<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Shaim\Comgate\WcCore\Payment\CashRounding;

/**
 * 2026-12-17 - Woo#816: castky objednavky v jine mene, nez ma FOX Currency Switcher (WOOCS) prave nastavenou.
 *
 * WooCommerce zaokrouhluje uz pri nacteni objednavky: celkovou castku (set_total), dan objednavky (set_total_tax) i dan
 * polozek (set_taxes pres wc_round_tax_total) na wc_get_price_decimals(). WOOCS do nej vraci desetinna mista sve prave
 * nastavene meny, v administraci a v planovaci zakladni meny obchodu. Objednavka 43,60 EUR v obchode s korunami bez
 * haleru se tak nacetla jako 44 s dani 8 a s dani polozky 6 misto 6,30 a z techto cisel sla dobirka dopravci, stitek,
 * parovani plateb, zalohova faktura i faktura (zmereno ve WordPressu s FOX 1.5.9, HPOS i uloziste prispevku).
 *
 * Trida vraci ctenarum objednavky hodnoty na desetinna mista meny objednavky: celkovou castku z ulozene hodnoty
 * (tabulka wc_orders, jinak meta _order_total), dan objednavky ze souctu nezaokrouhlenych vlastnosti cart_tax
 * a shipping_tax a dan polozky z jeji danove mapy. Zasahne jen tehdy, kdyz nactena hodnota odpovida zaokrouhleni na
 * mene desetinnych mist nektere meny WOOCS. Hodnotu zmenenou a jeste neulozenou (calculate_totals()), objednavku
 * v mene, kterou WOOCS nema, a obchod bez WOOCS nemeni; bez WOOCS se do databaze nepta. Nic nezapisuje.
 *
 * Text castky se znakem meny (wc_price) tim opraveny neni, volajici ho sklada s ExchangeRate::forceWoocsCurrency().
 */
final class WoocsOrderAmounts
{
    private const CACHE_LIMIT = 500;

    /**
     * Dobirka, se kterou zasilka odesla, jeji mena a znacka, ze ji ulozila uz verze s opravou castek. Zapisuje je modul Podani
     * zasilek (CarrierSubmission\SubmittedCod), parovani bank je cte i v samostatnem pluginu bez toho modulu.
     */
    public const COD_SUBMITTED = '_shaim_cod_submitted';
    public const COD_SUBMITTED_CURRENCY = '_shaim_cod_submitted_currency';
    public const COD_SUBMITTED_OWN = '_shaim_cod_submitted_own_decimals';

    /** Kurz, ktery WOOCS uklada k objednavce, viz orderRate(). */
    public const RATE_META = '_woocs_order_rate';

    /** @var array<int,array{total: string|null, currency: string}> ulozene hodnoty objednavky (ID => radek), do ulozeni objednavky */
    private static array $stored = [];

    /** @var bool|null WOOCS mezi aktivnimi pluginy (null = jeste nezjisteno) */
    private static ?bool $woocsActive = null;

    /** @var int|null desetinna mista obchodu po dobu holdDecimals(), jinak null */
    private static ?int $storeDecimals = null;

    public static function register(): void
    {
        // Placene samostatne pluginy i verejne buildy nesou jadro kazdy pod vlastnim namespace. Filtry registruje jen prvni
        // kopie, dalsi by tutez hodnotu pocitaly znovu. 2026-12-19 - Woo#826: klic je retezec s prefixem shaim_ primo
        // v kodu jako u ostatnich globalnich promennych jadra. Klic z konstanty tridy pravidlo WordPress.org PrefixAllGlobals
        // neprecte a hlasi ho jako promennou bez prefixu (PaymentInputStandardsTest Z4). Hodnota zustava, kopie jadra
        // starsi verze v jinem pluginu tak registraci dal pozna.
        if (!empty($GLOBALS['shaim_wc_woocs_order_amounts_v1']) || !function_exists('add_filter')) {
            return;
        }
        $GLOBALS['shaim_wc_woocs_order_amounts_v1'] = true;

        // Priorita 5: cizi filtry castky na vychozi priorite dostanou uz opravenou hodnotu.
        foreach (['order', 'order_refund'] as $type) {
            add_filter('woocommerce_' . $type . '_get_total', [self::class, 'total'], 5, 2);
            add_filter('woocommerce_' . $type . '_get_total_tax', [self::class, 'totalTax'], 5, 2);
            add_action('woocommerce_after_' . $type . '_object_save', [self::class, 'forget'], 10, 1);
        }
        add_filter('woocommerce_order_item_get_total_tax', [self::class, 'itemTotalTax'], 5, 2);
        add_filter('woocommerce_order_item_get_subtotal_tax', [self::class, 'itemSubtotalTax'], 5, 2);
        add_filter('woocommerce_rest_prepare_shop_order_object', [self::class, 'restOrder'], 5, 3);
        add_filter('woocommerce_rest_prepare_shop_order_refund_object', [self::class, 'restOrder'], 5, 3);
        WoocsRefundAmounts::register();
    }

    /**
     * Desetinna mista meny objednavky: z nastaveni WOOCS, kdyz menu ma, jinak desetinna mista obchodu. Pro rozhodnuti
     * "ceny na cele jednotky" u dokladu, ktere se nesmi ridit menou, kterou ma WOOCS zrovna nastavenou.
     *
     * @param mixed $order
     */
    public static function decimals($order): int
    {
        $store = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;
        if (!$order instanceof \WC_Abstract_Order) {
            return $store;
        }

        return self::currencyDecimals((string) $order->get_currency('edit'));
    }

    /**
     * Desetinna mista meny podle WOOCS, jinak desetinna mista obchodu (bez WOOCS a u meny, kterou WOOCS nema).
     */
    public static function currencyDecimals(string $currency): int
    {
        $store = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;

        return self::decimalsMap()[strtoupper($currency)] ?? $store;
    }

    /**
     * Kody men, ktere ma WOOCS nastavene; bez WOOCS prazdny seznam.
     *
     * @return list<string>
     */
    public static function currencies(): array
    {
        return array_keys(self::decimalsMap());
    }

    /**
     * Castky k uhrade, jak vychazely pred opravou: ulozena celkova castka zaokrouhlena na mene desetinnych mist jine meny
     * WOOCS, minus vraceno. S takovou dobirkou (44,00 misto 43,60 EUR) odesly zasilky podane pred opravou a dopravce ji
     * vyplati; parovani vyplat podle nich pozna zasilku, kterou by jinak nechalo nesparovanou.
     *
     * @param mixed $order
     *
     * @return list<float>
     */
    public static function roundedAmountsDue($order): array
    {
        if (!$order instanceof \WC_Abstract_Order) {
            return [];
        }
        $context = self::orderContext($order);
        $stored = $context === null ? null : self::stored((int) $order->get_id())['total'];
        if ($context === null || $stored === null) {
            return [];
        }
        $refunded = method_exists($order, 'get_total_refunded') ? (float) $order->get_total_refunded() : 0.0;
        $amounts = [];
        foreach ($context['lower'] as $decimals) {
            $amounts[] = max(0.0, round(round((float) $stored, $decimals) - $refunded, 6));
        }

        return $amounts;
    }

    /**
     * Dobirka zasilky podane pred opravou castek, kdyz se od dnesni castky k uhrade lisi prave starym zaokrouhlenim; jinak
     * null. Zasilka podana uz s castkou v mene objednavky (COD_SUBMITTED_OWN) ani objednavka zmenena po podani sem nepatri.
     *
     * @param mixed $order
     */
    public static function roundedCodSubmitted($order): ?float
    {
        if (!$order instanceof \WC_Abstract_Order || (string) $order->get_meta(self::COD_SUBMITTED_OWN) === '1') {
            return null;
        }
        $submitted = $order->get_meta(self::COD_SUBMITTED);
        if (!is_numeric($submitted) || strtoupper((string) $order->get_meta(self::COD_SUBMITTED_CURRENCY)) !== strtoupper((string) $order->get_currency('edit'))) {
            return null;
        }
        $submitted = round((float) $submitted, 2);
        foreach (self::roundedAmountsDue($order) as $rounded) {
            if (abs($submitted - $rounded) < 0.005 || abs($submitted - CashRounding::toFiveCents($rounded)) < 0.005) {
                return $submitted;
            }
        }

        return null;
    }

    /**
     * Spusti $callback s desetinnymi misty meny objednavky tam, kde je WOOCS aktivni, ale nenacteny (WooCommerce REST API):
     * wc_price() by castku 43,60 EUR vypsal na desetinna mista z nastaveni WooCommerce. S nactenym WOOCS prepina menu
     * volajici (ExchangeRate::forceWoocsCurrency()), bez WOOCS se nic nemeni.
     *
     * @param mixed $order
     *
     * @return mixed
     */
    public static function withOrderDecimals($order, callable $callback)
    {
        global $WOOCS;
        $decimals = self::decimals($order);
        if (is_object($WOOCS) || !function_exists('wc_get_price_decimals') || $decimals === (int) wc_get_price_decimals()) {
            return $callback();
        }
        $release = self::holdDecimals($decimals);
        try {
            return $callback();
        } finally {
            $release();
        }
    }

    /**
     * Do zavolani vracene funkce WooCommerce zaokrouhluje na $decimals desetinnych mist. Zaokrouhleni pri nacteni objednavky
     * se dal pozna podle desetinnych mist obchodu pred timto filtrem.
     */
    public static function holdDecimals(int $decimals): \Closure
    {
        $filter = static function () use ($decimals): int {
            return $decimals;
        };
        $previous = self::$storeDecimals;
        self::$storeDecimals = $previous ?? (int) wc_get_price_decimals();
        add_filter('wc_get_price_decimals', $filter, PHP_INT_MAX);

        return static function () use ($filter, $previous): void {
            remove_filter('wc_get_price_decimals', $filter, PHP_INT_MAX);
            self::$storeDecimals = $previous;
        };
    }

    /**
     * 2026-12-17 - Woo#819: kurz, se kterym objednavka vznikla: kolik jednotek jeji meny je za 1 jednotku zakladni meny
     * obchodu. WOOCS ho uklada k objednavce, plati tedy i po vypnuti pluginu. 1.0 = objednavka v zakladni mene,
     * 0.0 = kurz neni znamy.
     *
     * Ulozeny kurz, ktery k mene objednavky nepatri, se nepouzije. Zmena objednavky ho do teto opravy pri zmene meny
     * nechavala puvodni, objednavka prepoctena z korun na eura tak nese kurz 1. Takovy kurz je od dnesniho (WOOCS, jinak
     * modul Kurzy CNB) vic nez dvojnasobne jinde; bez dnesniho kurzu se odmitne jen 1.
     *
     * @param \WC_Abstract_Order $order
     */
    public static function orderRate($order): float
    {
        $base = strtoupper((string) get_option('woocommerce_currency', ''));
        $currency = strtoupper((string) $order->get_currency('edit'));
        if ($base === '' || $currency === '' || $currency === $base) {
            return 1.0;
        }
        $rate = $order->get_meta(self::RATE_META);
        $rate = is_numeric($rate) ? (float) $rate : 0.0;
        $orderBase = strtoupper((string) $order->get_meta('_woocs_order_base_currency'));
        if ($rate <= 0.0 || ($orderBase !== '' && $orderBase !== $base)) {
            return 0.0;
        }
        $today = ExchangeRate::feedRate($base, $currency);
        $plausible = $today > 0.0 ? $rate >= $today / 2 && $rate <= $today * 2 : !self::same($rate, 1.0);

        return $plausible ? $rate : 0.0;
    }

    /** Mena objednavky z uloziste, bez nacteni objednavky. */
    public static function storedCurrency(int $id): string
    {
        return self::stored($id)['currency'];
    }

    /**
     * Odpoved WooCommerce REST API (wc/vN) sklada radic z nactenych, tedy zaokrouhlenych dat objednavky, mimo filtry
     * get_total(): ucetni a skladovy system by u objednavky 43,60 EUR cetl "44". Parametr dp, na ktery radic castky
     * formatuje, ma navic vychozi hodnotu podle obchodu, doprava 6,03 proto odesla jako "6" a vratka 10,25 jako "10".
     * Vsechny castky objednavky, radku i vratek se v odpovedi nahradi hodnotami na desetinna mista meny objednavky
     * (nejmene tolik, kolik chce parametr dp), aby radky sedely na celkovou castku. Plati i pro vypis vratek. Nic neuklada.
     *
     * @param mixed $response
     * @param mixed $order
     * @param mixed $request
     *
     * @return mixed
     */
    public static function restOrder($response, $order, $request)
    {
        if (!$order instanceof \WC_Abstract_Order || !is_object($response) || !method_exists($response, 'get_data') || !method_exists($response, 'set_data')) {
            return $response;
        }
        $context = self::orderContext($order);
        $data = $response->get_data();
        if ($context === null || !is_array($data) || !function_exists('wc_format_decimal')) {
            return $response;
        }
        $dp = is_object($request) && method_exists($request, 'get_param') && is_numeric($request->get_param('dp')) ? (int) $request->get_param('dp') : 0;
        $dp = max($context['own'], min(6, $dp));
        foreach (['discount_total', 'discount_tax', 'shipping_total', 'shipping_tax', 'cart_tax', 'total', 'total_tax', 'amount'] as $key) {
            $getter = 'get_' . $key;
            if (!isset($data[$key]) || !method_exists($order, $getter)) {
                continue;
            }
            $value = $order->{$getter}('edit');
            $value = $key === 'total' ? self::total($value, $order) : ($key === 'total_tax' ? self::totalTax($value, $order) : $value);
            $data[$key] = wc_format_decimal(WoocsRefundAmounts::exactValue($key, $value, $order), $dp);
        }
        foreach (['line_items', 'tax_lines', 'shipping_lines', 'fee_lines', 'coupon_lines'] as $group) {
            foreach (isset($data[$group]) && is_array($data[$group]) ? $data[$group] : [] as $index => $line) {
                $item = is_array($line) && isset($line['id']) ? $order->get_item((int) $line['id']) : false;
                if ($item instanceof \WC_Order_Item) {
                    $data[$group][$index] = self::restLine($line, $item, $dp);
                }
            }
        }
        if (isset($data['refunds']) && is_array($data['refunds']) && method_exists($order, 'get_refunds')) {
            $refunds = [];
            foreach ($order->get_refunds() as $refund) {
                $refunds[(int) $refund->get_id()] = $refund;
            }
            foreach ($data['refunds'] as $index => $line) {
                $refund = is_array($line) && isset($line['id']) ? ($refunds[(int) $line['id']] ?? null) : null;
                if ($refund !== null && isset($line['total'])) {
                    $data['refunds'][$index]['total'] = '-' . wc_format_decimal($refund->get_amount(), $dp);
                }
                if ($refund !== null && isset($line['total_tax'])) {
                    $data['refunds'][$index]['total_tax'] = wc_format_decimal((float) $refund->get_total_tax(), $dp);
                }
            }
        }
        $response->set_data($data);

        return $response;
    }

    /**
     * Radek odpovedi REST API s castkami a danemi po sazbach na $dp desetinnych mist.
     *
     * @param array<string,mixed> $line
     *
     * @return array<string,mixed>
     */
    private static function restLine(array $line, \WC_Order_Item $item, int $dp): array
    {
        foreach (['subtotal', 'subtotal_tax', 'total', 'total_tax', 'tax_total', 'shipping_tax_total', 'discount', 'discount_tax'] as $key) {
            $getter = 'get_' . $key;
            if (!isset($line[$key]) || !method_exists($item, $getter)) {
                continue;
            }
            $value = $item->{$getter}('edit');
            if ($key === 'total_tax' || $key === 'subtotal_tax') {
                $value = self::itemTax($value, $item, substr($key, 0, -4));
            }
            $line[$key] = wc_format_decimal($value, $dp);
        }
        $taxes = method_exists($item, 'get_taxes') ? $item->get_taxes('edit') : [];
        foreach (isset($line['taxes']) && is_array($line['taxes']) ? $line['taxes'] : [] as $index => $tax) {
            foreach (['total', 'subtotal'] as $bucket) {
                $amount = is_array($tax) && isset($tax['id'], $taxes[$bucket]) && is_array($taxes[$bucket]) ? ($taxes[$bucket][$tax['id']] ?? null) : null;
                if (is_numeric($amount) && isset($tax[$bucket]) && is_numeric($tax[$bucket])) {
                    $line['taxes'][$index][$bucket] = wc_format_decimal($amount, $dp);
                }
            }
        }

        return $line;
    }

    /**
     * @param mixed $value
     * @param mixed $order
     *
     * @return mixed
     */
    public static function total($value, $order)
    {
        if (!$order instanceof \WC_Abstract_Order) {
            return $value;
        }
        $context = self::orderContext($order);
        if ($context === null || array_key_exists('total', $order->get_changes())) {
            return $value;
        }
        $loaded = $order->get_total('edit');
        if (!self::untouched($value, $loaded) || !self::roundedTo((float) $loaded, $context['lower'])) {
            return $value;
        }
        $stored = self::stored((int) $order->get_id())['total'];
        if ($stored === null) {
            return $value;
        }
        $fixed = round((float) $stored, $context['own']);
        if (self::same($fixed, (float) $loaded)) {
            return $value;
        }
        foreach ($context['lower'] as $decimals) {
            if (self::same(round((float) $stored, $decimals), (float) $loaded)) {
                return number_format($fixed, $context['own'], '.', '');
            }
        }

        return $value;
    }

    /**
     * @param mixed $value
     * @param mixed $order
     *
     * @return mixed
     */
    public static function totalTax($value, $order)
    {
        if (!$order instanceof \WC_Abstract_Order) {
            return $value;
        }
        $context = self::orderContext($order);
        if ($context === null || array_key_exists('total_tax', $order->get_changes())) {
            return $value;
        }
        $loaded = $order->get_total_tax('edit');
        if (!self::untouched($value, $loaded)) {
            return $value;
        }
        // WooCommerce: set_total_tax(cart_tax + shipping_tax), obe vlastnosti nacita bez zaokrouhleni.
        $sum = (float) $order->get_cart_tax('edit') + (float) $order->get_shipping_tax('edit');
        $fixed = round($sum, $context['own']);
        if (self::same($fixed, (float) $loaded)) {
            return $value;
        }
        foreach ($context['lower'] as $decimals) {
            if (self::same(round($sum, $decimals), (float) $loaded)) {
                return self::decimalString($fixed);
            }
        }

        return $value;
    }

    /**
     * @param mixed $value
     * @param mixed $item
     *
     * @return mixed
     */
    public static function itemTotalTax($value, $item)
    {
        return self::itemTax($value, $item, 'total');
    }

    /**
     * @param mixed $value
     * @param mixed $item
     *
     * @return mixed
     */
    public static function itemSubtotalTax($value, $item)
    {
        return self::itemTax($value, $item, 'subtotal');
    }

    /**
     * Ulozena hodnota objednavky se po jejim ulozeni cte znovu.
     *
     * @param mixed $order
     */
    public static function forget($order): void
    {
        if ($order instanceof \WC_Abstract_Order) {
            unset(self::$stored[(int) $order->get_id()]);
        }
    }

    /**
     * Dan polozky (produkt, poplatek, doprava) jako WooCommerce: soucet dani po sazbach, kazda zaokrouhlena zvlast, ale na
     * desetinna mista meny objednavky. Mapa dani zustava pri nacteni nezaokrouhlena.
     *
     * @param mixed $value
     * @param mixed $item
     *
     * @return mixed
     */
    private static function itemTax($value, $item, string $bucket)
    {
        $getter = 'get_' . $bucket . '_tax';
        if (!$item instanceof \WC_Order_Item || !method_exists($item, 'get_taxes') || !method_exists($item, $getter)) {
            return $value;
        }
        $map = self::decimalsMap();
        if (count(array_unique($map)) < 2 || !function_exists('wc_round_tax_total')) {
            return $value;
        }
        $changes = $item->get_changes();
        if (array_key_exists('taxes', $changes) || array_key_exists($bucket . '_tax', $changes)) {
            return $value;
        }
        $loaded = $item->{$getter}('edit');
        $taxes = $item->get_taxes('edit');
        $rates = is_array($taxes) && isset($taxes[$bucket]) && is_array($taxes[$bucket]) ? $taxes[$bucket] : [];
        if ($rates === [] || !self::untouched($value, $loaded)) {
            return $value;
        }
        $sums = [];
        foreach (array_unique($map) as $decimals) {
            $sum = 0.0;
            foreach ($rates as $tax) {
                $sum += is_numeric($tax) ? (float) wc_round_tax_total((float) $tax, $decimals) : 0.0;
            }
            $sums[$decimals] = $sum;
        }
        // Stejny soucet pri vsech desetinnych mistech men WOOCS: zaokrouhleni nic nezmenilo a mena objednavky se nehleda.
        if (count(array_unique(array_map(static function (float $sum): string {
            return number_format($sum, 6, '.', '');
        }, $sums))) < 2) {
            return $value;
        }
        // Hodnota odpovida nejvice desetinnym mistum, ktera WOOCS zna: polozka se nacetla presne a mena objednavky se nehleda.
        if (self::same($sums[max(array_keys($sums))], (float) $loaded)) {
            return $value;
        }
        $currency = strtoupper(self::stored((int) $item->get_order_id())['currency']);
        if (!isset($map[$currency])) {
            return $value;
        }
        $fixed = $sums[$map[$currency]];
        if (self::same($fixed, (float) $loaded)) {
            return $value;
        }
        foreach ($sums as $decimals => $sum) {
            if ($decimals < $map[$currency] && self::same($sum, (float) $loaded)) {
                return self::decimalString($fixed);
            }
        }

        return $value;
    }

    /**
     * Mena objednavky v kontextu 'edit': get_currency() pro zobrazeni by pres filtr WOOCS prepnul jeho menu.
     *
     * @return array{own: int, lower: list<int>}|null
     */
    private static function orderContext(\WC_Abstract_Order $order): ?array
    {
        return self::context((string) $order->get_currency('edit'));
    }

    /**
     * Desetinna mista meny objednavky a nizsi desetinna mista ostatnich men WOOCS. Null = neni co opravovat: bez WOOCS,
     * mena, kterou WOOCS nema, nebo zadna mena WOOCS nema mene desetinnych mist nez mena objednavky.
     *
     * @return array{own: int, lower: list<int>}|null
     */
    private static function context(string $currency): ?array
    {
        $map = self::decimalsMap();
        $currency = strtoupper($currency);
        if (!isset($map[$currency])) {
            return null;
        }
        $own = $map[$currency];
        $lower = [];
        foreach (array_unique($map) as $decimals) {
            if ($decimals < $own) {
                $lower[] = $decimals;
            }
        }

        return $lower === [] ? null : ['own' => $own, 'lower' => $lower];
    }

    /**
     * @return array<string,int> mena WOOCS => jeji desetinna mista, [] bez WOOCS
     */
    private static function decimalsMap(): array
    {
        global $WOOCS;
        $loaded = is_object($WOOCS) && method_exists($WOOCS, 'get_currencies');
        if (!$loaded && !self::woocsActive()) {
            return [];
        }
        // WOOCS aktivni, ale nenacteny (pro WooCommerce REST API wc/vN se sam vypina): meny z jeho volby "woocs".
        $currencies = $loaded ? $WOOCS->get_currencies() : get_option('woocs', []);
        if (!is_array($currencies)) {
            return [];
        }
        $map = [];
        foreach ($currencies as $code => $currency) {
            if (!is_string($code) || $code === '') {
                continue;
            }
            // Mena bez nastavenych desetinnych mist ma ve WOOCS 2 (get_currency_price_num_decimals()).
            $decimals = is_array($currency) && isset($currency['decimals']) && is_numeric($currency['decimals']) ? (int) $currency['decimals'] : 2;
            $map[strtoupper($code)] = max(0, min(6, $decimals));
        }
        if (!$loaded && $map !== [] && function_exists('wc_get_price_decimals')) {
            // Bez nacteneho WOOCS plati pro zakladni menu obchodu desetinna mista z nastaveni WooCommerce, na ta se zaokrouhluje.
            $map[strtoupper((string) get_option('woocommerce_currency', ''))] = max(0, min(6, self::$storeDecimals ?? (int) wc_get_price_decimals()));
            unset($map['']);
        }

        return $map;
    }

    /**
     * WOOCS je mezi aktivnimi pluginy webu nebo site. Obe volby WordPress nacita pri startu, dotaz do databaze to nestoji,
     * a vysledek se v pozadavku pamatuje.
     */
    private static function woocsActive(): bool
    {
        if (self::$woocsActive !== null) {
            return self::$woocsActive;
        }
        $plugins = function_exists('get_option') ? (array) get_option('active_plugins', []) : [];
        if (function_exists('is_multisite') && is_multisite() && function_exists('get_site_option')) {
            $plugins = array_merge($plugins, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        self::$woocsActive = false;
        foreach ($plugins as $plugin) {
            if (is_string($plugin) && preg_match('~(^|/)woocommerce-currency-switcher[^/]*/index\.php$~', $plugin) === 1) {
                self::$woocsActive = true;
                break;
            }
        }

        return self::$woocsActive;
    }

    /**
     * Ulozena celkova castka a mena objednavky nebo vratky bez zaokrouhleni pri nacteni: s HPOS radek tabulky wc_orders,
     * jinak meta prispevku (z cache meta, bez dotazu navic).
     *
     * @return array{total: string|null, currency: string}
     */
    private static function stored(int $id): array
    {
        if ($id <= 0) {
            return ['total' => null, 'currency' => ''];
        }
        if (isset(self::$stored[$id])) {
            return self::$stored[$id];
        }
        $total = null;
        $currency = '';
        if (class_exists(OrderUtil::class) && OrderUtil::custom_orders_table_usage_is_enabled()) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ulozena castka bez zaokrouhleni pri nacteni objednavky, WooCommerce ji jinak necte; v behu se pamatuje v self::$stored
            $row = $wpdb->get_row($wpdb->prepare('SELECT total_amount, currency FROM %i WHERE id = %d', $wpdb->prefix . 'wc_orders', $id), ARRAY_A);
            if (is_array($row)) {
                $total = $row['total_amount'] ?? null;
                $currency = (string) ($row['currency'] ?? '');
            }
        } elseif (function_exists('get_post_meta')) {
            $total = get_post_meta($id, '_order_total', true);
            $currency = (string) get_post_meta($id, '_order_currency', true);
        }
        if (count(self::$stored) >= self::CACHE_LIMIT) {
            self::$stored = [];
        }
        self::$stored[$id] = ['total' => is_numeric($total) ? (string) $total : null, 'currency' => $currency];

        return self::$stored[$id];
    }

    /**
     * Filtr dostal hodnotu tak, jak ji objednavka nese (jiny filtr ji uz nezmenil) a je ciselna.
     *
     * @param mixed $value
     * @param mixed $loaded
     */
    private static function untouched($value, $loaded): bool
    {
        return is_numeric($value) && is_numeric($loaded) && self::same((float) $value, (float) $loaded);
    }

    /**
     * @param list<int> $decimals
     */
    private static function roundedTo(float $value, array $decimals): bool
    {
        foreach ($decimals as $places) {
            if (self::same(round($value, $places), $value)) {
                return true;
            }
        }

        return false;
    }

    private static function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.0000005;
    }

    /** Cislo jako retezec ve tvaru, v jakem WooCommerce nese dane (wc_format_decimal bez poctu mist). */
    private static function decimalString(float $value): string
    {
        return function_exists('wc_format_decimal') ? (string) wc_format_decimal($value) : (string) $value;
    }
}
