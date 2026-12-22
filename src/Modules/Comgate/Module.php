<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Modules\Comgate;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Shaim\Comgate\WcCore\Module as CoreModule;
use Shaim\Comgate\WcCore\Order as CoreOrder;
use Shaim\Comgate\WcCore\Payment\PaymentLogos;
use Shaim\Comgate\WcCore\WoocsOrderAmounts;
use Shaim\Comgate\WcSuite\Support\LatePayment;
use Shaim\Comgate\WcSuite\Support\RefundPairing;

final class Module extends CoreModule
{
    public function id(): string
    {
        return 'comgate';
    }

    public function name(): string
    {
        return __('Comgate - payment gateway', 'dominikshaim-payment-gateway-for-comgate');
    }

    public function description(): string
    {
        return __('Online payments via Comgate (card, bank buttons, Apple/Google Pay) with automatic payment confirmation.', 'dominikshaim-payment-gateway-for-comgate');
    }

    public function group(): string
    {
        return 'payment';
    }

    public function paymentGatewayId(): string
    {
        return 'shaim_comgate';
    }

    public function boot(): void
    {
        // 2026-12-19 - Woo#826: castky objednavky v jine mene, nez ma FOX Currency Switcher prave nastavenou. Oznameni
        // brany bezi bez zakaznika v zakladni mene FOX: objednavka 43,60 EUR se cetla jako 44, zaplacena platba
        // neodpovidala a objednavka zustala Pozastavena, vratka z administrace sla jako 44. Placena sada a SoloRuntime
        // registruji totez samy, verejny build (PublicRuntime) ne. Filtry se registruji jednou za pozadavek.
        WoocsOrderAmounts::register();

        // 2026-12-08 - Woo#590 (parita PS "Zobrazeni platebnich log"): loga brany a karet v paticce webu nebo
        // shortcodem [shaim_payment_logos], vychozi nezobrazovat (volba v nastaveni brany)
        PaymentLogos::register(self::class, 'shaim_comgate', [
            'comgate'    => ['assets/img/payment-logo-comgate.png', 'Comgate'],
            'visa'       => ['assets/img/payment-logo-visa.png', 'Visa'],
            'mastercard' => ['assets/img/payment-logo-mastercard.png', 'Mastercard'],
        ]);

        // 2026-10-27 - znacka zruseni modulem zmizi, jakmile objednavka stav Zruseno opusti jinak (RCK-PAY-31)
        CoreOrder::registerModuleCancelTracking();
        // 2026-11-14 - Woo#169: objednavku, kterou zrusil sam WooCommerce po dobe drzeni zasob, pozdni platba obnovi
        LatePayment::registerUnpaidCancelTracking();
        // 2026-12-16 - Woo#786: predautorizaci objednavky, kterou nekdo zaplatil bez ID transakce, modul nestrhne
        add_action('woocommerce_payment_complete', [LatePayment::class, 'trackPaymentOutsideGateway']);
        // 2026-11-25 - Woo#291: stav prijateho vraceni nese ID vraceni WooCommerce, ktere ho zapise. Hook musi byt
        // registrovany pred wc_create_refund(), branu WooCommerce vytvori az v nem.
        RefundPairing::watchCreation();

        add_filter('woocommerce_payment_gateways', static function (array $gateways): array {
            $gateways[] = Gateway::class;

            return $gateways;
        });

        add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry): void {
            if (class_exists(AbstractPaymentMethodType::class)) {
                $registry->register(new Blocks());
            }
        });

        // Server-to-server notification endpoint: /wc-api/shaim_comgate
        add_action('woocommerce_api_shaim_comgate', static function (): void {
            (new Gateway())->handleCallback();
        });

        // Navrat zakaznika z brany (prohlizec): /wc-api/shaim_comgate_return
        add_action('woocommerce_api_shaim_comgate_return', static function (): void {
            (new Gateway())->handleReturn();
        });

        // 2026-12-16 - Woo#783: akce objednavky a pole s castkou ke strzeni jednou za pozadavek bez ohledu na to, kdy a
        // kolikrat brana vznikne. Nabidku akci vypise WooCommerce driv, nez si v detailu objednavky brany nacte, takze je
        // registrace v konstruktoru brany nestihla; druha instance brany by vypsala druhe pole se stejnym jmenem.
        add_filter('woocommerce_order_actions', static function ($actions, $order = null) {
            return is_array($actions) ? self::gateway()->orderActions($actions, $order) : $actions;
        }, 10, 2);
        add_action('woocommerce_order_action_shaim_comgate_capture', static function ($order): void {
            self::gateway()->captureAuthorization($order);
        });
        add_action('woocommerce_order_action_shaim_comgate_cancel', static function ($order): void {
            self::gateway()->cancelAuthorization($order);
        });
        add_action('woocommerce_order_action_shaim_comgate_clear_refund_uncertain', static function ($order): void {
            self::gateway()->clearUncertainRefund($order);
        });
        add_action('woocommerce_admin_order_data_after_order_details', static function ($order): void {
            self::gateway()->renderCaptureAmountField($order);
        });
    }

    /**
     * @return string[]
     */
    public function usage(): array
    {
        return [
            __('The customer pays for the order online by card, through an online banking button or with Apple/Google Pay, and the module marks it as paid after confirmation from the gateway.', 'dominikshaim-payment-gateway-for-comgate'),
            __('The module has no settings page of its own - enable and configure the gateway under WooCommerce - Settings - Payments - Shaim - Comgate.', 'dominikshaim-payment-gateway-for-comgate'),
            __('You need a Comgate account; you will find your Merchant ID and Secret in the client portal app.comgate.eu under Services - Payment gateways - your e-shop - Shop connection.', 'dominikshaim-payment-gateway-for-comgate'),
            __('In the Comgate portal, also set the URL for passing the result in the shop connection to /?wc-api=shaim_comgate on your domain so the order is marked as paid even if the customer does not return from the gateway.', 'dominikshaim-payment-gateway-for-comgate'),
            __('Before putting the gateway into live operation, test an order with test mode enabled.', 'dominikshaim-payment-gateway-for-comgate'),
        ];
    }

    /** Instance brany z WooCommerce (tataz, kterou pouziva pokladna), jinak nova. */
    private static function gateway(): Gateway
    {
        if (function_exists('WC') && WC() && method_exists(WC(), 'payment_gateways')) {
            $gateways = WC()->payment_gateways()->payment_gateways();
            if (isset($gateways['shaim_comgate']) && $gateways['shaim_comgate'] instanceof Gateway) {
                return $gateways['shaim_comgate'];
            }
        }

        return new Gateway();
    }
}
