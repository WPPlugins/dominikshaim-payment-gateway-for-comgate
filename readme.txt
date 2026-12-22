=== DominikShaim Payment Gateway for Comgate ===
Contributors: dominikshaim
Tags: comgate, payment gateway, platební brána, platba kartou, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 8.2
WC tested up to: 10.8
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept Comgate payments in WooCommerce: cards, bank buttons, Apple Pay and Google Pay, with automatic payment confirmation and refunds.

== Description ==

This plugin adds the Comgate payment gateway to the classic and block checkout of WooCommerce. The customer is redirected to the secure Comgate payment page and pays by card, with an online banking button, with Apple Pay or Google Pay, or with another method that Comgate enables for your account.

When Comgate confirms the payment, the plugin marks the order as paid. Comgate also sends the result to your store in a background notification, so the order is updated even when the customer does not return from the payment page. Before the plugin changes an order, it checks the payment status, amount and currency with Comgate.

Features:

* Classic and block checkout, HPOS compatibility.
* Test mode in the Comgate test environment, offered only to the IP addresses that you list in the gateway settings.
* Optional pre-authorization: the amount is only blocked and you capture it, in full or in part, or cancel it in the order actions.
* Full and partial refunds from the WooCommerce order. A refund with an unclear result blocks further refunds until you check it in the Comgate portal and unblock it.
* Optional list of payment methods that the customer chooses from directly in the checkout. Instalments, deferred payment and payment in thirds are offered only within the amount range that Comgate states for them.
* Optional restriction to selected shipping methods.
* Variable symbol from the order number or the order ID.
* The payment page opens in the current WordPress language when Comgate supports it, otherwise in Czech.
* Payments in EUR are created for the Slovak region, as Comgate documents for Slovak bank buttons and card payments in EUR.
* When the customer pays an order again, a previous payment that is still open is reused or cancelled first, so the customer does not pay twice by mistake.

You need a merchant account with Comgate. This plugin is not developed or endorsed by Comgate a.s. Its author is a Comgate partner, see Partner ID under External services. Comgate is a trademark of its owner.

The public plugin does not contact WooModuly.cz for licensing, telemetry, or updates. WordPress.org provides updates for this version.

Payment Gateway for Comgate is part of [WooModuly.cz](https://woomoduly.cz/), a collection of WooCommerce plugins for Czech and Slovak online stores.

== External services ==

The plugin connects to the payment gateway API of Comgate a.s. at `payments.comgate.cz`. The connection is needed to create, verify, capture, cancel and refund payments. All requests are sent from the store server over HTTPS, and only after you enable the gateway and enter the Merchant ID and Secret of your Comgate account.

This service is provided by Comgate a.s. under the following terms of use and privacy policy.

[Comgate Terms and Conditions](https://www.comgate.eu/files/12212-2024-en-tc-comgate-valid-from-23-aug-2024.pdf)

[Comgate privacy policy (information on the processing of personal data)](https://www.comgate.eu/files/gdpr-data-processing-en.pdf)

[All Comgate contractual documents](https://www.comgate.eu/documents)

= Creating a payment =

When a customer places an order with this payment method, the store sends a POST request to `https://payments.comgate.cz/v1.0/create`. It contains your Merchant ID and Secret, the test mode flag, the order total and currency, a payment label with the order number, the variable symbol, the order ID, the customer's billing email address, the payment region derived from the order currency, the language of the payment page, the return address in your store, the selected payment method and the pre-authorization flag. When filled in, it also contains the customer's billing name, phone number, street, city, postal code and country. Comgate returns the payment ID and the address of its payment page, to which the customer's browser is redirected.

= Partner ID =

Every payment creation request also contains the parameter `integrator=74729381`. This partner ID identifies the plugin author as a Comgate partner, and Comgate may pay the author a commission for merchants referred through this plugin. The value is fixed in the plugin and is sent with every payment.

= Verifying payments =

The store sends a POST request to `https://payments.comgate.cz/v1.0/status` with your Merchant ID, Secret and the Comgate payment ID when Comgate notifies the store about a payment change, when the customer returns from the payment page, when the customer pays an order that already has an open payment, and when the result of a pre-authorization action has to be verified. The answer is used to check the payment state, amount, currency and reference before the order is changed.

Comgate sends the notification to the address `/?wc-api=shaim_comgate` of your store, which you set in the Comgate client portal. The plugin does not rely on the content of the notification and always asks for the payment status as described above.

= Cancelling an open payment =

When the customer pays an order again and the previous open payment no longer matches the order, the store first cancels it with a POST request to `https://payments.comgate.cz/v1.0/cancel` containing your Merchant ID, Secret and the payment ID.

= Pre-authorization =

When you capture or cancel a pre-authorized payment in the order actions, the store sends a POST request to `https://payments.comgate.cz/v1.0/capturePreauth` with your Merchant ID, Secret, the payment ID and the amount to capture, or to `https://payments.comgate.cz/v1.0/cancelPreauth` with your Merchant ID, Secret and the payment ID.

= Refunds =

When you refund an order in WooCommerce, the store sends a POST request to `https://payments.comgate.cz/v1.0/refund` with your Merchant ID and Secret, the payment ID, the refund amount and currency, the test mode flag and a refund reference made from the variable symbol.

= Registration link =

The gateway settings contain the link Register with Comgate, which opens `https://www.comgate.eu/cs/objednat?r=2FVG` in your browser. It is a partner link: the code `r=2FVG` tells Comgate that the plugin author referred you. Using it is optional, and the plugin works the same with a Comgate account created in any other way.

[Register with Comgate (partner link)](https://www.comgate.eu/cs/objednat?r=2FVG)

[Comgate partner program](https://www.comgate.eu/partners)

== Installation ==

1. Install and activate the plugin in WordPress.
2. Open WooCommerce > Settings > Payments and open Shaim - Comgate.
3. Enable the gateway and enter the Merchant ID and Secret from the Comgate client portal, section Services > Payment gateways > your e-shop > Shop connection.
4. In the same section of the Comgate portal, set the URL for passing the payment result to `https://your-e-shop.example/?wc-api=shaim_comgate`, so that orders are marked as paid even when the customer does not return from the payment page.
5. Before you switch the gateway to live operation, enable Test mode, enter your IP address in Allowed IP addresses in test mode and place a test order.

WooCommerce must be active.

== Frequently Asked Questions ==

= Do I need a contract with Comgate? =

Yes. You need a merchant account with Comgate for your e-shop. The Merchant ID and Secret are then in the Comgate client portal under Services > Payment gateways > your e-shop > Shop connection.

= Which payment methods can customers use? =

The methods that Comgate enables for your account, for example cards, Apple Pay, Google Pay and online bank buttons. By default the customer chooses on the Comgate payment page. You can also list selected methods in the gateway settings, and the customer then chooses one of them already in the checkout.

= When is the order marked as paid? =

When Comgate reports the payment as paid. The plugin learns it from the Comgate notification or when the customer returns from the payment page, and it verifies the payment status, amount and currency with Comgate first. If the paid amount or currency does not match the order, the order is put on hold with a note for you.

= How do I test the gateway? =

Enable Test mode in the gateway settings and enter your IP address in Allowed IP addresses in test mode. The field description shows your current address. Payments are then created as test payments in the Comgate test environment, and the gateway is offered only to visitors from the listed addresses. With an empty list, the gateway is not offered to anyone in test mode.

= Can I refund a payment? =

Yes. Use the standard WooCommerce refund in the order, in full or in part. If Comgate does not answer clearly, further refunds of the order stay blocked until you check the refund in the Comgate portal and unblock it in the order actions.

= Does it work for Slovakia and payments in EUR? =

Yes. Payments in EUR are created for the Slovak region, which Comgate documents for Slovak bank buttons and card payments in EUR. The gateway is offered only for orders in a currency from the Comgate list, for example CZK, EUR, PLN or HUF.

= Does the plugin support HPOS and the block checkout? =

Yes. It declares HPOS compatibility and registers the payment method for the block checkout as well as the classic checkout.

= Do I need a license key? =

No. This public version is free and WordPress.org provides its updates.

== Screenshots ==

1. Gateway settings with the Merchant ID and Secret, test mode, pre-authorization, variable symbol and the payment methods offered in the checkout.
2. Classic checkout with the payment methods that the store lists in the gateway settings.
3. Block checkout with the same payment methods in a select box.
4. WooCommerce order with a pre-authorized payment: the amount to capture and the Comgate actions.

== Changelog ==

= 1.0.0 =
* Initial public release.
