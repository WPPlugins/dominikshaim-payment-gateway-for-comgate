<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Support;

use Shaim\Comgate\WcCore\Order as CoreOrder;
use WC_Order;

/**
 * 2026-12-03 - Woo#411: WC_Order::payment_complete() chyti Exception z ciziho hooku nebo filtru, zapise ji do poznamky
 * objednavky a vrati false (WooCommerce 10.8.1, class-wc-order.php:137-207). Kdyz chyba prisla pred save(), objednavka
 * dal ceka na platbu. Brany navrat nectly a notifikaci potvrdily, poskytovatel ji pak uz nezopakoval a zaplacena
 * objednavka zustala nezaplacena.
 */
final class PaymentCompletion
{
    /**
     * Zaplati objednavku a rekne, jestli ji zaplaceni opravdu nese. Po false z payment_complete() rozhodne znovu nactena
     * objednavka: chyba az po ulozeni (hook woocommerce_payment_complete) ID platby nechala zapsane a notifikaci neni
     * proc opakovat, chyba pred ulozenim nezapsala nic a volajici ma brane odpovedet chybou, at notifikaci zopakuje.
     */
    public static function complete(WC_Order $order, string $transactionId): bool
    {
        if ($order->payment_complete($transactionId) !== false) {
            return true;
        }
        $stored = CoreOrder::freshAfterClaim((int) $order->get_id(), CoreOrder::FRESH_BEST_EFFORT);

        return $stored instanceof WC_Order && hash_equals((string) $stored->get_transaction_id(), $transactionId);
    }
}
