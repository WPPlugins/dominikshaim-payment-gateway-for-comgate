<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

use WC_Order;

/**
 * HPOS-safe order helpers. Always go through WooCommerce CRUD (wc_get_order,
 * get_meta/update_meta_data/save) - never read wp_posts/postmeta directly, so
 * the suite works identically with legacy storage and High-Performance Order
 * Storage (custom_order_tables).
 */
final class Order
{
    private const FIRST_STATUS_DATES_META = '_shaim_first_status_dates';

    private const LAST_STATUS_DATES_META = '_shaim_last_status_dates';

    /** Nezaplacenou objednavku zrusil automaticky modul sady (hodnota = modul), ne obchodnik ani WooCommerce. */
    public const CANCELLED_BY_MODULE_META = '_shaim_cancelled_by_module';

    /**
     * 2026-12-16 - Woo#786: objednavku zaplatil zakaznik jinak nez pres branu a platba nema ID transakce (kontrola uhrady
     * ucetni sluzby: klic sluzby, jinak 'payment_complete'). Predautorizaci takove objednavky brana nestrhne, zakaznik by
     * zaplatil podruhe.
     */
    public const PAID_OUTSIDE_GATEWAY_META = '_shaim_paid_outside_gateway';

    /**
     * Rezim freshAfterClaim(): kazda vrstva cache objednavky musi jit smazat, jinak vrati null a volajici objednavku pod
     * zamkem nezpracuje (vychozi, rozhodnuti nestoji na stavu z cache).
     */
    public const FRESH_STRICT = 'strict';

    /**
     * Rezim freshAfterClaim(): vrstvy smaze forgetCachedOrder() podle toho, co WooCommerce nabizi, a objednavka se nacte
     * i tehdy, kdyz nektera vrstva smazat nesla. 2026-11-30 - #353: chovani dosavadnich kopii v modulech (platebni brany,
     * podani PPL, Heureka Marketplace, faktury, vernostni program, ucetni dobropisy).
     */
    public const FRESH_BEST_EFFORT = 'best-effort';

    private static bool $statusTrackingRegistered = false;

    private static bool $moduleCancelTrackingRegistered = false;

    public static function get(int $orderId): ?WC_Order
    {
        $order = wc_get_order($orderId);

        return $order instanceof WC_Order ? $order : null;
    }

    /**
     * Reload an order after acquiring an external database claim.
     *
     * WC_Order_Factory may otherwise return the request-local object selected
     * before the claim was acquired. Legacy CPT caches posts and raw order
     * meta, while HPOS additionally caches datastore rows and order objects.
     * All supported request-local cache layers are invalidated first.
     *
     * 2026-11-30 - #353: jedna metoda pro vsechny moduly misto 5 variant kopii. FRESH_STRICT (vychozi) vrati null, kdyz
     * nektera vrstva smazat nejde; FRESH_BEST_EFFORT vrstvy smaze pres forgetCachedOrder() a objednavku nacte vzdy.
     * Neznamy rezim se bere jako FRESH_STRICT.
     */
    public static function freshAfterClaim(int $orderId, string $mode = self::FRESH_STRICT): ?WC_Order
    {
        if ($orderId <= 0 || !function_exists('wc_get_order')) {
            return null;
        }

        if ($mode === self::FRESH_BEST_EFFORT) {
            self::forgetCachedOrder($orderId);

            return self::get($orderId);
        }

        if (!function_exists('wp_cache_delete') || !method_exists(WC_Order::class, 'generate_meta_cache_key')) {
            return null;
        }

        // Legacy CPT orders can be primed before the database claim is won.
        // Clear both native WordPress caches and Woo's raw meta cache so the
        // new WC_Order object below cannot reconstruct itself from stale rows.
        wp_cache_delete($orderId, 'posts');
        wp_cache_delete('post_parent:' . (string) $orderId, 'posts');
        wp_cache_delete($orderId, 'post_meta');
        $rawMetaKey = WC_Order::generate_meta_cache_key($orderId, 'orders');
        if (!is_string($rawMetaKey) || $rawMetaKey === '') {
            return null;
        }
        wp_cache_delete($rawMetaKey, 'orders');

        if (function_exists('wc_get_container')) {
            try {
                $container = wc_get_container();
                if (!method_exists($container, 'get')) {
                    return null;
                }

                // HPOS Data Caching (clear_cached_data) pribyla az po WooCommerce 8.2, kde
                // OrdersTableDataStore metodu nema. Obalka WC_Data_Store ji pres __call
                // predstira vzdy (is_callable), skutecnou dostupnost u aktualniho uloziste
                // objednavek hlasi jen has_callable(). Bez ni se preskoci jen tahle vrstva.
                if (class_exists('\WC_Data_Store')) {
                    $store = \WC_Data_Store::load('order');
                    $clear = [$store, 'clear_cached_data'];
                    if (method_exists($store, 'has_callable') && $store->has_callable('clear_cached_data') && is_callable($clear)) {
                        $clear([$orderId]);
                    }
                }

                $orderCacheClass = \Automattic\WooCommerce\Caches\OrderCache::class;
                if (class_exists($orderCacheClass)) {
                    $orderCache = $container->get($orderCacheClass);
                    if (!is_object($orderCache) || !method_exists($orderCache, 'remove')) {
                        return null;
                    }
                    $orderCache->remove($orderId);
                }
            } catch (\Throwable $error) {
                return null;
            }
        }

        return self::get($orderId);
    }

    /**
     * Smaze cache objednavky v ramci requestu, kterou WooCommerce na teto instalaci ma: objekt objednavky (OrderCache),
     * surova meta, data HPOS (Data Caching) a cache prispevku. Vrstva, kterou smazat nejde (starsi WooCommerce, kontejner
     * mimo request, izolovany test), se preskoci a ostatni se smazou i tak. Dalsi wc_get_order() pak cte z databaze.
     * Prime wp_cache_delete($id, 'orders') nestaci: OrderCache ma vlastni jmenny prostor klicu, meta HPOS lezi pod
     * generate_meta_cache_key($id, 'orders') a klasicke uloziste drzi objednavku jako prispevek. Bez toho by porazeny
     * soubezny beh pod zamkem videl stav z doby pred zamkem (druhy doklad, druha platba, druhe podani).
     *
     * 2026-11-30 - #353: drive kopie invalidateOrderCaches()/freshOrder() v 9 modulech a v ucetnich dobropisech, ve stejnem
     * poradi a se stejnym vysledkem (clean_post_cache misto primeho mazani skupin posts a post_meta jako u FRESH_STRICT).
     *
     * @param int $orderId objednavka nebo vratka
     *
     * @return void
     */
    public static function forgetCachedOrder(int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }

        if (function_exists('wc_get_container') && class_exists('\Automattic\WooCommerce\Caches\OrderCache')) {
            try {
                $cache = wc_get_container()->get('Automattic\WooCommerce\Caches\OrderCache');
                if (is_object($cache) && method_exists($cache, 'remove')) {
                    $cache->remove($orderId);
                }
            } catch (\Throwable $error) {
                // Starsi WooCommerce nebo izolovany beh bez kontejneru; ostatni vrstvy se smazou i tak.
            }
        }

        // generate_meta_cache_key() ma WooCommerce od 4.7, sada vyzaduje 8.2.
        if (function_exists('wp_cache_delete') && class_exists(WC_Order::class) && method_exists(WC_Order::class, 'generate_meta_cache_key')) {
            wp_cache_delete(WC_Order::generate_meta_cache_key($orderId, 'orders'), 'orders');
        }

        // Se zapnutou volbou HPOS Data Caching drzi WooCommerce data objednavky jeste ve skupinach orders_data a orders_meta
        // a OrderCache se prepne na neperzistentni skupinu. clear_cached_data() uklidi obe naraz a pri vypnute volbe nic
        // nedela. WC_Data_Store je obalka, metodu dorucuje __call, proto has_callable() a volani pres callable.
        if (class_exists('\WC_Data_Store')) {
            try {
                $store = \WC_Data_Store::load('order');
                $clear = [$store, 'clear_cached_data'];
                if (method_exists($store, 'has_callable') && $store->has_callable('clear_cached_data') && is_callable($clear)) {
                    $clear([$orderId]);
                }
            } catch (\Throwable $error) {
                // Starsi WooCommerce nema cache dat HPOS.
            }
        }

        if (function_exists('clean_post_cache')) {
            clean_post_cache($orderId);
        }
    }

    /**
     * Stavy objednavek pro volby nastaveni: klic bez predpony wc- => nazev z WooCommerce (i vlastni stavy pluginu).
     * Bez WooCommerce (izolovany beh) predany seznam modulu, take bez predpony wc-.
     *
     * 2026-11-30 - #353: drive kopie orderStatuses()/statusOptions()/orderStatusOptions() ve 24 modulech (8 variant,
     * lisily se jen nahradnim seznamem).
     *
     * @param array<string,string> $fallback
     *
     * @return array<string,string>
     */
    public static function statusOptions(array $fallback = []): array
    {
        $statuses = function_exists('wc_get_order_statuses') ? (array) wc_get_order_statuses() : $fallback;
        $options = [];
        foreach ($statuses as $status => $label) {
            $options[(string) preg_replace('/^wc-/', '', (string) $status)] = (string) $label;
        }

        return $options;
    }

    /**
     * @param mixed $value
     */
    public static function setMeta(WC_Order $order, string $key, $value): void
    {
        $order->update_meta_data($key, $value);
        $order->save();
    }

    /**
     * @return mixed
     */
    public static function getMeta(WC_Order $order, string $key)
    {
        return $order->get_meta($key);
    }

    /**
     * 2026-11-11 - #82 (parita PS#48, Forga slave-app#19413): castka, kterou zakaznik jeste zaplati, get_total() minus
     * get_total_refunded(). WooCommerce celkovou castku po vratce nemeni a vracene penize vede zvlast. Jedine misto pro
     * dobirku podani zasilek (ExportData::amountDue), parovani jeji vyplaty od dopravce (PairingEngine) a castku stitku
     * OrderLabelsPdf, aby dopravce vybral, vyplatil a stitek tiskl totez. Vraci surovy rozdil: zbytek pod nulou
     * (vratka vyssi nez objednavka) orezava volajici, dobirka ani stitek zapornou castku neposilaji.
     * 2026-12-17 - Woo#816: vracenou castku objednavky v cizi mene s FOX Currency Switcher (WOOCS) dorovna
     * WoocsRefundAmounts::totalRefunded(), stara vratka 10,50 EUR je v databazi jako 11. Pres filtr, verejne balicky pro
     * WordPress.org tu tridu nenesou.
     */
    public static function amountDue(WC_Order $order): float
    {
        /**
         * Filtruje vracenou castku objednavky.
         *
         * @param float    $refunded Soucet vratek, jak ho vraci WC_Order::get_total_refunded().
         * @param WC_Order $order    Objednavka.
         */
        $refunded = (float) $order->get_total_refunded();
        if (function_exists('apply_filters')) {
            $refunded = (float) apply_filters('shaim_wc_order_total_refunded', $refunded, $order);
        }

        return (float) $order->get_total() - $refunded;
    }

    /** Track the first and last observed transition into every order status. */
    public static function registerStatusTransitionTracking(): void
    {
        if (self::$statusTrackingRegistered) {
            return;
        }

        self::$statusTrackingRegistered = true;
        add_action('woocommerce_order_status_changed', [self::class, 'recordStatusTransition'], 10, 4);
    }

    /**
     * @param mixed $order
     */
    public static function recordStatusTransition(int $orderId, string $from, string $to, $order): void
    {
        if (!$order instanceof WC_Order) {
            $order = self::get($orderId);
        }
        if (!$order instanceof WC_Order) {
            return;
        }

        $status = self::normalizeStatus($to);
        if ($status === '') {
            return;
        }

        $modified  = $order->get_date_modified();
        $timestamp = $modified !== null ? $modified->getTimestamp() : time();
        $first     = self::statusDates($order, self::FIRST_STATUS_DATES_META);
        $last      = self::statusDates($order, self::LAST_STATUS_DATES_META);

        if (!isset($first[$status]) || $timestamp < $first[$status]) {
            $first[$status] = $timestamp;
        }
        if (!isset($last[$status]) || $timestamp > $last[$status]) {
            $last[$status] = $timestamp;
        }

        $order->update_meta_data(self::FIRST_STATUS_DATES_META, $first);
        $order->update_meta_data(self::LAST_STATUS_DATES_META, $last);
        $order->save_meta_data();
    }

    /**
     * 2026-10-27 - Zrusi nezaplacenou objednavku jmenem modulu a oznaci ji znackou, podle ktere ji parovani plateb
     * z banky po pozdni platbe obnovi, jako PS objednavku zrusenou modulem (RCK-PAY-31, PS PAY-D-04). Znacka se zapise
     * az po prechodu do stavu Zruseno, hook prechodu (forgetModuleCancel) tak smaze jen starou znacku. Objednavku, ktera
     * zrusena uz byla, modul neoznaci: zrusil ji nekdo jiny. Vraci vysledek update_status().
     *
     * @param WC_Order $order
     * @param string   $module
     * @param string   $note
     *
     * @return bool
     */
    public static function cancelByModule(WC_Order $order, string $module, string $note): bool
    {
        $wasCancelled = $order->has_status('cancelled');
        $updated = $order->update_status('cancelled', $note);
        if ($updated !== false && !$wasCancelled && $order->has_status('cancelled')) {
            $order->update_meta_data(self::CANCELLED_BY_MODULE_META, $module);
            $order->save();
        }

        return $updated === true;
    }

    /**
     * Modul, ktery objednavku automaticky zrusil; prazdne, kdyz objednavka zrusena neni nebo ji zrusil obchodnik
     * ci WooCommerce (napr. lhuta pro zadrzeni skladu u nezaplacene objednavky).
     *
     * @param WC_Order $order
     *
     * @return string
     */
    public static function cancelledByModule(WC_Order $order): string
    {
        if ((string) $order->get_status() !== 'cancelled') {
            return '';
        }

        return trim((string) $order->get_meta(self::CANCELLED_BY_MODULE_META));
    }

    /**
     * Znacku zahodi kazdy odchod ze stavu Zruseno a kazde zruseni nekym jinym. Registruje ji kazdy modul, ktery znacku
     * pise nebo cte.
     *
     * @return void
     */
    public static function registerModuleCancelTracking(): void
    {
        if (self::$moduleCancelTrackingRegistered) {
            return;
        }

        self::$moduleCancelTrackingRegistered = true;
        add_action('woocommerce_order_status_changed', [self::class, 'forgetModuleCancel'], 10, 4);
    }

    /**
     * @param int    $orderId
     * @param string $from
     * @param string $to
     * @param mixed  $order
     *
     * @return void
     */
    public static function forgetModuleCancel(int $orderId, string $from, string $to, $order = null): void
    {
        if ($from !== 'cancelled' && $to !== 'cancelled') {
            return;
        }
        if (!$order instanceof WC_Order) {
            $order = self::get($orderId);
        }
        if (!$order instanceof WC_Order || (string) $order->get_meta(self::CANCELLED_BY_MODULE_META) === '') {
            return;
        }

        $order->delete_meta_data(self::CANCELLED_BY_MODULE_META);
        $order->save_meta_data();
    }

    /**
     * Returns the first known transition into any configured eligible status.
     * Existing orders created before tracking use native paid/completed dates;
     * when WooCommerce has no status timestamp, creation can be used as a
     * backwards-compatible fallback. Callers with a newly configured, separate
     * deadline-start status list can disable that fallback.
     *
     * @param mixed[] $eligibleStatuses
     */
    public static function firstEligibleStatusTimestamp(WC_Order $order, array $eligibleStatuses, bool $fallbackWhenUnknown = true): ?int
    {
        $statuses = [];
        foreach ($eligibleStatuses as $status) {
            if (!is_scalar($status)) {
                continue;
            }
            $normalized = self::normalizeStatus((string) $status);
            if ($normalized !== '') {
                $statuses[$normalized] = true;
            }
        }

        $created  = $order->get_date_created();
        $fallback = $created !== null ? $created->getTimestamp() : null;
        if ($statuses === []) {
            return $fallback;
        }

        $candidates = [];
        $recorded   = self::firstStatusDates($order);
        foreach (array_keys($statuses) as $status) {
            if (isset($recorded[$status])) {
                $candidates[] = $recorded[$status];
            }
        }

        // WooCommerce persists these two dates independently of order notes,
        // so they provide reliable history for orders predating this tracker.
        if (isset($statuses['processing'])) {
            $paid = $order->get_date_paid();
            if ($paid !== null) {
                $candidates[] = $paid->getTimestamp();
            }
        }
        if (isset($statuses['completed'])) {
            $completed = $order->get_date_completed();
            if ($completed !== null) {
                $candidates[] = $completed->getTimestamp();
            }
        }

        if ($candidates !== []) {
            return min($candidates);
        }

        return $fallbackWhenUnknown ? $fallback : null;
    }

    /**
     * Returns the last known transition into any configured status. Historical
     * orders fall back to the old first-transition map and native Woo dates.
     *
     * @param mixed[] $eligibleStatuses
     */
    public static function lastEligibleStatusTimestamp(WC_Order $order, array $eligibleStatuses, bool $fallbackWhenUnknown = true): ?int
    {
        $statuses = self::normalizeStatuses($eligibleStatuses);
        $created  = $order->get_date_created();
        $fallback = $created !== null ? $created->getTimestamp() : null;
        if ($statuses === []) {
            return $fallback;
        }

        $candidates = [];
        $first      = self::firstStatusDates($order);
        $last       = self::statusDates($order, self::LAST_STATUS_DATES_META);
        foreach (array_keys($statuses) as $status) {
            if (isset($last[$status])) {
                $candidates[] = $last[$status];
            } elseif (isset($first[$status])) {
                $candidates[] = $first[$status];
            }
        }

        // date_paid zastupuje prechod do Zpracovava se jen u objednavky bez zaznamu: pozdeji potvrzena
        // platba dobirky (ID transakce) ho prepise na den potvrzeni a lhuta by se znovu otevrela.
        if (isset($statuses['processing']) && !isset($last['processing']) && !isset($first['processing'])) {
            $paid = $order->get_date_paid();
            if ($paid !== null) {
                $candidates[] = $paid->getTimestamp();
            }
        }
        if (isset($statuses['completed'])) {
            $completed = $order->get_date_completed();
            if ($completed !== null) {
                $candidates[] = $completed->getTimestamp();
            }
        }

        return $candidates !== [] ? max($candidates) : ($fallbackWhenUnknown ? $fallback : null);
    }

    /** @param mixed[] $statuses */
    public static function hasReachedAnyStatus(WC_Order $order, array $statuses): bool
    {
        $normalized = self::normalizeStatuses($statuses);
        if ($normalized === []) {
            return true;
        }

        $current = self::normalizeStatus($order->get_status());
        if ($current !== '' && isset($normalized[$current])) {
            return true;
        }

        return self::firstEligibleStatusTimestamp($order, array_keys($normalized), false) !== null;
    }

    /**
     * Guest access matches the billing e-mail. A logged-in owner may also use
     * the current account e-mail, which can legitimately differ from billing.
     */
    public static function matchesCustomerEmail(WC_Order $order, string $email): bool
    {
        $email = trim($email);
        if ($email === '') {
            return false;
        }

        if (strcasecmp((string) $order->get_billing_email(), $email) === 0) {
            return true;
        }

        $userId = get_current_user_id();
        if ($userId <= 0 || (int) $order->get_user_id() !== $userId) {
            return false;
        }

        $user = wp_get_current_user();

        return isset($user->user_email) && strcasecmp((string) $user->user_email, $email) === 0;
    }

    /** E-mail used for the logged-in owner's workflow and notifications. */
    public static function customerEmail(WC_Order $order): string
    {
        $userId = get_current_user_id();
        if ($userId > 0 && (int) $order->get_user_id() === $userId) {
            $user = wp_get_current_user();
            if (isset($user->user_email) && trim((string) $user->user_email) !== '') {
                return (string) $user->user_email;
            }
        }

        return (string) $order->get_billing_email();
    }

    /** Raw WC ID fallback must not reinterpret a leading-zero reference. */
    public static function matchesRawOrderId(WC_Order $order, string $orderNumber): bool
    {
        $normalized = trim($orderNumber);
        if (strpos($normalized, '#') === 0) {
            $normalized = substr($normalized, 1);
        }

        return $normalized !== ''
            && ctype_digit($normalized)
            && $normalized === (string) $order->get_id();
    }

    /** @return array<string,int> */
    private static function firstStatusDates(WC_Order $order): array
    {
        return self::statusDates($order, self::FIRST_STATUS_DATES_META);
    }

    /** @return array<string,int> */
    private static function statusDates(WC_Order $order, string $metaKey): array
    {
        $raw = $order->get_meta($metaKey, true);
        if (!is_array($raw)) {
            return [];
        }

        $dates = [];
        foreach ($raw as $status => $timestamp) {
            $normalized = self::normalizeStatus((string) $status);
            $timestamp  = (int) $timestamp;
            if ($normalized !== '' && $timestamp > 0) {
                $dates[$normalized] = $timestamp;
            }
        }

        return $dates;
    }

    /**
     * @param mixed[] $statuses
     * @return array<string,bool>
     */
    private static function normalizeStatuses(array $statuses): array
    {
        $normalized = [];
        foreach ($statuses as $status) {
            if (!is_scalar($status)) {
                continue;
            }
            $key = self::normalizeStatus((string) $status);
            if ($key !== '') {
                $normalized[$key] = true;
            }
        }

        return $normalized;
    }

    private static function normalizeStatus(string $status): string
    {
        $status = strtolower(trim($status));

        return (string) preg_replace('/^wc-/', '', $status);
    }
}
