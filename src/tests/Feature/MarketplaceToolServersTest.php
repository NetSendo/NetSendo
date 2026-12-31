<?php

namespace Tests\Feature;

use App\Models\BrainConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Marketplace pages of services that have a tool server of their own (Aderlo Cloud, Telofia,
 * Voxiora, GAPLI, AI Agent HUB Social Media, Higgsfield). Each page connects its service with one
 * button: it knows the service by a key, and only the server knows the address that belongs to the key. Stripe is connected the same way
 * from Brain → Tools and has no page here.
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
            'Gapli' => ['marketplace.gapli', 'Gapli', 'gapli', 'https://gapli.com/mcp'],
            'AI Agent HUB Social Media' => ['marketplace.aiagenthub-social', 'AiAgentHubSocial', 'aiagenthub-social', 'https://sms.aiagenthub.pl/mcp'],
            'Higgsfield' => ['marketplace.higgsfield', 'Higgsfield', 'higgsfield', 'https://mcp.higgsfield.ai/mcp'],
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
        // The row of the service on Brain → Tools leads to the same page
        $this->assertStringContainsString("page: \"{$route}\"", $this->source('Pages/Brain/Tools/Index.vue'));
    }

    #[DataProvider('services')]
    public function test_the_service_of_the_page_is_one_the_panel_connects(string $route, string $component, string $key, string $address): void
    {
        $this->assertSame($address, config("netsendo.brain_tools.services.{$key}.url"));
        $this->assertStringContainsString("service-key=\"{$key}\"", $this->source("Pages/Marketplace/{$component}.vue"));
    }

    public function test_no_page_shows_the_address_of_a_tool_server(): void
    {
        $files = [
            'Components/Marketplace/ToolServerPage.vue',
            'Components/Marketplace/VoiceAssistantPage.vue',
            'Components/Brain/Tools/ServiceConnect.vue',
            'Pages/Marketplace/AderloCloud.vue',
            'Pages/Marketplace/Telofia.vue',
            'Pages/Marketplace/Voxiora.vue',
            'Pages/Marketplace/Gapli.vue',
            'Pages/Marketplace/AiAgentHubSocial.vue',
            'Pages/Marketplace/Higgsfield.vue',
            'Pages/Brain/Tools/Index.vue',
            'locales/en.json',
            'locales/pl.json',
            'locales/de.json',
            'locales/es.json',
        ];
        $addresses = ['/api/mcp', ...array_column(config('netsendo.brain_tools.services'), 'url')];

        foreach ($files as $file) {
            // A locale file writes a slash as it is or escaped
            $source = str_replace('\\/', '/', $this->source($file));

            foreach ($addresses as $address) {
                $this->assertStringNotContainsString($address, $source, $file);
            }
        }
    }

    public function test_the_button_sends_only_the_key_of_the_service(): void
    {
        $button = $this->source('Components/Brain/Tools/ServiceConnect.vue');

        $this->assertStringContainsString('window.axios.post(`/brain/tools/services/${props.service.key}/connect`)', $button);
        $this->assertStringContainsString('<ServiceConnect', $this->source('Components/Marketplace/ToolServerPage.vue'));
        $this->assertStringContainsString('page.props.brainTools?.enabled === true', $this->source('Components/Marketplace/ToolServerPage.vue'));
    }

    #[DataProvider('services')]
    public function test_the_page_is_told_what_the_owner_has_of_the_service(string $route, string $component, string $key, string $address): void
    {
        config(['netsendo.brain_tools.enabled' => true]);
        $owner = User::factory()->create();
        $this->withoutVite();

        $this->actingAs($owner)->get(route($route))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('service.key', $key)
            ->where('service.connection', null));

        $connection = BrainConnection::create([
            'user_id' => $owner->id,
            'name' => 'Mine',
            'url' => $address,
            'auth' => 'oauth',
            'status' => 'connected',
        ]);

        $this->get(route($route))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('service', [
                'key' => $key,
                'name' => config("netsendo.brain_tools.services.{$key}.name"),
                'connection' => ['id' => $connection->id, 'status' => 'connected'],
            ]));
    }

    public function test_only_the_owner_is_told_about_the_connection_and_only_while_tools_are_on(): void
    {
        config(['netsendo.brain_tools.enabled' => true]);
        $owner = User::factory()->create();
        BrainConnection::create([
            'user_id' => $owner->id,
            'name' => 'Telofia',
            'url' => 'https://telofia.com/api/mcp',
            'auth' => 'oauth',
            'status' => 'connected',
        ]);
        $this->withoutVite();
        $untold = fn (AssertableInertia $page) => $page->where('service.key', 'telofia')->where('service.connection', null);

        $this->actingAs(User::factory()->create(['admin_user_id' => $owner->id]))
            ->get(route('marketplace.telofia'))->assertOk()->assertInertia($untold);

        config(['netsendo.brain_tools.enabled' => false]);
        $this->actingAs($owner)->get(route('marketplace.telofia'))->assertOk()->assertInertia($untold);
    }

    public function test_the_tools_page_offers_the_services_and_opens_the_tools_after_the_sign_in(): void
    {
        $page = $this->source('Pages/Brain/Tools/Index.vue');

        $this->assertStringContainsString('<ServiceConnect', $page);
        // The return from a service's sign-in page names the connection whose tools to show
        $this->assertStringContainsString('.get("review")', $page);
        // The state of the services is asked for again with the rest of the page
        $this->assertStringContainsString('only: ["connections", "services", ', $page);
    }

    public function test_every_service_the_panel_connects_is_described_on_the_tools_page(): void
    {
        $services = array_keys(config('netsendo.brain_tools.services'));

        $this->assertSame(['aderlo-cloud', 'telofia', 'voxiora', 'gapli', 'aiagenthub-social', 'higgsfield', 'stripe'], $services);
        $this->assertSame('https://gapli.com/mcp', config('netsendo.brain_tools.services.gapli.url'));
        $this->assertSame('https://sms.aiagenthub.pl/mcp', config('netsendo.brain_tools.services.aiagenthub-social.url'));
        $this->assertSame('https://mcp.higgsfield.ai/mcp', config('netsendo.brain_tools.services.higgsfield.url'));
        $this->assertSame('https://mcp.stripe.com', config('netsendo.brain_tools.services.stripe.url'));

        foreach (['en', 'pl', 'de', 'es'] as $language) {
            $texts = json_decode(file_get_contents(resource_path("js/locales/{$language}.json")), true);

            foreach ($services as $key) {
                $this->assertNotSame(
                    '',
                    trim($texts['brain']['tools']['services']['texts'][$key] ?? ''),
                    "brain.tools.services.texts.{$key} in {$language}"
                );
            }
        }
    }

    public function test_every_text_exists_in_all_four_languages(): void
    {
        $groups = ['tool_server', 'aderlo', 'voice', 'telofia', 'voxiora', 'gapli', 'social_hub', 'higgsfield'];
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
            'Components/Brain/Tools/ServiceConnect.vue',
            'Pages/Marketplace/AderloCloud.vue',
            'Pages/Marketplace/Gapli.vue',
            'Pages/Marketplace/AiAgentHubSocial.vue',
            'Pages/Marketplace/Higgsfield.vue',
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
