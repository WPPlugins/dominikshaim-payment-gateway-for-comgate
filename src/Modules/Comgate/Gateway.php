<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Modules\Comgate;

use Shaim\Comgate\WcCore\Log;
use Shaim\Comgate\WcCore\Order as CoreOrder;
use Shaim\Comgate\WcCore\Payment\Gateway as BaseGateway;
use Shaim\Comgate\WcCore\Payment\PaymentLogos;
use Shaim\Comgate\WcCore\Phone;
use Shaim\Comgate\WcSuite\Support\CaptureAmount;
use Shaim\Comgate\WcSuite\Support\LatePayment;
use Shaim\Comgate\WcSuite\Support\PaymentCompletion;
use Shaim\Comgate\WcSuite\Support\RefundLock;
use Shaim\Comgate\WcSuite\Support\RefundPairing;
use Shaim\Comgate\WcSuite\Support\RefundRecovery;
use WC_Order;

/**
 * Comgate payment gateway: creates a payment, redirects the customer, and
 * completes the order from the server-to-server notification (re-querying the
 * status for trust).
 */
class Gateway extends BaseGateway
{
    private const REFUND_LOCK_TTL = 300;

    private const REFUND_RECOVERY_META = '_shaim_comgate_refund_recovery';

    private const REFUND_RECOVERY_GENERATION_META = '_shaim_comgate_refund_recovery_generation';

    /** @var array<string,bool> */
    private array $releasedAuthorizationLocks = [];

    /** @var array<string,array{owner:string,state_key:string}> lock key => accepted refund of this request */
    private array $completedRefunds = [];

    /** Woo#411: Comgate platbu potvrdil, ale WooCommerce zaplaceni objednavky neulozil; notifikace dostane 503. */
    private bool $paymentNotStored = false;

    private ?RefundRecovery $refunds = null;

    /** Objednavka, jejiz castka omezuje metody, zatimco ji process_payment() zaklada u brany. */
    private ?WC_Order $amountOrder = null;

    public function __construct()
    {
        $this->id = 'shaim_comgate';
        $this->method_title = __('Shaim - Comgate', 'dominikshaim-payment-gateway-for-comgate');
        $this->method_description = __('Comgate payment gateway (card, bank buttons, Apple/Google Pay).', 'dominikshaim-payment-gateway-for-comgate');
        $this->has_fields = false;
        $this->supports = ['products', 'refunds'];

        $this->init_form_fields();
        $this->init_settings();
        $this->migrateVariableSymbolSource('id_order');

        $this->enableManagedProviderMethods();

        $this->title = (string) $this->get_option('title');
        $this->description = (string) $this->get_option('description');
        $this->enabled = (string) $this->get_option('enabled');

        // Akce objednavky a pole s castkou ke strzeni registruje Module::boot() (Woo#783).
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
    }

    /**
     * Comgate umi jen meny ze sveho ciselniku (shaim_comgate.php:104). U jine
     * meny se brana v PS originalu vubec nenabidne; replikujeme pres currency
     * guard v BaseGateway::is_available(), aby objednavka v nepodporovane mene
     * neskoncila chybou az na brane.
     *
     * @return string[]
     */
    protected function allowedCurrencies(): array
    {
        return ['CZK', 'EUR', 'PLN', 'HUF', 'USD', 'GBP', 'RON', 'HRK', 'NOK', 'SEK'];
    }

    /**
     * Splatky, tretiny a odlozenou platbu z nastaveni nabidne pokladna jen v pasmu, ktere
     * pro metodu uvadi Comgate (FinancingAmountBand). Ostatni metody i prazdny vyber
     * (method=ALL) zustavaji, jak byly.
     *
     * @return array<string,string>
     */
    protected function providerMethods(): array
    {
        $methods = parent::providerMethods();
        $payment = $this->paymentAmount();

        return $payment === null
            ? $methods
            : FinancingAmountBand::admitted($methods, $payment['cents'], $payment['currency']);
    }

    /**
     * Pole s vyberem ridi nastaveni, ne castka: brana vznika driv, nez ma kosik spocitany
     * total, a vyber metod se zuzi pri kazdem vykresleni pokladny znovu.
     *
     * @return void
     */
    protected function enableManagedProviderMethods(): void
    {
        $this->has_fields = parent::providerMethods() !== [];
    }

    /**
     * @param WC_Order $order
     *
     * @return string
     */
    protected function recordProviderMethod(WC_Order $order): string
    {
        $this->amountOrder = $order;
        try {
            return parent::recordProviderMethod($order);
        } finally {
            $this->amountOrder = null;
        }
    }

    /**
     * Cela platba vcetne dopravy v setinach meny, jak ji brana dostane jako `price`, a mena:
     * u zakladane platby total objednavky, na strance Zaplatit objednavku total te objednavky
     * (stejne jako WC_Payment_Gateway::get_order_total()), jinak total kosiku.
     *
     * @return array{cents:int,currency:string}|null
     */
    private function paymentAmount(): ?array
    {
        $order = $this->amountOrder;
        if ($order === null && function_exists('get_query_var')) {
            $orderPayId = absint(get_query_var('order-pay'));
            $orderPay = $orderPayId > 0 ? wc_get_order($orderPayId) : null;
            $order = $orderPay instanceof WC_Order ? $orderPay : null;
        }
        if ($order !== null) {
            return [
                'cents'    => (int) round((float) $order->get_total() * 100),
                'currency' => (string) $order->get_currency(),
            ];
        }
        if (!function_exists('WC') || !WC() || !WC()->cart) {
            return null;
        }

        return [
            'cents'    => (int) round((float) WC()->cart->get_total('edit') * 100),
            'currency' => get_woocommerce_currency(),
        ];
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            // Registracni odkaz s partnerskym kodem (?r=2FVG) - shoda s PS modulem
            // (shaim_comgate.php:1685). Provize za zprostredkovani uctu u Comgate.
            'setup'       => [
                'title'       => __('Comgate registration', 'dominikshaim-payment-gateway-for-comgate'),
                'type'        => 'title',
                'description' => sprintf(
                    /* translators: %s: link to the Comgate registration */
                    __('Don\'t have a Comgate account yet? %s. You will then find your credentials (Merchant ID and Secret) in the client portal app.comgate.eu -> Services -> Payment gateways -> your e-shop -> Shop connection.', 'dominikshaim-payment-gateway-for-comgate'),
                    '<a href="https://www.comgate.eu/cs/objednat?r=2FVG" target="_blank" rel="noopener">' . esc_html__('Register with Comgate', 'dominikshaim-payment-gateway-for-comgate') . '</a>'
                ),
            ],
            'enabled'     => ['title' => __('Enabled', 'dominikshaim-payment-gateway-for-comgate'), 'type' => 'checkbox', 'label' => __('Enable Comgate', 'dominikshaim-payment-gateway-for-comgate'), 'default' => 'no'],
            'title'       => ['title' => __('Title in checkout', 'dominikshaim-payment-gateway-for-comgate'), 'type' => 'text', 'default' => __('Online card payment', 'dominikshaim-payment-gateway-for-comgate')],
            'description' => ['title' => __('Description', 'dominikshaim-payment-gateway-for-comgate'), 'type' => 'textarea', 'default' => __('You will be redirected to the secure Comgate payment gateway.', 'dominikshaim-payment-gateway-for-comgate')],
            'merchant'    => ['title' => __('Merchant ID', 'dominikshaim-payment-gateway-for-comgate'), 'type' => 'text', 'default' => '', 'custom_attributes' => ['autocomplete' => 'off', 'autocapitalize' => 'off', 'autocorrect' => 'off', 'spellcheck' => 'false']],
            'secret'      => ['title' => __('Password (secret)', 'dominikshaim-payment-gateway-for-comgate'), 'type' => 'password', 'default' => '', 'custom_attributes' => ['autocomplete' => 'new-password', 'autocapitalize' => 'off', 'autocorrect' => 'off', 'spellcheck' => 'false']],
            'test'        => ['title' => __('Test mode', 'dominikshaim-payment-gateway-for-comgate'), 'type' => 'checkbox', 'label' => __('Use test environment', 'dominikshaim-payment-gateway-for-comgate'), 'default' => 'no'],
            'preauth'     => ['title' => __('Pre-authorization', 'dominikshaim-payment-gateway-for-comgate'), 'type' => 'checkbox', 'label' => __('Only block the amount and deduct it from the order later', 'dominikshaim-payment-gateway-for-comgate'), 'default' => 'no'],
            'vs_source'   => $this->variableSymbolField(),
        ];

        $this->form_fields = $this->parityFields($this->form_fields);
        // 2026-12-08 - Woo#590 (parita PS "Zobrazeni platebnich log"): vychozi nezobrazovat, obchod beze zmeny
        $this->form_fields[PaymentLogos::FIELD] = PaymentLogos::field();
    }

    protected function client(): Client
    {
        return new Client(
            (string) $this->get_option('merchant'),
            (string) $this->get_option('secret'),
            $this->get_option('test') === 'yes'
        );
    }

    /**
     * Mapuje ISO kod zeme na hodnotu prijatelnou pro Comgate create endpoint.
     *
     * Replikuje HandleCountry() z PS originalu (shaim_comgate.php:675): jen kody
     * z ciselniku Comgate se posilaji primo; jakykoli jiny (vc. prazdneho nebo
     * neznameho) se prevede na 'ALL', protoze u zalozeni platby Comgate neznamy
     * country kod odmitne. Pro zjisteni metod by se naopak country vynechalo
     * uplne - to ale tahle brana nepouziva (posila method=ALL).
     */
    private function handleCountry(string $iso, string $currency): string
    {
        // 2026-12-05 - Woo#471 (parita PS#841, slave-app#25439): region platby patri k mene, ne k fakturacni zemi. Objednavka
        // v CZK se slovenskou adresou posilala country=SK a curr=CZK, coz brana odmita chybou 1308; podle apidoc.comgate.cz
        // se country "nevaze k zemi, z niz nakupuje zakaznik" a musi sedet s menou (CZ s CZK, SK s EUR, PL s PLN). Tabulka
        // jako PS HandleCountry(); mena mimo ni plati dal podle zeme. Skutecna zeme platce jde v billingAddrCountry (3DS).
        $currencyRegions = ['CZK' => 'CZ', 'EUR' => 'SK', 'USD' => 'US', 'PLN' => 'PL', 'HUF' => 'HU', 'GBP' => 'GB', 'RON' => 'RO', 'NOK' => 'NO', 'SEK' => 'SE'];
        if (isset($currencyRegions[$currency])) {
            return $currencyRegions[$currency];
        }

        // 2026-10-23 - vycet regionu z apidoc.comgate.cz (create, parametr country) jako PS HandleCountry():
        // Slovinsko SI a Svedsko SE (SL a SV jsou ISO kody Sierry Leone a Salvadoru), Recko je region EL.
        if ($iso === 'GR') {
            $iso = 'EL';
        }
        $allowed = [
            'AT', 'BE', 'CY', 'CZ', 'DE', 'EE', 'EL', 'ES', 'FI', 'FR', 'GB',
            'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'NO', 'PL',
            'PT', 'RO', 'SI', 'SK', 'SE', 'US',
        ];

        return in_array($iso, $allowed, true) ? $iso : 'ALL';
    }

    /**
     * @param int $order_id
     * @return array{result:string,redirect?:string}
     */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return ['result' => 'failure'];
        }

        $preauthorization = $this->get_option('preauth', 'no') === 'yes';
        $creationLock = '';
        if ($preauthorization) {
            $creationLock = $this->acquireAuthorizationLock($order->get_id());
            if ($creationLock === '') {
                wc_add_notice(__('The payment is currently being processed. Please try again.', 'dominikshaim-payment-gateway-for-comgate'), 'error');

                return ['result' => 'failure'];
            }
        }

        try {
            if ($preauthorization) {
                $fresh = $this->freshOrder($order);
                if (!$fresh instanceof WC_Order || $fresh->get_payment_method() !== $this->id) {
                    return ['result' => 'failure'];
                }
                $order = $fresh;
                if ($this->everPaid($order)
                    || $this->activeAuthorization($order) !== null
                    || $this->pendingAuthorization($order) !== null) {
                    wc_add_notice(__('There is already an active or being processed pre-authorization for the order.', 'dominikshaim-payment-gateway-for-comgate'), 'error');

                    return ['result' => 'failure'];
                }
            }

            $variableSymbol = $this->configuredVariableSymbol($order);
            if ($variableSymbol === '') {
                (new Log('comgate'))->error('Objednavka #' . $order->get_id() . ' nema platny variabilni symbol.');
                wc_add_notice(__('The payment could not be initiated. Please try again.', 'dominikshaim-payment-gateway-for-comgate'), 'error');

                return ['result' => 'failure'];
            }

            $providerMethod = $this->recordProviderMethod($order);
            $requestedMethod = $providerMethod !== '' ? $providerMethod : 'ALL';

            // 2026-11-27 - Woo#323 CG-05: Zaplatit znovu i navrat z platebni stranky do pokladny se stejnym kosikem
            // zakladaly pokazde novou platbu a predchozi zustala u Comgate zaplatitelna, takze zakaznik zaplatil obe
            // (testovaci prostredi Comgate 27. 11.). Otevrenou platbu se shodnou castkou, menou, metodou a rezimem
            // proto pouzijeme znovu jako PS repeat.php (PAY-A-02), slave-app a Woo GoPay (PAY-A-08). Kolo 2 (N-02):
            // cekajici platbu, kterou znovu pouzit nejde (jina castka, mena nebo metoda), pred zalozenim nove zrusime
            // jako PS a slave-app. Kolo 3 (R323-N1): kdyz storno neprojde, nova platba nevznikne (PS repeat.php:243-260),
            // jinak by zustaly dve zaplatitelne platby. Predautorizaci hlida jeji vlastni zamek vyse.
            if (!$preauthorization) {
                $previous = $this->previousPayment($order, $requestedMethod);
                if ($previous['reuse'] !== '') {
                    $order->update_status('pending', __('Awaiting Comgate payment.', 'dominikshaim-payment-gateway-for-comgate'));
                    $order->save();

                    return ['result' => 'success', 'redirect' => $previous['reuse']];
                }
                if ($previous['cancel'] !== '' && !$this->cancelReplacedPayment($order, $previous['cancel'])) {
                    wc_add_notice(__('The previous payment status could not be verified at this time. Please try again in a moment.', 'dominikshaim-payment-gateway-for-comgate'), 'error');

                    return ['result' => 'failure'];
                }
            }

            // Region platby (parametr country) urcuje, ktere platebni metody Comgate nabidne, a musi sedet s menou
            // objednavky (Woo#471); fakturacni zeme rozhoduje jen u meny mimo ciselnik brany, neznama zeme -> 'ALL'.
            $country = $this->handleCountry(strtoupper((string) $order->get_billing_country()), strtoupper((string) $order->get_currency()));
            $localeParts = preg_split('/[-_]/', (string) get_locale()) ?: [];
            $language = strtolower((string) ($localeParts[0] ?? ''));
            $language = preg_match('/^[a-z]{2}$/', $language) === 1 ? $language : '';
            $language = in_array($language, ['nb', 'nn'], true) ? 'no' : $language;
            $allowedLanguages = ['bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fr', 'hr', 'hu', 'it', 'lt', 'lv', 'nl', 'no', 'pl', 'pt', 'ro', 'ru', 'sl', 'sk', 'sv', 'uk', 'vi'];

            // Navratova URL zakaznika (prohlizec). Bez ni Comgate pouzije staticke URL
            // z merchant panelu (typicky kosik) - po zaplaceni pak zakaznik skonci na
            // prazdnem kosiku. url_paid/url_pending/url_cancelled smerujeme na vlastni
            // navratovy handler (handleReturn), ktery posle na dekovaci stranku.
            $returnUrl = add_query_arg(
                [
                    'wc-api' => 'shaim_comgate_return',
                    'order'  => $order->get_id(),
                    'key'    => $order->get_order_key(),
                ],
                home_url('/')
            );

            // 2026-10-23 - od 1. 8. 2024 chce Comgate u karetni platby jmeno platce a e-mail nebo telefon
            // (fullName, phone ve tvaru +420777112233) a pro 3DS fakturacni adresu se zemi ISO alpha-2, jako PS
            // shaim_comgate validation.php. Prazdne hodnoty se neposilaji.
            $payer = array_filter([
                'fullName'              => trim(trim((string) $order->get_billing_first_name()) . ' ' . trim((string) $order->get_billing_last_name())),
                'phone'                 => Phone::e164((string) $order->get_billing_phone(), (string) $order->get_billing_country()),
                'billingAddrCity'       => trim((string) $order->get_billing_city()),
                'billingAddrStreet'     => trim((string) $order->get_billing_address_1()),
                'billingAddrPostalCode' => (string) preg_replace('/\s+/', '', (string) $order->get_billing_postcode()),
                'billingAddrCountry'    => strtoupper(trim((string) $order->get_billing_country())),
            ], static function (string $value): bool {
                return $value !== '';
            });

            $result = $this->client()->createPayment([
                'price'         => (string) (int) round((float) $order->get_total() * 100),
                'curr'          => $order->get_currency(),
                'label'         => substr('Obj ' . $order->get_order_number(), 0, 16),
                'refId'         => $variableSymbol,
                'payerId'       => (string) $order->get_id(),
                'email'         => $order->get_billing_email(),
                'country'       => $country,
                'lang'          => in_array($language, $allowedLanguages, true) ? $language : 'cs',
                'url_paid'      => $returnUrl,
                'url_pending'   => $returnUrl,
                'url_cancelled' => $returnUrl,
                'method'        => $requestedMethod,
                'preauth'       => $preauthorization ? 'true' : 'false',
            ] + $payer);

            if (!$result['ok'] || $result['redirect'] === '') {
                (new Log('comgate'))->error('Zalozeni platby selhalo u objednavky #' . $order->get_id() . ': ' . $result['raw']);
                wc_add_notice(__('The payment could not be initiated. Please try again.', 'dominikshaim-payment-gateway-for-comgate'), 'error');

                return ['result' => 'failure'];
            }

            // _shaim_comgate_transid = posledni transId (kompatibilita/zobrazeni). Vedle nej
            // udrzujeme seznam vsech zalozenych transId, aby pri opakovani platby (novy
            // pokus = novy transId) sla potvrdit i drive zalozena, ale az pozdeji
            // zaplacena transakce.
            $order->update_meta_data('_shaim_comgate_transid', $result['transId']);
            // 2026-11-27 - Woo#323 CG-05: platebni stranka posledni platby pro navrat zakaznika k otevrene platbe.
            $order->update_meta_data('_shaim_comgate_open_payment', [
                'transId' => $result['transId'],
                'url'     => $result['redirect'],
                'method'  => $requestedMethod,
                'preauth' => $preauthorization ? 'yes' : 'no',
            ]);
            $this->rememberTransId($order, $result['transId']);
            $this->rememberProviderReference(
                $order,
                '_shaim_comgate_variable_symbols',
                $result['transId'],
                $variableSymbol
            );
            if ($preauthorization) {
                $order->update_meta_data('_shaim_comgate_preauth_state', 'requested');
                $order->update_meta_data('_shaim_comgate_preauth_amount', (string) (int) round((float) $order->get_total() * 100));
                $this->writeAuthorizationRecord(
                    $order,
                    $result['transId'],
                    'requested',
                    (int) round((float) $order->get_total() * 100),
                    $order->get_currency()
                );
            }
            $order->update_status('pending', __('Awaiting Comgate payment.', 'dominikshaim-payment-gateway-for-comgate'));
            $order->save();

            return ['result' => 'success', 'redirect' => $result['redirect']];
        } finally {
            $this->releaseAuthorizationLock($creationLock);
        }
    }

    /**
     * Server-to-server notification (WC API: /wc-api/shaim_comgate).
     *
     * Trust model: nothing from the request is believed. We re-query the status
     * server-to-server and take the order reference, amount and currency from the
     * re-queried response (not from $_REQUEST). The transId must also match the
     * one we stored when creating the payment, so a real PAID transaction cannot
     * be replayed onto someone else's order.
     */
    public function handleCallback(): void
    {
        $transId = isset($_REQUEST['transId']) ? sanitize_text_field(wp_unslash($_REQUEST['transId'])) : '';

        if ($transId === '') {
            status_header(400);
            echo 'code=1&message=missing transId';
            exit;
        }

        $status = $this->client()->getStatus($transId);

        // Stav se nepodarilo zjistit - vypadek brany, prazdna nebo chybova
        // odpoved (code != 0). "code=0&message=OK" znamena pro Comgate
        // "notifikace zpracovana" a uz ji nikdy nezopakuje, takze zaplacena
        // objednavka by zustala natrvalo nezaplacena. Docasna chyba (503 +
        // code=1) branu vyzve k opakovani. Neplest s "objednavka neni nase" -
        // to je platny vysledek a potvrzeni dostane.
        if (($status['code'] ?? '') !== '0' || ($status['refId'] ?? '') === '') {
            (new Log('comgate'))->error(
                'Callback: stav transakce ' . $transId . ' se nepodarilo zjistit (code='
                . ($status['code'] ?? '-') . ', message=' . ($status['message'] ?? '') . ').'
            );
            status_header(503);
            echo 'code=1&message=status unavailable';
            exit;
        }

        // payerId je oddelena interni identita objednavky. Legacy platby ji
        // neposilaly, proto u nich zustava puvodni fallback pres refId.
        $orderId = isset($status['payerId']) && ctype_digit((string) $status['payerId'])
            ? (int) $status['payerId']
            : (int) $status['refId'];
        $order = wc_get_order($orderId);

        if (!$order instanceof WC_Order || $order->get_payment_method() !== $this->id) {
            status_header(200);
            echo 'code=0&message=OK';
            exit;
        }

        // transId musi sedet s nekterym z drive zalozenych (opakovany pokus = vic
        // transId). Fallback na jednoduche _shaim_comgate_transid u starych objednavek.
        if (!$this->transIdMatches($order, $transId)) {
            (new Log('comgate'))->error('Callback: transId nesouhlasi u objednavky #' . $order->get_id());
            status_header(200);
            echo 'code=0&message=OK';
            exit;
        }

        if (!$this->providerReferenceMatches($order, $transId, (string) $status['refId'])) {
            (new Log('comgate'))->error('Callback: refId nesouhlasi u objednavky #' . $order->get_id());
            status_header(200);
            echo 'code=0&message=OK';
            exit;
        }

        $state = (string) ($status['status'] ?? '');
        if (in_array($state, ['AUTHORIZED', 'PAID', 'CANCELLED'], true)) {
            $lock = $this->acquireAuthorizationLock($order->get_id());
            if ($lock === '') {
                status_header(503);
                echo 'code=1&message=order busy';
                exit;
            }

            try {
                $fresh = $this->freshOrder($order);
                if (!$fresh instanceof WC_Order) {
                    status_header(503);
                    echo 'code=1&message=order reload failed';
                    exit;
                }
                if ($fresh instanceof WC_Order
                    && $fresh->get_payment_method() === $this->id
                    && $this->transIdMatches($fresh, $transId)
                    && $this->providerReferenceMatches($fresh, $transId, (string) $status['refId'])
                ) {
                    $this->paymentNotStored = false;
                    $this->applyCallbackStatus($fresh, $transId, $state, $status, $lock);
                }
            } finally {
                $this->releaseAuthorizationLock($lock);
            }
            // 2026-12-03 - Woo#411: "code=0&message=OK" by notifikaci uzavrelo a zaplacena objednavka by zustala cekat na platbu.
            if ($this->paymentNotStored) {
                status_header(503);
                echo 'code=1&message=payment not stored';
                exit;
            }
        } elseif ($state === 'PENDING') {
            // PENDING = zakaznik jeste plati (napr. bankovni prevod). Objednavka
            // zustava v on-hold/pending - zadnou zmenu stavu neprovadime, jen
            // potvrdime prijem notifikace. Zabranime nahodnemu prepsani stavu
            // napr. po navratu zakaznika pred dokoncenim bankovniho prevodu.
        }

        status_header(200);
        echo 'code=0&message=OK';
        exit;
    }

    /**
     * @param array<string,string> $actions
     * @param mixed $order
     * @return array<string,string>
     */
    public function orderActions(array $actions, $order = null): array
    {
        if (!$order instanceof WC_Order) {
            return $actions;
        }

        $own = $order->get_payment_method() === $this->id;
        $pending = $this->pendingAuthorization($order);
        $active = $this->activeAuthorization($order);
        if ($pending !== null) {
            if ($pending['pending_action'] === 'cancel') {
                $actions['shaim_comgate_cancel'] = __('Comgate: verify and complete the cancellation of the pre-authorization', 'dominikshaim-payment-gateway-for-comgate');
            } elseif ($own) {
                $actions['shaim_comgate_capture'] = __('Comgate: verify and complete the pre-authorization capture', 'dominikshaim-payment-gateway-for-comgate');
            }
        } elseif ($active !== null) {
            if (LatePayment::allowsCapture($order, $this->id, $active['id'])) {
                $actions['shaim_comgate_capture'] = __('Comgate: capture the pre-authorization', 'dominikshaim-payment-gateway-for-comgate');
            }
            $actions['shaim_comgate_cancel'] = __('Comgate: cancel pre-authorization', 'dominikshaim-payment-gateway-for-comgate');
        }

        if ($own && $this->refundRecovery($order) !== null) {
            $actions['shaim_comgate_clear_refund_uncertain'] = __('Comgate: unblock refund after checking the portal', 'dominikshaim-payment-gateway-for-comgate');
        }

        return $actions;
    }

    /** @param mixed $order */
    public function clearUncertainRefund($order): void
    {
        if (!$order instanceof WC_Order || $order->get_payment_method() !== $this->id) {
            return;
        }

        $recovery = $this->refundRecovery($order);
        if ($recovery === null) {
            return;
        }

        $this->refunds()->clearUncertain(
            $order,
            $recovery,
            __('Comgate: the refund block was manually removed after checking the portal. Start another refund only if the previous one was not processed.', 'dominikshaim-payment-gateway-for-comgate'),
            $this->id
        );
    }

    /**
     * WooCommerce zapsal vraceni, ktere Comgate v tomto pozadavku prijal: stav se sparuje s ID vraceni
     * a zamek se uvolni. Bezi jako posledni handler woocommerce_order_refunded (RefundPairing::pairLast).
     *
     * @param mixed $orderId
     * @param mixed $refundId
     */
    public function releaseCompletedRefundLock($orderId, $refundId = 0): void
    {
        $this->refunds()->releaseCompleted($orderId, $refundId, $this->completedRefunds, $this->id);
    }

    /** @param mixed $order */
    public function captureAuthorization($order): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }

        $this->runAuthorizationAction($order, 'capture');
    }

    /** @param mixed $order */
    public function cancelAuthorization($order): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }

        $this->runAuthorizationAction($order, 'cancel');
    }

    /** @param mixed $order */
    public function renderCaptureAmountField($order): void
    {
        if (!$order instanceof WC_Order || $order->get_payment_method() !== $this->id) {
            return;
        }

        $pending = $this->pendingAuthorization($order);
        if ($pending !== null && $pending['pending_action'] === 'cancel') {
            return;
        }
        if ($pending !== null) {
            $amountCents = (int) $pending['capture_amount'];
            $currency = (string) $pending['currency'];
        } else {
            $active = $this->activeAuthorization($order);
            if ($active !== null && !LatePayment::allowsCapture($order, $this->id, $active['id'])) {
                return;
            }
            $amountCents = $active !== null ? (int) $active['amount'] : 0;
            $currency = $active !== null ? (string) $active['currency'] : '';
        }
        if ($amountCents <= 0) {
            return;
        }

        $amount = number_format($amountCents / 100, 2, '.', '');
        echo '<p class="form-field form-field-wide">';
        echo '<label for="shaim_comgate_capture_amount">' . esc_html__('Comgate amount to capture', 'dominikshaim-payment-gateway-for-comgate') . '</label>';
        echo '<input type="text" inputmode="decimal" pattern="' . esc_attr(CaptureAmount::pattern($currency)) . '" title="' . esc_attr(CaptureAmount::hint()) . '" name="shaim_comgate_capture_amount" id="shaim_comgate_capture_amount" value="' . esc_attr($amount) . '">';
        echo '</p>';
    }

    private function runAuthorizationAction(WC_Order $order, string $action): void
    {
        $lock = $this->acquireAuthorizationLock($order->get_id());
        if ($lock === '') {
            (new Log('comgate'))->error('Preautorizace: objednavka #' . $order->get_id() . ' je uzamcena jinym pozadavkem.');

            return;
        }

        try {
            $fresh = $this->freshOrder($order);
            if (!$fresh instanceof WC_Order) {
                return;
            }

            $recoveredCaptureAmount = 0;
            $pending = $this->pendingAuthorization($fresh);
            // Objednavce prevedene na jinou platebni metodu jde blokaci jen zrusit (Woo#786).
            if ($fresh->get_payment_method() !== $this->id
                && ($action !== 'cancel' || ($pending !== null && $pending['pending_action'] !== 'cancel'))) {
                return;
            }
            if ($pending !== null) {
                $recoveredCaptureAmount = (int) $pending['capture_amount'];
                if ($pending['state'] === 'captured_pending_local') {
                    $this->recoverConfirmedCapture(
                        $fresh,
                        (string) $pending['id'],
                        (int) $pending['capture_amount'],
                        $lock
                    );

                    return;
                }
                $resolved = $this->reconcileAuthorization(
                    $fresh,
                    (string) $pending['id'],
                    (string) $pending['pending_action'],
                    (int) $pending['capture_amount'],
                    true,
                    $lock
                );
                if ($resolved !== 'authorized') {
                    return;
                }
                $fresh = $this->freshOrder($fresh);
                if (!$fresh instanceof WC_Order) {
                    return;
                }
            }

            $active = $this->activeAuthorization($fresh);
            if ($active === null
                || ($action === 'capture' && !LatePayment::allowsCapture($fresh, $this->id, $active['id']))) {
                return;
            }

            $transId = (string) $active['id'];
            $amount = (int) $active['amount'];
            if ($action === 'capture') {
                $amount = $recoveredCaptureAmount > 0
                    && (!isset($_POST['shaim_comgate_capture_amount']) || $_POST['shaim_comgate_capture_amount'] === '')
                    ? $recoveredCaptureAmount
                    : $this->requestedCaptureAmount($amount, (string) $active['currency']);
                if ($amount === null) {
                    $fresh->add_order_note(CaptureAmount::unreadableNote('Comgate'));
                    $fresh->save();

                    return;
                }
                if ($amount <= 0 || $amount > (int) $active['amount']) {
                    $fresh->add_order_note(__('Comgate: the amount to capture must be greater than 0 and no greater than the pre-authorized amount.', 'dominikshaim-payment-gateway-for-comgate'));
                    $fresh->save();

                    return;
                }
            }

            $nextState = $action === 'capture' ? 'capturing' : 'cancelling';
            $this->writeAuthorizationRecord(
                $fresh,
                $transId,
                $nextState,
                (int) $active['amount'],
                (string) $active['currency'],
                $action === 'capture' ? $amount : 0,
                $action
            );
            $fresh->update_meta_data('_shaim_comgate_active_authorization', $transId);
            $fresh->update_meta_data('_shaim_comgate_preauth_state', $nextState);
            $fresh->update_meta_data('_shaim_comgate_preauth_pending_action', $action);
            if ($action === 'capture') {
                $fresh->update_meta_data('_shaim_comgate_preauth_capture_amount', (string) $amount);
            }
            // Durable claim is saved before the external side effect. A process
            // death can therefore be recovered by status reconciliation.
            $fresh->save();

            try {
                $result = $action === 'capture'
                    ? $this->client()->capturePreauthorization($transId, $amount)
                    : $this->client()->cancelPreauthorization($transId);
            } catch (\Throwable $e) {
                $this->reconcileAuthorization($fresh, $transId, $action, $amount, false, $lock);

                return;
            }

            if (!empty($result['ok'])) {
                if ($action === 'capture') {
                    $this->completeCapture($fresh, $transId, $amount, __('Comgate: the pre-authorized amount was captured.', 'dominikshaim-payment-gateway-for-comgate'), $lock);
                } else {
                    $this->completeCancellation($fresh, $transId, $lock);
                }

                return;
            }

            if (!empty($result['uncertain'])) {
                $this->reconcileAuthorization($fresh, $transId, $action, $amount, false, $lock);

                return;
            }

            // 2026-12-16 - Woo#786: odmitnutou akci rozhodne skutecny stav u brany. Blokaci, ktera mezitim propadla nebo ji nekdo
            // vyridil v portalu, by modul jinak nabizel dal.
            $this->reconcileAuthorization($fresh, $transId, $action, $amount, true, $lock, $action === 'capture'
                ? __('Comgate: the capture was declined by the provider; the pre-authorization remains active.', 'dominikshaim-payment-gateway-for-comgate')
                : __('Comgate: the cancellation was refused by the provider, the pre-authorization remains active.', 'dominikshaim-payment-gateway-for-comgate'));
        } finally {
            $this->releaseAuthorizationLock($lock);
        }
    }

    /**
     * @param array<string,string> $status
     */
    private function applyCallbackStatus(
        WC_Order $order,
        string $transId,
        string $state,
        array $status,
        string $lock = '',
        string $paidNote = ''
    ): void {
        if ($state === 'AUTHORIZED') {
            if (!$this->amountMatches($order, $status)) {
                return;
            }
            $known = ($this->authorizationRecords($order)[$transId]['state'] ?? '') === 'authorized';
            $this->writeAuthorizationRecord(
                $order,
                $transId,
                'authorized',
                (int) $status['price'],
                (string) $status['curr']
            );
            $this->syncActiveAuthorization($order);
            if (LatePayment::keepsCancelled($order)) {
                // 2026-12-05 - Woo#490 (PS RCK-PAY-22, RCK-PAY-25): on-hold obnovil objednavku zrusenou obchodnikem, odepsal sklad
                // a poslal zakaznikovi e-mail. Predautorizace se jen zapise (akce objednavky ji strhne nebo zrusi), poznamka jednou.
                if (!$known) {
                    LatePayment::noteAuthorization($order, 'Comgate', $transId);
                }
            } elseif (!LatePayment::awaitsPayment($order) || !LatePayment::allowsCapture($order, $this->id, $transId)) {
                // 2026-12-16 - Woo#786: objednavku uz obchodnik prevedl dal nebo ji zaplatila jina platba. Stav se nemeni, blokaci
                // nabidnou akce objednavky. Dosud se zahodila bez poznamky a zakaznikovi drzela, dokud nepropadla.
                if (!$known && ($this->authorizationRecords($order)[$transId]['state'] ?? '') === 'authorized') {
                    $order->add_order_note(__('Comgate: the amount was pre-authorized.', 'dominikshaim-payment-gateway-for-comgate'));
                }
            } elseif ($this->pendingAuthorization($order) === null && $this->activeAuthorization($order) !== null) {
                $order->update_status('on-hold', __('Comgate: the amount was pre-authorized.', 'dominikshaim-payment-gateway-for-comgate'));
            }
            $order->save();

            return;
        }

        if ($state === 'PAID') {
            // Pred kontrolou castky: druha uhrada starsi platbou muze nest i drivejsi castku objednavky.
            $this->reportSecondPayment($order, $transId, $status);
            $outsideCapture = $this->captureOutsideAdministration($order, $transId, $status);
            if (!$this->paymentAmountMatches($order, $transId, $status, $outsideCapture)) {
                (new Log('comgate'))->error('Callback: castka/mena platby ' . $transId . ' nesouhlasi u objednavky #' . $order->get_id());
                $this->reportAmountMismatch($order, $transId, $status);

                return;
            }

            $captureAmount = $this->recordCaptureAmount($order, $transId);
            $preauthorization = $this->hasPreauthorizationContext($order, $transId);
            if ($this->locallyPaid($order)) {
                if ($preauthorization) {
                    $this->writeAuthorizationRecord($order, $transId, 'captured', 0, '', $captureAmount);
                    $order->save();
                }

                return;
            }
            // 2026-11-14 - Woo#169: opakovana notifikace nebo navrat k platbe, kterou modul u zrusene objednavky jen zapsal.
            if (LatePayment::recorded($order, $transId)) {
                return;
            }
            // Objednavku zrusenou obchodnikem platba neobnovi (PS RCK-PAY-09). Strzeni, o ktere obchodnik
            // pozadal v administraci objednavky (castka ke strzeni v zaznamu preautorizace), ji obnovi dal jako v PS.
            // Strzeni mimo administraci (Woo#666) castku ke strzeni v zaznamu nema, zrusenou objednavku tedy neobnovi.
            $this->completeCapture(
                $order,
                $transId,
                $outsideCapture > 0 ? $outsideCapture : $captureAmount,
                $outsideCapture > 0
                    ? __('Comgate: the pre-authorization was captured outside the e-shop administration.', 'dominikshaim-payment-gateway-for-comgate')
                    : ($paidNote !== '' ? $paidNote : __('Comgate: payment received.', 'dominikshaim-payment-gateway-for-comgate')),
                $lock,
                $preauthorization,
                $captureAmount === 0 && LatePayment::keepsCancelled($order)
            );

            return;
        }

        if ($state === 'CANCELLED') {
            $this->completeCancellation(
                $order,
                $transId,
                $lock,
                $this->hasPreauthorizationContext($order, $transId),
                true
            );
        }
    }

    /**
     * 2026-11-27 - Woo#323 CG-02: zaplacena platba u objednavky, kterou uz zaplatila jina platba (opakovana platba
     * pres Zaplatit nebo drive otevrena platba), se tise zahodila a obchodnik se o druhe uhrade nedozvedel. Poznamka
     * vznika jednou na platbu, opakovana notifikace ji neopakuje (PS RCK-PAY-11, Woo GoPay a ThePay PAY-A-08).
     *
     * @param WC_Order             $order
     * @param string               $transId
     * @param array<string,string> $status
     *
     * @return void
     */
    private function reportSecondPayment(WC_Order $order, string $transId, array $status): void
    {
        if (!$this->locallyPaid($order)) {
            return;
        }
        $firstPaymentId = (string) $order->get_transaction_id();
        if ($firstPaymentId === '') {
            // 2026-12-05 - Woo#490: platba objednavky prevedene obchodnikem dal bez platby skoncila tise bez ID transakce
            // a poznamky (PS ji ohlasi, Besteron RECORD_MOVED zapise).
            LatePayment::recordMoved($order, 'Comgate', $transId);

            return;
        }
        $reported = $order->get_meta('_shaim_comgate_second_payments');
        $reported = is_array($reported) ? array_values(array_map('strval', $reported)) : [];
        if ($firstPaymentId === $transId || in_array($transId, $reported, true)) {
            return;
        }

        $reported[] = $transId;
        $order->update_meta_data('_shaim_comgate_second_payments', $reported);
        $order->add_order_note(
            sprintf(
                /* translators: 1: ID of the second payment, 2: amount, 3: currency, 4: ID of the payment that paid the order */
                __('Comgate: The order was paid a second time, by payment %1$s (%2$s %3$s). It was first paid by payment %4$s. Refund one of the payments to the customer.', 'dominikshaim-payment-gateway-for-comgate'),
                $transId,
                number_format((int) ($status['price'] ?? 0) / 100, 2, '.', ''),
                (string) ($status['curr'] ?? ''),
                $firstPaymentId
            )
        );
        $order->save();
    }

    /**
     * 2026-11-27 - Woo#323 kolo 3 (R323-N1): zaplacena platba s jinou castkou nebo menou, nez ma nezaplacena objednavka
     * (obchodnik objednavku upravil a zakaznik zaplatil starsi platbu), skoncila jen v logu bez ID platby a obchodnik
     * se o penezich nedozvedel. Poznamka vznika jednou na platbu s castkou a menou podle stavu z Comgate a s castkou
     * objednavky, jako PS shaim_comgate.php:2340-2352. Zaplacenou objednavku hlasi reportSecondPayment().
     *
     * @param WC_Order             $order
     * @param string               $transId
     * @param array<string,string> $status
     *
     * @return void
     */
    private function reportAmountMismatch(WC_Order $order, string $transId, array $status): void
    {
        $reported = $order->get_meta('_shaim_comgate_mismatch_payments');
        $reported = is_array($reported) ? array_values(array_map('strval', $reported)) : [];
        if ($this->locallyPaid($order) || in_array($transId, $reported, true)) {
            return;
        }

        $reported[] = $transId;
        $order->update_meta_data('_shaim_comgate_mismatch_payments', $reported);
        // 2026-12-09 - Woo#637: po dilcim strzeni nese poznamka pozadovanou castku strzeni, castka objednavky by se rovnala
        // zaplacene cele blokaci (PS shaim_comgate uvadi ocekavanou castku stejne).
        $partialCapture = $this->partialCaptureAmount($order, $transId);
        $order->add_order_note(
            sprintf(
                /* translators: 1: payment ID, 2: paid amount, 3: payment currency, 4: order total, 5: order currency */
                __('Comgate: Payment %1$s was paid in the amount of %2$s %3$s, but the order total is %4$s %5$s, so the module did not mark it as paid. Verify the payment and refund it to the customer if needed.', 'dominikshaim-payment-gateway-for-comgate'),
                $transId,
                number_format((int) ($status['price'] ?? 0) / 100, 2, '.', ''),
                (string) ($status['curr'] ?? ''),
                $partialCapture > 0 ? number_format($partialCapture / 100, 2, '.', '') : number_format((float) $order->get_total(), 2, '.', ''),
                $order->get_currency()
            )
        );
        // 2026-12-05 - Woo#490: objednavka cekala dal na platbu, nikdo nedostal e-mail a WooCommerce ji po dobe drzeni zasob
        // zrusil. Ceka proto na rucni posouzeni (on-hold) jako u CSOB, GP webpay a PayPalu; zrusenou obchodnikem, vracenou
        // ani smazanou objednavku stav nemeni, objednavka uz on-hold dostane jen poznamku.
        if (LatePayment::keepsCancelled($order) || $order->has_status(['refunded', 'trash'])) {
            $order->save();
        } else {
            $order->update_status('on-hold');
        }
    }

    private function reconcileAuthorization(
        WC_Order $order,
        string $transId,
        string $action,
        int $captureAmount,
        bool $allowAuthorizedRecovery,
        string $lock = '',
        string $declinedNote = ''
    ): string {
        try {
            $status = $this->client()->getStatus($transId);
        } catch (\Throwable $e) {
            $status = [];
        }

        $state = (string) ($status['status'] ?? '');
        if (($status['code'] ?? '') === '0'
            && $this->providerReferenceMatches($order, $transId, (string) ($status['refId'] ?? ''))
            && $this->transIdMatches($order, $transId)) {
            if ($state === 'PAID' && $this->paymentAmountMatches($order, $transId, $status, $captureAmount)) {
                $this->completeCapture(
                    $order,
                    $transId,
                    $captureAmount,
                    __('Comgate: the provider confirmed the pre-authorization capture during reconciliation.', 'dominikshaim-payment-gateway-for-comgate'),
                    $lock
                );

                return 'paid';
            }
            if ($state === 'CANCELLED') {
                // Obchodnik chtel strhnout: blokaci zrusila brana (pozdni platba z banky pak objednavku obnovi), ne on.
                $this->completeCancellation($order, $transId, $lock, true, $action === 'capture');

                return 'cancelled';
            }
            if ($state === 'AUTHORIZED'
                && $this->amountMatches($order, $status)
                && $allowAuthorizedRecovery
                && $declinedNote === '') {
                $this->restoreAuthorization($order, $transId, __('Comgate: the previous unfinished action has been verified, the pre-authorization is still active.', 'dominikshaim-payment-gateway-for-comgate'));

                return 'authorized';
            }
        }

        if ($declinedNote !== '') {
            $this->restoreAuthorization($order, $transId, $declinedNote);

            return 'authorized';
        }

        $this->markAuthorizationForReview($order, $transId, $action, $captureAmount);

        return 'manual_review';
    }

    /**
     * @param WC_Order $order
     * @param string   $transId
     * @param int      $captureAmount
     * @param string   $note
     * @param string   $lock
     * @param bool     $preauthorization
     * @param bool     $keepCancelled 2026-11-14 - Woo#169: zrusenou objednavku nezaplatit, platbu jen zapsat (LatePayment)
     *
     * @return void
     */
    private function completeCapture(
        WC_Order $order,
        string $transId,
        int $captureAmount,
        string $note,
        string $lock = '',
        bool $preauthorization = true,
        bool $keepCancelled = false
    ): void {
        $locallyPaid = $this->locallyPaid($order);
        $displayAmount = $captureAmount > 0
            ? $captureAmount
            : (int) round((float) $order->get_total() * 100);
        $order->update_meta_data('_shaim_comgate_transid', $transId);
        $order->update_meta_data('_shaim_comgate_ever_paid', 'yes');
        if (!$preauthorization) {
            $order->save();
            $this->releaseAuthorizationLock($lock);
            if ($keepCancelled) {
                LatePayment::record($order, 'Comgate', $transId);
            } elseif (!$locallyPaid) {
                // 2026-12-03 - Woo#411: payment_complete() po chybe ciziho hooku pred ulozenim vrati false a objednavka dal
                // ceka na platbu. Navrat se necetl a notifikace dostala potvrzeni, Comgate ji pak uz nezopakoval.
                if (!PaymentCompletion::complete($order, $transId)) {
                    $this->paymentNotStored = true;
                    (new Log('comgate'))->error(
                        'Platba ' . $transId . ' je zaplacena, ale zaplaceni objednavky #' . $order->get_id()
                        . ' se neulozilo (chybu zachytil WooCommerce, je v poznamce objednavky).'
                    );

                    return;
                }
                $order->add_order_note($note);
                $order->save();
            }

            return;
        }

        // 2026-12-16 - Woo#786: objednavce, kterou do jejiho stavu prevedl obchodnik, strzeni jen zapise platbu. Zapise ji pred
        // uvolnenim zamku, jinak by soubezna notifikace hlasila platbu prijatou az po prevedeni objednavky.
        $belongs = LatePayment::belongsToOrder($order, $this->id, $transId);
        $awaitsPayment = LatePayment::awaitsPayment($order);
        if ($belongs && !$awaitsPayment) {
            LatePayment::assign($order, $transId);
        }
        $order->update_meta_data('_shaim_comgate_active_authorization', '');
        $this->writeAuthorizationRecord($order, $transId, 'captured_pending_local', 0, '', $displayAmount, 'capture');
        $order->update_meta_data('_shaim_comgate_preauth_state', 'captured_pending_local');
        $order->update_meta_data('_shaim_comgate_preauth_pending_action', 'capture');
        $order->update_meta_data('_shaim_comgate_preauth_capture_amount', (string) $displayAmount);
        $order->save();
        $this->releaseAuthorizationLock($lock);

        if ($belongs && $awaitsPayment && !$keepCancelled) {
            // 2026-12-03 - Woo#418: Exception ciziho hooku chyti WooCommerce sam a payment_complete() vrati false, nic
            // nevyleti. Kod pak zapsal "captured" a vymazal cekajici akci, strzena objednavka zustala Pozastaveno a
            // zotaveni z captured_pending_local ji uz nenaslo. Bez save(): ID platby a datum zaplaceni, ktere
            // payment_complete() pred chybou nastavil jen v pameti, se do databaze nesmi dostat (locallyPaid()).
            try {
                $stored = PaymentCompletion::complete($order, $transId);
            } catch (\Throwable $e) {
                $stored = false;
            }
            if (!$stored) {
                $this->paymentNotStored = true;
                (new Log('comgate'))->error(
                    'Preautorizace: provider potvrdil strzeni transakce ' . $transId
                    . ', ale lokalni dokonceni objednavky #' . $order->get_id() . ' selhalo.'
                );

                return;
            }
        }

        $this->writeAuthorizationRecord($order, $transId, 'captured', 0, '', $displayAmount);
        $order->update_meta_data('_shaim_comgate_preauth_state', 'captured');
        $order->update_meta_data('_shaim_comgate_preauth_pending_action', '');
        if ($keepCancelled) {
            LatePayment::record($order, 'Comgate', $transId);

            return;
        }
        $order->add_order_note($note . ' ' . number_format($displayAmount / 100, 2, '.', '') . ' ' . $order->get_currency());
        $order->save();
    }

    private function recoverConfirmedCapture(
        WC_Order $order,
        string $transId,
        int $captureAmount,
        string $lock
    ): void {
        if (!LatePayment::awaitsPayment($order)) {
            if (LatePayment::belongsToOrder($order, $this->id, $transId)) {
                LatePayment::assign($order, $transId);
            }
            $this->writeAuthorizationRecord($order, $transId, 'captured', 0, '', $captureAmount);
            $order->update_meta_data('_shaim_comgate_active_authorization', '');
            $order->update_meta_data('_shaim_comgate_preauth_state', 'captured');
            $order->update_meta_data('_shaim_comgate_preauth_pending_action', '');
            $order->save();

            return;
        }

        try {
            $status = $this->client()->getStatus($transId);
        } catch (\Throwable $e) {
            $status = [];
        }

        if (($status['code'] ?? '') === '0'
            && $this->providerReferenceMatches($order, $transId, (string) ($status['refId'] ?? ''))
            && ($status['status'] ?? '') === 'PAID'
            && $this->transIdMatches($order, $transId)
            && $this->paymentAmountMatches($order, $transId, $status, $captureAmount)) {
            $this->completeCapture(
                $order,
                $transId,
                $captureAmount,
                __('Comgate: local completion of the confirmed capture was recovered.', 'dominikshaim-payment-gateway-for-comgate'),
                $lock
            );
        }
    }

    /**
     * @param WC_Order $order
     * @param string   $transId
     * @param string   $lock
     * @param bool     $preauthorization
     * @param bool     $byProvider zruseni ohlasil Comgate (notifikace, navrat zakaznika), ne obchodnik akci v administraci
     *
     * @return void
     */
    private function completeCancellation(
        WC_Order $order,
        string $transId,
        string $lock = '',
        bool $preauthorization = true,
        bool $byProvider = false
    ): void {
        $previousState = (string) ($this->authorizationRecords($order)[$transId]['state'] ?? '');
        if ($preauthorization) {
            $this->writeAuthorizationRecord($order, $transId, 'cancelled');
            $order->update_meta_data('_shaim_comgate_preauth_pending_action', '');
            $this->syncActiveAuthorization($order);
        }
        // 2026-11-14 - Woo#152: zruseni platby bez predautorizace neshodi do failed (stav k platbe) ani zrusenou objednavku.
        // WooCommerce rusi nezaplacenou objednavku z pokladny po dobe drzeni zasob a Comgate opustenou platbu zrusi az
        // pozdeji, zakaznik by ji zaplatil znovu a dostal e-mail o neuspesne objednavce. Vracenou hlida everPaid().
        // 2026-11-14 - Woo#168: objednavku smazanou do kose nemeni zadne zruseni, update_status() by ji z kose vratil.
        // 2026-11-27 - Woo#323 kolo 2: zruseni nahrazene platby (storno pred novou platbou, vyprseni starsi platby)
        // objednavku, ktera ceka na novejsi platbu, neshodi do failed ani nezrusi; zaznam predautorizace se zapise dal.
        // 2026-12-16 - Woo#786: ani stav, ktery objednavce dal obchodnik. Uvolneni blokace neni zruseni objednavky, zakaznik mohl
        // zaplatit jinak (PS RCK-PAY-30). Zruseni i propadnuti blokace pak rekne poznamka.
        $noneActive = $this->activeAuthorization($order) === null;
        $shouldCancel = !$this->everPaid($order)
            && $noneActive
            && !$order->has_status('trash')
            && $this->isCurrentPayment($order, $transId)
            && (!$preauthorization || ($order->get_payment_method() === $this->id && LatePayment::awaitsPayment($order)))
            && ($preauthorization || !$order->has_status(['on-hold', 'cancelled']));
        $note = $preauthorization
            && in_array($previousState, ['authorized', 'capturing', 'cancelling', 'manual_review'], true)
            && ($noneActive || !$byProvider)
            && (!$shouldCancel || $order->has_status('cancelled'));
        if ($preauthorization && $noneActive && ($shouldCancel || $note)) {
            $order->update_meta_data('_shaim_comgate_preauth_state', 'cancelled');
        }
        if ($preauthorization) {
            $order->save();
        }
        $this->releaseAuthorizationLock($lock);
        if ($note) {
            $order->add_order_note(__('Comgate: the pre-authorization was canceled.', 'dominikshaim-payment-gateway-for-comgate'));
        } elseif ($shouldCancel) {
            if ($preauthorization && $byProvider) {
                // 2026-10-27 - preautorizaci zrusenou u Comgate rusi modul, pozdni platbu z banky parovani objednavce zapise a obnovi ji; zruseni akci v administraci je rozhodnuti obchodnika (RCK-PAY-31)
                CoreOrder::cancelByModule($order, 'comgate', __('Comgate: the pre-authorization was canceled.', 'dominikshaim-payment-gateway-for-comgate'));
            } else {
                $order->update_status(
                    $preauthorization ? 'cancelled' : 'failed',
                    $preauthorization
                        ? __('Comgate: the pre-authorization was canceled.', 'dominikshaim-payment-gateway-for-comgate')
                        : __('Comgate: payment cancelled.', 'dominikshaim-payment-gateway-for-comgate')
                );
            }
            $order->save();
        }
    }

    private function restoreAuthorization(WC_Order $order, string $transId, string $note): void
    {
        $records = $this->authorizationRecords($order);
        $record = $records[$transId] ?? [];
        $this->writeAuthorizationRecord(
            $order,
            $transId,
            'authorized',
            (int) ($record['amount'] ?? 0),
            (string) ($record['currency'] ?? '')
        );
        $order->update_meta_data('_shaim_comgate_preauth_pending_action', '');
        $this->syncActiveAuthorization($order);
        $order->add_order_note($note);
        $order->save();
    }

    private function markAuthorizationForReview(WC_Order $order, string $transId, string $action, int $captureAmount): void
    {
        $records = $this->authorizationRecords($order);
        $record = $records[$transId] ?? [];
        $this->writeAuthorizationRecord(
            $order,
            $transId,
            'manual_review',
            (int) ($record['amount'] ?? 0),
            (string) ($record['currency'] ?? ''),
            $captureAmount,
            $action
        );
        $order->update_meta_data('_shaim_comgate_active_authorization', $transId);
        $order->update_meta_data('_shaim_comgate_preauth_state', 'manual_review');
        $order->update_meta_data('_shaim_comgate_preauth_pending_action', $action);
        $order->add_order_note($action === 'capture'
            ? __('Comgate: the capture result is unconfirmed. Automatic reconciliation was inconclusive; verify the transaction with the provider.', 'dominikshaim-payment-gateway-for-comgate')
            : __('Comgate: the cancellation result is not confirmed. Automatic check did not decide it, verify the transaction with the provider.', 'dominikshaim-payment-gateway-for-comgate'));
        $order->save();
    }

    /**
     * Castka ke strzeni z pole v detailu objednavky, prazdne pole = cela blokace.
     *
     * @param int    $authorizedAmount blokace v setinach meny
     * @param string $currency         mena blokace
     *
     * @return int|null setiny meny, null = zapis nejde precist a nic se nestrhne (CaptureAmount)
     */
    private function requestedCaptureAmount(int $authorizedAmount, string $currency): ?int
    {
        if (!isset($_POST['shaim_comgate_capture_amount']) || $_POST['shaim_comgate_capture_amount'] === '') {
            return $authorizedAmount;
        }
        if (!is_scalar($_POST['shaim_comgate_capture_amount'])) {
            return null;
        }

        return CaptureAmount::cents(sanitize_text_field(wp_unslash((string) $_POST['shaim_comgate_capture_amount'])), $currency);
    }

    /** @return array{id:string,state:string,amount:int,currency:string,capture_amount:int,pending_action:string}|null */
    private function activeAuthorization(WC_Order $order): ?array
    {
        $records = $this->authorizationRecords($order);
        $ids = $this->orderedAuthorizationIds($order, $records);
        for ($index = count($ids) - 1; $index >= 0; $index--) {
            $id = $ids[$index];
            if (($records[$id]['state'] ?? '') === 'authorized') {
                return $this->authorizationResult($id, $records[$id]);
            }
        }

        return null;
    }

    /** @return array{id:string,state:string,amount:int,currency:string,capture_amount:int,pending_action:string}|null */
    private function pendingAuthorization(WC_Order $order): ?array
    {
        $records = $this->authorizationRecords($order);
        $ids = $this->orderedAuthorizationIds($order, $records);
        for ($index = count($ids) - 1; $index >= 0; $index--) {
            $id = $ids[$index];
            $state = (string) ($records[$id]['state'] ?? '');
            if (in_array($state, ['capturing', 'cancelling', 'captured_pending_local', 'manual_review'], true)) {
                $result = $this->authorizationResult($id, $records[$id]);
                if ($result['pending_action'] === '') {
                    $result['pending_action'] = $state === 'cancelling' ? 'cancel' : 'capture';
                }

                return $result;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $record
     * @return array{id:string,state:string,amount:int,currency:string,capture_amount:int,pending_action:string}
     */
    private function authorizationResult(string $id, array $record): array
    {
        return [
            'id' => $id,
            'state' => (string) ($record['state'] ?? ''),
            'amount' => (int) ($record['amount'] ?? 0),
            'currency' => (string) ($record['currency'] ?? ''),
            'capture_amount' => (int) ($record['capture_amount'] ?? 0),
            'pending_action' => (string) ($record['pending_action'] ?? ''),
        ];
    }

    /** @return array<string,array<string,mixed>> */
    private function authorizationRecords(WC_Order $order): array
    {
        $records = $order->get_meta('_shaim_comgate_preauth_records');
        $records = is_array($records) ? $records : [];
        foreach ($records as $id => $record) {
            if (!is_array($record)) {
                unset($records[$id]);
            } elseif (($record['state'] ?? '') === 'ignored_after_paid') {
                // Tak starsi verze zapsala predautorizaci objednavky s datem zaplaceni, u brany ale drzi dal (Woo#786).
                $records[$id]['state'] = 'authorized';
            }
        }
        $legacyId = (string) $order->get_meta('_shaim_comgate_transid');
        $legacyState = (string) $order->get_meta('_shaim_comgate_preauth_state');
        if ($legacyId !== '' && $legacyState !== '' && $records === []) {
            $records[$legacyId] = [
                'state' => $legacyState,
                'amount' => (int) $order->get_meta('_shaim_comgate_preauth_amount'),
                'currency' => $order->get_currency(),
                'capture_amount' => (int) $order->get_meta('_shaim_comgate_preauth_capture_amount'),
                'pending_action' => (string) $order->get_meta('_shaim_comgate_preauth_pending_action'),
            ];
        }

        return $records;
    }

    /**
     * @param array<string,array<string,mixed>> $records
     * @return string[]
     */
    private function orderedAuthorizationIds(WC_Order $order, array $records): array
    {
        $ids = $order->get_meta('_shaim_comgate_transids');
        $ids = is_array($ids) ? array_values(array_map('strval', $ids)) : [];
        foreach (array_keys($records) as $id) {
            if (!in_array((string) $id, $ids, true)) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    private function writeAuthorizationRecord(
        WC_Order $order,
        string $transId,
        string $state,
        int $amount = 0,
        string $currency = '',
        int $captureAmount = 0,
        string $pendingAction = ''
    ): void {
        if ($transId === '') {
            return;
        }

        $records = $this->authorizationRecords($order);
        $current = isset($records[$transId]) && is_array($records[$transId]) ? $records[$transId] : [];
        $currentState = (string) ($current['state'] ?? '');
        if ((in_array($currentState, ['captured', 'paid'], true)
                && !in_array($state, ['captured', 'paid'], true))
            || ($currentState === 'captured_pending_local'
                && !in_array($state, ['captured', 'paid', 'manual_review'], true))
            || ($currentState === 'cancelled' && $state === 'authorized')) {
            return;
        }
        $records[$transId] = [
            'state' => $state,
            'amount' => $amount > 0 ? $amount : (int) ($current['amount'] ?? 0),
            'currency' => $currency !== '' ? $currency : (string) ($current['currency'] ?? $order->get_currency()),
            'capture_amount' => $captureAmount > 0 ? $captureAmount : (int) ($current['capture_amount'] ?? 0),
            'pending_action' => $pendingAction,
            'updated_at' => time(),
        ];
        $order->update_meta_data('_shaim_comgate_preauth_records', $records);
    }

    private function syncActiveAuthorization(WC_Order $order): void
    {
        $pending = $this->pendingAuthorization($order);
        if ($pending !== null) {
            $order->update_meta_data('_shaim_comgate_active_authorization', $pending['id']);
            $order->update_meta_data('_shaim_comgate_preauth_state', $pending['state']);

            return;
        }

        $active = $this->activeAuthorization($order);
        if ($active === null) {
            $order->update_meta_data('_shaim_comgate_active_authorization', '');

            return;
        }

        $order->update_meta_data('_shaim_comgate_active_authorization', $active['id']);
        if (!LatePayment::allowsCapture($order, $this->id, $active['id'])) {
            return; // ID platby objednavky patri platbe, ktera ji zaplatila (Woo#786)
        }
        $order->update_meta_data('_shaim_comgate_transid', $active['id']);
        $order->update_meta_data('_shaim_comgate_preauth_state', 'authorized');
        $order->update_meta_data('_shaim_comgate_preauth_amount', (string) $active['amount']);
    }

    private function everPaid(WC_Order $order): bool
    {
        return $this->locallyPaid($order)
            || (string) $order->get_meta('_shaim_comgate_ever_paid') === 'yes';
    }

    private function locallyPaid(WC_Order $order): bool
    {
        return $order->is_paid()
            || (method_exists($order, 'get_date_paid') && $order->get_date_paid() !== null);
    }

    private function recordCaptureAmount(WC_Order $order, string $transId): int
    {
        $records = $this->authorizationRecords($order);

        return isset($records[$transId]) && is_array($records[$transId])
            ? (int) ($records[$transId]['capture_amount'] ?? 0)
            : 0;
    }

    private function hasPreauthorizationContext(WC_Order $order, string $transId): bool
    {
        $stored = $order->get_meta('_shaim_comgate_preauth_records');
        if (is_array($stored) && isset($stored[$transId]) && is_array($stored[$transId])) {
            return true;
        }

        $legacyState = (string) $order->get_meta('_shaim_comgate_preauth_state');

        return $legacyState !== ''
            && (string) $order->get_meta('_shaim_comgate_transid') === $transId;
    }

    /** @param array<string,string> $status */
    private function paymentAmountMatches(WC_Order $order, string $transId, array $status, int $captureAmount = 0): bool
    {
        if (!isset($status['price'], $status['curr'])
            || strcasecmp((string) $status['curr'], $order->get_currency()) !== 0) {
            return false;
        }

        // 2026-12-09 - Woo#637 (jako GoPay, PS shaim_comgate RCK-PAY-01): po dilcim strzeni hlasi Comgate PAID se strzenou
        // castkou (PS sandbox 24. 10. 2026: blokace 1234,50 CZK, strzeno 1000, PAID price 100000). Cela blokace ani castka
        // objednavky dilci strzeni nepotvrdi, PAID s nimi je nesoulad. Bez dilciho strzeni beze zmeny.
        $partialCapture = $this->partialCaptureAmount($order, $transId, $captureAmount);
        if ($partialCapture > 0) {
            return (int) $status['price'] === $partialCapture;
        }

        $records = $this->authorizationRecords($order);
        $authorizedAmount = isset($records[$transId]) && is_array($records[$transId])
            ? (int) ($records[$transId]['amount'] ?? 0)
            : 0;
        $storedCapture = $this->recordCaptureAmount($order, $transId);
        $allowed = array_filter([
            (int) round((float) $order->get_total() * 100),
            $authorizedAmount,
            $captureAmount,
            $storedCapture,
        ], static function (int $amount): bool {
            return $amount > 0;
        });

        return in_array((int) $status['price'], $allowed, true);
    }

    /**
     * Castka dilciho strzeni preautorizace (Woo#637): pozadovane strzeni nizsi nez blokace, predane kontrolou, jinak
     * ulozene u zaznamu platby. Bez dilciho strzeni 0.
     */
    private function partialCaptureAmount(WC_Order $order, string $transId, int $captureAmount = 0): int
    {
        $authorizedAmount = (int) ($this->authorizationRecords($order)[$transId]['amount'] ?? 0);
        $capture = $captureAmount > 0 ? $captureAmount : $this->recordCaptureAmount($order, $transId);

        return $capture > 0 && $capture < $authorizedAmount ? $capture : 0;
    }

    /**
     * 2026-12-10 - Woo#666 (PS shaim_comgate RCK-PAY-13): strzeni nizsi castky v Klientskem portalu Comgate (bezny krok
     * obchodnika) zaznam preautorizace nezmeni, PAID s nizsi castkou pak paymentAmountMatches() odmitl. Objednavka zustala
     * Pozastaveno s vyzvou vratit penize a zaznam authorized. PAID nizsi nez potvrzena blokace bez castky ke strzeni
     * z administrace je takove strzeni: vrati jeho castku v halerich a dal se bere jako dilci strzeni (Woo#637), jinak 0.
     * Menu kriziva paymentAmountMatches().
     *
     * @param WC_Order             $order
     * @param string               $transId
     * @param array<string,string> $status
     *
     * @return int
     */
    private function captureOutsideAdministration(WC_Order $order, string $transId, array $status): int
    {
        $record = $this->authorizationRecords($order)[$transId] ?? [];
        $price = (int) ($status['price'] ?? 0);

        return ($record['state'] ?? '') === 'authorized'
            && $this->recordCaptureAmount($order, $transId) === 0
            && $price > 0
            && $price < (int) ($record['amount'] ?? 0)
            ? $price
            : 0;
    }

    private function acquireAuthorizationLock(int $orderId): string
    {
        global $wpdb;
        if ($orderId <= 0 || !is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
            return '';
        }

        $scope = (defined('DB_NAME') ? (string) DB_NAME : '') . '|' . (string) ($wpdb->prefix ?? '');
        $lock = 'shaim_preauth_' . substr(hash('sha256', $scope . '|comgate|' . $orderId), 0, 40);
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, 0));

        if ((int) $got !== 1) {
            return '';
        }
        unset($this->releasedAuthorizationLocks[$lock]);

        return $lock;
    }

    private function releaseAuthorizationLock(string $lock): void
    {
        global $wpdb;
        if ($lock !== ''
            && !isset($this->releasedAuthorizationLocks[$lock])
            && is_object($wpdb)
            && method_exists($wpdb, 'query')
            && method_exists($wpdb, 'prepare')) {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            $this->releasedAuthorizationLocks[$lock] = true;
        }
    }

    private function freshOrder(WC_Order $fallback): ?WC_Order
    {
        // Rozhodnuti pod zamkem stoji na stavu z databaze, ne z cache (jadro, #353).
        return CoreOrder::freshAfterClaim((int) $fallback->get_id(), CoreOrder::FRESH_BEST_EFFORT);
    }

    /**
     * Navrat zakaznika z brany (prohlizec) - endpoint /wc-api/shaim_comgate_return.
     *
     * Comgate sem presmeruje po zaplaceni/zruseni (url_paid/url_pending/url_cancelled
     * z process_payment). Objednavku dohleda podle ?order + ?key, best-effort znovu
     * zjisti stav (kdyby S2S notifikace jeste nedorazila) a presmeruje na dekovaci
     * stranku (zaplaceno) nebo na opakovani platby. NIKDY nekonci na prazdnem kosiku.
     */
    public function handleReturn(): void
    {
        $orderId = isset($_GET['order']) ? absint($_GET['order']) : 0;
        $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        $order = $orderId > 0 ? wc_get_order($orderId) : null;

        // Neznama / nesedici objednavka -> radeji pokladna nez prazdny kosik.
        if (!$order instanceof WC_Order || !hash_equals($order->get_order_key(), $key)) {
            wp_safe_redirect(wc_get_checkout_url());
            exit;
        }

        // Best-effort dotaz na stav (kdyby S2S notifikace jeste nedorazila), aby
        // zakaznik na dekovaci strance uz videl zaplaceno. transId cteme z objednavky
        // (nase ulozene id), takze tu neni replay riziko jako v callbacku.
        // 2026-11-27 - Woo#323 kolo 2 (N-01): zrusena platba (overeny stav CANCELLED z API u aktualni platby, ne parametr
        // URL) dosud zakaznika poslala na dekovaci stranku nezaplacene objednavky a stav failed prisel az s notifikaci.
        // Ted cekajici objednavku prevede na failed a posle zakaznika na Zaplatit objednavku. Predautorizaci dal resi
        // notifikace, zaplacenou ani jinak dokoncenou objednavku navrat nemeni.
        $cancelledOnReturn = false;
        if (!$this->locallyPaid($order)) {
            $transId = (string) $order->get_meta('_shaim_comgate_transid');
            if ($transId !== '') {
                $status = $this->client()->getStatus($transId);
                $state = (string) ($status['status'] ?? '');
                $cancelled = $state === 'CANCELLED' && !$this->hasPreauthorizationContext($order, $transId);
                if (($status['code'] ?? '') === '0'
                    && $this->providerReferenceMatches($order, $transId, (string) ($status['refId'] ?? ''))
                    && $this->transIdMatches($order, $transId)
                    && (in_array($state, ['AUTHORIZED', 'PAID'], true) || $cancelled)) {
                    $lock = $this->acquireAuthorizationLock($order->get_id());
                    if ($lock !== '') {
                        try {
                            $fresh = $this->freshOrder($order);
                            if ($fresh instanceof WC_Order
                                && $fresh->get_payment_method() === $this->id
                                && $this->transIdMatches($fresh, $transId)
                            ) {
                                if ($cancelled) {
                                    // Zruseni nahrazene platby objednavce neuplatni completeCancellation() (isCurrentPayment).
                                    $this->completeCancellation($fresh, $transId, $lock, false, true);
                                    $cancelledOnReturn = true;
                                } else {
                                    $note = $state === 'PAID'
                                        ? __('Comgate: payment received (customer return).', 'dominikshaim-payment-gateway-for-comgate')
                                        : '';
                                    $this->applyCallbackStatus($fresh, $transId, $state, $status, $lock, $note);
                                }
                            }
                        } finally {
                            $this->releaseAuthorizationLock($lock);
                        }
                        $fresh = $this->freshOrder($order);
                        if ($fresh instanceof WC_Order) {
                            $order = $fresh;
                        }
                    }
                }
            }
        }

        // Zaplaceno / zpracovava se -> dekovaci stranka. Zruseno/selhalo -> opakovani
        // platby s upozornenim. Pending/neznamy -> taky dekovaci stranka (objednavka
        // existuje). V zadnem pripade prazdny kosik.
        // 2026-11-14 - Woo#169: zrusenou objednavku, jejiz pozdni platbu modul jen zapsal, zakaznik zaplatil, vyzva
        // k opakovani platby by byla nepravdiva.
        // 2026-12-05 - Woo#490 (kontrola RV5W20 B1): totez u objednavky zrusene obchodnikem, kterou predautorizace uz
        // neodlozi na on-hold. Castka je zakaznikovi zablokovana, vyzva platit znovu by vedla k dvoji platbe.
        if ($order->is_paid() || $order->has_status(['processing', 'completed', 'on-hold'])
            || $this->activeAuthorization($order) !== null || LatePayment::recorded($order)) {
            wp_safe_redirect($order->get_checkout_order_received_url());
            exit;
        }

        if ($cancelledOnReturn && $order->has_status('failed')) {
            wc_add_notice(__('The payment was cancelled. You can pay for the order again.', 'dominikshaim-payment-gateway-for-comgate'), 'notice');
            wp_safe_redirect($order->get_checkout_payment_url());
            exit;
        }

        if ($order->has_status(['failed', 'cancelled'])) {
            wc_add_notice(__('The payment was not completed. You can try again.', 'dominikshaim-payment-gateway-for-comgate'), 'error');
            wp_safe_redirect($order->get_checkout_payment_url());
            exit;
        }

        wp_safe_redirect($order->get_checkout_order_received_url());
        exit;
    }

    /**
     * WooCommerce refund hook. Vola se z administrace objednavky pri vytvoreni dobropisu.
     *
     * Comgate refunduje v halerich (int). Castecna i plna refundace.
     * Vraci true pri uspechu, WP_Error pri chybe (dle WC kontraktu).
     *
     * @param int        $order_id
     * @param float|null $amount   castka refundace v hlavni mene (napr. 12.50); null = plna refundace
     * @param string     $reason   duvod (WC ho posila, my ho Comgate API neposilame - neni v protokolu)
     * @return true|\WP_Error
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return new \WP_Error('invalid_order', __('Invalid order.', 'dominikshaim-payment-gateway-for-comgate'));
        }
        // 2026-11-27 - Woo#323 CG-01: vraceni 0 Kc (WooCommerce ho povoli, napr. jen kvuli naskladneni) dosud
        // poslalo brane celou castku objednavky. Brane jde jen kladna castka, kterou WooCommerce zapisuje (jako PS).
        if ($amount !== null && (float) $amount <= 0.0) {
            return new \WP_Error('invalid_amount', __('Refund amount must be greater than 0.', 'dominikshaim-payment-gateway-for-comgate'));
        }

        $transId = (string) $order->get_transaction_id();
        if ($transId === '') {
            $transId = (string) $order->get_meta('_shaim_comgate_transid');
        }
        if ($transId === '') {
            return new \WP_Error('no_transid', __('Comgate: transaction ID not found.', 'dominikshaim-payment-gateway-for-comgate'));
        }

        // Bez castky (volani mimo WooCommerce) refundujeme plnou castku objednavky.
        $refundAmount = $amount !== null ? (float) $amount : (float) $order->get_total();
        $amountCents  = (int) round($refundAmount * 100);
        $curr         = $order->get_currency();
        // 2026-11-25 - Woo#291: po smazani vraceni ve WooCommerce pocet klesne a vrati se klic drive zapsaneho
        // vraceni. Sekvence zapsane stavy preskoci, jinak by zkratka "succeeded" vratila true bez volani brany.
        $sequence     = $this->refundSequence($order, $transId, $amountCents, $this->successfulRefundCount($order));
        $reference    = $this->refundReference($order, $transId, $sequence);
        $stateKey     = $this->refundStateKey($order, $transId, $amountCents, $sequence);
        $lockKey      = $this->refundLockKey($order);

        $state = $this->refundState($stateKey);
        if (($state['state'] ?? '') === 'uncertain') {
            if ($this->markRefundUncertain($order, $stateKey, $lockKey, null)) {
                return new \WP_Error(
                    'refund_uncertain',
                    __('Comgate: the previous refund has an uncertain outcome. Check it in the Comgate portal, then select the refund unblock action for the order.', 'dominikshaim-payment-gateway-for-comgate')
                );
            }

            return new \WP_Error(
                'refund_in_progress',
                __('Comgate: another refund for this order is currently being processed.', 'dominikshaim-payment-gateway-for-comgate')
            );
        }
        if (($state['state'] ?? '') === 'processing'
            && $this->markRefundUncertain($order, $stateKey, $lockKey, null)) {

            return new \WP_Error(
                'refund_uncertain',
                __('Comgate: the previous refund did not finish. Check it in the Comgate portal, then select the refund unblock action for the order.', 'dominikshaim-payment-gateway-for-comgate')
            );
        }
        $lockOwner = $this->acquireRefundLock($lockKey);
        if ($lockOwner === '') {
            return new \WP_Error(
                'refund_in_progress',
                __('Comgate: another refund of this order is currently being processed or requires manual verification.', 'dominikshaim-payment-gateway-for-comgate')
            );
        }

        // Soubezne vraceni stejne castky mohl WooCommerce zapsat, nez tento pozadavek ziskal zamek.
        $lockedSequence = $this->refundSequence($order, $transId, $amountCents, $sequence);
        if ($lockedSequence !== $sequence) {
            $sequence  = $lockedSequence;
            $reference = $this->refundReference($order, $transId, $sequence);
            $stateKey  = $this->refundStateKey($order, $transId, $amountCents, $sequence);
        }

        $state = $this->refundState($stateKey);
        if (($state['state'] ?? '') === 'processing') {
            if (!$this->markRefundUncertain($order, $stateKey, $lockKey, $lockOwner)) {
                return new \WP_Error(
                    'refund_in_progress',
                    __('Comgate: another refund for this order is currently being processed.', 'dominikshaim-payment-gateway-for-comgate')
                );
            }

            return new \WP_Error(
                'refund_uncertain',
                __('Comgate: the previous refund did not finish. Check it in the Comgate portal, then select the refund unblock action for the order.', 'dominikshaim-payment-gateway-for-comgate')
            );
        }
        if (($state['state'] ?? '') === 'succeeded') {
            // Jen prijate a WooCommerce dosud nezapsane vraceni (pad PHP po prijeti), zapsana sekvence preskocila.
            // 2026-11-25 - Woo#291: stav prejde na prave vznikajici vraceni WooCommerce, po chybe PHP v pozdejsim
            // handleru tak zustane doklad, ze ho WooCommerce zapsal.
            if (!$this->transitionRefundState($stateKey, $lockKey, $lockOwner, 'succeeded', true)) {
                return new \WP_Error(
                    'refund_in_progress',
                    __('Comgate: another refund of this order is currently being processed or requires manual verification.', 'dominikshaim-payment-gateway-for-comgate')
                );
            }
            $this->completedRefunds[$lockKey] = ['owner' => $lockOwner, 'state_key' => $stateKey];
            // 2026-11-25 - Woo#291: parovani az po vsech handlerech vraceni, vyjimka v nich zaznam ve WooCommerce smaze.
            RefundPairing::pairLast([$this, 'releaseCompletedRefundLock']);

            return true;
        }
        if (!$this->transitionRefundState($stateKey, $lockKey, $lockOwner, 'processing', true)) {
            return new \WP_Error(
                'refund_in_progress',
                __('Comgate: another refund for this order is currently being processed.', 'dominikshaim-payment-gateway-for-comgate')
            );
        }

        $result = $this->client()->refundPayment(
            $transId,
            $amountCents,
            $curr,
            $reference
        );
        if (!$this->ownsRefundLock($lockKey, $lockOwner)) {
            return new \WP_Error(
                'refund_uncertain',
                __('Comgate: a concurrent attempt took over the lock. Check the status of the refund in the Comgate portal.', 'dominikshaim-payment-gateway-for-comgate')
            );
        }

        if (!$result['ok']) {
            (new Log('comgate'))->error(
                'Refund selhal u objednavky #' . $order->get_id()
                . ': code=' . $result['code'] . ' / ' . $result['message']
            );

            if (!empty($result['uncertain'])) {
                if (!$this->markRefundUncertain($order, $stateKey, $lockKey, $lockOwner)) {
                    return new \WP_Error(
                        'refund_in_progress',
                        __('Comgate: another refund for this order is currently being processed.', 'dominikshaim-payment-gateway-for-comgate')
                    );
                }

                return new \WP_Error(
                    'refund_uncertain',
                    __('Comgate: the refund outcome could not be verified. Check it in the Comgate portal, then select the refund unblock action for the order.', 'dominikshaim-payment-gateway-for-comgate')
                );
            }

            if (!$this->transitionRefundState($stateKey, $lockKey, $lockOwner, 'failed', false)) {
                return new \WP_Error(
                    'refund_in_progress',
                    __('Comgate: another refund for this order is currently being processed.', 'dominikshaim-payment-gateway-for-comgate')
                );
            }

            return new \WP_Error(
                'refund_failed',
                sprintf(
                    /* translators: 1: error code, 2: error message */
                    __('Comgate refund failed: %1$s / %2$s', 'dominikshaim-payment-gateway-for-comgate'),
                    esc_html($result['code']),
                    esc_html($result['message'])
                )
            );
        }

        if (!$this->transitionRefundState($stateKey, $lockKey, $lockOwner, 'succeeded', true)) {
            return new \WP_Error(
                'refund_uncertain',
                __('Comgate: a concurrent attempt took over the lock. Check the status of the refund in the Comgate portal.', 'dominikshaim-payment-gateway-for-comgate')
            );
        }
        $this->completedRefunds[$lockKey] = ['owner' => $lockOwner, 'state_key' => $stateKey];
        // 2026-11-25 - Woo#291: parovani az po vsech handlerech vraceni, vyjimka v nich zaznam ve WooCommerce smaze.
        RefundPairing::pairLast([$this, 'releaseCompletedRefundLock']);

        $order->add_order_note(
            sprintf(
                /* translators: 1: amount, 2: currency */
                __('Comgate: refund %1$s %2$s sent.', 'dominikshaim-payment-gateway-for-comgate'),
                number_format($refundAmount, 2, '.', ''),
                esc_html($curr)
            )
        );

        return true;
    }

    /**
     * Merchant-side reference aligned with the frozen PS module. Comgate uses
     * it for pairing, not for provider-side deduplication.
     */
    private function refundReference(
        WC_Order $order,
        string $transId,
        ?int $successfulRefunds = null
    ): string {
        $successfulRefunds = $successfulRefunds ?? $this->successfulRefundCount($order);
        $variableSymbol = $this->storedProviderReference(
            $order,
            '_shaim_comgate_variable_symbols',
            $transId
        ) ?? (string) $order->get_id();

        return $variableSymbol . 'R' . (string) ($successfulRefunds + 1);
    }

    private function successfulRefundCount(WC_Order $order): int
    {
        $count = 0;
        foreach ($order->get_refunds() as $refund) {
            if ($refund instanceof \WC_Order_Refund && $refund->get_refunded_payment()) {
                $count++;
            }
        }

        return $count;
    }

    /** Prvni sekvence od $start, jejiz stav neni vraceni zapsane ve WooCommerce. */
    private function refundSequence(WC_Order $order, string $transId, int $amountCents, int $start): int
    {
        // 2026-11-25 - Woo#291 E2: nedokonceny pokus teze castky pod nizsim poradim se obnovi (rucni overeni),
        // jine vraceni mezitim zvysilo pocet a novy klic by penize poslal podruhe.
        return RefundPairing::sequence(
            $start,
            function (int $sequence) use ($order, $transId, $amountCents): array {
                return $this->refundState($this->refundStateKey($order, $transId, $amountCents, $sequence));
            },
            ['processing']
        );
    }

    private function refundStateKey(WC_Order $order, string $transId, int $amountCents, int $sequence): string
    {
        return '_shaim_comgate_refund_' . substr(
            hash('sha256', implode('|', [(string) $order->get_id(), $transId, (string) $amountCents, (string) $sequence])),
            0,
            40
        );
    }

    private function refundLockKey(WC_Order $order): string
    {
        return $this->refunds()->lockKey($order);
    }

    /** @return array<string,mixed> */
    private function refundState(string $stateKey): array
    {
        return $this->refunds()->state($stateKey);
    }

    private function transitionRefundState(
        string $stateKey,
        string $lockKey,
        string $owner,
        string $state,
        bool $keepLock
    ): bool {
        return $this->refunds()->transition($stateKey, $lockKey, $owner, $state, $keepLock);
    }

    /** @return array{state_key:string,lock_key:string,generation:int}|null */
    private function refundRecovery(WC_Order $order): ?array
    {
        return $this->refunds()->recovery($order);
    }

    private function markRefundUncertain(
        WC_Order $order,
        string $stateKey,
        string $lockKey,
        ?string $owner
    ): bool {
        return $this->refunds()->markUncertain(
            $order,
            $stateKey,
            $lockKey,
            $owner,
            __('Comgate: the refund has an uncertain outcome. Check it in the portal first, then you can unblock another attempt in the order actions.', 'dominikshaim-payment-gateway-for-comgate')
        );
    }

    /** Sdilena cast vraceni penez (zamek, stav, obnova po nejiste refundaci a parovani), Woo#353. */
    private function refunds(): RefundRecovery
    {
        if ($this->refunds === null) {
            $this->refunds = (new RefundRecovery('comgate', self::REFUND_LOCK_TTL))->withRecoveryMeta(
                self::REFUND_RECOVERY_META,
                self::REFUND_RECOVERY_GENERATION_META,
                function (WC_Order $order): ?WC_Order {
                    return $this->freshOrder($order);
                }
            );
        }

        return $this->refunds;
    }

    private function acquireRefundLock(string $lockKey): string
    {
        return RefundLock::acquire($lockKey, self::REFUND_LOCK_TTL);
    }

    private function ownsRefundLock(string $lockKey, string $owner): bool
    {
        return RefundLock::owns($lockKey, $owner);
    }

    /**
     * Prida transId do seznamu vsech zalozenych transId objednavky (bez duplicit).
     * Seznam dovoli v callbacku potvrdit i drive zalozenou, ale az pozdeji
     * zaplacenou transakci (opakovany pokus o platbu zalozi novy transId).
     */
    private function rememberTransId(WC_Order $order, string $transId): void
    {
        if ($transId === '') {
            return;
        }
        $ids = $order->get_meta('_shaim_comgate_transids');
        $ids = is_array($ids) ? $ids : [];
        if (!in_array($transId, $ids, true)) {
            $ids[] = $transId;
            $order->update_meta_data('_shaim_comgate_transids', $ids);
        }
    }

    /**
     * Overi, ze prichozi transId odpovida nekteremu z drive zalozenych. Fallback
     * na jednoduche _shaim_comgate_transid u objednavek zalozenych pred zavedenim
     * seznamu (zpetna kompatibilita).
     */
    private function transIdMatches(WC_Order $order, string $incoming): bool
    {
        $ids = $order->get_meta('_shaim_comgate_transids');
        if (is_array($ids) && $ids !== []) {
            foreach ($ids as $stored) {
                if (hash_equals((string) $stored, $incoming)) {
                    return true;
                }
            }

            return false;
        }

        $stored = (string) $order->get_meta('_shaim_comgate_transid');

        return $stored !== '' && hash_equals($stored, $incoming);
    }

    /**
     * Nove pokusy overuji refId proti presne ulozene hodnote. Legacy pokusy
     * vznikly pred mapou VS a pouzivaly v refId primo Woo ID.
     */
    private function providerReferenceMatches(WC_Order $order, string $transId, string $incoming): bool
    {
        $stored = $this->storedProviderReference(
            $order,
            '_shaim_comgate_variable_symbols',
            $transId
        );

        return $stored !== null
            ? hash_equals($stored, $incoming)
            : hash_equals((string) $order->get_id(), $incoming);
    }

    /**
     * Overi, ze castka a mena z re-query odpovedi odpovidaji objednavce.
     * Comgate vraci cenu v halirich (price) a kod meny (curr).
     *
     * @param array<string,string> $status
     */
    private function amountMatches(WC_Order $order, array $status): bool
    {
        if (!isset($status['price'], $status['curr'])) {
            return false;
        }

        $expected = (int) round((float) $order->get_total() * 100);
        $paid = (int) $status['price'];

        return $paid === $expected
            && strcasecmp((string) $status['curr'], $order->get_currency()) === 0;
    }

    /**
     * 2026-11-27 - Woo#323 CG-05 a kolo 2 (N-02): posledni platba objednavky pred dalsim Zaplatit znovu. Kdyz ji Comgate
     * porad vede jako cekajici (PENDING) ve stejnem rezimu a patri teto objednavce (transId, refId), vrati bud adresu
     * jeji platebni stranky ke znovupouziti (shodna castka, mena a metoda, ulozena stranka Comgate), nebo jeji transId ke
     * stornu. Cokoli jineho (predautorizace, jiny stav, chybova odpoved, vypadek dotazu) vrati oboji prazdne a vznikne
     * nova platba jako dosud.
     *
     * @param WC_Order $order
     * @param string   $method
     *
     * @return array{reuse:string,cancel:string}
     */
    private function previousPayment(WC_Order $order, string $method): array
    {
        $none = ['reuse' => '', 'cancel' => ''];
        $transId = (string) $order->get_meta('_shaim_comgate_transid');
        $open = $order->get_meta('_shaim_comgate_open_payment');
        $open = is_array($open) && (string) ($open['transId'] ?? '') === $transId ? $open : null;
        if ($transId === ''
            || ($open !== null && (string) ($open['preauth'] ?? '') !== 'no')
            || $this->hasPreauthorizationContext($order, $transId)) {
            return $none;
        }

        try {
            $status = $this->client()->getStatus($transId);
        } catch (\Throwable $e) {
            return $none;
        }

        if (($status['code'] ?? '') !== '0'
            || ($status['status'] ?? '') !== 'PENDING'
            || ($status['transId'] ?? '') !== $transId
            || ($status['test'] ?? '') !== ($this->get_option('test') === 'yes' ? 'true' : 'false')
            || !$this->providerReferenceMatches($order, $transId, (string) ($status['refId'] ?? ''))) {
            return $none;
        }

        // Kolo 3: platbu, jejiz storno skoncilo bez odpovedi (mohlo projit), modul znovu nepouzije, zkusi ji stornovat znovu.
        if ($open !== null
            && (string) ($open['method'] ?? '') === $method
            && self::isPaymentPageUrl((string) ($open['url'] ?? ''))
            && $this->amountMatches($order, $status)
            && !in_array($transId, $this->replacedTransIds($order), true)) {
            return ['reuse' => (string) $open['url'], 'cancel' => ''];
        }

        return ['reuse' => '', 'cancel' => $transId];
    }

    /**
     * 2026-11-27 - Woo#323 kolo 2 (N-02): nahrazenou cekajici platbu pred zalozenim nove zrusi u Comgate (/v1.0/cancel),
     * aby ji zakaznik uz nemohl zaplatit (PS repeat.php, slave-app PaymentCreateService). Notifikaci o zruseni teto
     * platby completeCancellation() objednavce neuplatni, protoze uz neni aktualni.
     *
     * Kolo 3 (R323-N2): platba prestane byt aktualni a ulozi se jeste pred stornem (PS repeat.php:262), jinak notifikace
     * o zruseni, ktera dorazi pred ulozenim nove platby, objednavku shodila do failed. Kolo 3 (R323-N1): kdyz storno
     * neprojde, vrati false a nova platba nevznikne. Odmitnuti Comgate (napr. 1400, platba uz muze byt zaplacena) platbu
     * nezrusilo, zustava proto aktualni. Bez odpovedi (vypadek) storno projit mohlo, platba zustava oznacena jako PS
     * radek "ZRUSENO bez odpovedi brany" a dalsi Zaplatit znovu ji zkusi stornovat znovu.
     *
     * @param WC_Order $order
     * @param string   $transId
     *
     * @return bool storno potvrzene Comgate
     */
    private function cancelReplacedPayment(WC_Order $order, string $transId): bool
    {
        $replaced = $this->replacedTransIds($order);
        if (!in_array($transId, $replaced, true)) {
            $order->update_meta_data('_shaim_comgate_replaced_transids', array_merge($replaced, [$transId]));
            $order->save();
        }

        $result = $this->client()->cancelPayment($transId);
        if ($result['ok']) {
            $order->add_order_note(sprintf(
                /* translators: %s: ID of the cancelled payment */
                __('Comgate: The previous payment %s was cancelled, the customer is paying with a new payment.', 'dominikshaim-payment-gateway-for-comgate'),
                $transId
            ));

            return true;
        }

        if (!$result['uncertain']) {
            $order->update_meta_data('_shaim_comgate_replaced_transids', array_values(array_diff($this->replacedTransIds($order), [$transId])));
            $order->save();
        }
        $detail = 'code ' . ($result['code'] !== '' ? $result['code'] : '-');
        (new Log('comgate'))->error(
            'Storno nahrazene platby ' . $transId . ' u objednavky #' . $order->get_id() . ' selhalo (' . $detail . '), nova platba nevznikla.'
        );
        $order->add_order_note(sprintf(
            /* translators: 1: ID of the payment that could not be cancelled, 2: Comgate response code */
            __('Comgate: The previous payment %1$s could not be cancelled (%2$s), so the module did not create a new payment. The customer can try to pay the order again in a moment.', 'dominikshaim-payment-gateway-for-comgate'),
            $transId,
            $detail
        ));

        return false;
    }

    /**
     * 2026-11-27 - Woo#323 kolo 2: aktualni je posledni zalozena platba objednavky. Zruseni nahrazene platby (storno
     * modulem nebo vyprseni starsi platby) objednavku, ktera ceka na novejsi platbu, neshodi. Objednavka bez ulozeneho
     * posledniho transId (starsi data) se chova jako dosud. Kolo 3 (R323-N2): platba, kterou modul stornuje kvuli nove,
     * aktualni neni uz od chvile pred stornem.
     */
    private function isCurrentPayment(WC_Order $order, string $transId): bool
    {
        if (in_array($transId, $this->replacedTransIds($order), true)) {
            return false;
        }
        $current = (string) $order->get_meta('_shaim_comgate_transid');

        return $current === '' || hash_equals($current, $transId);
    }

    /**
     * Platby, ktere modul stornuje kvuli nove platbe (kolo 3, R323-N2).
     *
     * @return string[]
     */
    private function replacedTransIds(WC_Order $order): array
    {
        $replaced = $order->get_meta('_shaim_comgate_replaced_transids');

        return is_array($replaced) ? array_values(array_map('strval', $replaced)) : [];
    }

    /**
     * Ulozena adresa se znovu pouzije jen jako platebni stranka Comgate: https, hostitel payments.comgate.cz nebo
     * payN.comgate.cz, bez uzivatele, hesla a portu. Cokoli jineho se odmitne a vznikne nova platba.
     */
    private static function isPaymentPageUrl(string $url): bool
    {
        $parts = wp_parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && preg_match('/^(?:payments|pay[1-9][0-9]?)\.comgate\.cz$/D', (string) ($parts['host'] ?? '')) === 1
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['port']);
    }
}
