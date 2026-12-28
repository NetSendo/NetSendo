<?php
/**
 * Plugin Name: NetSendo for WooCommerce
 * Plugin URI: https://netsendo.com/integrations/woocommerce
 * Description: Integracja WooCommerce z NetSendo - automatyczne zapisywanie klientów na listy mailingowe po zakupie lub próbie zakupu.
 * Version: 1.2.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: NetSendo
 * Author URI: https://netsendo.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: netsendo-woocommerce
 * Domain Path: /languages
 * WC requires at least: 5.0
 * WC tested up to: 10.7
 */

if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('NETSENDO_WC_VERSION', '1.2.0');
define('NETSENDO_WC_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('NETSENDO_WC_PLUGIN_URL', plugin_dir_url(__FILE__));
define('NETSENDO_WC_PLUGIN_BASENAME', plugin_basename(__FILE__));

/**
 * Check if WooCommerce is active
 */
function netsendo_wc_check_woocommerce() {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function() {
            ?>
            <div class="notice notice-error">
                <p><?php _e('NetSendo for WooCommerce requires WooCommerce to be installed and active.', 'netsendo-woocommerce'); ?></p>
            </div>
            <?php
        });
        return false;
    }
    return true;
}

/**
 * Initialize the plugin
 */
function netsendo_wc_init() {
    if (!netsendo_wc_check_woocommerce()) {
        return;
    }

    // Load text domain for translations
    load_plugin_textdomain('netsendo-woocommerce', false, dirname(NETSENDO_WC_PLUGIN_BASENAME) . '/languages');

    // Include required files
    require_once NETSENDO_WC_PLUGIN_DIR . 'includes/class-netsendo-api.php';
    require_once NETSENDO_WC_PLUGIN_DIR . 'includes/class-admin-settings.php';
    require_once NETSENDO_WC_PLUGIN_DIR . 'includes/class-product-meta.php';

    // Initialize classes
    NetSendo_WC_Admin_Settings::init();
    NetSendo_WC_Product_Meta::init();

    // Register hooks for order processing
    add_action('woocommerce_order_status_completed', 'netsendo_wc_handle_order_completed', 10, 1);
    add_action('woocommerce_order_status_processing', 'netsendo_wc_handle_order_completed', 10, 1);
    add_action('woocommerce_checkout_order_processed', 'netsendo_wc_handle_checkout', 10, 1);
    add_action('woocommerce_store_api_checkout_order_processed', 'netsendo_wc_handle_checkout', 10, 1);
    add_action('woocommerce_order_refunded', 'netsendo_wc_handle_refund', 10, 1);
    add_action('netsendo_wc_report', 'netsendo_wc_report', 10, 2);

    // Thank you page redirect hook
    add_action('woocommerce_thankyou', 'netsendo_wc_handle_thank_you_redirect', 5, 1);

    // Heartbeat and update notifications
    add_action('admin_init', 'netsendo_wc_maybe_send_heartbeat');
    add_action('admin_notices', 'netsendo_wc_show_update_notice');
}
add_action('plugins_loaded', 'netsendo_wc_init');

/**
 * Declare WooCommerce HPOS and Blocks compatibility
 */
add_action('before_woocommerce_init', function() {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

/**
 * Seconds after the checkout when an order that still needs payment is reported as unpaid.
 * Every order needs payment at the checkout itself.
 */
const NETSENDO_WC_UNPAID_DELAY = 1800;

/**
 * Seconds until a report that NetSendo did not take is sent again: 5 minutes, 1 hour, 6 hours,
 * 1 day and 2 days after the previous try. Then the plugin stops.
 */
const NETSENDO_WC_RETRY_DELAYS = [300, 3600, 21600, 86400, 172800];

/**
 * Handle paid order - report the sale, and refunds that could not be reported before
 *
 * @param int $order_id
 */
function netsendo_wc_handle_order_completed($order_id) {
    netsendo_wc_start_report($order_id, 'purchase');
    netsendo_wc_start_report($order_id, 'refund');
}

/**
 * Handle checkout - plan the report of an unpaid order
 *
 * @param int|WC_Order $order The classic checkout gives the ID, the block checkout the order
 */
function netsendo_wc_handle_checkout($order) {
    $order = wc_get_order(is_object($order) ? $order->get_id() : $order);

    if ($order && netsendo_wc_get_reports($order, 'pending')) {
        $order->update_meta_data('_netsendo_pending_attempts', 0);
        $order->save();
        netsendo_wc_schedule_report($order, 'pending', NETSENDO_WC_UNPAID_DELAY);
    }
}

/**
 * Handle refund
 *
 * @param int $order_id
 */
function netsendo_wc_handle_refund($order_id) {
    netsendo_wc_start_report($order_id, 'refund');
}

/**
 * Report something that has just happened, with all the tries ahead
 *
 * @param int $order_id
 * @param string $type 'purchase', 'pending' or 'refund'
 */
function netsendo_wc_start_report($order_id, $type) {
    $order = wc_get_order($order_id);

    if ($order && netsendo_wc_get_reports($order, $type)) {
        $order->update_meta_data("_netsendo_{$type}_attempts", 0);
        $order->save();
        netsendo_wc_report($order_id, $type);
    }
}

/**
 * Send NetSendo what it does not have yet. What it refuses is sent again later.
 *
 * @param int $order_id
 * @param string $type 'purchase', 'pending' or 'refund'
 */
function netsendo_wc_report($order_id, $type) {
    $order = wc_get_order($order_id);
    $reports = $order ? netsendo_wc_get_reports($order, $type) : [];
    if (!$reports || ($type === 'pending' && netsendo_wc_has_paid_since($order))) {
        return;
    }

    $api = new NetSendo_WC_API();
    $sent = $order->get_meta("_netsendo_{$type}_sent") ?: [];
    $failure = null;

    foreach ($reports as $key => $report) {
        $result = $api->send_order_event($report['event'], $report['data']);

        if ($result === true) {
            $sent[] = $key;
            /* translators: %s: what was sent, e.g. "Order (list 12)" */
            $order->add_order_note(sprintf(__('NetSendo: %s sent.', 'netsendo-woocommerce'), $report['name']));
        } else {
            /* translators: %1$s: what was not sent, e.g. "Order (list 12)", %2$s: reason */
            $failure = sprintf(__('NetSendo: %1$s not sent: %2$s.', 'netsendo-woocommerce'), $report['name'], sanitize_text_field($result));
        }
    }

    $order->update_meta_data("_netsendo_{$type}_sent", $sent);

    if ($failure !== null) {
        netsendo_wc_retry_report($order, $type, $failure);
    } elseif ($type === 'purchase') {
        $order->update_meta_data('_netsendo_purchase_processed', time());
    }

    $order->save();

    if ($type === 'purchase') {
        // One made while NetSendo did not know the order yet
        netsendo_wc_start_report($order_id, 'refund');
    }
}

/**
 * Whether the buyer has paid another order since this one. A changed cart makes a new order and
 * leaves the old one unpaid.
 *
 * @param WC_Order $order
 * @return bool
 */
function netsendo_wc_has_paid_since($order) {
    return (bool) wc_get_orders([
        'billing_email' => $order->get_billing_email(),
        'status' => wc_get_is_paid_statuses(),
        'date_created' => '>=' . $order->get_date_created()->getTimestamp(),
        'limit' => 1,
        'return' => 'ids',
    ]);
}

/**
 * Plan the next try of a refused report. The shop owner learns of it from the order notes.
 *
 * @param WC_Order $order
 * @param string $type
 * @param string $failure
 */
function netsendo_wc_retry_report($order, $type, $failure) {
    $attempt = (int) $order->get_meta("_netsendo_{$type}_attempts");
    $order->update_meta_data("_netsendo_{$type}_attempts", $attempt + 1);

    if ($attempt < count(NETSENDO_WC_RETRY_DELAYS)) {
        if ($attempt === 0) {
            $order->add_order_note($failure . ' ' . __('The plugin will try again.', 'netsendo-woocommerce'));
        }
        netsendo_wc_schedule_report($order, $type, NETSENDO_WC_RETRY_DELAYS[$attempt]);
        return;
    }

    $failure .= ' ' . __('The plugin has stopped trying.', 'netsendo-woocommerce');
    if ($type === 'purchase') {
        $failure .= ' ' . __('To send it again, correct the settings and set the order status to Processing or Completed once more.', 'netsendo-woocommerce');
    }
    $order->add_order_note($failure);
}

/**
 * Plan a report, in place of the one of this type that the order already waits for
 *
 * @param WC_Order $order
 * @param string $type
 * @param int $delay Seconds from now
 */
function netsendo_wc_schedule_report($order, $type, $delay) {
    $args = [$order->get_id(), $type];

    as_unschedule_all_actions('netsendo_wc_report', $args, 'netsendo');
    as_schedule_single_action(time() + $delay, 'netsendo_wc_report', $args, 'netsendo');
}

/**
 * What NetSendo should hear about an order and has not taken yet: the sale of a paid order and
 * the wait for payment of an unpaid one, once per list, and each refund of a sale it knows
 *
 * @param WC_Order $order
 * @param string $type 'purchase', 'pending' or 'refund'
 * @return array Reports by list ID or refund ID
 */
function netsendo_wc_get_reports($order, $type) {
    $reports = [];

    if ($type === 'refund') {
        if (!$order->get_meta('_netsendo_purchase_processed') && !$order->get_meta('_netsendo_purchase_sent')) {
            return [];
        }

        foreach ($order->get_refunds() as $refund) {
            // Goods put back in stock without paying anything back are a refund of zero
            if ((float) $refund->get_amount()) {
                $reports[$refund->get_id()] = [
                    'event' => 'order_refunded',
                    /* translators: %d: refund ID */
                    'name' => sprintf(__('Refund %d', 'netsendo-woocommerce'), $refund->get_id()),
                    'data' => [
                        'order_id' => $order->get_id(),
                        'refund_id' => $refund->get_id(),
                        'refund_total' => (string) $refund->get_amount(),
                        'shop_url' => home_url(),
                    ],
                ];
            }
        }
    } elseif ($order->get_billing_email()) {
        $paid = $type === 'purchase';
        if ($paid ? !$order->is_paid() || $order->get_meta('_netsendo_purchase_processed') : !$order->needs_payment()) {
            return [];
        }

        $data = netsendo_wc_get_order_data($order);
        $lists = netsendo_wc_get_order_lists($order, $type);
        if ($paid) {
            // The buyer leaves these, unless the order puts them there
            $data['unpaid_list_ids'] = array_values(array_diff(netsendo_wc_get_order_lists($order, 'pending'), $lists));
        }

        foreach ($lists as $list_id) {
            $reports[$list_id] = [
                'event' => $paid ? 'order_completed' : 'order_pending',
                /* translators: %d: list ID */
                'name' => sprintf($paid ? __('Order (list %d)', 'netsendo-woocommerce') : __('Unpaid order (list %d)', 'netsendo-woocommerce'), $list_id),
                'data' => ['list_id' => $list_id] + $data,
            ];
        }
    }

    return array_diff_key($reports, array_flip($order->get_meta("_netsendo_{$type}_sent") ?: []));
}

/**
 * Lists an order belongs to: those of its products, or the default one
 *
 * @param WC_Order $order
 * @param string $type 'purchase' or 'pending'
 * @return int[]
 */
function netsendo_wc_get_order_lists($order, $type) {
    $list_ids = [];

    foreach ($order->get_items() as $item) {
        $product_settings = netsendo_wc_get_product_settings($item->get_product_id());
        $list_ids[] = (int) ($product_settings[$type . '_list_id'] ?: NetSendo_WC_Admin_Settings::get_effective_list_id($type));
    }

    return array_values(array_unique(array_filter($list_ids)));
}

/**
 * What NetSendo is told about an order, whichever list it goes to
 *
 * @param WC_Order $order
 * @return array
 */
function netsendo_wc_get_order_data($order) {
    $product_ids = $names = [];
    foreach ($order->get_items() as $item) {
        $product_ids[] = $item->get_product_id();
        $names[] = $item->get_name();
    }
    $product_ids = array_unique($product_ids);

    $created = $order->get_date_created();

    // NetSendo takes at most 255 characters of a text
    return [
        'email' => $order->get_billing_email(),
        'first_name' => mb_substr($order->get_billing_first_name(), 0, 255),
        'last_name' => mb_substr($order->get_billing_last_name(), 0, 255),
        'order_id' => $order->get_id(),
        'order_total' => (string) $order->get_total(),
        'currency' => $order->get_currency(),
        // Not $created->date('c'): it gives the shop's local time with the offset of UTC
        'order_date' => $created ? gmdate('c', $created->getTimestamp()) : null,
        'product_id' => count($product_ids) === 1 ? $product_ids[0] : null,
        'product_name' => mb_substr(implode(', ', $names), 0, 255),
        'shop_url' => home_url(),
    ];
}

/**
 * Handle thank you page redirect
 *
 * @param int $order_id
 */
function netsendo_wc_handle_thank_you_redirect($order_id) {
    $order = wc_get_order($order_id);
    if (!$order) {
        return;
    }

    // Only redirect for completed/processing orders
    if (!in_array($order->get_status(), ['completed', 'processing'])) {
        return;
    }

    // Check if already redirected
    if ($order->get_meta('_netsendo_redirected')) {
        return;
    }

    $settings = NetSendo_WC_Admin_Settings::get_settings();
    $redirect_url = null;
    $first_product_id = null;

    // Check each product for custom redirect URL (first one wins)
    foreach ($order->get_items() as $item) {
        $product_id = $item->get_product_id();
        if (!$first_product_id) {
            $first_product_id = $product_id;
        }
        $product_settings = netsendo_wc_get_product_settings($product_id);

        if (!empty($product_settings['redirect_url'])) {
            $redirect_url = $product_settings['redirect_url'];
            break;
        }

        // Check for product-specific external page
        if (!empty($product_settings['external_page_id'])) {
            $api_url = $settings['api_url'] ?? '';
            $redirect_url = rtrim($api_url, '/') . '/p/' . $product_settings['external_page_id'];
            break;
        }
    }

    // Fall back to default redirect URL from settings
    if (!$redirect_url) {
        $redirect_url = NetSendo_WC_Admin_Settings::get_redirect_url();
    }

    if ($redirect_url) {
        // Add order data to URL for NetSendo external page processing
        $redirect_url = add_query_arg([
            'order_id' => $order_id,
            'order_key' => $order->get_order_key(),
            'email' => urlencode($order->get_billing_email()),
            'product_id' => $first_product_id,
            'source' => 'woocommerce',
        ], $redirect_url);

        // Mark as redirected
        $order->update_meta_data('_netsendo_redirected', time());
        $order->save();

        // Output JavaScript redirect
        ?>
        <script type="text/javascript">
            window.location.href = <?php echo json_encode(esc_url($redirect_url)); ?>;
        </script>
        <?php
        exit;
    }
}

/**
 * Get product-specific NetSendo settings
 *
 * @param int $product_id
 * @return array
 */
function netsendo_wc_get_product_settings($product_id) {
    $override = get_post_meta($product_id, '_netsendo_override_settings', true);

    if ($override !== 'yes') {
        return [
            'purchase_list_id' => '',
            'pending_list_id' => '',
            'external_page_id' => '',
            'redirect_url' => '',
        ];
    }

    return [
        'purchase_list_id' => get_post_meta($product_id, '_netsendo_purchase_list_id', true),
        'pending_list_id' => get_post_meta($product_id, '_netsendo_pending_list_id', true),
        'external_page_id' => get_post_meta($product_id, '_netsendo_external_page_id', true),
        'redirect_url' => get_post_meta($product_id, '_netsendo_redirect_url', true),
    ];
}

/**
 * Plugin activation hook
 */
function netsendo_wc_activate() {
    // Create default options
    if (!get_option('netsendo_wc_settings')) {
        update_option('netsendo_wc_settings', [
            'api_key' => '',
            'api_url' => '',
            'default_purchase_list_id' => '',
            'default_pending_list_id' => '',
            'default_redirect_url' => '',
        ]);
    }
}
register_activation_hook(__FILE__, 'netsendo_wc_activate');

/**
 * Add settings link to plugins page
 */
function netsendo_wc_plugin_action_links($links) {
    $settings_link = '<a href="' . admin_url('admin.php?page=netsendo-woocommerce') . '">' .
                     __('Settings', 'netsendo-woocommerce') . '</a>';
    array_unshift($links, $settings_link);
    return $links;
}
add_filter('plugin_action_links_' . NETSENDO_WC_PLUGIN_BASENAME, 'netsendo_wc_plugin_action_links');

// =============================================================================
// NETSENDO PIXEL TRACKING
// =============================================================================

/**
 * Check if WordPress plugin is handling Pixel
 *
 * @return bool
 */
function netsendo_wc_is_wordpress_plugin_handling_pixel() {
    // Check if WordPress plugin already loaded Pixel via constant
    if (defined('NETSENDO_PIXEL_LOADED') && NETSENDO_PIXEL_LOADED) {
        return true;
    }

    // Check if WordPress plugin is active and has Pixel enabled
    if (class_exists('NetSendo_WP_Admin_Settings')) {
        $wp_settings = NetSendo_WP_Admin_Settings::get_settings();
        if (!empty($wp_settings['enable_pixel']) && !empty($wp_settings['user_id'])) {
            return true;
        }
    }

    return false;
}

/**
 * Inject NetSendo Pixel script into WooCommerce pages
 * Only injects if WordPress plugin is NOT handling the Pixel
 */
function netsendo_wc_inject_pixel_script() {
    // Skip if WordPress plugin is handling the Pixel (collision detection)
    if (netsendo_wc_is_wordpress_plugin_handling_pixel()) {
        return;
    }

    $settings = NetSendo_WC_Admin_Settings::get_settings();
    $api_url = isset($settings['api_url']) ? rtrim($settings['api_url'], '/') : '';
    $user_id = $settings['user_id'] ?? '';

    // Only inject if properly configured
    if (empty($user_id) || empty($api_url)) {
        return;
    }

    ?>
    <!-- NetSendo Pixel -->
    <script>
    (function(n,e,t,s,d,o){n.NetSendo=n.NetSendo||[];
    n.NetSendo.push(['init',{userId:<?php echo (int)$user_id; ?>,apiUrl:'<?php echo esc_js($api_url); ?>/t/pixel'}]);
    var a=e.createElement(t);a.async=1;a.src='<?php echo esc_js($api_url); ?>/t/pixel/<?php echo (int)$user_id; ?>';
    var m=e.getElementsByTagName(t)[0];m.parentNode.insertBefore(a,m);
    })(window,document,'script');
    </script>
    <!-- End NetSendo Pixel -->
    <?php
}
add_action('wp_head', 'netsendo_wc_inject_pixel_script', 1);

/**
 * Track product views
 */
function netsendo_wc_track_product_view() {
    if (!is_product()) {
        return;
    }

    global $product;
    if (!$product) {
        return;
    }

    $categories = wp_get_post_terms($product->get_id(), 'product_cat', ['fields' => 'names']);
    $category_string = is_array($categories) ? implode(', ', $categories) : '';

    ?>
    <script>
    if (typeof NetSendo !== 'undefined') {
        NetSendo.push(['track', 'product_view', {
            product_id: '<?php echo esc_js($product->get_id()); ?>',
            product_name: '<?php echo esc_js($product->get_name()); ?>',
            product_price: <?php echo (float)$product->get_price(); ?>,
            product_category: '<?php echo esc_js($category_string); ?>'
        }]);
    }
    </script>
    <?php
}
add_action('woocommerce_after_single_product', 'netsendo_wc_track_product_view');

/**
 * Track add to cart events (AJAX)
 */
function netsendo_wc_track_add_to_cart_script() {
    if (!is_woocommerce() && !is_cart() && !is_checkout()) {
        return;
    }

    ?>
    <script>
    jQuery(function($) {
        // Track AJAX add to cart
        $(document.body).on('added_to_cart', function(event, fragments, cart_hash, $button) {
            if (typeof NetSendo === 'undefined') return;

            var productId = $button.data('product_id');
            var productName = $button.closest('.product').find('.woocommerce-loop-product__title, .product_title').first().text() || '';
            var productPrice = $button.closest('.product').find('.price .woocommerce-Price-amount').first().text() || '';

            NetSendo.push(['track', 'add_to_cart', {
                product_id: String(productId),
                product_name: productName.trim(),
                product_price: parseFloat(productPrice.replace(/[^0-9.,]/g, '').replace(',', '.')) || 0
            }]);
        });

        // Track remove from cart
        $(document.body).on('removed_from_cart', function(event, fragments, cart_hash, $button) {
            if (typeof NetSendo === 'undefined') return;

            var productName = $button.closest('tr').find('.product-name a').first().text() || '';

            NetSendo.push(['track', 'remove_from_cart', {
                product_name: productName.trim()
            }]);
        });
    });
    </script>
    <?php
}
add_action('wp_footer', 'netsendo_wc_track_add_to_cart_script');

/**
 * Track single product add to cart (non-AJAX)
 */
function netsendo_wc_track_single_add_to_cart($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data) {
    if (wp_doing_ajax()) {
        return; // Already handled by AJAX tracking
    }

    $product = wc_get_product($product_id);
    if (!$product) {
        return;
    }

    // Store in session to track on next page load
    WC()->session->set('netsendo_track_add_to_cart', [
        'product_id' => $product_id,
        'product_name' => $product->get_name(),
        'product_price' => $product->get_price(),
        'quantity' => $quantity,
    ]);
}
add_action('woocommerce_add_to_cart', 'netsendo_wc_track_single_add_to_cart', 10, 6);

/**
 * Output tracking for non-AJAX add to cart from session
 */
function netsendo_wc_output_session_tracking() {
    if (!WC()->session) {
        return;
    }

    $track_data = WC()->session->get('netsendo_track_add_to_cart');
    if ($track_data) {
        WC()->session->set('netsendo_track_add_to_cart', null);
        ?>
        <script>
        if (typeof NetSendo !== 'undefined') {
            NetSendo.push(['track', 'add_to_cart', {
                product_id: '<?php echo esc_js($track_data['product_id']); ?>',
                product_name: '<?php echo esc_js($track_data['product_name']); ?>',
                product_price: <?php echo (float)$track_data['product_price']; ?>
            }]);
        }
        </script>
        <?php
    }
}
add_action('wp_footer', 'netsendo_wc_output_session_tracking');

/**
 * Track checkout page view
 */
function netsendo_wc_track_checkout() {
    if (!is_checkout()) {
        return;
    }

    $cart = WC()->cart;
    if (!$cart) {
        return;
    }

    $cart_total = $cart->get_cart_contents_total();

    ?>
    <script>
    if (typeof NetSendo !== 'undefined') {
        NetSendo.push(['track', 'checkout_started', {
            cart_value: <?php echo (float)$cart_total; ?>,
            product_currency: '<?php echo esc_js(get_woocommerce_currency()); ?>'
        }]);
    }
    </script>
    <?php
}
add_action('woocommerce_before_checkout_form', 'netsendo_wc_track_checkout');

/**
 * Identify user on checkout (when email is entered)
 */
function netsendo_wc_identify_on_checkout() {
    if (!is_checkout()) {
        return;
    }

    ?>
    <script>
    jQuery(function($) {
        var identifyTimeout;
        $('#billing_email').on('change blur', function() {
            var email = $(this).val();
            if (!email || !email.includes('@')) return;

            clearTimeout(identifyTimeout);
            identifyTimeout = setTimeout(function() {
                if (typeof NetSendo !== 'undefined') {
                    NetSendo.push(['identify', { email: email }]);
                }
            }, 500);
        });
    });
    </script>
    <?php
}
add_action('woocommerce_after_checkout_form', 'netsendo_wc_identify_on_checkout');

/**
 * Track successful purchase
 */
function netsendo_wc_track_purchase($order_id) {
    $order = wc_get_order($order_id);
    if (!$order) {
        return;
    }

    $products = [];
    foreach ($order->get_items() as $item) {
        $products[] = [
            'id' => $item->get_product_id(),
            'name' => $item->get_name(),
            'price' => $order->get_item_total($item, false, true),
            'quantity' => $item->get_quantity(),
        ];
    }

    ?>
    <script>
    if (typeof NetSendo !== 'undefined') {
        NetSendo.push(['track', 'purchase', {
            order_id: '<?php echo esc_js($order_id); ?>',
            cart_value: <?php echo (float)$order->get_total(); ?>,
            product_currency: '<?php echo esc_js($order->get_currency()); ?>',
            custom_data: <?php echo json_encode(['products' => $products]); ?>
        }]);

        // Also identify the customer
        NetSendo.push(['identify', {
            email: '<?php echo esc_js($order->get_billing_email()); ?>'
        }]);
    }
    </script>
    <?php
}
add_action('woocommerce_thankyou', 'netsendo_wc_track_purchase', 10, 1);

// =============================================================================
// HEARTBEAT AND UPDATE NOTIFICATIONS
// =============================================================================

/**
 * Check if we should send heartbeat and send if needed
 */
function netsendo_wc_maybe_send_heartbeat() {
    $last_heartbeat = get_option('netsendo_wc_last_heartbeat', 0);
    // Send heartbeat once per day
    if (time() - $last_heartbeat > 86400) {
        netsendo_wc_send_heartbeat();
        update_option('netsendo_wc_last_heartbeat', time());
    }
}

/**
 * Send heartbeat to NetSendo API
 */
function netsendo_wc_send_heartbeat() {
    $settings = NetSendo_WC_Admin_Settings::get_settings();
    if (empty($settings['api_key']) || empty($settings['api_url'])) {
        return;
    }

    $response = wp_remote_post(
        rtrim($settings['api_url'], '/') . '/api/v1/plugin/heartbeat',
        [
            'headers' => [
                'Authorization' => 'Bearer ' . $settings['api_key'],
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => json_encode([
                'plugin_type' => 'woocommerce',
                'site_url' => home_url(),
                'site_name' => get_bloginfo('name'),
                'plugin_version' => NETSENDO_WC_VERSION,
                'wp_version' => get_bloginfo('version'),
                'wc_version' => defined('WC_VERSION') ? WC_VERSION : null,
                'php_version' => phpversion(),
            ]),
            'timeout' => 10,
        ]
    );

    if (!is_wp_error($response)) {
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!empty($body['update_available']) && !empty($body['latest_version'])) {
            update_option('netsendo_wc_update_available', [
                'version' => $body['latest_version'],
                'download_url' => $body['download_url'] ?? '',
                'checked_at' => time(),
            ]);
        } else {
            delete_option('netsendo_wc_update_available');
        }
    }
}

/**
 * Show update notice in admin
 */
function netsendo_wc_show_update_notice() {
    $update = get_option('netsendo_wc_update_available');
    if (!$update) {
        return;
    }

    // Refresh if older than 24 hours
    if (time() - ($update['checked_at'] ?? 0) > 86400) {
        netsendo_wc_send_heartbeat();
        $update = get_option('netsendo_wc_update_available');
        if (!$update) {
            return;
        }
    }

    $settings = NetSendo_WC_Admin_Settings::get_settings();
    $panel_url = !empty($settings['api_url'])
        ? rtrim($settings['api_url'], '/') . '/marketplace/woocommerce'
        : '#';
    ?>
    <div class="notice notice-warning is-dismissible">
        <p>
            <strong>NetSendo for WooCommerce:</strong>
            <?php printf(
                /* translators: %1$s: new version number, %2$s: link to download */
                __('Dostępna jest nowa wersja wtyczki (v%1$s). <a href="%2$s" target="_blank">Pobierz aktualizację</a> z panelu NetSendo.', 'netsendo-woocommerce'),
                esc_html($update['version']),
                esc_url($panel_url)
            ); ?>
        </p>
    </div>
    <?php
}
