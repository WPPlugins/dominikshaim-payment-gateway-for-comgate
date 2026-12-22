<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Support;

/**
 * Serializes the short local transitions of provider refund locks.
 *
 * The named mutex is held only while WordPress options are read or changed.
 * Provider HTTP and SOAP calls remain outside it and are guarded by the owner
 * token stored in the option.
 */
final class RefundLock
{
    private const MUTEX_WAIT_SECONDS = 2;

    public static function acquire(string $lockKey, int $ttl): string
    {
        $owner = bin2hex(random_bytes(16));
        $result = self::synchronized(
            $lockKey,
            static function () use ($lockKey, $ttl, $owner): string {
                $now = time();
                $lock = ['owner' => $owner, 'acquired' => $now];
                if (self::addOption($lockKey, $lock)) {
                    return $owner;
                }

                $current = self::freshOption($lockKey);
                $lockedAt = self::timestamp($current);
                if ($lockedAt === null || $lockedAt > $now - $ttl) {
                    return '';
                }

                delete_option($lockKey);

                return self::addOption($lockKey, $lock) ? $owner : '';
            }
        );

        return is_string($result) ? $result : '';
    }

    public static function owns(string $lockKey, string $owner): bool
    {
        return $owner !== '' && self::ownerMatches(self::freshOption($lockKey), $owner);
    }

    public static function refresh(string $lockKey, string $owner): bool
    {
        return self::synchronized(
            $lockKey,
            static function () use ($lockKey, $owner): bool {
                if (!self::ownerMatches(self::freshOption($lockKey), $owner)) {
                    return false;
                }

                update_option($lockKey, ['owner' => $owner, 'acquired' => time()], false);

                return self::ownerMatches(self::freshOption($lockKey), $owner);
            }
        ) === true;
    }

    public static function release(string $lockKey, string $owner): bool
    {
        return self::synchronized(
            $lockKey,
            static function () use ($lockKey, $owner): bool {
                if (!self::ownerMatches(self::freshOption($lockKey), $owner)) {
                    return false;
                }

                delete_option($lockKey);

                return self::freshOption($lockKey) === null;
            }
        ) === true;
    }

    /**
     * Runs one short local state transition only while the caller still owns
     * the per-order lock. The callback must not perform provider I/O.
     *
     * @param callable():bool $transition
     */
    public static function mutateOwned(
        string $lockKey,
        string $owner,
        callable $transition,
        bool $keepLock
    ): bool {
        if ($owner === '') {
            return false;
        }

        return self::synchronized(
            $lockKey,
            static function () use ($lockKey, $owner, $transition, $keepLock): bool {
                if (!self::ownerMatches(self::freshOption($lockKey), $owner)) {
                    return false;
                }

                if ($keepLock) {
                    if (!self::refreshOwnedLock($lockKey, $owner)) {
                        return false;
                    }
                }

                if ($transition() !== true) {
                    return false;
                }

                if ($keepLock) {
                    return self::ownerMatches(self::freshOption($lockKey), $owner);
                }

                delete_option($lockKey);

                return self::freshOption($lockKey) === null;
            }
        ) === true;
    }

    /**
     * Converts a missing/stale lock or a lock owned by the current request to
     * the persistent uncertain sentinel together with its state record.
     */
    public static function markUncertain(
        string $lockKey,
        string $stateKey,
        ?string $owner,
        int $ttl
    ): bool {
        return self::synchronized(
            $lockKey,
            static function () use ($lockKey, $stateKey, $owner, $ttl): bool {
                $lock = self::freshOption($lockKey);
                $state = self::freshOption($stateKey);
                $stateName = is_array($state) ? (string) ($state['state'] ?? '') : '';
                if (!in_array($stateName, ['processing', 'uncertain'], true)) {
                    return false;
                }

                if ($owner !== null) {
                    if (!self::ownerMatches($lock, $owner)) {
                        return false;
                    }
                } elseif ($lock !== 'uncertain') {
                    $lockedAt = self::timestamp($lock);
                    if ($lock !== null && ($lockedAt === null || $lockedAt > time() - $ttl)) {
                        return false;
                    }
                }

                update_option($lockKey, 'uncertain', false);
                update_option($stateKey, ['state' => 'uncertain', 'updated' => time()], false);
                $storedState = self::freshOption($stateKey);

                return self::freshOption($lockKey) === 'uncertain'
                    && is_array($storedState)
                    && ($storedState['state'] ?? '') === 'uncertain';
            }
        ) === true;
    }

    public static function isUncertain(string $lockKey, string $stateKey): bool
    {
        return self::synchronized(
            $lockKey,
            static function () use ($lockKey, $stateKey): bool {
                $state = self::freshOption($stateKey);

                return self::freshOption($lockKey) === 'uncertain'
                    && ($state === null
                        || (is_array($state) && ($state['state'] ?? '') === 'uncertain'));
            }
        ) === true;
    }

    /**
     * @param callable():bool      $validate
     * @param null|callable():bool $afterDelete
     */
    public static function clearUncertain(
        string $lockKey,
        string $stateKey,
        callable $validate,
        ?callable $afterDelete = null
    ): bool {
        return self::synchronized(
            $lockKey,
            static function () use ($lockKey, $stateKey, $validate, $afterDelete): bool {
                $state = self::freshOption($stateKey);
                if (self::freshOption($lockKey) !== 'uncertain'
                    || ($state !== null
                        && (!is_array($state) || ($state['state'] ?? '') !== 'uncertain'))
                    || !$validate()) {
                    return false;
                }

                delete_option($lockKey);
                if (self::freshOption($lockKey) !== null) {
                    return false;
                }

                delete_option($stateKey);
                if (self::freshOption($stateKey) !== null) {
                    update_option($lockKey, 'uncertain', false);

                    return false;
                }

                try {
                    $finalized = $afterDelete === null || $afterDelete();
                } catch (\Throwable $e) {
                    $finalized = false;
                }
                if (!$finalized) {
                    if (is_array($state)) {
                        update_option($stateKey, $state, false);
                    }
                    update_option($lockKey, 'uncertain', false);

                    return false;
                }

                return self::freshOption($stateKey) === null
                    && self::freshOption($lockKey) === null;
            }
        ) === true;
    }

    /** @return mixed */
    private static function synchronized(string $lockKey, callable $callback)
    {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)
            || !method_exists($wpdb, 'get_var')
            || !method_exists($wpdb, 'query')
            || !method_exists($wpdb, 'prepare')) {
            return null;
        }

        $database = isset($wpdb->dbname) && is_string($wpdb->dbname) ? $wpdb->dbname : '';
        $prefix = isset($wpdb->prefix) && is_string($wpdb->prefix) ? $wpdb->prefix : '';
        $scope = $database . "\0" . $prefix . "\0" . $lockKey;
        $mutex = 'shaim_wc_refund_' . substr(hash('sha256', $scope), 0, 48);
        $got = $wpdb->get_var(
            $wpdb->prepare('SELECT GET_LOCK(%s, %d)', $mutex, self::MUTEX_WAIT_SECONDS)
        );
        if ((int) $got !== 1) {
            return null;
        }

        try {
            return $callback();
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $mutex));
        }
    }

    /**
     * @return mixed
     * @phpstan-impure
     */
    private static function freshOption(string $key)
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($key, 'options');
            wp_cache_delete('notoptions', 'options');
        }

        return get_option($key, null);
    }

    /**
     * @param mixed $value
     * @phpstan-impure
     */
    private static function addOption(string $key, $value): bool
    {
        return add_option($key, $value, '', false);
    }

    /** @phpstan-impure */
    private static function refreshOwnedLock(string $lockKey, string $owner): bool
    {
        update_option($lockKey, ['owner' => $owner, 'acquired' => time()], false);

        return self::ownerMatches(self::freshOption($lockKey), $owner);
    }

    /** @param mixed $lock */
    private static function timestamp($lock): ?int
    {
        if (is_numeric($lock)) {
            return (int) $lock;
        }
        if (is_array($lock) && isset($lock['acquired']) && is_numeric($lock['acquired'])) {
            return (int) $lock['acquired'];
        }

        return null;
    }

    /** @param mixed $lock */
    private static function ownerMatches($lock, string $owner): bool
    {
        return is_array($lock)
            && isset($lock['owner'])
            && is_string($lock['owner'])
            && hash_equals($lock['owner'], $owner);
    }
}
