<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Support;

/**
 * Refund state, recovery after an uncertain provider result and pairing with
 * the WooCommerce refund, shared by the payment gateways (Woo#353).
 *
 * Every gateway keeps process_refund(), its provider calls, its state key and
 * its texts. This class holds what the gateways did identically around them:
 * the per-order lock key, the fresh read of a refund state, the owned state
 * transition, the recovery record in the order meta and the manual unblocking
 * after the merchant checked the provider portal. What differs between the
 * gateways stays a parameter of the call (payment method check, note, extra
 * recovery fields, rollback after an unverified save).
 *
 * The object holds no refund of the current request: the gateway keeps its
 * map of accepted refunds and passes it to releaseCompleted().
 */
final class RefundRecovery
{
    private string $slug;

    private int $lockTtl;

    private string $recoveryMeta = '';

    private string $generationMeta = '';

    /** @var null|callable(\WC_Order):?\WC_Order */
    private $freshOrder;

    /** @var null|callable(\WC_Order):(array{state_key:string,lock_key:string,generation:int}|null) */
    private $record;

    /**
     * @param string $slug    gateway part of the option keys: "_shaim_<slug>_refund_lock_..." and "_shaim_<slug>_refund_..."
     * @param int    $lockTtl seconds after which a lock of a dead request may be taken over
     */
    public function __construct(string $slug, int $lockTtl)
    {
        $this->slug = $slug;
        $this->lockTtl = $lockTtl;
    }

    /**
     * Gateways that keep an uncertain refund blocked until the merchant unblocks
     * it store the recovery record in the order meta.
     *
     * @param string                         $recoveryMeta   order meta with the recovery record
     * @param string                         $generationMeta order meta with the number of finished recovery cycles
     * @param callable(\WC_Order):?\WC_Order $freshOrder     the order read from the database, not from cache
     * @param null|callable(\WC_Order):(array{state_key:string,lock_key:string,generation:int}|null) $record reader of the stored record of a gateway
     *                                                      that keeps its own fields in it; it extends recoveryMeta()
     */
    public function withRecoveryMeta(
        string $recoveryMeta,
        string $generationMeta,
        callable $freshOrder,
        ?callable $record = null
    ): self {
        $this->recoveryMeta = $recoveryMeta;
        $this->generationMeta = $generationMeta;
        $this->freshOrder = $freshOrder;
        $this->record = $record;

        return $this;
    }

    public function lockKey(\WC_Order $order): string
    {
        return '_shaim_' . $this->slug . '_refund_lock_' . substr(hash('sha256', (string) $order->get_id()), 0, 32);
    }

    /**
     * @return array<string,mixed>
     *
     * @phpstan-impure
     */
    public function state(string $stateKey): array
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($stateKey, 'options');
        }
        $state = get_option($stateKey, []);

        return is_array($state) ? $state : [];
    }

    /**
     * Writes the state only while the request still owns the lock and confirms
     * that the write is readable. Without $write the record is the state, its
     * time and the pairing fields of an accepted refund.
     *
     * @param null|callable():void $write gateway writer of the state record
     */
    public function transition(
        string $stateKey,
        string $lockKey,
        string $owner,
        string $state,
        bool $keepLock,
        ?callable $write = null
    ): bool {
        return RefundLock::mutateOwned(
            $lockKey,
            $owner,
            function () use ($stateKey, $state, $write): bool {
                if ($write !== null) {
                    $write();
                } else {
                    // Prijaty stav nese "recorded" false a ID vznikajiciho vraceni WooCommerce (Woo#291).
                    update_option($stateKey, ['state' => $state, 'updated' => time()] + RefundPairing::stateFields($state), false);
                }

                return ($this->state($stateKey)['state'] ?? '') === $state;
            },
            $keepLock
        );
    }

    /**
     * Recovery record stored in the order, valid only for a state key of this
     * gateway and the lock of this order. Gateway fields of the record are not
     * part of it; a gateway that keeps some reads them in its own reader.
     *
     * @return array{state_key:string,lock_key:string,generation:int}|null
     */
    public function recoveryMeta(\WC_Order $order): ?array
    {
        $recovery = $order->get_meta($this->recoveryMeta);
        if (!is_array($recovery)) {
            return null;
        }

        $stateKey = (string) ($recovery['state_key'] ?? '');
        $lockKey = (string) ($recovery['lock_key'] ?? '');
        $generation = isset($recovery['generation']) && is_numeric($recovery['generation'])
            ? max(0, (int) $recovery['generation'])
            : max(0, (int) $order->get_meta($this->generationMeta));
        if (preg_match('/^_shaim_' . preg_quote($this->slug, '/') . '_refund_[a-f0-9]{40}$/D', $stateKey) !== 1
            || $lockKey !== $this->lockKey($order)) {
            return null;
        }

        return ['state_key' => $stateKey, 'lock_key' => $lockKey, 'generation' => $generation];
    }

    /**
     * Recovery record of a refund that is still uncertain.
     *
     * @return array{state_key:string,lock_key:string,generation:int}|null
     */
    public function recovery(\WC_Order $order): ?array
    {
        $recovery = $this->recoveryMeta($order);
        if ($recovery === null
            || !RefundLock::isUncertain($recovery['lock_key'], $recovery['state_key'])) {
            return null;
        }

        return $recovery;
    }

    /**
     * Turns the lock and the state into the persistent uncertain sentinel and
     * stores the recovery record with a note in the order.
     *
     * @param null|callable(\WC_Order,null|array<string,mixed>):array<string,mixed> $fields gateway fields of the new record; gets the fresh order and its previous record
     */
    public function markUncertain(
        \WC_Order $order,
        string $stateKey,
        string $lockKey,
        ?string $owner,
        string $note,
        ?callable $fields = null
    ): bool {
        if (!RefundLock::markUncertain($lockKey, $stateKey, $owner, $this->lockTtl)) {
            return false;
        }

        $this->remember($order, $stateKey, $lockKey, $note, $fields);

        return true;
    }

    /**
     * Stores the recovery record in the fresh order. An unchanged record is not
     * written again, so a repeated attempt adds no second note.
     *
     * @param null|callable(\WC_Order,null|array<string,mixed>):array<string,mixed> $fields
     */
    private function remember(\WC_Order $order, string $stateKey, string $lockKey, string $note, ?callable $fields = null): void
    {
        $fresh = $this->fresh($order);
        if ($fresh instanceof \WC_Order) {
            $order = $fresh;
        }
        $previous = $this->storedRecord($order);
        $recovery = [
            'state_key' => $stateKey,
            'lock_key' => $lockKey,
            'generation' => max(0, (int) $order->get_meta($this->generationMeta)),
        ];
        if ($fields !== null) {
            $recovery += $fields($order, $previous);
        }
        if ($previous === $recovery) {
            return;
        }

        $order->update_meta_data($this->recoveryMeta, $recovery);
        $order->add_order_note($note);
        $order->save();
    }

    /**
     * Manual unblocking after the merchant checked the provider: deletes the
     * uncertain lock and state and closes the recovery cycle in the order, all
     * inside one serialized transition. The record must still be the one the
     * merchant saw; another cycle with the same option keys has another
     * generation.
     *
     * @param array{state_key:string,lock_key:string,generation:int} $recovery record of the uncertain refund the merchant saw
     * @param null|string                         $note              order note written before the save; null writes none
     * @param null|string                         $paymentMethod     the fresh order must still use this payment method; null skips the check
     * @param null|callable(\WC_Order):void        $apply             gateway change of the fresh order saved together with the cycle
     * @param bool                                $restoreUnverified puts the record back when the saved change cannot be read back
     * @param null|callable(\WC_Order):?\WC_Order $freshOrder        order reader of this call instead of the one from withRecoveryMeta()
     */
    public function clearUncertain(
        \WC_Order $order,
        array $recovery,
        ?string $note,
        ?string $paymentMethod,
        ?callable $apply = null,
        bool $restoreUnverified = true,
        ?callable $freshOrder = null
    ): bool {
        $fresh = function (\WC_Order $current) use ($freshOrder): ?\WC_Order {
            return $freshOrder !== null ? $freshOrder($current) : $this->fresh($current);
        };

        return RefundLock::clearUncertain(
            $recovery['lock_key'],
            $recovery['state_key'],
            function () use ($order, $recovery, $paymentMethod, $fresh): bool {
                $current = $fresh($order);

                return $current instanceof \WC_Order
                    && ($paymentMethod === null || $current->get_payment_method() === $paymentMethod)
                    && $this->storedRecord($current) === $recovery;
            },
            function () use ($order, $recovery, $note, $paymentMethod, $apply, $restoreUnverified, $fresh): bool {
                $current = $fresh($order);
                if (!$current instanceof \WC_Order
                    || ($paymentMethod !== null && $current->get_payment_method() !== $paymentMethod)
                    || $this->storedRecord($current) !== $recovery) {
                    return false;
                }

                $generation = $recovery['generation'] + 1;
                try {
                    $current->update_meta_data($this->generationMeta, $generation);
                    $current->delete_meta_data($this->recoveryMeta);
                    if ($apply !== null) {
                        $apply($current);
                    }
                    if ($note !== null) {
                        $current->add_order_note($note);
                    }
                    $current->save();
                } catch (\Throwable $e) {
                    $current->update_meta_data($this->generationMeta, $recovery['generation']);
                    $current->update_meta_data($this->recoveryMeta, $recovery);
                    try {
                        $current->save();
                    } catch (\Throwable $ignored) {
                    }

                    return false;
                }

                $verified = $fresh($current);
                if ($verified instanceof \WC_Order
                    && $verified->get_meta($this->recoveryMeta) === ''
                    && (int) $verified->get_meta($this->generationMeta) === $generation) {
                    return true;
                }
                if (!$restoreUnverified) {
                    return false;
                }

                $rollback = $verified instanceof \WC_Order ? $verified : $current;
                $rollback->update_meta_data($this->generationMeta, $recovery['generation']);
                $rollback->update_meta_data($this->recoveryMeta, $recovery);
                try {
                    $rollback->save();
                } catch (\Throwable $ignored) {
                }

                return false;
            }
        );
    }

    /**
     * WooCommerce recorded the refund the provider accepted in this request:
     * the state is paired with the refund ID and the lock is released. Runs as
     * the last handler of woocommerce_order_refunded (RefundPairing::pairLast).
     *
     * @template TAccepted of array{owner:string,state_key:string}
     *
     * @param mixed                                       $orderId
     * @param mixed                                       $refundId
     * @param array<string,TAccepted>                     $completed     lock key => accepted refund of this request, kept by the gateway
     * @param null|string                                 $paymentMethod the order must use this payment method; null skips the check
     * @param null|callable(\WC_Order,TAccepted,int):void $beforeRelease gateway record of the pairing, written before the lock is released
     *
     * @param-out array<string,TAccepted> $completed
     */
    public function releaseCompleted(
        $orderId,
        $refundId,
        array &$completed,
        ?string $paymentMethod,
        ?callable $beforeRelease = null
    ): void {
        $order = is_numeric($orderId) ? wc_get_order((int) $orderId) : false;
        if (!$order instanceof \WC_Order || ($paymentMethod !== null && $order->get_payment_method() !== $paymentMethod)) {
            return;
        }

        $lockKey = $this->lockKey($order);
        $accepted = $completed[$lockKey] ?? null;
        // Rucni vraceni teze objednavky ve stejnem pozadavku (bez brany) prijate vraceni nesparuje.
        if ($accepted === null || !RefundPairing::isGatewayRefund($refundId)) {
            return;
        }
        unset($completed[$lockKey]);

        if ($beforeRelease !== null) {
            $beforeRelease($order, $accepted, (int) $refundId);
        }
        RefundPairing::recordAndRelease($lockKey, $accepted['owner'], $accepted['state_key'], (int) $refundId);
    }

    private function fresh(\WC_Order $order): ?\WC_Order
    {
        return $this->freshOrder !== null ? ($this->freshOrder)($order) : null;
    }

    /** @return array{state_key:string,lock_key:string,generation:int}|null */
    private function storedRecord(\WC_Order $order): ?array
    {
        return $this->record !== null ? ($this->record)($order) : $this->recoveryMeta($order);
    }
}
