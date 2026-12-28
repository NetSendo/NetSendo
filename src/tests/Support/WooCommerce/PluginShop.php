<?php

namespace Tests\Support\WooCommerce;

use Closure;
use RuntimeException;

/**
 * A shop with the NetSendo for WooCommerce plugin from public/plugins, so that what the plugin
 * sends meets the application as it is. See shop.php for the WordPress side.
 */
class PluginShop
{
    /** @var list<array{url: string, headers: array<string, string>, body: string}> requests of the plugin */
    public array $requests = [];

    /** @var array<int, array<string, mixed>> what the plugin keeps with each order */
    public array $meta = [];

    /** @var array<int, list<string>> order notes, which the shop owner reads */
    public array $notes = [];

    /** @var list<array{delay: int, hook: string, args: array}> tasks still waiting in the shop */
    public array $tasks = [];

    /** @var array<int, array<string, mixed>> */
    private array $orders = [];

    /** @var list<array{string, ?int, mixed}> */
    private array $events = [];

    /** @var array<int, array<string, string>> */
    private array $productMeta = [];

    /**
     * @param array<string, mixed> $settings the plugin's settings screen
     * @param Closure(array{url: string, headers: array<string, string>, body: string}): array{status: int, body: string}|array{error: string} $server
     */
    public function __construct(
        private array $settings,
        private Closure $server,
        private string $url = 'https://shop.example',
        private ?string $plugin = null,
    ) {
    }

    /** @param array<int, string|list<string>> $items names by product id; several for variants of one product */
    public function order(int $id, array $items = [12 => 'Course'], array $overrides = []): static
    {
        $lines = [];
        foreach ($items as $productId => $names) {
            foreach ((array) $names as $name) {
                $lines[] = ['product_id' => $productId, 'name' => $name];
            }
        }

        $this->orders[$id] = $overrides + [
            'id' => $id,
            'status' => 'pending',
            'items' => $lines,
            'total' => '199.00',
            'currency' => 'PLN',
            'created' => now()->toIso8601String(),
            'email' => 'anna@example.com',
            'first_name' => 'Anna',
            'last_name' => 'Nowak',
        ];

        return $this;
    }

    /** The product's own lists, set on its NetSendo tab. */
    public function product(int $id, array $lists): static
    {
        $this->productMeta[$id] = ['_netsendo_override_settings' => 'yes'];
        foreach ($lists as $kind => $listId) {
            $this->productMeta[$id]["_netsendo_{$kind}_list_id"] = (string) $listId;
        }

        return $this;
    }

    public function happens(string $event, ?int $orderId = null, mixed $value = null): static
    {
        $this->events[] = [$event, $orderId, $value];

        return $this;
    }

    /** Run the plugin through all of it, in order. */
    public function run(): static
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/shop.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        [$in, $out, $errors] = $pipes;

        $this->tell($in, [
            'plugin' => $this->plugin ?? public_path('plugins/woocommerce/netsendo-woocommerce/netsendo-woocommerce.php'),
            'url' => $this->url,
            'options' => ['netsendo_wc_settings' => $this->settings],
            'product_meta' => $this->productMeta,
            'orders' => $this->orders,
            'events' => $this->events,
        ]);

        $end = null;
        while ($end === null && ($line = fgets($out)) !== false) {
            $said = json_decode($line, true) ?? throw new RuntimeException("The shop said: {$line}");
            if (isset($said['request'])) {
                $this->requests[] = $said['request'];
                $this->tell($in, ($this->server)($said['request']));
            } else {
                $end = $said['done'];
            }
        }

        $failure = stream_get_contents($errors);
        proc_close($process);
        if ($end === null || $failure !== '') {
            throw new RuntimeException("The plugin failed in the shop: {$failure}");
        }

        ['meta' => $this->meta, 'notes' => $this->notes, 'tasks' => $this->tasks] = $end;

        return $this;
    }

    /** @param resource $in */
    private function tell($in, array $line): void
    {
        fwrite($in, json_encode($line, JSON_THROW_ON_ERROR) . "\n");
    }
}
