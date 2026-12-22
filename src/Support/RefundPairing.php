<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Support;

/**
 * Pairs a refund the provider accepted with the WooCommerce refund that recorded it.
 *
 * Gateways key a refund state by order, payment, amount and a sequence that
 * starts at the number of WooCommerce refunds with refunded_payment. When the
 * provider accepts the refund, the state becomes "succeeded", stays "not
 * recorded" and carries the ID of the WooCommerce refund being created. The
 * last handler of woocommerce_order_refunded of the same wc_create_refund()
 * call marks it recorded. WooCommerce runs every refund handler inside one try
 * and deletes its own record when one of them throws, so pairing any earlier
 * would mark a refund recorded that WooCommerce then deletes.
 *
 * Only an accepted refund WooCommerce kept no record of may answer a retry
 * without calling the provider: PHP died after the provider accepted it, or an
 * exception made wc_create_refund() delete its own record. A recorded state
 * belongs to a WooCommerce refund that really existed. When the merchant
 * deletes that refund, the count drops and the same key comes back, so the
 * sequence skips every recorded state and the next refund gets a new state key
 * and a new provider identifier instead of a silent "success".
 */
final class RefundPairing
{
    /**
     * A succeeded state from before pairing has no "recorded" field. For one
     * day it keeps the crash shortcut (a retry of a refund that PHP lost just
     * before the update), later it counts as recorded.
     */
    private const LEGACY_SHORTCUT_SECONDS = 86400;

    /** WooCommerce refund that wc_create_refund() is creating in this request. */
    private static ?\WC_Order_Refund $creating = null;

    /**
     * Registers the hook every refund gateway shares. Module::boot() calls it:
     * WooCommerce creates the gateway only inside wc_create_refund(), after
     * woocommerce_create_refund has fired.
     */
    public static function watchCreation(): void
    {
        add_action('woocommerce_create_refund', [self::class, 'rememberCreating'], PHP_INT_MAX, 1);
    }

    /** @param mixed $refund */
    public static function rememberCreating($refund): void
    {
        self::$creating = $refund instanceof \WC_Order_Refund ? $refund : null;
    }

    /**
     * Makes $pairing the last handler of woocommerce_order_refunded, the last
     * action inside the try of wc_create_refund() (WooCommerce 10.8.1,
     * wc-order-functions.php). A gateway calls it when the provider accepted
     * the refund, so the pairing also follows handlers registered later with
     * the same priority.
     */
    public static function pairLast(callable $pairing): void
    {
        remove_action('woocommerce_order_refunded', $pairing, PHP_INT_MAX);
        add_action('woocommerce_order_refunded', $pairing, PHP_INT_MAX, 2);
    }

    /**
     * WooCommerce refund refunded through the gateway. Only such a refund pairs
     * an accepted state; a manual refund created in the same request does not.
     *
     * @param mixed $refundId
     */
    public static function isGatewayRefund($refundId): bool
    {
        if (!is_numeric($refundId) || (int) $refundId <= 0) {
            return false;
        }
        $refund = wc_get_order((int) $refundId);

        return $refund instanceof \WC_Order_Refund && $refund->get_refunded_payment();
    }

    /**
     * Extra fields of a state record written in the given state: the refund
     * the provider has just accepted is not recorded by WooCommerce yet and
     * belongs to the WooCommerce refund being created.
     *
     * @return array<string,bool|int>
     */
    public static function stateFields(string $state): array
    {
        if ($state !== 'succeeded') {
            return [];
        }
        $refund = self::$creating;
        $refundId = $refund !== null && !$refund->get_refunded_payment() ? (int) $refund->get_id() : 0;

        return $refundId > 0 ? ['recorded' => false, 'woo_refund_id' => $refundId] : ['recorded' => false];
    }

    /**
     * The provider accepted the refund and WooCommerce has not recorded it, so
     * a retry of the same refund must not send the money again.
     *
     * @param array<string,mixed> $state
     */
    public static function isAcceptedUnrecorded(array $state): bool
    {
        if (($state['state'] ?? '') !== 'succeeded') {
            return false;
        }
        if (array_key_exists('recorded', $state)) {
            return empty($state['recorded']);
        }

        $updated = isset($state['updated']) && is_numeric($state['updated']) ? (int) $state['updated'] : 0;

        return $updated > time() - self::LEGACY_SHORTCUT_SECONDS;
    }

    /**
     * The state belongs to a refund WooCommerce recorded; it never answers a
     * new refund.
     *
     * @param array<string,mixed> $state
     */
    public static function isRecorded(array $state): bool
    {
        return ($state['state'] ?? '') === 'succeeded' && !self::isAcceptedUnrecorded($state);
    }

    /**
     * First sequence from $start whose state is neither a refund WooCommerce
     * recorded or kept nor $consumed. Without deleted refunds that is $start
     * itself, so the keys and provider identifiers of ordinary refunds stay
     * unchanged. A $consumed state keeps its key because the provider knows its
     * identifier from a terminal attempt (PayU "canceled").
     *
     * Below $start an earlier attempt of the same amount is resumed when its
     * outcome is still open: a state listed in $unresolved ("processing" after
     * PHP died during the provider call or after the provider answer failed to
     * save), or a refund the provider accepted and WooCommerce kept no record
     * of. Another refund recorded in the meantime raised the count, and a fresh
     * key would send the money a second time. The gateway then handles that
     * state as on a plain retry: an accepted refund answers without a provider
     * call, an open one stops for a manual check or repeats the provider
     * identifier. The pass covers every sequence below $start, so a count read
     * before the lock is as good as a fresh one.
     *
     * @param callable(int):array<string,mixed> $stateAt
     * @param list<string>                      $unresolved
     * @param list<string>                      $consumed
     */
    public static function sequence(int $start, callable $stateAt, array $unresolved = [], array $consumed = []): int
    {
        $start = max(0, $start);
        for ($earlier = 0; $earlier < $start; $earlier++) {
            $state = $stateAt($earlier);
            if (in_array((string) ($state['state'] ?? ''), $unresolved, true)
                || (self::isPairable($state) && !self::isKept($state))) {
                return $earlier;
            }
        }

        $sequence = $start;
        while (self::isTaken($stateAt($sequence), $consumed)) {
            $sequence++;
        }

        return $sequence;
    }

    /**
     * Marks the accepted state as recorded by the WooCommerce refund and
     * releases the lock of this request in one serialized transition. Another
     * owner's lock stays untouched; without a refund ID the lock is only
     * released.
     */
    public static function recordAndRelease(string $lockKey, string $owner, string $stateKey, int $refundId): bool
    {
        return RefundLock::mutateOwned(
            $lockKey,
            $owner,
            static function () use ($stateKey, $refundId): bool {
                $state = self::freshState($stateKey);
                if ($refundId <= 0 || !self::isAcceptedUnrecorded($state)) {
                    return true;
                }

                update_option($stateKey, array_merge($state, ['recorded' => true, 'woo_refund_id' => $refundId]), false);

                return self::isRecorded(self::freshState($stateKey));
            },
            false
        );
    }

    /**
     * @param array<string,mixed> $state
     * @param list<string>        $consumed
     */
    private static function isTaken(array $state, array $consumed): bool
    {
        return self::isRecorded($state)
            || self::isKept($state)
            || in_array((string) ($state['state'] ?? ''), $consumed, true);
    }

    /**
     * Accepted state written since pairing exists, waiting for its WooCommerce
     * refund. A state from before has no "recorded" field.
     *
     * @param array<string,mixed> $state
     */
    private static function isPairable(array $state): bool
    {
        return ($state['state'] ?? '') === 'succeeded' && ($state['recorded'] ?? null) === false;
    }

    /**
     * The accepted state still has its WooCommerce refund, refunded through the
     * gateway: WooCommerce recorded it and only the last handler did not run (a
     * PHP error in an earlier one). Without that refund (deleted after an
     * exception, PHP died before refunded_payment, or the provider call did not
     * come from wc_create_refund()) the money went out without a record.
     *
     * @param array<string,mixed> $state
     */
    private static function isKept(array $state): bool
    {
        return self::isPairable($state) && self::isGatewayRefund($state['woo_refund_id'] ?? 0);
    }

    /** @return array<string,mixed> */
    private static function freshState(string $stateKey): array
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($stateKey, 'options');
        }
        $state = get_option($stateKey, []);

        return is_array($state) ? $state : [];
    }
}
