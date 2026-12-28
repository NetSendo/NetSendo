<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Marketplace pages of services that have a tool server of their own (Aderlo Cloud, Telofia,
 * Voxiora). Each page links to Brain → Tools with a key, and the tools page turns the key into
 * the server's address; a link never carries an address.
 */
class MarketplaceToolServersTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string, string, string}> route name, page, link key, server address */
    public static function services(): array
    {
        return [
            'Aderlo Cloud' => ['marketplace.aderlo-cloud', 'AderloCloud', 'aderlo-cloud', 'https://aderlo.cloud/api/mcp'],
            'Telofia' => ['marketplace.telofia', 'Telofia', 'telofia', 'https://telofia.com/api/mcp'],
            'Voxiora' => ['marketplace.voxiora', 'Voxiora', 'voxiora', 'https://voxiora.com/api/mcp'],
        ];
    }

    #[DataProvider('services')]
    public function test_a_signed_in_user_opens_the_page(string $route, string $component): void
    {
        $this->withoutVite();

        $this->actingAs(User::factory()->create())
            ->get(route($route))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component("Marketplace/{$component}"));
    }

    #[DataProvider('services')]
    public function test_a_guest_is_sent_to_the_login_page(string $route): void
    {
        $this->get(route($route))->assertRedirect('/login');
    }

    #[DataProvider('services')]
    public function test_the_list_of_integrations_links_to_the_page(string $route): void
    {
        $this->assertStringContainsString("route: \"{$route}\"", $this->source('Pages/Marketplace/Index.vue'));
    }

    #[DataProvider('services')]
    public function test_the_page_names_a_server_the_tools_page_knows(string $route, string $component, string $key, string $address): void
    {
        $host = parse_url($address, PHP_URL_HOST);
        $page = $this->source("Pages/Marketplace/{$component}.vue");
        $tools = $this->source('Pages/Brain/Tools/Index.vue');

        $this->assertMatchesRegularExpression('/(add-key|service-key)="'.preg_quote($key, '/').'"/', $page);
        $this->assertStringContainsString($host, $page);
        $this->assertMatchesRegularExpression('/"?'.preg_quote($key, '/').'"?: "'.preg_quote($address, '/').'"/', $tools);
    }

    public function test_the_shared_page_opens_the_tools_page_with_the_key(): void
    {
        $layout = $this->source('Components/Marketplace/ToolServerPage.vue');

        $this->assertStringContainsString("route('brain.tools.index', { add: addKey })", $layout);
        $this->assertStringContainsString('page.props.brainTools?.enabled === true', $layout);
    }

    public function test_every_text_exists_in_all_four_languages(): void
    {
        $groups = ['tool_server', 'aderlo', 'voice', 'telofia', 'voxiora'];
        $english = $this->texts('en');

        foreach ($groups as $group) {
            $this->assertNotEmpty($english[$group] ?? [], "English texts of marketplace.{$group}");
        }

        foreach (['pl', 'de', 'es'] as $language) {
            $texts = $this->texts($language);

            foreach ($groups as $group) {
                $this->assertSame(
                    array_keys(Arr::dot($english[$group])),
                    array_keys(Arr::dot($texts[$group] ?? [])),
                    "Keys of marketplace.{$group} in {$language}"
                );

                foreach (Arr::dot($texts[$group]) as $key => $text) {
                    $this->assertNotSame('', trim($text), "marketplace.{$group}.{$key} in {$language}");
                    $this->assertSame(
                        substr_count(Arr::get($english[$group], $key), '{name}') > 0,
                        substr_count($text, '{name}') > 0,
                        "The service name in marketplace.{$group}.{$key} in {$language}"
                    );
                }
            }
        }
    }

    public function test_every_text_the_pages_ask_for_exists(): void
    {
        $english = Arr::dot(['marketplace' => $this->texts('en')]);
        $files = [
            'Components/Marketplace/ToolServerPage.vue',
            'Components/Marketplace/VoiceAssistantPage.vue',
            'Pages/Marketplace/AderloCloud.vue',
        ];

        foreach ($files as $file) {
            preg_match_all('/t\(\s*["\'`](marketplace\.[a-z_.]+)["\'`]/', $this->source($file), $found);
            $this->assertNotEmpty($found[1], "Text keys in {$file}");

            foreach ($found[1] as $key) {
                $this->assertArrayHasKey($key, $english, "{$key} asked for in {$file}");
            }
        }
    }

    private function source(string $path): string
    {
        return file_get_contents(resource_path("js/{$path}"));
    }

    /** @return array<string, mixed> */
    private function texts(string $language): array
    {
        return json_decode(file_get_contents(resource_path("js/locales/{$language}.json")), true)['marketplace'];
    }
}
