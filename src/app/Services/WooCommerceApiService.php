<?php

namespace App\Services;

use App\Models\WooCommerceSettings;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class WooCommerceApiService
{
    /** How many redirects within one shop are followed before the address counts as wrong */
    protected const MAX_REDIRECTS = 3;

    protected WooCommerceSettings $settings;
    protected int $timeout = 30;

    public function __construct(WooCommerceSettings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Create instance from user ID
     * @param int $userId User ID
     * @param int|null $storeId Optional specific store ID, otherwise uses default
     */
    public static function forUser(int $userId, ?int $storeId = null): ?self
    {
        if ($storeId) {
            $settings = WooCommerceSettings::getByIdForUser($storeId, $userId);
        } else {
            $settings = WooCommerceSettings::getDefaultForUser($userId);
        }

        if (!$settings || !$settings->isConnected()) {
            return null;
        }

        return new self($settings);
    }

    /**
     * Get the store ID
     */
    public function getStoreId(): int
    {
        return $this->settings->id;
    }

    /**
     * Test connection to WooCommerce API
     *
     * Asks for what the integration is for: the list of products. The index of the API, which
     * this used to ask for, is public: WooCommerce gives it to anyone, with or without a key,
     * so it said nothing about the key. A shop with no products passes; a key the shop does
     * not accept does not.
     *
     * @return array{success: true, store_info: array}|array{success: false, reason: string, error: string, transient: bool}
     */
    public function testConnection(): array
    {
        try {
            $this->makeRequest('products', ['per_page' => 1, '_fields' => 'id']);
        } catch (WooCommerceApiException $e) {
            Log::warning('WooCommerce connection test failed', [
                'store_id' => $this->settings->id,
                'store_url' => $this->settings->store_url,
                'reason' => $e->reason,
                'shop_status' => $e->shopStatus,
                'shop_code' => $e->shopCode,
            ]);

            return [
                'success' => false,
                'reason' => $e->reason,
                'error' => $e->userMessage(),
                'transient' => $e->isTransient(),
            ];
        }

        return [
            'success' => true,
            'store_info' => $this->getStoreInfo(),
        ];
    }

    /**
     * Get store information
     *
     * The status report of the shop needs more rights than reading products (manage_woocommerce),
     * so a key that reads products may be refused here: the shop is then described by its address.
     */
    public function getStoreInfo(): array
    {
        try {
            $systemStatus = $this->makeRequest('system_status');

            return [
                'name' => $systemStatus['environment']['site_url'] ?? $this->settings->store_url,
                'currency' => $systemStatus['settings']['currency'] ?? 'PLN',
                'currency_symbol' => $systemStatus['settings']['currency_symbol'] ?? 'zł',
                'wc_version' => $systemStatus['environment']['version'] ?? null,
                'wp_version' => $systemStatus['environment']['wp_version'] ?? null,
            ];
        } catch (\Exception $e) {
            return [
                'name' => $this->settings->store_url,
                'currency' => 'PLN',
                'currency_symbol' => 'zł',
            ];
        }
    }

    /**
     * Fetch products from WooCommerce
     */
    public function getProducts(int $page = 1, int $perPage = 20, array $params = []): array
    {
        $result = $this->getProductsWithMeta($page, $perPage, $params);
        return $result['products'];
    }

    /**
     * Fetch products from WooCommerce with pagination metadata
     */
    public function getProductsWithMeta(int $page = 1, int $perPage = 20, array $params = []): array
    {
        $cacheKey = $this->cacheKey("products_meta_{$page}_{$perPage}_" . md5(json_encode($params)));

        return Cache::remember($cacheKey, 300, function () use ($page, $perPage, $params) {
            $queryParams = array_merge([
                'page' => $page,
                'per_page' => min($perPage, 100),
                'status' => 'publish',
                'orderby' => 'date',
                'order' => 'desc',
            ], $params);

            $result = $this->makeRequestWithHeaders('products', $queryParams);

            return [
                'products' => $result['data'],
                'total' => $result['headers']['total'],
                'total_pages' => $result['headers']['total_pages'],
            ];
        });
    }

    /**
     * Search products
     */
    public function searchProducts(string $query, int $limit = 20): array
    {
        $result = $this->searchProductsWithMeta($query, 1, $limit);
        return $result['products'];
    }

    /**
     * Search products with pagination metadata
     */
    public function searchProductsWithMeta(string $query, int $page = 1, int $perPage = 20): array
    {
        $result = $this->makeRequestWithHeaders('products', [
            'search' => $query,
            'page' => $page,
            'per_page' => min($perPage, 100),
            'status' => 'publish',
        ]);

        return [
            'products' => $result['data'],
            'total' => $result['headers']['total'],
            'total_pages' => $result['headers']['total_pages'],
        ];
    }

    /**
     * Get single product by ID
     */
    public function getProduct(int $productId): ?array
    {
        $cacheKey = $this->cacheKey("product_{$productId}");

        return Cache::remember($cacheKey, 600, function () use ($productId) {
            try {
                return $this->makeRequest("products/{$productId}");
            } catch (WooCommerceApiException $e) {
                // Only the shop saying "no such product" means there is none. A refused key or
                // a shop that is down is not a missing product
                if ($e->isMissingResource()) {
                    return null;
                }

                throw $e;
            }
        });
    }

    /**
     * Get products by IDs
     */
    public function getProductsByIds(array $productIds): array
    {
        if (empty($productIds)) {
            return [];
        }

        return $this->makeRequest('products', [
            'include' => implode(',', $productIds),
            'per_page' => count($productIds),
        ]);
    }

    /**
     * Get product categories
     */
    public function getCategories(int $perPage = 100): array
    {
        $cacheKey = $this->cacheKey('categories');

        return Cache::remember($cacheKey, 3600, function () use ($perPage) {
            return $this->makeRequest('products/categories', [
                'per_page' => $perPage,
                'hide_empty' => true,
            ]);
        });
    }

    /**
     * Make authenticated request to WooCommerce API
     */
    protected function makeRequest(string $endpoint, array $params = []): array
    {
        $result = $this->makeRequestWithHeaders($endpoint, $params);
        return $result['data'];
    }

    /**
     * Make authenticated request to WooCommerce API and return with headers
     *
     * @throws WooCommerceApiException whenever the shop did not answer with data
     */
    protected function makeRequestWithHeaders(string $endpoint, array $params = []): array
    {
        // Validate credentials are available
        $consumerKey = $this->settings->consumer_key;
        $consumerSecret = $this->settings->consumer_secret;

        if (empty($consumerKey) || empty($consumerSecret)) {
            Log::error('WooCommerce API: Missing credentials', [
                'store_id' => $this->settings->id,
                'store_url' => $this->settings->store_url,
                'has_consumer_key' => !empty($consumerKey),
                'has_consumer_secret' => !empty($consumerSecret),
            ]);
            throw new WooCommerceApiException(WooCommerceApiException::MISSING_CREDENTIALS);
        }

        $url = $this->settings->getApiUrl() . '/' . ltrim($endpoint, '/');
        if (!empty($params)) {
            $url .= '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        }

        try {
            $response = $this->send($url, $consumerKey, $consumerSecret);

            if (!$response->successful()) {
                throw $this->refusal($response);
            }

            $data = $response->json();

            // A page where data was expected: a maintenance screen, a login wall, the output
            // of another plugin in front of the JSON
            if (!is_array($data)) {
                throw new WooCommerceApiException(WooCommerceApiException::INVALID_RESPONSE, $response->status());
            }
        } catch (WooCommerceApiException $e) {
            Log::warning('WooCommerce API request failed', [
                'store_id' => $this->settings->id,
                'store_url' => $this->settings->store_url,
                'endpoint' => $endpoint,
                'reason' => $e->reason,
                'status' => $e->shopStatus,
                'code' => $e->shopCode,
                'redirect_target' => $e->redirectTarget,
            ]);

            throw $e;
        }

        return [
            'data' => $data,
            'headers' => [
                'total' => (int) $response->header('X-WP-Total'),
                'total_pages' => (int) $response->header('X-WP-TotalPages'),
            ],
        ];
    }

    /**
     * Send the request with the key of the shop, following redirects by hand.
     *
     * The HTTP client drops the Authorization header whenever a redirect changes the host, and
     * rightly so. But a shop saved as "www.example.com" whose server sends everything to
     * "example.com" (or the other way round) then answers a request that carries no key:
     * WooCommerce takes it for an anonymous one and refuses to list products, although the key
     * is right. So a redirect that stays within the shop is followed with the key, and one that
     * leaves it is not followed at all.
     */
    protected function send(string $url, string $consumerKey, string $consumerSecret): Response
    {
        for ($hop = 0; ; $hop++) {
            try {
                $response = Http::withBasicAuth($consumerKey, $consumerSecret)
                    ->timeout($this->timeout)
                    ->withoutRedirecting()
                    ->get($url);
            } catch (ConnectionException $e) {
                // The message of the client holds the full address of the request: only its kind is kept
                throw new WooCommerceApiException(
                    preg_match('/cURL error 28\b|timed? ?out/i', $e->getMessage()) === 1
                        ? WooCommerceApiException::TIMEOUT
                        : WooCommerceApiException::UNREACHABLE
                );
            } catch (GuzzleException|\InvalidArgumentException $e) {
                // An address that cannot be asked at all
                throw new WooCommerceApiException(WooCommerceApiException::UNREACHABLE);
            }

            $location = $response->header('Location');

            if (!in_array($response->status(), [301, 302, 303, 307, 308], true) || $location === '') {
                return $response;
            }

            $target = $this->resolveRedirect($url, $location);

            if ($target === null || $hop >= self::MAX_REDIRECTS || !$this->isSameShop($url, $target)) {
                throw new WooCommerceApiException(
                    WooCommerceApiException::REDIRECTED,
                    redirectTarget: $this->origin($target ?? $url),
                );
            }

            $url = $target;
        }
    }

    /**
     * Where a Location header points, as a full address
     */
    protected function resolveRedirect(string $from, string $location): ?string
    {
        try {
            $target = UriResolver::resolve(new Uri($from), new Uri($location));
        } catch (\Throwable $e) {
            return null;
        }

        return $target->getHost() === '' ? null : (string) $target;
    }

    /**
     * Whether a redirect stays within the shop: the same host give or take a leading "www.",
     * the same port, and never from an encrypted address to a plain one
     */
    protected function isSameShop(string $from, string $to): bool
    {
        $from = new Uri($from);
        $to = new Uri($to);

        $host = fn (Uri $uri) => preg_replace('/^www\./', '', strtolower($uri->getHost()));

        if ($host($from) !== $host($to)) {
            return false;
        }

        if ($to->getScheme() !== 'https' && $to->getScheme() !== $from->getScheme()) {
            return false;
        }

        return $from->getPort() === $to->getPort();
    }

    /**
     * The scheme and host of an address: enough to name a site, nothing of the request
     */
    protected function origin(string $url): string
    {
        $uri = new Uri($url);

        return $uri->getScheme() . '://' . $uri->getHost() . ($uri->getPort() ? ':' . $uri->getPort() : '');
    }

    /**
     * Why the shop did not answer with data, from its status and its error code.
     *
     * WooCommerce refuses the list of products with one and the same sentence ("Sorry, you
     * cannot list resources") in two different cases, told apart only by the status: 401 when
     * it saw no key it knows (the request was anonymous), 403 when it knows the key but the
     * user behind it may not read products.
     */
    protected function refusal(Response $response): WooCommerceApiException
    {
        $status = $response->status();
        $body = $response->json();
        $code = is_array($body) && is_string($body['code'] ?? null) && preg_match('/^[a-z0-9_\-]{1,64}$/i', $body['code']) === 1
            ? $body['code']
            : null;

        $reason = match (true) {
            // Not an answer of WordPress at all: something in front of it refused
            in_array($status, [401, 403], true) && $code === null => WooCommerceApiException::BLOCKED,
            $status === 401 && $code === 'woocommerce_rest_authentication_error' => WooCommerceApiException::KEY_REJECTED,
            $status === 401 => WooCommerceApiException::NOT_AUTHENTICATED,
            $status === 403 => WooCommerceApiException::NO_PERMISSION,
            $status === 404 && ($code === null || $code === 'rest_no_route') => WooCommerceApiException::NOT_FOUND,
            default => WooCommerceApiException::SHOP_ERROR,
        };

        return new WooCommerceApiException($reason, $status, $code);
    }

    /**
     * A cache key of this shop.
     *
     * It carries the address and the key the answer was read with: once either is changed,
     * nothing read from the previous shop or with the previous key is served.
     */
    protected function cacheKey(string $name): string
    {
        $fingerprint = substr(sha1($this->settings->store_url . '|' . $this->settings->consumer_key), 0, 12);

        return "wc_{$this->settings->id}_{$fingerprint}_{$name}";
    }

    /**
     * Format product data for template builder
     */
    public function formatProductForTemplate(array $product): array
    {
        $image = $product['images'][0]['src'] ?? null;
        $regularPrice = (float) ($product['regular_price'] ?? 0);
        $salePrice = (float) ($product['sale_price'] ?? 0);
        $isVariable = ($product['type'] ?? 'simple') === 'variable';

        $formatted = [
            'id' => $product['id'],
            'sku' => $product['sku'] ?? '',
            'name' => $product['name'],
            'description' => strip_tags($product['short_description'] ?? $product['description'] ?? ''),
            'price' => $salePrice > 0 ? $salePrice : $regularPrice,
            'regular_price' => $regularPrice,
            'sale_price' => $salePrice > 0 ? $salePrice : null,
            'currency' => $this->settings->store_info['currency'] ?? 'PLN',
            'image' => $image,
            'url' => $product['permalink'] ?? '',
            'in_stock' => $product['in_stock'] ?? true,
            'categories' => array_map(fn($cat) => $cat['name'], $product['categories'] ?? []),
            'type' => $product['type'] ?? 'simple',
            'has_variations' => $isVariable,
        ];

        // Add variation-specific data for variable products
        if ($isVariable) {
            $variations = $product['variations'] ?? [];
            $formatted['variations_count'] = count($variations);
            $formatted['attributes'] = $product['attributes'] ?? [];

            // Calculate price range from variation prices if available
            if (!empty($product['price'])) {
                // WooCommerce returns price as the minimum price for variable products
                $minPrice = (float) ($product['price'] ?? 0);
                $maxPrice = (float) ($product['price'] ?? 0);

                // Try to get actual range from price_html or calculate
                if (isset($product['variations']) && is_array($product['variations'])) {
                    $prices = array_filter(array_map(fn($v) => (float) ($v['price'] ?? 0), $product['variations']));
                    if (!empty($prices)) {
                        $minPrice = min($prices);
                        $maxPrice = max($prices);
                    }
                }

                $formatted['price_range'] = [
                    'min' => $minPrice,
                    'max' => $maxPrice,
                ];
            }
        }

        return $formatted;
    }

    /**
     * Get variations for a variable product
     */
    public function getProductVariations(int $productId, int $perPage = 100): array
    {
        $cacheKey = $this->cacheKey("variations_{$productId}");

        return Cache::remember($cacheKey, 600, function () use ($productId, $perPage) {
            return $this->makeRequest("products/{$productId}/variations", [
                'per_page' => $perPage,
                'status' => 'publish',
            ]);
        });
    }

    /**
     * Format a single variation for template use
     */
    public function formatVariationForTemplate(array $variation, array $parentProduct): array
    {
        $image = $variation['image']['src'] ?? ($parentProduct['images'][0]['src'] ?? null);
        $regularPrice = (float) ($variation['regular_price'] ?? 0);
        $salePrice = (float) ($variation['sale_price'] ?? 0);

        return [
            'id' => $variation['id'],
            'parent_id' => $parentProduct['id'],
            'sku' => $variation['sku'] ?? '',
            'name' => $this->buildVariationName($parentProduct['name'], $variation['attributes'] ?? []),
            'attributes' => $variation['attributes'] ?? [],
            'price' => $salePrice > 0 ? $salePrice : $regularPrice,
            'regular_price' => $regularPrice,
            'sale_price' => $salePrice > 0 ? $salePrice : null,
            'currency' => $this->settings->store_info['currency'] ?? 'PLN',
            'image' => $image,
            'url' => $variation['permalink'] ?? $parentProduct['permalink'] ?? '',
            'in_stock' => $variation['in_stock'] ?? ($variation['stock_status'] ?? 'instock') === 'instock',
            'is_variation' => true,
        ];
    }

    /**
     * Build variation name from parent name and attributes
     */
    protected function buildVariationName(string $parentName, array $attributes): string
    {
        if (empty($attributes)) {
            return $parentName;
        }

        $attrStr = implode(', ', array_map(fn($a) => $a['option'] ?? '', $attributes));
        return $attrStr ? "{$parentName} - {$attrStr}" : $parentName;
    }

    /**
     * Clear product cache for user
     */
    public function clearCache(): void
    {
        Cache::forget($this->cacheKey('categories'));
        // Note: Individual product caches will expire naturally
    }
}
