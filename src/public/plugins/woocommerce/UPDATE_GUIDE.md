# NetSendo for WooCommerce - Update & Version Guide

## Current Version: 1.2.0

## Version History

| Version | Date       | Changes                                                                              |
| ------- | ---------- | ------------------------------------------------------------------------------------ |
| 1.2.0   | 2026-12-28 | Orders reach NetSendo (every one was refused before) and are recorded as sales, refunds, retries, unpaid orders reported after 30 minutes, block checkout |
| 1.1.1   | 2026-01-13 | Connection test saves the settings and the user_id for the Pixel                     |
| 1.1.0   | 2026-01-12 | Added Pixel collision detection, auto user_id retrieval from API                     |
| 1.0.0   | 2026-01-12 | Initial release with order tracking, heartbeat, update notifications, pixel tracking |

---

## How to Update Plugin Version

`tests/Feature/WooCommercePluginPackageTest.php` checks that steps 1-4 are done.

### Step 1: Update Plugin Version

Edit the main plugin file and update version in two places, and `Stable tag` and the changelog in `readme.txt`:

**File:** `netsendo-woocommerce.php`

```php
// Line 6 - Plugin header
* Version: X.Y.Z

// Line 24 - Constant
define('NETSENDO_WC_VERSION', 'X.Y.Z');
```

### Step 2: Update NetSendo Configuration

Update the server-side version to trigger update notifications for users:

**File:** `src/config/netsendo.php`

```php
'plugins' => [
    ...
    'woocommerce' => [
        'version' => 'X.Y.Z',  // <-- Update this
        ...
    ],
],
```

### Step 3: Update This Changelog

Add a new entry to the Version History table above.

### Step 4: Rebuild ZIP Package

```bash
cd src/public/plugins/woocommerce
rm -f netsendo-woocommerce.zip
zip -rX netsendo-woocommerce.zip netsendo-woocommerce/ -x '*.DS_Store'
```

### Step 5: Test

1. Install the new ZIP on a test WooCommerce site
2. Verify the heartbeat sends correct version (with wc_version)
3. Confirm update notification appears when server version is higher
4. Test order processing: a paid order (contact on the list, sale in the ledger), an unpaid one after 30 minutes, a refund

`tests/Feature/WooCommercePluginTest.php` runs the plugin against the application without a shop.

---

## Plugin Structure

```
netsendo-woocommerce/
├── assets/
│   ├── admin.css
│   ├── admin.js
│   └── netsendo-logo.png
├── includes/
│   ├── class-netsendo-api.php
│   ├── class-admin-settings.php
│   └── class-product-meta.php
├── netsendo-woocommerce.php   (main plugin file)
└── readme.txt
```

---

## Key Features

-   **Order Auto-Subscribe**: Add customers to lists once their order is paid
-   **Sales**: Record paid orders and refunds in the sales ledger
-   **Cart Recovery**: Add customers whose order is still unpaid after 30 minutes to the pending list, until they pay
-   **Retries**: Send an order again when NetSendo did not take it
-   **Product-Specific Settings**: Override lists per product
-   **External Page Redirects**: Send to sales funnels after purchase
-   **Pixel Tracking**: Track product views, add to cart, checkout, purchase
-   **Collision Detection**: Skips base Pixel when WordPress plugin is active
-   **Heartbeat System**: Reports version (including WC version) to NetSendo daily
-   **Update Notifications**: Shows update banner in WP admin

---

## API Endpoints Used

| Endpoint                   | Method | Purpose                 |
| -------------------------- | ------ | ----------------------- |
| `/api/v1/plugin/heartbeat` | POST   | Send version info daily |
| `/api/v1/account`          | GET    | Get user_id for Pixel   |
| `/api/v1/lists`            | GET    | Lists to choose from    |
| `/api/v1/external-pages`   | GET    | Pages to redirect to    |
| `/webhooks/woocommerce`    | POST   | Receive order events    |
| `/t/pixel/{user_id}`       | GET    | Pixel tracking script   |

---

## Heartbeat Payload

The WooCommerce plugin sends additional data compared to WordPress:

```json
{
    "plugin_type": "woocommerce",
    "site_url": "https://store.example.com",
    "site_name": "My Store",
    "plugin_version": "1.0.0",
    "wp_version": "6.4",
    "wc_version": "8.5", // <-- WooCommerce-specific
    "php_version": "8.2"
}
```

---

## Order Processing Hooks

| Hook                                             | Action                                             |
| ------------------------------------------------ | -------------------------------------------------- |
| `woocommerce_order_status_completed`             | Report the sale (`order_completed`)                |
| `woocommerce_order_status_processing`            | Report the sale (`order_completed`)                |
| `woocommerce_checkout_order_processed`           | Plan the check for payment in 30 minutes           |
| `woocommerce_store_api_checkout_order_processed` | The same, for the block checkout                   |
| `woocommerce_order_refunded`                     | Report the refund (`order_refunded`)               |
| `netsendo_wc_report`                             | Planned task: unpaid order (`order_pending`), retry |
| `woocommerce_thankyou`                           | Redirect to external page                          |

An order is sent once per list. The sale has the whole amount of the order, however many lists its products have. Only an order that still needs payment (status Pending payment or Failed) is reported as unpaid; one that waits for a bank transfer (On hold) is not, and neither is one whose buyer has paid another order since. If WooCommerce cancels unpaid orders sooner than after 30 minutes (Settings → Products → Inventory → Hold stock), they are not reported either.

Planned tasks run in WooCommerce → Status → Scheduled Actions, group `netsendo`.

### Order meta

| Key                                               | Holds                                                      |
| ------------------------------------------------- | ---------------------------------------------------------- |
| `_netsendo_purchase_processed`                    | Time when NetSendo had taken the sale for all lists        |
| `_netsendo_purchase_sent`, `_netsendo_pending_sent` | List IDs NetSendo has taken                              |
| `_netsendo_refund_sent`                           | Refund IDs NetSendo has taken                              |
| `_netsendo_{purchase,pending,refund}_attempts`    | Refused tries in a row                                     |

### Shops with version 1.1.1 or older

These versions send orders to `POST /api/v1/subscribers` with `list_id`, and marked them as processed although NetSendo refused them. NetSendo now takes their paid orders as if they came to `/webhooks/woocommerce`: the currency is that of the shop connected in Settings → WooCommerce under the same address, or PLN. A shop that sells in another currency and is not connected there has its amounts recorded as PLN until it is connected or updates the plugin. Unpaid orders from these versions are still refused, because they report every order as unpaid just before the payment. Orders sent before NetSendo was updated are not sent again.

---

## Troubleshooting

### Heartbeat not sending

-   Check API key is configured in WooCommerce → NetSendo
-   Verify NetSendo URL is correct
-   Check `netsendo_wc_last_heartbeat` option in wp_options

### Update notification not showing

-   Heartbeat must complete successfully first
-   Check `netsendo_wc_update_available` option
-   Verify server version in config/netsendo.php is higher

### Orders not creating subscribers

-   Verify list IDs are configured: an order without a list is not reported
-   Check order notes for NetSendo messages: a refused order has the reason there
-   Ensure API key has the `subscribers:write` permission
-   An order that was refused is sent again after 5 minutes, 1 hour, 6 hours, 1 day and 2 days. After that, set its status to Processing or Completed once more
-   A customer who unsubscribed from the list, or bounced on it, is not added again; the sale is recorded all the same
