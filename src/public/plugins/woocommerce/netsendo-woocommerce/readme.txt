=== NetSendo for WooCommerce ===
Contributors: netsendo
Tags: email marketing, woocommerce, mailing list, newsletter, abandoned cart
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
WC requires at least: 5.0
WC tested up to: 10.7
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Integrate WooCommerce with NetSendo - automatically add customers to mailing lists after purchase or abandoned cart.

== Description ==

**NetSendo for WooCommerce** connects your WooCommerce store with your NetSendo email marketing platform. Automatically segment customers based on their purchase behavior.

= Features =

* **Automatic Subscription** - Add customers to mailing lists when their order is paid
* **Sales in NetSendo** - Paid orders and refunds are recorded in the sales ledger of your account
* **Abandoned Cart Recovery** - Capture emails from unpaid orders for follow-up campaigns
* **Per-Product Settings** - Override default lists for individual products
* **Custom Redirect URLs** - Send customers to a custom thank-you page after purchase
* **Easy Setup** - Connect with just your API key

= How It Works =

1. Install and activate the plugin
2. Enter your NetSendo API URL and API Key
3. Select default lists for completed and pending orders
4. Optionally customize settings per product

= Requirements =

* WooCommerce 5.0 or higher
* NetSendo account with API access
* PHP 7.4 or higher

== Installation ==

1. Upload the `netsendo-woocommerce` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to WooCommerce > NetSendo to configure your settings
4. Enter your NetSendo URL and API Key
5. Test the connection and select your default lists

== Frequently Asked Questions ==

= Where do I find my API Key? =

Log in to your NetSendo dashboard, go to Settings > API Keys, and create a new API key.

= Can I use different lists for different products? =

Yes! Edit any WooCommerce product and look for the "NetSendo" tab in the Product Data panel. Enable "Override Default Settings" to use custom lists for that product.

= What happens with abandoned carts? =

When an order still needs payment 30 minutes after the checkout, the customer is added to the "pending" list and you can send automated follow-up emails through NetSendo. Once the order is paid, the customer leaves that list. Orders that wait for a bank transfer (status On hold) are not reported as unpaid.

= What happens when NetSendo refuses an order? =

The reason is in the notes of the order. The plugin sends it again after 5 minutes, 1 hour, 6 hours, 1 day and 2 days, and then stops. To send it once more, correct the settings and set the order status to Processing or Completed again.

= Does a purchase subscribe somebody who has unsubscribed? =

No. A customer who unsubscribed from the list stays unsubscribed. An address on the NetSendo blocklist is taken off it by an order placed after the block.

= Does this work with variable products? =

Yes, the plugin works with simple, variable, and subscription products.

== Screenshots ==

1. Plugin settings page
2. Product-level settings
3. Connection test

== Changelog ==

= 1.2.0 =
* Fixed: orders never reached NetSendo, and the plugin marked them as processed all the same
* An order NetSendo did not take is sent again, and the reason is in the order notes
* Paid orders are recorded in the NetSendo sales ledger, in the currency of the order
* Refunds are reported and lower the recorded sale
* Orders are reported as unpaid 30 minutes after the checkout and only if they still need payment; customers leave that list when they pay
* The block checkout is supported for unpaid orders
* An order with several products is sent once per list, not once per product

= 1.1.1 =
* The connection test saves the settings and the User ID of the Pixel

= 1.1.0 =
* Pixel events, with no second Pixel where the NetSendo plugin for WordPress runs one
* Notice about a new version of the plugin

= 1.0.0 =
* Initial release
* Automatic subscription on order completion
* Pending order capture for abandoned cart recovery
* Per-product settings override
* Custom redirect URL support

== Upgrade Notice ==

= 1.2.0 =
Orders reach NetSendo again. Orders from before the update are not sent.

= 1.0.0 =
Initial release.
