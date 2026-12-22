<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/**
 * 2026-12-17 - Woo#816 (N14): vratky objednavky v mene s vic desetinnymi misty, nez ma obchod (eura v obchode s korunami
 * bez haleru, FOX Currency Switcher - WOOCS).
 *
 * WooCommerce zaokrouhluje castku vratky, jeji dopravu a dan i zbytek k vraceni na wc_get_price_decimals(), tedy na
 * desetinna mista obchodu. Celou vratku 43,60 EUR ulozila administrace jako 44 a brane poslala 4400 centu, vic, nez
 * zakaznik zaplatil; castecna vratka 10,50 EUR odesla na branu i na dobropis jako 11,00 (zmereno ve WordPressu s FOX
 * 1.5.9, HPOS i uloziste prispevku).
 *
 * Po dobu vytvareni vratky proto WooCommerce pocita s desetinnymi misty meny objednavky: v okne vratky v administraci
 * a v pozadavcich REST API, ktere vratku zakladaji. Vratku zalozenou jinou cestou (zmena stavu na Vraceno, oznameni
 * platebni brany, cizi plugin) dorovna akce woocommerce_create_refund pred ulozenim. Co obchodnik potvrdil, to se ulozi,
 * to dostane brana a to je na dobropisu i v exportech.
 *
 * Vratky ulozene driv zaokrouhlene se v databazi nemeni. Kdyz jejich radky davaji presnou castku, ktera se zaokrouhli na
 * ulozenou, ctou se presne jako castky objednavky (WoocsOrderAmounts). Vratka odeslana platebni branou zustava na
 * ulozene castce, tolik brana zakaznikovi opravdu vratila.
 *
 * Objednavka v zakladni mene, mena, ktera nema vic desetinnych mist nez obchod, a obchod bez WOOCS se nemeni.
 */
final class WoocsRefundAmounts
{
    /** Mista WooCommerce, ktera pocitaji zbytek k vraceni: get_total() minus soucet vratek z databaze. */
    private const REMAINDER_CALLERS = ['get_remaining_refund_amount', 'refund_line_items', 'wc_order_fully_refunded'];

    /** @var array<int,array<string,array{0: float, 1: float}>> opravene castky vratky (ID => vlastnost => [ulozena, presna]), do ulozeni vratky */
    private static array $exact = [];

    /** @var array{0: object, 1: \Closure}|null pozadavek REST API, ktery zaklada vratku, a navrat desetinnych mist po nem */
    private static ?array $rest = null;

    /** Vola ji WoocsOrderAmounts::register(), filtry registruje jen prvni kopie jadra. */
    public static function register(): void
    {
        foreach (['amount', 'total', 'total_tax', 'cart_tax', 'shipping_total', 'shipping_tax'] as $prop) {
            // Priorita 6: az po oprave zaokrouhleni pri nacteni (WoocsOrderAmounts, 5), pred cizimi filtry na vychozi priorite.
            add_filter('woocommerce_order_refund_get_' . $prop, static function ($value, $refund) use ($prop) {
                return self::exactValue($prop, $value, $refund);
            }, 6, 2);
        }
        add_action('woocommerce_after_order_refund_object_save', [self::class, 'forget'], 10, 1);
        add_filter('shaim_wc_order_total_refunded', static function ($refunded, $order) {
            return $order instanceof \WC_Abstract_Order ? self::totalRefunded($order) : $refunded;
        }, 5, 2);
        add_filter('woocommerce_order_get_total', [self::class, 'remainderTotal'], PHP_INT_MAX, 2);
        add_action('wp_ajax_woocommerce_refund_line_items', [self::class, 'beginAdminRefund'], 5, 0);
        add_filter('rest_request_before_callbacks', [self::class, 'beginRestRefund'], 10, 3);
        add_filter('rest_request_after_callbacks', [self::class, 'endRestRefund'], 10, 3);
        add_action('woocommerce_create_refund', [self::class, 'createRefund'], 5, 1);
    }

    /**
     * Vracena castka objednavky: get_total_refunded() secte v databazi castky, jak je WooCommerce ulozilo, vratku 10,50 EUR
     * z doby pred opravou tedy jako 11. U objednavky, ktere se zaokrouhleni tyka, se scitaji castky jednotlivych vratek.
     *
     * @param \WC_Abstract_Order $order
     */
    public static function totalRefunded($order): float
    {
        $stored = method_exists($order, 'get_total_refunded') ? (float) $order->get_total_refunded() : 0.0;
        if ($stored === 0.0 || !method_exists($order, 'get_refunds') || self::places((string) $order->get_currency('edit')) === null) {
            return $stored;
        }
        $refunded = 0.0;
        foreach ($order->get_refunds() as $refund) {
            $refunded += (float) $refund->get_amount();
        }

        return round($refunded, 6);
    }

    /**
     * Cela vratka z doby pred opravou: objednavka za 43,40 EUR ma vraceno 43 a objednavka za 43,60 EUR 44, protoze WooCommerce
     * zaokrouhlilo celkovou castku i vratku stejne. Vratka, ktera nese castku uz na desetinna mista objednavky, sem nepatri.
     *
     * @param \WC_Abstract_Order $order
     */
    public static function roundedFullRefund($order): bool
    {
        $places = self::places((string) $order->get_currency('edit'));
        if ($places === null || !method_exists($order, 'get_refunds') || !method_exists($order, 'get_total_refunded')
            || !self::same((float) $order->get_total_refunded(), round((float) $order->get_total(), $places['store']))) {
            return false;
        }
        foreach ($order->get_refunds() as $refund) {
            if (self::decimalsOf((string) $refund->get_amount('edit')) < $places['own']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Castka vratky, jak se uklada: na desetinna mista meny objednavky ("12.00"). Podle poctu mist se pozna vedome vracenych
     * 12,00 EUR k radkum za 12,10 od stare vratky 12,10 ulozene jako "12". Mimo takovou menu text beze zmeny.
     */
    public static function amountText(string $amount, string $currency): string
    {
        $places = self::places($currency);

        return $places !== null && is_numeric($amount) && self::decimalsOf($amount) < $places['own']
            ? number_format((float) $amount, $places['own'], '.', '')
            : $amount;
    }

    /**
     * Presna hodnota vlastnosti vratky ulozene driv zaokrouhlene, jinak $value beze zmeny.
     *
     * @param mixed $value
     * @param mixed $refund
     *
     * @return mixed
     */
    public static function exactValue(string $prop, $value, $refund)
    {
        // Novou ani zmenenou, jeste neulozenou vratku WooCommerce nezaokrouhlilo. Pri nacitani (set_cart_tax() cte dan dopravy)
        // nema vratka jeste vsechny hodnoty.
        if (!$refund instanceof \WC_Order_Refund || (int) $refund->get_id() <= 0 || !$refund->get_object_read()
            || !is_numeric($value) || array_key_exists($prop, $refund->get_changes())) {
            return $value;
        }
        $places = self::places((string) $refund->get_currency('edit'));
        // Hodnota s halerem nebo centem zaokrouhlena neni, radky vratky se kvuli ni nenacitaji.
        if ($places === null || !self::same(round((float) $value, $places['store']), (float) $value)) {
            return $value;
        }
        $fixed = self::exact($refund, $places)[$prop] ?? null;

        return $fixed !== null && self::same($fixed[0], (float) $value) ? number_format($fixed[1], $places['own'], '.', '') : $value;
    }

    /**
     * Vratka se po ulozeni pocita znovu.
     *
     * @param mixed $refund
     */
    public static function forget($refund): void
    {
        if ($refund instanceof \WC_Order_Refund) {
            unset(self::$exact[(int) $refund->get_id()]);
        }
    }

    /**
     * Zbytek k vraceni. WooCommerce ho pocita na trech mistech jako get_total() minus soucet vratek z databaze a pred
     * zalozenim vratky s nim porovna jeji castku, vlastni filtr pro nej ale nema. Volajici se proto pozna podle zasobniku,
     * vsude jinde zustava castka objednavky:
     * - zbytek WC_Order::get_remaining_refund_amount() se spocita na desetinna mista meny objednavky. Na cela eura
     *   zaokrouhleny zbytek 33 odmitl vratku 33,10 EUR, kterou oznamila brana, a zmena stavu objednavky za 43,40 EUR na
     *   Vraceno mimo jeji detail (oznameni brany, planovac, REST API) vratku vubec nezalozila.
     * - vratky ulozene driv zaokrouhlene se odectou presne, jak se ctou. Po vratce 10,50 EUR ulozene jako 11 by zbylych
     *   33,10 EUR neslo vratit, WooCommerce by nabizelo nejvys 32,60.
     *
     * @param mixed $value
     * @param mixed $order
     *
     * @return mixed
     */
    public static function remainderTotal($value, $order)
    {
        if (!$order instanceof \WC_Order || !is_numeric($value)) {
            return $value;
        }
        $places = self::places((string) $order->get_currency('edit'));
        if ($places === null) {
            return $value;
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- jediny zpusob, jak poznat vypocet zbytku k vraceni, WooCommerce pro nej filtr nema; jen objednavky v cizi mene, 6 ramcu bez argumentu
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6)[5]['function'] ?? '';
        if (!in_array($caller, self::REMAINDER_CALLERS, true)) {
            return $value;
        }
        $rounding = (float) $order->get_total_refunded() - self::totalRefunded($order);
        if (!self::same($rounding, 0.0)) {
            $value = number_format((float) $value + $rounding, $places['own'], '.', '');
        }
        if ($caller === 'get_remaining_refund_amount' && (int) wc_get_price_decimals() < $places['own']) {
            self::holdNextDecimals($places['own']);
        }

        return $value;
    }

    /**
     * Okno vratky v administraci: WooCommerce zaokrouhli castku, kterou obchodnik potvrdil, na desetinna mista obchodu hned
     * pri prevzeti (WC_AJAX::refund_line_items()), WOOCS se pro tento pozadavek nenacte. Plati do konce pozadavku, na
     * desetinna mista meny objednavky tak pocita i platebni brana, dobropis a e-mail.
     */
    public static function beginAdminRefund(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- cte se jen mena objednavky, nonce a opravneni overi hned pote WC_AJAX::refund_line_items()
        self::holdOrderDecimals(isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0);
    }

    /**
     * Vratka pres WooCommerce REST API (wc/v1 az v4 vcetne nahledu vratky): po dobu jejiho pozadavku.
     *
     * @param mixed $response
     * @param mixed $handler
     * @param mixed $request
     *
     * @return mixed
     */
    public static function beginRestRefund($response, $handler, $request)
    {
        if (self::$rest !== null || !$request instanceof \WP_REST_Request || $request->get_method() !== 'POST'
            || preg_match('~^/wc/v\d+/(?:orders/(\d+)/)?refunds(?:/preview)?/?$~', $request->get_route(), $match) !== 1) {
            return $response;
        }
        $orderId = ($match[1] ?? '') !== '' ? $match[1] : $request->get_param('order_id');
        $release = self::holdOrderDecimals(is_scalar($orderId) ? absint($orderId) : 0);
        if ($release !== null) {
            self::$rest = [$request, $release];
        }

        return $response;
    }

    /**
     * @param mixed $response
     * @param mixed $handler
     * @param mixed $request
     *
     * @return mixed
     */
    public static function endRestRefund($response, $handler, $request)
    {
        if (self::$rest !== null && self::$rest[0] === $request) {
            (self::$rest[1])();
            self::$rest = null;
        }

        return $response;
    }

    /**
     * Vratka tesne pred ulozenim, at ji zaklada kdokoliv. Mimo okno administrace a REST API spocitalo WooCommerce jeji
     * dopravu, dane a celkem na desetinna mista obchodu, slozi se proto z radku znovu; castka vratky se jen zapise na
     * desetinna mista meny objednavky.
     *
     * @param mixed $refund
     */
    public static function createRefund($refund): void
    {
        if (!$refund instanceof \WC_Order_Refund) {
            return;
        }
        $places = self::places((string) $refund->get_currency('edit'));
        if ($places === null) {
            return;
        }
        $amount = self::amountText((string) $refund->get_amount('edit'), (string) $refund->get_currency('edit'));
        if ((int) wc_get_price_decimals() < $places['own']) {
            $release = WoocsOrderAmounts::holdDecimals($places['own']);
            try {
                foreach (self::lines($refund) as $item) {
                    $item->set_taxes($item->get_taxes('edit'));
                }
                $refund->update_taxes();
                $refund->calculate_totals(false);
                $refund->set_total((string) (-1 * (float) $amount));
            } finally {
                $release();
            }
        }
        $refund->set_amount($amount);
    }

    /**
     * Desetinna mista meny objednavky a obchodu. Null = neni co resit: bez WOOCS, zakladni mena obchodu, mena, kterou WOOCS
     * nema, nebo mena, ktera nema vic desetinnych mist nez obchod.
     *
     * @return array{own: int, store: int}|null
     */
    private static function places(string $currency): ?array
    {
        $currencies = WoocsOrderAmounts::currencies();
        $currency = strtoupper($currency);
        $base = strtoupper((string) get_option('woocommerce_currency', ''));
        if ($currency === $base || !in_array($currency, $currencies, true)) {
            return null;
        }
        $own = WoocsOrderAmounts::currencyDecimals($currency);
        $store = WoocsOrderAmounts::currencyDecimals($base);

        return $own > $store ? ['own' => $own, 'store' => $store] : null;
    }

    /**
     * Od ted WooCommerce zaokrouhluje na desetinna mista meny objednavky.
     *
     * @return \Closure|null navrat k puvodnim mistum, null = nebylo co menit
     */
    private static function holdOrderDecimals(int $orderId): ?\Closure
    {
        $places = self::places(WoocsOrderAmounts::storedCurrency($orderId));

        return $places !== null && (int) wc_get_price_decimals() < $places['own'] ? WoocsOrderAmounts::holdDecimals($places['own']) : null;
    }

    /** Desetinna mista jen pro nejblizsi dotaz na wc_get_price_decimals(), dalsi uz vraci mista obchodu. */
    private static function holdNextDecimals(int $decimals): void
    {
        $filter = static function () use (&$filter, $decimals): int {
            remove_filter('wc_get_price_decimals', $filter, PHP_INT_MAX);

            return $decimals;
        };
        add_filter('wc_get_price_decimals', $filter, PHP_INT_MAX);
    }

    /**
     * Castky vratky, ktere WooCommerce ulozilo zaokrouhlene a jeji radky je davaji presne. Doprava a dane v hlavicce se
     * opravi u kazde takove vratky, castka vratky jen kdyz ji nevracela platebni brana.
     *
     * @param array{own: int, store: int} $places
     *
     * @return array<string,array{0: float, 1: float}> vlastnost => [ulozena, presna]
     */
    private static function exact(\WC_Order_Refund $refund, array $places): array
    {
        $id = (int) $refund->get_id();
        if (isset(self::$exact[$id])) {
            return self::$exact[$id];
        }
        $rows = self::rows($refund, $places);
        $fixed = [];
        $stored = $header = [];
        foreach (['cart_tax', 'shipping_total', 'shipping_tax'] as $prop) {
            $stored[$prop] = $header[$prop] = (float) $refund->{'get_' . $prop}('edit');
            if (self::same($stored[$prop], $rows['rounded'][$prop])) {
                $header[$prop] = round($rows['exact'][$prop], $places['own']);
                $fixed[$prop] = [$stored[$prop], $header[$prop]];
            }
        }
        $fixed['total_tax'] = [round($stored['cart_tax'] + $stored['shipping_tax'], $places['own']), round($header['cart_tax'] + $header['shipping_tax'], $places['own'])];

        $text = (string) $refund->get_amount('edit');
        $amount = (float) $text;
        $confirmed = round($rows['gross'], $places['own']);
        if ($rows['count'] > 0 && !$refund->get_refunded_payment('edit') && self::decimalsOf($text) < $places['own']
            && self::same(round($confirmed, $places['store']), $amount)) {
            $fixed['amount'] = [$amount, $confirmed];
            $amount = $confirmed;
        }
        // Vratka s centy zalozena cizim systemem (REST API) nese presnou castku, WooCommerce zaokrouhlilo jen jeji celkem.
        $fixed['total'] = [-1 * round($amount, $places['store']), -1 * $amount];

        self::$exact[$id] = array_filter($fixed, static function (array $pair): bool {
            return !self::same($pair[0], $pair[1]);
        });

        return self::$exact[$id];
    }

    /**
     * Soucty radku vratky: presne a tak, jak je pri zalozeni vratky zaokrouhlilo WooCommerce (WC_Abstract_Order::update_taxes()
     * a calculate_totals(): dan kazde sazby a kazda doprava zvlast).
     *
     * @param array{own: int, store: int} $places
     *
     * @return array{count: int, gross: float, exact: array<string,float>, rounded: array<string,float>}
     */
    private static function rows(\WC_Order_Refund $refund, array $places): array
    {
        $sums = ['exact' => ['cart_tax' => 0.0, 'shipping_total' => 0.0, 'shipping_tax' => 0.0], 'rounded' => ['cart_tax' => 0.0, 'shipping_total' => 0.0, 'shipping_tax' => 0.0]];
        $roundAtSubtotal = get_option('woocommerce_tax_round_at_subtotal') === 'yes';
        $count = 0;
        $gross = 0.0;
        foreach (self::lines($refund) as $item) {
            $shipping = $item instanceof \WC_Order_Item_Shipping;
            $net = (float) $item->get_total('edit');
            $gross -= $net;
            $count++;
            if ($shipping) {
                $sums['exact']['shipping_total'] += $net;
                $sums['rounded']['shipping_total'] += round($net, $places['store']);
            }
            $taxes = $item->get_taxes('edit');
            foreach (is_array($taxes) && isset($taxes['total']) && is_array($taxes['total']) ? $taxes['total'] : [] as $tax) {
                $tax = is_numeric($tax) ? (float) $tax : 0.0;
                $gross -= $tax;
                $key = $shipping ? 'shipping_tax' : 'cart_tax';
                $sums['exact'][$key] += $roundAtSubtotal ? $tax : (float) wc_round_tax_total($tax, $places['own']);
                $sums['rounded'][$key] += $roundAtSubtotal ? $tax : (float) wc_round_tax_total($tax, $places['store']);
            }
        }

        return ['count' => $count, 'gross' => $gross] + $sums;
    }

    /**
     * Radky vratky, ze kterych WooCommerce sklada jeji dane a soucty.
     *
     * @return array<int,\WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping>
     */
    private static function lines(\WC_Order_Refund $refund): array
    {
        return array_values(array_filter($refund->get_items(['line_item', 'fee', 'shipping']), static function ($item): bool {
            return $item instanceof \WC_Order_Item_Product || $item instanceof \WC_Order_Item_Fee || $item instanceof \WC_Order_Item_Shipping;
        }));
    }

    private static function decimalsOf(string $amount): int
    {
        $dot = strpos($amount, '.');

        return $dot === false ? 0 : strlen($amount) - $dot - 1;
    }

    private static function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.0000005;
    }
}
