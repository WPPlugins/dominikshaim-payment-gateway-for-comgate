<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore\Payment;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Shaim\Comgate\WcCore\Suite;

/**
 * Base integration for the WooCommerce Cart/Checkout Blocks (the new block
 * checkout). Concrete gateways extend this, set $name to their gateway id and
 * register their front-end script.
 *
 * The settings are loaded for the gateway named by $name and the parity
 * availability contract is the default; a gateway with another rule overrides
 * is_active().
 *
 * Building this in from day one - for every module, not "most" - is one of the
 * concrete edges over the incumbents, whose block-checkout support is partial
 * or still buggy.
 */
abstract class BlocksSupport extends AbstractPaymentMethodType
{
    /** Script dependencies of a payment method script in the block checkout. */
    private const SCRIPT_DEPENDENCIES = ['wc-blocks-registry', 'wp-element', 'wp-html-entities'];

    public function initialize(): void
    {
        $this->settings = $this->gatewaySettings($this->name);
    }

    public function is_active(): bool
    {
        return $this->parityIsActive($this->settings);
    }

    /**
     * Load the underlying gateway's WC settings array.
     *
     * @return array<string,mixed>
     */
    protected function gatewaySettings(string $gatewayId): array
    {
        return get_option('woocommerce_' . $gatewayId . '_settings', []);
    }

    /**
     * Shared server-side part of the parity availability contract. In test mode only the listed IP addresses get the
     * gateway, an empty list nobody (Gateway::ipAllowed(), Woo#674), the same as the classic checkout.
     *
     * @param array<string,mixed> $settings
     */
    protected function parityIsActive(array $settings): bool
    {
        if (($settings['enabled'] ?? 'no') !== 'yes') {
            return false;
        }

        $testMode = ($settings['test'] ?? 'no') === 'yes'
            || ($settings['sandbox'] ?? 'no') === 'yes'
            || stripos((string) ($settings['api_url'] ?? ''), 'demo.') !== false;

        return !$testMode || Gateway::ipAllowed(
            Gateway::visitorIp(),
            (string) ($settings['test_ip_allowlist'] ?? '')
        );
    }

    /**
     * Parity availability of a gateway whose test mode is open only to listed
     * IP addresses: with an empty list the test mode admits nobody. Since Woo#674
     * parityIsActive() refuses an empty list in every test mode as well; the
     * condition stays as the explicit contract of the installment gateways (PAY-C-02).
     *
     * @param array<string,mixed> $settings
     */
    protected function parityIsActiveListedTest(array $settings): bool
    {
        return $this->parityIsActive($settings)
            && (($settings['test'] ?? 'no') !== 'yes' || trim((string) ($settings['test_ip_allowlist'] ?? '')) !== '');
    }

    /**
     * Title, description and the parity data of a gateway without fields of
     * its own in the block checkout.
     *
     * @return array{title:mixed,description:mixed,supports:array{string},allowedMethods:string[],providerMethods:array<string,string>,paymentMethodLabel:string}
     */
    protected function parityMethodData(string $defaultTitle): array
    {
        return array_merge([
            'title'       => $this->settings['title'] ?? $defaultTitle,
            'description' => $this->settings['description'] ?? '',
            'supports'    => ['products'],
        ], $this->parityData($this->settings));
    }

    /**
     * @param array<string,mixed> $settings
     * @return array{allowedMethods:string[],providerMethods:array<string,string>,paymentMethodLabel:string}
     */
    protected function parityData(array $settings): array
    {
        // Anglicky msgid: trida jde i do verejneho pluginu na WordPress.org (wporg/BankwireQr/metadata.json).
        return [
            'allowedMethods'     => Gateway::parseShippingMethods((string) ($settings['allowed_shipping_methods'] ?? '')),
            'providerMethods'    => Gateway::parseProviderMethods((string) ($settings['provider_methods'] ?? '')),
            'paymentMethodLabel' => __('Payment method', 'dominikshaim-payment-gateway-for-comgate'),
        ];
    }

    /**
     * Register the shared Blocks selector/restriction runtime and return its handle.
     *
     * @param non-empty-string $url
     * @return non-empty-string
     */
    protected function parityScript(string $url, string $version): string
    {
        $handle = 'shaim-payment-parity-blocks';
        wp_register_script(
            $handle,
            $url,
            ['wc-blocks-registry', 'wp-element', 'wp-html-entities'],
            $version,
            true
        );

        return $handle;
    }

    /**
     * Register a block checkout script of the module and return its handle.
     *
     * The asset path and the version stay literals in the module: the solo
     * build bundles the assets it finds in the module source and gives every
     * plugin its own version constant.
     *
     * @param non-empty-string   $handle
     * @param non-empty-string   $asset path under the plugin directory
     * @param non-empty-string[] $dependencies
     * @return non-empty-string
     */
    protected function blocksScript(string $handle, string $asset, string $version, array $dependencies = self::SCRIPT_DEPENDENCIES): string
    {
        wp_register_script($handle, Suite::instance()->assetUrl(static::class, $asset), $dependencies, $version, true);

        return $handle;
    }

    /**
     * Register the shared parity runtime and the module script that depends on
     * it; return the handle of the module script.
     *
     * @param non-empty-string $handle
     * @param non-empty-string $asset
     * @param non-empty-string $parityAsset
     * @return non-empty-string
     */
    protected function parityBlocksScript(string $handle, string $asset, string $parityAsset, string $version): string
    {
        $parity = $this->parityScript(Suite::instance()->assetUrl(static::class, $parityAsset), $version);

        return $this->blocksScript($handle, $asset, $version, [$parity]);
    }
}
