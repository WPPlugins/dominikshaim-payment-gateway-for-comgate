<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Support;

use Shaim\Comgate\WcCore\Order as CoreOrder;
use WC_Order;

/**
 * 2026-11-14 - Woo#169 (parita s PS RCK-PAY-09): platba, ktera prisla az po zruseni objednavky obchodnikem, objednavku
 * neobnovi. payment_complete() bere i stav Zruseno (WooCommerce 10.8.1), objednavka by se vratila do zpracovani, odepsal
 * by se sklad a zakaznik by dostal e-mail o zpracovani. Brana platbu jen zapise (ID transakce pro vraceni penez
 * a soukroma poznamka obchodnikovi jednou na platbu), jako PS radek platby a soukroma zprava OhlasPozdniPlatbu().
 * Objednavku, kterou zrusil automaticky modul sady (Order::cancelByModule) nebo sam WooCommerce po dobe drzeni zasob
 * (wc_cancel_unpaid_orders), platba dal obnovi jako PS zruseni bez zamestnance (RCK-PAY-31, rozhodnuti vlastnika
 * 27. 10. 2026, u WooCommerce rozhodnuti koordinatora k Woo#169 N1).
 */
final class LatePayment
{
    /** ID plateb, ktere prisly az po zruseni objednavky a modul je jen zapsal. */
    public const META = '_shaim_late_payments';

    /** Nezaplacenou objednavku zrusil sam WooCommerce po dobe drzeni zasob (wc_cancel_unpaid_orders), ne obchodnik. */
    public const WC_UNPAID_CANCEL_META = '_shaim_cancelled_unpaid_by_wc';

    private static bool $unpaidCancelTrackingRegistered = false;

    /**
     * Zrusena objednavka, kterou pozdni platba neobnovi: zrusil ji obchodnik, ne modul sady ani WooCommerce po dobe
     * drzeni zasob.
     */
    public static function keepsCancelled(WC_Order $order): bool
    {
        return $order->has_status('cancelled') && CoreOrder::cancelledByModule($order) === ''
            && (string) $order->get_meta(self::WC_UNPAID_CANCEL_META) === '';
    }

    /**
     * 2026-11-14 - Woo#169 N1: WooCommerce rusi nezaplacene objednavky po dobe drzeni zasob funkci
     * wc_cancel_unpaid_orders() jen v naplanovane akci woocommerce_cancel_unpaid_orders (Action Scheduler i WP-Cron ji
     * spousti pres do_action). Prechod do stavu Zruseno v jejim behu objednavku oznaci, kazdy jiny prechod znacku smaze.
     * Registruje boot() sedmi bran.
     *
     * @return void
     */
    public static function registerUnpaidCancelTracking(): void
    {
        if (self::$unpaidCancelTrackingRegistered) {
            return;
        }

        self::$unpaidCancelTrackingRegistered = true;
        add_action('woocommerce_order_status_changed', [self::class, 'trackUnpaidCancel'], 10, 4);
    }

    /**
     * @param int    $orderId
     * @param string $from
     * @param string $to
     * @param mixed  $order
     *
     * @return void
     */
    public static function trackUnpaidCancel(int $orderId, string $from, string $to, $order = null): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }
        $automatic = $to === 'cancelled' && doing_action('woocommerce_cancel_unpaid_orders');
        if ($automatic === ((string) $order->get_meta(self::WC_UNPAID_CANCEL_META) !== '')) {
            return;
        }
        if ($automatic) {
            $order->update_meta_data(self::WC_UNPAID_CANCEL_META, 'yes');
        } else {
            $order->delete_meta_data(self::WC_UNPAID_CANCEL_META);
        }
        $order->save_meta_data();
    }

    /**
     * 2026-12-16 - Woo#786: ceka objednavka podle stavu na platbu? Vycet i filtr jako WC_Order::payment_complete(). Kazdy jiny
     * stav ji dal obchodnik nebo jiny doplnek a predautorizace ho uz nemeni.
     *
     * @param WC_Order $order
     *
     * @return bool
     */
    public static function awaitsPayment(WC_Order $order): bool
    {
        $statuses = ['on-hold', 'pending', 'failed', 'cancelled'];
        if (function_exists('apply_filters')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter, applied the same way as in WC_Order::payment_complete().
            $statuses = apply_filters('woocommerce_valid_order_statuses_for_payment_complete', $statuses, $order);
        }

        return !$order->is_paid() && $order->has_status($statuses);
    }

    /**
     * 2026-12-16 - Woo#786: patri platba brany k objednavce? Nepatri, kdyz je objednavka prevedena na jinou platebni metodu nebo ji
     * zaplatila jina platba. Datum zaplaceni samo nic nerika, WooCommerce ho zapise i pri rucni zmene stavu bez platby. Jinou
     * platbu pozna ID transakce, jen u objednavky, ktera dal ceka na platbu, ho mohl nechat neuspesny pokus jine brany. Vlastnimu
     * stavu (treba Uhrazeno po sparovani prevodu z banky) WooCommerce datum zaplaceni nezapise.
     *
     * @param WC_Order $order
     * @param string   $gatewayId ID brany ve WooCommerce (shaim_comgate, shaim_gopay)
     * @param string   $paymentId ID platby u brany
     *
     * @return bool
     */
    public static function belongsToOrder(WC_Order $order, string $gatewayId, string $paymentId): bool
    {
        return $order->get_payment_method() === $gatewayId
            && (in_array((string) $order->get_transaction_id(), ['', $paymentId], true)
                || (self::awaitsPayment($order) && $order->get_date_paid() === null));
    }

    /**
     * 2026-12-16 - Woo#786: smi se predautorizace strhnout? U objednavky vracene, prevedene na jinou metodu nebo zaplacene jinou
     * platbou ne (zakaznik by platil podruhe), tam jde blokaci jen zrusit. Jina platba nechava v objednavce ID transakce, znacku
     * platby mimo branu nebo zapis opozdene platby. Rucni zmena stavu ani datum zaplaceni nerozhoduji, blokaci by jinak nikdo
     * nestrhl a propadla by.
     *
     * @param WC_Order $order
     * @param string   $gatewayId ID brany ve WooCommerce (shaim_comgate, shaim_gopay)
     * @param string   $paymentId ID predautorizovane platby u brany
     *
     * @return bool
     */
    public static function allowsCapture(WC_Order $order, string $gatewayId, string $paymentId): bool
    {
        return !$order->has_status('refunded')
            && (string) $order->get_meta('_' . $gatewayId . '_ever_paid') !== 'yes'
            && (string) $order->get_meta(CoreOrder::PAID_OUTSIDE_GATEWAY_META) === ''
            && !self::recorded($order)
            && self::belongsToOrder($order, $gatewayId, $paymentId);
    }

    /**
     * 2026-12-16 - Woo#786: payment_complete() bez ID transakce. Brany sady ID predavaji vzdy, takhle objednavku zaplati jen nekdo
     * jiny: cizi doplnek s fakturami nebo parovanim plateb, Heureka Marketplace. Pouhou zmenu stavu ciziho doplnku od rucni zmeny
     * odlisit nejde. Registruje boot() obou bran s predautorizaci (hook woocommerce_payment_complete).
     *
     * @param mixed $orderId
     *
     * @return void
     */
    public static function trackPaymentOutsideGateway($orderId): void
    {
        $order = wc_get_order((int) $orderId);
        if (!$order instanceof WC_Order || (string) $order->get_transaction_id() !== ''
            || !in_array($order->get_payment_method(), ['shaim_comgate', 'shaim_gopay'], true)) {
            return;
        }
        $order->update_meta_data(CoreOrder::PAID_OUTSIDE_GATEWAY_META, 'payment_complete');
        $order->save_meta_data();
    }

    /**
     * 2026-12-16 - Woo#786: zapise strzenou platbu objednavce, kterou do jejiho stavu prevedl obchodnik: ID transakce pro
     * vraceni penez a datum zaplaceni. Stav nemeni, takze podruhe neodejde e-mail, neodepise se sklad ani nevznikne faktura.
     *
     * @param WC_Order $order
     * @param string   $paymentId ID platby u brany
     *
     * @return void
     */
    public static function assign(WC_Order $order, string $paymentId): void
    {
        $order->set_transaction_id($paymentId);
        if ($order->get_date_paid() === null) {
            $order->set_date_paid(time());
        }
    }

    /** Je platba (prazdne ID = kterakoli) zapsana jako pozdni platba zrusene objednavky? */
    public static function recorded(WC_Order $order, string $paymentId = ''): bool
    {
        $payments = self::payments($order);

        return $paymentId === '' ? $payments !== [] : in_array($paymentId, $payments, true);
    }

    /**
     * Zapise pozdni platbu zrusene objednavky: ID transakce (vraceni penez z administrace, zobrazeni platby) a soukromou
     * poznamku obchodnikovi. Opakovana notifikace nebo navrat zakaznika poznamku nezdvoji, stav objednavky se nemeni.
     *
     * @param WC_Order $order
     * @param string   $provider nazev brany v poznamce (PayU, Comgate...)
     * @param string   $paymentId ID platby u brany
     *
     * @return void
     */
    public static function record(WC_Order $order, string $provider, string $paymentId): void
    {
        if ((string) $order->get_transaction_id() === '') {
            $order->set_transaction_id($paymentId);
        }
        $payments = self::payments($order);
        if (!in_array($paymentId, $payments, true)) {
            $payments[] = $paymentId;
            $order->update_meta_data(self::META, $payments);
            $order->add_order_note(sprintf(
                /* translators: 1: payment gateway name, 2: payment ID at the gateway */
                __('%1$s: the order was paid (payment %2$s) only after it had been cancelled, so the module did not change the order status. If you want to fulfil it, change it to Processing, otherwise refund the customer.', 'dominikshaim-payment-gateway-for-comgate'),
                $provider,
                $paymentId
            ));
        }
        $order->save();
    }

    /**
     * 2026-12-05 - Woo#490 (parita PS RCK-PAY-09 OhlasPozdniPlatbu, Besteron Decision::RECORD_MOVED): platba objednavky,
     * kterou obchodnik prevedl do zaplaceneho stavu bez platby (ID transakce chybi), skoncila tise bez ID transakce
     * a poznamky. Brana ji zapise jako platbu objednavky (ID transakce pro vraceni penez z administrace) s poznamkou
     * obchodnikovi, stav objednavky nemeni. Opakovana notifikace uz nese tutez platbu jako ID transakce, dalsi platbu ohlasi
     * poznamka o druhe uhrade.
     *
     * @param WC_Order $order
     * @param string   $provider nazev brany v poznamce (PayU, Comgate...)
     * @param string   $paymentId ID platby u brany
     *
     * @return void
     */
    public static function recordMoved(WC_Order $order, string $provider, string $paymentId): void
    {
        $order->set_transaction_id($paymentId);
        $order->add_order_note(sprintf(
            /* translators: 1: payment gateway name, 2: payment ID at the gateway, 3: order status */
            __('%1$s: the order was paid (payment %2$s) only after it moved to the status %3$s, so the module did not change the order status. If you do not fulfil the order, refund the customer.', 'dominikshaim-payment-gateway-for-comgate'),
            $provider,
            $paymentId,
            wc_get_order_status_name((string) $order->get_status())
        ));
        $order->save();
    }

    /**
     * 2026-12-05 - Woo#490 (parita PS RCK-PAY-22 a RCK-PAY-25): predautorizace, ktera prisla az po zruseni objednavky
     * obchodnikem, objednavku neobnovi do on-hold (sklad, e-mail zakaznikovi). Brana ji zapise a obchodnik dostane poznamku,
     * ze je castka zakaznikovi zablokovana. Jednou na platbu hlida brana, ulozi ji s objednavkou.
     *
     * @param WC_Order $order
     * @param string   $provider nazev brany v poznamce (Comgate, GoPay)
     * @param string   $paymentId ID platby u brany
     *
     * @return void
     */
    public static function noteAuthorization(WC_Order $order, string $provider, string $paymentId): void
    {
        $order->add_order_note(sprintf(
            /* translators: 1: payment gateway name, 2: payment ID at the gateway */
            __('%1$s: payment %2$s was pre-authorized only after the order had been cancelled, so the module did not change the order status. The amount is blocked for the customer: if you fulfil the order, capture the pre-authorization in the order actions, otherwise cancel it.', 'dominikshaim-payment-gateway-for-comgate'),
            $provider,
            $paymentId
        ));
    }

    /**
     * @param WC_Order $order
     *
     * @return string[]
     */
    private static function payments(WC_Order $order): array
    {
        $stored = $order->get_meta(self::META);

        return is_array($stored) ? array_values(array_map('strval', $stored)) : [];
    }
}
