<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/**
 * Wrapper over WC_Logger. Replaces the PrestaShop log_<crc32>.txt pattern with
 * WooCommerce's native logging (WooCommerce > Status > Logs), scoped by source.
 */
final class Log
{
    private string $source;

    public function __construct(string $source = 'shaim')
    {
        $this->source = $source;
    }

    /** @param array<string,mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /** @param array<string,mixed> $context */
    private function write(string $level, string $message, array $context): void
    {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        $context['source'] = $this->source;
        wc_get_logger()->log($level, $message, $context);
    }
}
