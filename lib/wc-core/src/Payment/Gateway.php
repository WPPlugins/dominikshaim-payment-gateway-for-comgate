<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore\Payment;

use Shaim\Comgate\WcCore\Http;
use Shaim\Comgate\WcCore\Suite;
use Shaim\Comgate\WcCore\VariableSymbol;
use WC_Order;
use WC_Payment_Gateway;
use WC_Shipping_Method;
use WC_Shipping_Zones;

/**
 * Base class for all suite payment gateways.
 *
 * Holds the bits every gateway repeats: a logger, a currency guard, and the
 * common "offline" completion flow (bank transfer, COD, cash) that just moves
 * an order to a waiting status and returns the redirect. Real online gateways
 * (Comgate, GoPay) extend this and override process_payment().
 */
abstract class Gateway extends WC_Payment_Gateway
{
    /**
     * Radky dopravy bez urceneho zpusobu dopravy: N/A ('') a Jina ('other') z administrace WooCommerce a obecny radek
     * modulu Zmena objednavky ('shaim_manual', OrderChange\OrderBox::setShippingCost(), administrace ho ukazuje jako
     * Jina). Na strance Zaplatit objednavku omezeni na zpusoby dopravy nepodlehaji (Woo#372).
     */
    private const UNSPECIFIED_SHIPPING_METHOD_IDS = ['', 'other', 'shaim_manual'];

    /**
     * Append opt-in parity controls shared by hosted payment providers.
     *
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    protected function parityFields(array $fields, bool $providerMethods = true): array
    {
        $fields['allowed_shipping_methods'] = [
            'title'       => __('Allowed shipping methods', 'dominikshaim-payment-gateway-for-comgate'),
            'type'        => 'textarea',
            'description' => __('Optional, one Woo method_id or method_id:instance_id per line. Empty = no restrictions.', 'dominikshaim-payment-gateway-for-comgate'),
            'default'     => '',
        ];
        // 2026-12-10 - Woo#674 (PS: v testovacim rezimu jen IP ze seznamu, prazdny seznam nikomu, viz ipAllowed()): napoveda
        // rekne, ze prazdne pole testovaci platbu nikomu nenabidne, a ukaze IP spravce, kterou si do pole vlozi (PS ma
        // tlacitko "Pridat mou IP adresu").
        $testIpHelp = __('One valid IPv4 or IPv6 address per line. In test mode the payment method is offered only to these addresses, with an empty field to nobody.', 'dominikshaim-payment-gateway-for-comgate');
        $adminIp = self::visitorIp();
        if (filter_var($adminIp, FILTER_VALIDATE_IP) !== false) {
            /* translators: %s: IP address of the administrator viewing the settings */
            $testIpHelp .= ' ' . sprintf(__('Your current IP address: %s', 'dominikshaim-payment-gateway-for-comgate'), $adminIp);
        }
        $fields['test_ip_allowlist'] = [
            'title'       => __('Allowed IP addresses in test mode', 'dominikshaim-payment-gateway-for-comgate'),
            'type'        => 'textarea',
            'description' => $testIpHelp,
            'default'     => '',
        ];
        if ($providerMethods) {
            $fields['provider_methods'] = [
                'title'       => __('Provider payment methods', 'dominikshaim-payment-gateway-for-comgate'),
                'type'        => 'textarea',
                'description' => __('Optional, one line in the format code|name. Line order determines the order at checkout; leave empty to let the provider handle the selection.', 'dominikshaim-payment-gateway-for-comgate'),
                'default'     => '',
            ];
        }

        return $fields;
    }

    /** @return array<string,mixed> */
    protected function variableSymbolField(): array
    {
        return [
            'title'       => __('Variable symbol', 'dominikshaim-payment-gateway-for-comgate'),
            'type'        => 'select',
            'options'     => [
                'reference' => __('Order number', 'dominikshaim-payment-gateway-for-comgate'),
                'id_order'  => __('Order ID', 'dominikshaim-payment-gateway-for-comgate'),
            ],
            'default'     => 'reference',
        ];
    }

    /**
     * Zachova zdroj VS na instalaci, ktera uz mela ulozene nastaveni brany.
     * Nova instalace dostane form default, existujici bez vs_source svuj
     * provider-specific legacy zdroj. Zapis je deterministicky a idempotentni.
     */
    protected function migrateVariableSymbolSource(string $legacySource): bool
    {
        if (!in_array($legacySource, ['reference', 'id_order'], true)
            || $this->settings === []
            || array_key_exists('vs_source', $this->settings)) {
            return false;
        }

        $this->settings['vs_source'] = $legacySource;
        if (function_exists('update_option')) {
            $optionKey = method_exists($this, 'get_option_key')
                ? $this->get_option_key()
                : 'woocommerce_' . $this->id . '_settings';
            update_option($optionKey, $this->settings);
        }

        return true;
    }

    /**
     * Sjednoti PS volbu zdroje s presnym vystupnim kontraktem WcCore.
     * Alias order_id zachovava kompatibilitu s drivejsim Woo nastavenim bankwire.
     */
    protected function configuredVariableSymbol(WC_Order $order): string
    {
        $source = (string) $this->get_option('vs_source', 'reference');
        if (in_array($source, ['id_order', 'order_id'], true)) {
            return VariableSymbol::resolve($order->get_id());
        }

        return VariableSymbol::resolve($order->get_id(), (string) $order->get_order_number());
    }

    /**
     * Ulozi presnou merchant referenci podle nemenne provider identity pokusu.
     * Provider ID zustava pro callback, refundaci a idempotenci oddelene od VS.
     */
    protected function rememberProviderReference(
        WC_Order $order,
        string $metaKey,
        string $providerId,
        string $reference
    ): void {
        if ($providerId === '') {
            return;
        }

        $stored = $order->get_meta($metaKey);
        $references = is_array($stored) ? $stored : [];
        $recordKey = hash('sha256', $providerId);
        if (array_key_exists($recordKey, $references)) {
            return;
        }

        $references[$recordKey] = [
            'provider_id' => $providerId,
            'reference'   => $reference,
        ];
        $order->update_meta_data($metaKey, $references);
    }

    /** Vrati presnou merchant referenci konkretniho pokusu, nebo null pro legacy data. */
    protected function storedProviderReference(
        WC_Order $order,
        string $metaKey,
        string $providerId
    ): ?string {
        if ($providerId === '') {
            return null;
        }

        $stored = $order->get_meta($metaKey);
        if (!is_array($stored)) {
            return null;
        }

        $record = $stored[hash('sha256', $providerId)] ?? null;
        if (!is_array($record)
            || !isset($record['provider_id'], $record['reference'])
            || !is_scalar($record['provider_id'])
            || !is_scalar($record['reference'])) {
            return null;
        }

        $storedProviderId = (string) $record['provider_id'];
        $reference = (string) $record['reference'];

        if ($storedProviderId === '' || !hash_equals($storedProviderId, $providerId)) {
            return null;
        }

        return $reference;
    }

    /**
     * Restrict availability to a set of currencies, or [] for any.
     *
     * @return string[]
     */
    protected function allowedCurrencies(): array
    {
        return [];
    }

    public function is_available(): bool
    {
        if (!parent::is_available()) {
            return false;
        }

        $allowed = $this->allowedCurrencies();
        if ($allowed !== [] && !in_array(get_woocommerce_currency(), $allowed, true)) {
            return false;
        }
        if (!$this->shippingAllowedHere((string) $this->get_option('allowed_shipping_methods', ''))) {
            return false;
        }
        if ($this->testModeActive()
            && !$this->testVisitorAllowed((string) $this->get_option('test_ip_allowlist', ''))) {
            return false;
        }

        return true;
    }

    /**
     * 2026-11-25 - Woo#286 L3: na strance Zaplatit objednavku rozhoduje doprava objednavky (PS CARRIER-GATE-01). Session
     * tam nese kosik, ktery zakaznik mezitim zmenil, takze by branu skryla nebo nabidla podle jine dopravy. Jinde
     * (kosik, pokladna) plati vybrana doprava v session jako dosud.
     */
    private function shippingAllowedHere(string $raw): bool
    {
        if (self::parseShippingMethods($raw) === []) {
            return true;
        }
        $order = self::orderPayPageOrder();

        return $order !== null ? self::orderShippingMethodsAllowed($order, $raw) : $this->shippingMethodAllowed($raw);
    }

    /** Objednavka na strance Zaplatit objednavku (endpoint order-pay), jinde null. */
    private static function orderPayPageOrder(): ?WC_Order
    {
        if (!function_exists('get_query_var') || !function_exists('wc_get_order')) {
            return null;
        }
        $orderId = (int) get_query_var('order-pay');
        if ($orderId <= 0) {
            return null;
        }
        $order = wc_get_order($orderId);

        return $order instanceof WC_Order ? $order : null;
    }

    /**
     * Doprava objednavky proti povolenym zpusobum dopravy (metoda nebo metoda:instance); objednavka bez dopravy omezeni
     * nepodleha (PS).
     *
     * 2026-12-02 - Woo#372: objednavka z administrace nebo z REST API nese u radku dopravy jen method_id (N/A = '',
     * Jina = 'other', typ metody s instanci '' nebo '0'). Radek bez urceneho zpusobu dopravy (UNSPECIFIED_SHIPPING_METHOD_IDS)
     * omezeni nepodleha stejne jako objednavka bez dopravy, radek bez instance projde, kdyz nektera povolena hodnota ma
     * tyz method_id (cast pred dvojteckou).
     *
     * 2026-12-05 - Woo#490: radek, kteremu spravce v detailu objednavky zmenil typ dopravy, si necha instance_id puvodni
     * metody (WooCommerce meni jen method_id) a brana omezena na instanci se skryla. Instance jine metody plati jako radek
     * bez instance.
     */
    public static function orderShippingMethodsAllowed(WC_Order $order, string $raw): bool
    {
        $allowed = self::parseShippingMethods($raw);
        if ($allowed === []) {
            return true;
        }
        $allowedMethodIds = array_map(static function (string $value): string {
            return explode(':', $value, 2)[0];
        }, $allowed);
        foreach ($order->get_shipping_methods() as $item) {
            $method = (string) $item->get_method_id();
            if (in_array($method, self::UNSPECIFIED_SHIPPING_METHOD_IDS, true)) {
                continue;
            }
            $instance = (string) $item->get_instance_id();
            if ($instance !== '' && $instance !== '0' && !self::instanceOfMethod((int) $instance, $method)) {
                $instance = '';
            }
            $matches = $instance !== '' && $instance !== '0'
                ? in_array($method . ':' . $instance, $allowed, true) || in_array($method, $allowed, true)
                : in_array($method, $allowedMethodIds, true);
            if (!$matches) {
                return false;
            }
        }

        return true;
    }

    /** Instance dopravy patri metode $method (Woo#490); smazane instanci se veri jako dosud. */
    private static function instanceOfMethod(int $instance, string $method): bool
    {
        $shippingMethod = WC_Shipping_Zones::get_shipping_method($instance);

        return !$shippingMethod instanceof WC_Shipping_Method || $shippingMethod->id === $method;
    }

    /** @return array<string,string> ordered provider method map */
    public static function parseProviderMethods(string $raw): array
    {
        $methods = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $parts = explode('|', trim($line), 2);
            $code = trim((string) ($parts[0] ?? ''));
            $rawLabel = (string) ($parts[1] ?? '');
            $label = trim(wp_strip_all_tags($rawLabel));
            if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $code) !== 1 || $label === '') {
                continue;
            }
            $methods[$code] = function_exists('mb_substr') ? mb_substr($label, 0, 80) : substr($label, 0, 80);
        }

        return $methods;
    }

    /** @return array<string,string> */
    protected function providerMethods(): array
    {
        return self::parseProviderMethods((string) $this->get_option('provider_methods', ''));
    }

    protected function enableManagedProviderMethods(): void
    {
        $this->has_fields = $this->providerMethods() !== [];
    }

    public function payment_fields(): void
    {
        if ($this->description !== '') {
            echo wp_kses_post(wpautop($this->description));
        }
        $methods = $this->providerMethods();
        if ($methods !== []) {
            $this->renderProviderMethods($methods);
        }
    }

    /**
     * Styl poli platby v klasicke pokladne: vypise se jednou na stranku a znovu v odpovedi na prepocet pokladny, ktera box
     * plateb kresli cely. Jen pres WordPress: jadro jde i do verejnych pluginu a tam vlastni znacka stylu nesmi byt
     * (tools/lib/wporg-reviewer-rules.ps1, pravidlo R5).
     *
     * 2026-12-17 - Woo#808: styl se registruje s verzi pluginu (kontrola WordPress.org). Bez souboru ji WordPress do stranky
     * nevypisuje, vystup pokladny se nemeni.
     */
    protected function printFieldStyle(string $handle, string $css): void
    {
        if (function_exists('wp_print_styles') && wp_register_style($handle, false, [], Suite::instance()->version())) {
            wp_add_inline_style($handle, $css);
            wp_print_styles($handle);
        }
    }

    /**
     * Vyber metody brany v klasicke pokladne, spolecny i pro splatky Cofidis a ESSOX.
     *
     * 2026-12-15 - Woo#747: v sablone, ktera fieldset nestyluje (Twenty Twenty-Five), zustal kolem voleb ramecek a odsazeni
     * prohlizece. Pravidlo ve :where() ma nulovou specificitu, odebere tedy jen vychozi vzhled prohlizece; sablona, ktera
     * fieldset styluje sama (Storefront), ma prednost.
     *
     * @param array<string,string> $methods kod metody => nazev
     */
    protected function renderProviderMethods(array $methods): void
    {
        $field = 'shaim_provider_method_' . $this->id;
        $selected = $this->selectedProviderMethod();
        $this->printFieldStyle('shaim-provider-methods', ':where(.shaim-provider-methods){margin:0;padding:0;border:0}');
        echo '<fieldset class="shaim-provider-methods">';
        foreach ($methods as $code => $label) {
            echo '<label><input type="radio" name="' . esc_attr($field) . '" value="' . esc_attr($code) . '" '
                . checked($selected, $code, false) . '> ' . esc_html($label) . '</label><br>';
        }
        echo '</fieldset>';
    }

    public function validate_fields(): bool
    {
        $methods = $this->providerMethods();
        if ($methods === []) {
            return true;
        }
        $selected = $this->postedProviderMethod(false) ?? (string) array_key_first($methods);
        if (!array_key_exists($selected, $methods)) {
            wc_add_notice(__('Select a valid payment method.', 'dominikshaim-payment-gateway-for-comgate'), 'error');

            return false;
        }

        return true;
    }

    protected function selectedProviderMethod(): string
    {
        $methods = $this->providerMethods();
        if ($methods === []) {
            return '';
        }
        $selected = (string) $this->postedProviderMethod(true);

        return array_key_exists($selected, $methods) ? $selected : (string) array_key_first($methods);
    }

    /**
     * Metoda brany odeslana z pokladny: null = formular pole nenese, '' = misto textu prislo pole.
     *
     * 2026-12-15 - Woo#764: prepocet klasicke pokladny (update_order_review) kresli box plateb znovu a formular posila jen
     * v post_data; zvolena metoda se bez nej vratila na prvni. Volbu vraci server a ne id poli: podle nej WooCommerce nastavi
     * stav pred prepoctem vsem polim a po zmizeni zvolene metody (castkove pasmo) by nezustala vybrana zadna.
     *
     * 2026-12-17 - Woo#808: hodnota z pozadavku se cte na jednom miste podle WordPress Coding Standards. Lomitka pridana
     * WordPressem se odeberou prave jednou (hodnote z post_data se odebirala dvakrat a zpetne lomitko v ni zaniklo) a text
     * projde sanitize_text_field(). Formular v post_data rozklada wp_parse_str().
     *
     * @param bool $withRefresh true = pri prepoctu pokladny cti i formular v post_data
     */
    private function postedProviderMethod(bool $withRefresh): ?string
    {
        $field = 'shaim_provider_method_' . $this->id;
        if (isset($_POST[$field])) {
            return is_scalar($_POST[$field]) ? sanitize_text_field(wp_unslash((string) $_POST[$field])) : '';
        }
        if (!$withRefresh || !isset($_POST['post_data']) || !is_string($_POST['post_data'])) {
            return null;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Serialized checkout form: sanitize_text_field() would strip its percent-encoded characters. The value read from it is sanitized below.
        wp_parse_str(wp_unslash($_POST['post_data']), $form);
        if (!isset($form[$field])) {
            return null;
        }

        return is_scalar($form[$field]) ? sanitize_text_field((string) $form[$field]) : '';
    }

    protected function recordProviderMethod(WC_Order $order): string
    {
        $method = $this->selectedProviderMethod();
        if ($method !== '') {
            $order->update_meta_data('_shaim_provider_method', $method);
        }

        return $method;
    }

    /** @return string[] */
    public static function parseShippingMethods(string $raw): array
    {
        $values = preg_split('/[\s,;]+/', trim($raw)) ?: [];

        return array_values(array_unique(array_filter(array_map(static function ($value): string {
            $value = trim((string) $value);

            return preg_match('/^[A-Za-z0-9_.-]+(?::[0-9]+)?$/', $value) === 1 ? $value : '';
        }, $values))));
    }

    protected function shippingMethodAllowed(string $raw): bool
    {
        $allowed = self::parseShippingMethods($raw);
        if ($allowed === []) {
            return true;
        }
        $chosen = [];
        if (function_exists('WC') && WC() && isset(WC()->session) && WC()->session) {
            $chosen = (array) WC()->session->get('chosen_shipping_methods', []);
        }
        if ($chosen === []) {
            return true;
        }
        foreach ($chosen as $method) {
            $method = (string) $method;
            if ($method === '') {
                continue;
            }
            $base = explode(':', $method, 2)[0];
            if (!in_array($method, $allowed, true) && !in_array($base, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 2026-12-10 - Woo#674 (PS shaim_comgate.php:1623, shaim_gopay.php:1656, shaim_csob.php:1250, shaim_gpwebpay.php:1326,
     * shaim_paypal.php:1237, shaim_payu.php:1292, shaim_thepay.php:1379): v testovacim rezimu se brana nabidne jen IP ze
     * seznamu, prazdny seznam (i jen z mezer a oddelovacu) nikomu. Dosud pustil kazdeho, takze testovaci platbu
     * s neodeslanymi penezi videli vsichni zakaznici. Neplatna adresa v seznamu dal nepusti nikoho.
     */
    public static function ipAllowed(string $remoteAddress, string $rawAllowlist): bool
    {
        $tokens = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $rawAllowlist) ?: [])));
        if ($tokens === []) {
            return false;
        }
        foreach ($tokens as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                return false;
            }
        }

        return filter_var($remoteAddress, FILTER_VALIDATE_IP) !== false
            && in_array($remoteAddress, $tokens, true);
    }

    /**
     * 2026-12-10 - Woo#687 (PS IpKlienta() = IpKlientaOS::Ip(), shaim_comgate.php:900, PS#602): IP navstevnika pro
     * testovaci rezim a napovedu s IP spravce. Za proxy v privatni siti (nginx pred Apache, load balancer) adresa, kterou
     * pripojila proxy obchodu; hlavicce od verejne adresy se neveri, Cloudflare bez obnovy IP na serveru zustava jako v PS.
     * Drive jen REMOTE_ADDR, za proxy tak spravce testovaci platbu nevidel a napoveda ukazala adresu proxy.
     */
    public static function visitorIp(): string
    {
        return Http::clientIp(Http::CLIENT_IP_PRIVATE_PROXY);
    }

    protected function testVisitorAllowed(string $rawAllowlist): bool
    {
        return self::ipAllowed(self::visitorIp(), $rawAllowlist);
    }

    protected function testModeActive(): bool
    {
        if ($this->get_option('test', 'no') === 'yes' || $this->get_option('sandbox', 'no') === 'yes') {
            return true;
        }
        $apiUrl = strtolower((string) $this->get_option('api_url', ''));

        return $apiUrl !== '' && strpos($apiUrl, 'demo.') !== false;
    }

    /**
     * Shared completion for offline-style payments.
     *
     * @return array{result:string,redirect:string}
     */
    protected function completeOffline(WC_Order $order, string $status = 'on-hold', string $note = ''): array
    {
        $order->update_status($status, $note);

        wc_reduce_stock_levels($order->get_id());

        if (function_exists('WC') && WC()->cart) {
            WC()->cart->empty_cart();
        }

        return [
            'result'   => 'success',
            'redirect' => $this->get_return_url($order),
        ];
    }
}
