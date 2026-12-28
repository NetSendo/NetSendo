<?php

/**
 * A WordPress shop reduced to what the NetSendo for WooCommerce plugin calls. It runs in a
 * process of its own, because WordPress and Laravel both define __(). PluginShop starts it.
 *
 * Reads the shop and what happens in it as one line of JSON, then runs the real plugin. Every
 * HTTP request of the plugin goes out as a line of JSON and its answer is read back; the last
 * line says what the shop holds in the end.
 */

define('ABSPATH', __DIR__);

$shop = json_decode(fgets(STDIN), true);
$hooks = $tasks = $meta = [];

function say(array $line): void
{
    fwrite(STDOUT, json_encode($line) . "\n");
}

// ==================== WordPress ====================

function add_action($hook, $callback, $priority = 10, $args = 1)
{
    $GLOBALS['hooks'][$hook][$priority][] = [$callback, $args];
}

function add_filter($hook, $callback, $priority = 10, $args = 1)
{
    add_action($hook, $callback, $priority, $args);
}

function do_action($hook, ...$values)
{
    $callbacks = $GLOBALS['hooks'][$hook] ?? [];
    ksort($callbacks);
    foreach (array_merge(...array_values($callbacks)) as [$callback, $args]) {
        $callback(...array_slice($values, 0, $args));
    }
}

class WP_Error
{
    public function __construct(private string $message)
    {
    }

    public function get_error_message()
    {
        return $this->message;
    }
}

function wp_remote_post($url, $args = [])
{
    say(['request' => ['url' => $url, 'headers' => $args['headers'] ?? [], 'body' => $args['body'] ?? '']]);
    $answer = json_decode(fgets(STDIN), true);

    return isset($answer['error']) ? new WP_Error($answer['error']) : $answer;
}

function is_wp_error($thing) { return $thing instanceof WP_Error; }
function wp_remote_retrieve_response_code($response) { return $response['status']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function wp_json_encode($data) { return json_encode($data); }
function get_option($name, $default = false) { return $GLOBALS['shop']['options'][$name] ?? $default; }
function get_post_meta($id, $key, $single) { return $GLOBALS['shop']['product_meta'][$id][$key] ?? ''; }
function home_url() { return $GLOBALS['shop']['url']; }
function plugin_dir_path($file) { return dirname($file) . '/'; }
function plugin_dir_url($file) { return 'https://shop.example/plugin/'; }
function plugin_basename($file) { return basename($file); }
function register_activation_hook($file, $callback) {}
function load_plugin_textdomain($domain, $deprecated, $path) {}
function sanitize_text_field($text) { return trim(strip_tags($text)); }
function __($text, $domain = 'default') { return $text; }

// ==================== WooCommerce ====================

class WooCommerce
{
}

class WC_DateTime extends DateTime
{
}

class WC_Order_Item_Product
{
    public function __construct(private array $item)
    {
    }

    public function get_product_id() { return $this->item['product_id']; }
    public function get_name() { return $this->item['name']; }
}

class WC_Order_Refund
{
    public function __construct(private array $refund)
    {
    }

    public function get_id() { return $this->refund['id']; }
    public function get_amount() { return $this->refund['amount']; }
}

/** Like the real one, a changed order is stored only by save(). */
class WC_Order
{
    private array $meta;

    public function __construct(private array $order)
    {
        $this->meta = $GLOBALS['meta'][$order['id']] ?? [];
    }

    public function get_id() { return $this->order['id']; }
    public function get_status() { return $GLOBALS['shop']['orders'][$this->order['id']]['status']; }
    public function is_paid() { return in_array($this->get_status(), wc_get_is_paid_statuses(), true); }
    public function needs_payment() { return in_array($this->get_status(), ['pending', 'failed'], true); }
    public function get_items() { return array_map(fn ($item) => new WC_Order_Item_Product($item), $this->order['items']); }
    public function get_total() { return $this->order['total']; }
    public function get_refunds() { return array_map(fn ($refund) => new WC_Order_Refund($refund), $GLOBALS['shop']['orders'][$this->order['id']]['refunds'] ?? []); }
    public function get_currency() { return $this->order['currency']; }
    public function get_date_created() { return new WC_DateTime($this->order['created']); }
    public function get_billing_email() { return $this->order['email']; }
    public function get_billing_first_name() { return $this->order['first_name']; }
    public function get_billing_last_name() { return $this->order['last_name']; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function add_order_note($note) { $GLOBALS['shop']['orders'][$this->order['id']]['notes'][] = $note; }
    public function save() { $GLOBALS['meta'][$this->order['id']] = $this->meta; }
}

function wc_get_order($id)
{
    $order = $GLOBALS['shop']['orders'][$id] ?? null;

    return $order ? new WC_Order($order) : false;
}

/** Takes the filters the plugin uses, and no others. */
function wc_get_orders($args)
{
    $since = (int) ltrim($args['date_created'], '>=');

    return array_values(array_map(fn ($order) => $order['id'], array_filter($GLOBALS['shop']['orders'], fn ($order) => $order['email'] === $args['billing_email']
        && in_array($order['status'], $args['status'], true)
        && strtotime($order['created']) >= $since)));
}

function wc_get_is_paid_statuses() { return ['processing', 'completed']; }

function as_schedule_single_action($timestamp, $hook, $args = [], $group = '')
{
    $GLOBALS['tasks'][] = ['delay' => $timestamp - time(), 'hook' => $hook, 'args' => $args];

    return count($GLOBALS['tasks']);
}

function as_unschedule_all_actions($hook, $args = [], $group = '')
{
    $GLOBALS['tasks'] = array_values(array_filter(
        $GLOBALS['tasks'],
        fn ($task) => [$task['hook'], $task['args']] !== [$hook, $args]
    ));
}

// ==================== What happens in the shop ====================

foreach ($shop['orders'] as $id => $order) {
    $meta[$id] = $order['meta'] ?? [];
}

require $shop['plugin'];
do_action('plugins_loaded');

foreach ($shop['events'] as [$event, $id, $value]) {
    switch ($event) {
        case 'checkout':
            do_action('woocommerce_checkout_order_processed', $id, [], wc_get_order($id));
            break;
        case 'block_checkout':
            do_action('woocommerce_store_api_checkout_order_processed', wc_get_order($id));
            break;
        case 'status':
            $shop['orders'][$id]['status'] = $value;
            do_action("woocommerce_order_status_{$value}", $id);
            break;
        case 'refund':
            $shop['orders'][$id]['refunds'][] = $value;
            do_action('woocommerce_order_refunded', $id, $value['id']);
            break;
        case 'run_tasks': // the ones waiting now, not those they add
            [$due, $tasks] = [$tasks, []];
            foreach ($due as $task) {
                do_action($task['hook'], ...$task['args']);
            }
            break;
    }
}

say(['done' => [
    'meta' => $meta,
    'notes' => array_map(fn ($order) => $order['notes'] ?? [], $shop['orders']),
    'tasks' => $tasks,
]]);
