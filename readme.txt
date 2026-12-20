=== WooFlow Pagamentos para Mercado Pago ===
Contributors: davidwilliamdacosta
Tags: mercado pago, pix, boleto, credit card, woocommerce
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.6.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Credit card, Pix and boleto for WooCommerce through the Mercado Pago Orders API, fully configurable from the WooFlow panel.

== Description ==

Brazilian payments for WooCommerce, charged through the Mercado Pago **Orders API** (`/v1/orders`). This is an independent plugin: it is not affiliated with, endorsed by or sponsored by Mercado Pago or Mercado Libre. "Mercado Pago" is a trademark of its owners.

**Payment methods**

* **Credit and debit card**: secure fields from the official Mercado Pago.js, accepted brands, installments, 3-D Secure challenge when the issuer requires it, full and partial refunds.
* **Pix**: QR code and copy-and-paste code, countdown, confirmation by page polling and by webhook, automatic cancellation at expiry (the order is checked before it is cancelled).
* **Boleto**: requires CPF/CNPJ and a complete address, minimum amount of R$ 4.00, due date from 1 to 25 days, digitable line and link on the thank-you page, in the account area and in the e-mail.

**Reliability**

* Webhook (`orders` topic) with `x-signature` validated by HMAC-SHA256 (one secret per environment). The order is always fetched again from the API before any action is taken.
* Hourly reconciliation: an `on-hold` order whose webhook was lost is checked and updated (at most 20 orders per run).
* Idempotency key on every request, so a retry never charges twice.
* Logs redact tokens, card data and documents.

**Compatibility**

* Works with the classic checkout and with the WooFlow Checkout (multi-step). There is no integration with the block-based checkout.
* Declares compatibility with High-Performance Order Storage (HPOS).
* Lives side by side with the official Mercado Pago plugin (different gateway ids and order meta); the diagnostics warn if both are active at checkout.
* Complete settings screen inside the WooFlow panel (`wfa_payment_providers` contract). Without the panel, configure it in WooCommerce > Settings > Payments.

= Requirements =

* PHP 8.1 or newer, WordPress 6.4 or newer and WooCommerce.
* SSL on the site.
* A Mercado Pago account with production credentials activated, and an application created in "Your integrations".

== Installation ==

1. Upload the plugin and activate it.
2. In WooCommerce > Settings > Payments (or in the WooFlow panel), open **Mercado Pago - Card** and fill in the access token and public key of your application.
3. Copy the webhook URL shown on the same screen into "Your integrations" (topic `orders`) and paste the generated secret back into the plugin.
4. Enable the methods you want: card, Pix and boleto.
5. Run the diagnostics action to confirm credentials, webhook and SSL.

== Frequently Asked Questions ==

= Does it work with test credentials? =

Yes. Choose the sandbox environment in the settings and use the test cards from the Mercado Pago documentation.

= Boleto does not show up at checkout. =

Boleto is hidden for orders below R$ 4.00 (the API minimum).

= Does it work with the block-based checkout? =

No. Use the classic checkout or the WooFlow Checkout.

= Can I use it together with the official Mercado Pago plugin? =

Yes, the gateway ids and order meta are different. Keep only one of them enabled at checkout to avoid duplicated options.

== Changelog ==

= 0.6.2 =
* Hardened order matching in webhook lookup and synchronization so charges from other stores or with mismatched references, amounts or payment methods are ignored without modifying the order.
* Cleared leftover Pix, boleto and underpayment metadata when retrying a failed attempt, and incremented the idempotency attempt counter when Pix or boleto returns a failed or cancelled state or missing payment data on a 2xx response.

= 0.6.1 =
* WordPress auto-updates are turned on for this plugin once, on install or on updating to this version. Store owners can still turn them off on the Plugins screen, and that choice is kept.

= 0.6.0 =
* Updates are delivered from the public GitHub releases: the Plugins screen, one-click update, auto-updates and WP-CLI work as with any plugin. Can be turned off with the WFMP_DISABLE_UPDATER constant or the wfmp_updater_enabled filter.

= 0.5.2 =
* Payments approved for an already cancelled WooCommerce order are now placed on hold with a warning note and admin order notice instead of releasing automatically.
* Cancelling a WooCommerce order now also cancels its pending Pix or boleto charge on the Mercado Pago Orders API.

= 0.5.1 =
* Support for Brazilian alphanumeric CNPJ in customer validation, card checkout form and log redaction.
* Per-order lock around payment and refund synchronization to prevent duplicate confirmations and duplicate refunds.
* Refund order notes now include the Mercado Pago refund ID when available.
* Hardened logger against incompatible or failing third-party WooCommerce loggers.

= 0.5.0 =
* Distribution and updates through Freemius. Cleanup on uninstall now runs through the Freemius after_uninstall hook.

= 0.4.5 =
* Boleto and Pix retry after a failed attempt now adopts the new order instead of ignoring it.
* Ambiguous refund answers (429, 5xx, timeout) are reconciled by fetching the order again.
* Removed the unused block checkout code.

= 0.4.4 =
* Thank-you page buttons follow the WooFlow Checkout colors and radius.

= 0.4.0 =
* Boleto support.

= 0.3.0 =
* Credit card support with 3-D Secure.

= 0.2.0 =
* Pix support.

== Upgrade Notice ==

= 0.5.0 =
Adds Freemius for updates. No change in payment behavior.

= 0.4.5 =
Fixes retry after a failed boleto/Pix and refund handling when the API answers ambiguously.
