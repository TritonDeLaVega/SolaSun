=== PayMongo Hosted Checkout for WooCommerce ===
Tags: payments
Requires at least: 5.0
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.3.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept Cards, GCash, GrabPay, Maya, and more — all through a single PayMongo Hosted Checkout integration for WooCommerce.

== Description ==

Accept Credit/Debit Card, GCash, GrabPay, Maya, QR Ph, ShopeePay, BillEase, Google Pay, BPI Online, UBP Online, BDO (via Brankas), Landbank (via Brankas), Metrobank (via Brankas), RCBC (via Brankas), and more — all directly on your store with the PayMongo Hosted Checkout Plugin for WooCommerce.

Unlike previous integrations that required separate plugins for each payment method, the Hosted Checkout Plugin lets you manage every supported payment method in one place — with the flexibility to enable only the ones you want to offer.

**Notes**
* PayMongo API **only** supports the **PHP (Philippine Peso)** currency at the moment. Prices for your shop should be configured to PHP for the plugin to work.
* PayMongo API can process a minimum amount of **₱1.00** per transaction, except for select payment methods (e.g. BDO, minimum **₱100.00**)
* Some WordPress themes/plugins may not be compatible with this plugin. To isolate which theme/plugin, you may follow [this guide](https://woocommerce.com/document/woocommerce-self-service-guide/#plugin-and-theme-conflicts). Once isolated, you may contact PayMongo Support at support@paymongo.com.

== External services ==

This plugin relies on PayMongo as a third-party payment gateway to securely process transactions on your WooCommerce store.

What the service is and what it is used for:
PayMongo is a financial technology company that provides payment processing solutions. This plugin integrates directly with the PayMongo API (using v1 and v2 endpoints) to create secure hosted checkout sessions, retrieve available payment methods for your account, register webhook events, and process order refunds.

What data is sent and when:
When a customer selects PayMongo at checkout and clicks "Place order", the plugin sends the following data to PayMongo's servers to initialize the payment session:
* Order details (line items, quantities, totals, currency, taxes, shipping fees, and any fees added to the order)
* Product details shown on the hosted checkout (item names and, when available, item descriptions and image URLs)
* Customer billing information (name, email address, phone number, and billing address)
* Store/session metadata (WooCommerce Order ID, store name, plugin version, logged-in WooCommerce customer ID if available, the plugin agent identifier, and the success/cancel return URLs)

Under which conditions:
Data is transmitted to PayMongo under the following conditions:
1. During Checkout: When a customer places an order using PayMongo as their payment method.
2. During Order Management: When a store administrator manually issues a refund or cancels an order from the WooCommerce dashboard, the plugin contacts PayMongo to sync the refund or expire the checkout session.
3. During Settings Configuration: When verifying your API keys or registering webhook URLs in the plugin settings.
4. In the background (WP-Cron): When refreshing cached merchant capabilities / available payment methods (typically triggered by prior checkout or admin activity).

No credit card numbers or sensitive payment details are ever entered into or stored on your WordPress site. All payment processing occurs securely on PayMongo's hosted checkout page.

Optional Telemetry:
This plugin also includes optional usage telemetry powered by PostHog (https://posthog.com/). By default, all tracking is completely disabled. If you explicitly opt-in via the plugin settings, the plugin will capture payment resolution analytics when PayMongo webhooks are received to help us improve the plugin. The data sent includes a base64-encoded store URL identifier, payment ID, amount, payment method, and whether sandbox mode is enabled. No customer data or personally identifiable information (PII) is sent to PostHog.

For more details on how PayMongo handles your data, please review their official policies:
* PayMongo Terms of Service: https://www.paymongo.com/terms
* PayMongo Privacy Policy: https://www.paymongo.com/privacy
* PostHog Privacy Policy: https://posthog.com/privacy

== Disclaimer ==

This plugin was developed by [Cynder](https://www.cynder.io) in collaboration with [PayMongo](https://www.paymongo.com).

*All product and company names are trademarks™ or registered® trademarks of their respective holders. Use of them does not imply any affiliation with or endorsement by them.*

= One Plugin, All Your Payment Methods =

The PayMongo Hosted Checkout Plugin extends WooCommerce, letting you accept payments through [PayMongo's Payment API](https://developers.paymongo.com/) — without needing to install and configure a separate plugin for every payment method.

== Installation ==

This gateway requires WooCommerce 3.9.3 and above.

### Automatic Installation
1. Log in to your WordPress dashboard.
2. Navigate to the Plugins page from the left sidebar.
3. Click Add New.
4. Search for “PayMongo Hosted Checkout for WooCommerce” and wait for it to load.
5. Click Install Now.

### Manual Installation
Download the plugin and upload it to your web server via FTP. Instructions [here](https://wordpress.org/documentation/article/manage-plugins/#manual-plugin-installation-1).

### Setup and Configuration
*This step assumes you have already installed the plugin on your WordPress deployment, alongside the WooCommerce plugin.*

1. Activate the plugin.
2. From the left sidebar, navigate to WooCommerce > Settings > Payments.
3. Click Set Up or Manage for Card Payments via PayMongo. (**Note:** API key configuration for the entire plugin — including all e-wallet methods like GCash, GrabPay, and Maya — is managed from this section, even if you don’t plan to offer card payments.)
4. Configure your Public Key, Secret Key, and Webhook Secret for both Test and Live environments.
5. Click Save Changes. These settings apply to all payment methods in the plugin.
6. Turn on the payment methods you want to offer. Available methods include Credit/Debit Card, GCash, GrabPay, Maya, and more. If a payment method you need does not appear, please reach out to support@paymongo.com for assistance.

### Keeping API keys out of the database (optional)
You can define your keys in `wp-config.php` instead of saving them in the settings page. A defined constant overrides the saved value, and the field is shown read-only. Saving the settings page after defining a constant also removes that key's stored copy from the database. If you later remove the constant, enter the key in the settings page again.

`define( 'PAYMONGO_HCP_PUBLIC_KEY', 'pk_live_...' );`
`define( 'PAYMONGO_HCP_SECRET_KEY', 'sk_live_...' );`
`define( 'PAYMONGO_HCP_WEBHOOK_SECRET', 'whsk_...' );`
`define( 'PAYMONGO_HCP_TEST_PUBLIC_KEY', 'pk_test_...' );`
`define( 'PAYMONGO_HCP_TEST_SECRET_KEY', 'sk_test_...' );`
`define( 'PAYMONGO_HCP_TEST_WEBHOOK_SECRET', 'whsk_...' );`

Once you have saved the settings page, this keeps keys out of database backups and exports. Backups taken earlier still contain the old key. It does not protect them from anyone who can read files on the server, so rotate your keys in the PayMongo Dashboard if the server may have been compromised.

### Reviewing past orders (if you ran 1.2.0 or earlier with a currency switcher)
Find PayMongo orders that were not in Philippine pesos (PHP). If you updated from 1.3.0 or 1.3.1 and never ran 1.2.0 or earlier, you can skip this.

The queries below only read data; they do not change anything. If you do not normally run database queries, ask your developer or hosting provider to run them for you. Adjust the table prefix (`wp_`) to match your site.

To see which order storage your store uses, go to WooCommerce > Settings > Advanced > Features.

With HPOS (High-Performance Order Storage):

`SELECT id, status, currency, total_amount, date_created_gmt FROM wp_wc_orders WHERE type = 'shop_order' AND payment_method = 'paymongo_hcp' AND currency <> 'PHP';`

With legacy post storage:

`SELECT p.ID, p.post_status, c.meta_value AS currency, t.meta_value AS total, p.post_date_gmt FROM wp_posts p JOIN wp_postmeta m ON m.post_id = p.ID AND m.meta_key = '_payment_method' AND m.meta_value = 'paymongo_hcp' JOIN wp_postmeta c ON c.post_id = p.ID AND c.meta_key = '_order_currency' LEFT JOIN wp_postmeta t ON t.post_id = p.ID AND t.meta_key = '_order_total' WHERE p.post_type = 'shop_order' AND c.meta_value <> 'PHP';`

Compare each order with the amount PayMongo actually charged, shown in your PayMongo Dashboard. Refund any customer who was overcharged. Where a customer was undercharged, decide whether to contact them.

== Screenshots ==

1. Payment methods available on the Hosted Checkout settings page.
2. The settings panel used to configure your API keys and webhook secrets.
3. Payment methods as displayed on the checkout page.

== Changelog ==

= 1.3.2 =
*Release Date - 1 Dec 2026*

* [SECURITY] A payment is only accepted if both the order and the payment are in Philippine pesos (PHP). If PayMongo does not report the payment currency, or a currency switcher left the order in another currency, the order is put on hold for your review. 1.3.0 and 1.3.1 already blocked most of these cases; this update closes the rest. If you ran 1.2.0 or earlier with a currency switcher, see "Reviewing past orders" under Installation.

= 1.3.1 =
*Release Date - 25 Nov 2026*

* [SECURITY] Fixed an issue where a payment that did not belong to an order could be applied to it. A payment is now applied only to the order whose checkout it came from. We recommend updating, then checking recent PayMongo orders for any where the payment amount in the order notes is less than the order total.

= 1.3.0 =
*Release Date - 18 Nov 2026*

* [SECURITY] A payment is only accepted if the amount and currency match the order. Underpayments or wrong-currency payments put the order on hold for your review.
* [SECURITY] API keys and webhook secrets are no longer written to the logs
* [FEATURE] Optionally keep your API keys in wp-config.php instead of the database (see Installation)
* [FIX] Customers are charged exactly the order total. Discounts and fees no longer cause an overcharge.
* [FIX] Orders marked failed are completed if the payment later succeeds
* [FIX] Payments are no longer missed on multilingual sites (WPML, Polylang)
* [FIX] Retrying payment no longer leaves an old checkout link payable. If the customer already paid, no new link is created.
* [FIX] Order notes now flag duplicate payments, overpayments, and payments received after an order was cancelled, so you know when to refund
* [FIX] "Verify Payment" now follows the same rules as automatic payment confirmation
* [FIX] Product descriptions show as plain text on the checkout page
* [FIX] Refund notes show the correct remaining refundable amount
* [CHANGE] The gateway is only offered when your store currency is PHP
* [CHANGE] Requires PHP 7.4 or higher

= 1.2.0 =
*Release Date - 16 Oct 2026*

* [FEATURE] Show up to four enabled payment methods under the option on the classic checkout page

= 1.1.0 =
*Release Date - 28 Aug 2026*

* [CHANGE] Add plugin metadata to checkout payload

== Upgrade Notice ==

= 1.3.2 =
Security update. With a currency switcher, 1.2.0 and earlier can complete orders not in Philippine pesos (PHP) for far less or more than the total. 1.3.0+ blocked most cases; this closes the rest. Update, and if you ran 1.2.0 or earlier, see Installation > Reviewing past orders.
