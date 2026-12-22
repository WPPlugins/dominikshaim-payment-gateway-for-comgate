<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore\Payment;

use Shaim\Comgate\WcCore\Suite;

/**
 * Loga platebni brany a karetnich spolecnosti v obchode (Woo#590, parita PS "Zobrazeni platebnich log" u bran Comgate,
 * GoPay, GP webpay, CSOB, ThePay, PayU a PayPal; napoveda PS modulu uvadi zobrazeni log jako povinnost).
 *
 * Brana ma volbu payment_logos: "no" (vychozi, nic se nezobrazi, obchod beze zmeny) nebo "footer" (paticka webu, hook
 * wp_footer). Shortcode [shaim_payment_logos] vypise loga vsech zapnutych bran kdekoli (sablona paticky blokoveho
 * motivu, widget), bez ohledu na volbu paticky. Loga se sbiraji filtrem s pevnym nazvem: samostatne pluginy maji jadro
 * kazdy pod vlastnim namespace, filtr a znacka vypsane paticky jsou ale spolecne, takze se paticka vypise jednou a stejne
 * logo (Visa, Mastercard) jen jednou i pri vic zapnutych branach.
 */
final class PaymentLogos
{
    public const FIELD = 'payment_logos';

    /** Nazev filtru; apply_filters() v html() ho nese doslova, aby kontrola WordPress.org videla prefix. */
    public const FILTER = 'shaim_payment_logos';

    public const SHORTCODE = 'shaim_payment_logos';

    /** Loga karetnich spolecnosti jdou az za loga bran. */
    private const CARD_KEYS = ['visa' => true, 'mastercard' => true];

    private static bool $hooked = false;

    /**
     * Pole nastaveni brany.
     *
     * @return array<string,mixed>
     */
    public static function field(): array
    {
        return [
            'title'       => __('Payment logos', 'dominikshaim-payment-gateway-for-comgate'),
            'type'        => 'select',
            'options'     => [
                'no'     => __('Do not display', 'dominikshaim-payment-gateway-for-comgate'),
                'footer' => __('Site footer', 'dominikshaim-payment-gateway-for-comgate'),
            ],
            'default'     => 'no',
            'description' => __('Logos of the payment gateway and the card companies, which the provider may require on the website. The shortcode [shaim_payment_logos] displays the logos of all enabled gateways anywhere, for example in the footer of a block theme. A logo shared by several gateways (Visa, Mastercard) is displayed only once.', 'dominikshaim-payment-gateway-for-comgate'),
        ];
    }

    /**
     * Loga brany do spolecneho seznamu; vola boot() modulu brany.
     *
     * @param class-string                           $ownerClass trida modulu brany, urci plugin, z jehoz slozky se loga nacitaji
     * @param array<string,array{0:non-empty-string,1:string}> $logos      klic loga => [cesta pod pluginem, alternativni text]
     */
    public static function register(string $ownerClass, string $gatewayId, array $logos): void
    {
        add_filter(self::FILTER, static function ($collected, $placement = 'shortcode') use ($ownerClass, $gatewayId, $logos): array {
            return self::collect(is_array($collected) ? $collected : [], (string) $placement, $ownerClass, $gatewayId, $logos);
        }, 10, 2);

        if (self::$hooked) {
            return;
        }
        self::$hooked = true;
        add_action('wp_footer', [self::class, 'renderFooter']);
        add_shortcode(self::SHORTCODE, [self::class, 'shortcode']);
    }

    /**
     * Prida loga zapnute brany; do paticky jen s volbou "footer". Uz pridane logo (klic) zustava.
     *
     * @param array<string,mixed>                    $collected
     * @param class-string                           $ownerClass
     * @param array<string,array{0:non-empty-string,1:string}> $logos
     *
     * @return array<string,mixed>
     */
    public static function collect(array $collected, string $placement, string $ownerClass, string $gatewayId, array $logos): array
    {
        $settings = get_option('woocommerce_' . $gatewayId . '_settings', []);
        if (!is_array($settings) || ($settings['enabled'] ?? 'no') !== 'yes') {
            return $collected;
        }
        if ($placement === 'footer' && ($settings[self::FIELD] ?? 'no') !== 'footer') {
            return $collected;
        }

        foreach ($logos as $key => $logo) {
            if (!isset($collected[$key])) {
                $collected[$key] = ['src' => Suite::instance()->assetUrl($ownerClass, $logo[0]), 'alt' => $logo[1]];
            }
        }

        return $collected;
    }

    public static function renderFooter(): void
    {
        // Spolecna znacka vsech kopii jadra: paticka uz je vypsana. 2026-12-17 - Woo#808: nazev je tu doslova, kontrola
        // WordPress.org prefix v konstante nevidi.
        if (!empty($GLOBALS['shaim_payment_logos_footer_done'])) {
            return;
        }
        $GLOBALS['shaim_payment_logos_footer_done'] = true;

        $html = self::html('footer');
        if ($html === '') {
            return;
        }
        // 2026-12-15 - Woo#747: Storefront ma na mobilu pevnou spodni listu, ktera loga na konci stranky zakryla (u jedne brany
        // vsechna). Misto o vysce listy dostanou jen do sirky, do ktere se lista ukazuje, a jen na strance, kde lista je
        // (pokladnu a kosik z bloku sablona kresli bez ni).
        if (get_template() === 'storefront') {
            wp_register_style('shaim-payment-logos', false, [], Suite::instance()->version());
            wp_add_inline_style('shaim-payment-logos', '@media (max-width:767px){body:has(.storefront-handheld-footer-bar) .shaim-payment-logos--footer{margin-bottom:4.3em}}');
            wp_enqueue_style('shaim-payment-logos');
        }

        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escapuje
    }

    /**
     * @param mixed $atts
     */
    public static function shortcode($atts = []): string
    {
        return self::html('shortcode');
    }

    public static function html(string $placement): string
    {
        $logos = apply_filters('shaim_payment_logos', [], $placement);
        if (!is_array($logos)) {
            return '';
        }
        $cards = array_intersect_key($logos, self::CARD_KEYS);
        $logos = array_diff_key($logos, $cards) + $cards;

        $images = '';
        foreach ($logos as $logo) {
            if (!is_array($logo) || !is_string($logo['src'] ?? null) || $logo['src'] === '') {
                continue;
            }
            $images .= '<img src="' . esc_url($logo['src']) . '" alt="' . esc_attr((string) ($logo['alt'] ?? '')) . '"'
                . ' height="32" loading="lazy" decoding="async" style="height:32px;width:auto;max-width:none">';
        }
        if ($images === '') {
            return '';
        }

        return '<div class="shaim-payment-logos shaim-payment-logos--' . esc_attr($placement) . '"'
            . ' style="display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:12px;padding:12px 0">'
            . $images . '</div>';
    }
}
