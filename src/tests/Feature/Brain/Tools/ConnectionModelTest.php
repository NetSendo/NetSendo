<?php

namespace Tests\Feature\Brain\Tools;

use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\User;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConnectionModelTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
    }

    private function base(?User $user = null): array
    {
        return [
            'user_id' => ($user ?? $this->owner)->id,
            'name' => 'CRM server',
            'url' => 'https://tools.example.com/mcp',
            'auth' => 'oauth',
        ];
    }

    private function tool(array $attributes = []): BrainConnectionTool
    {
        return BrainConnection::create($this->base())->tools()->create([
            'name' => 'find_contact',
            'definition_hash' => str_repeat('a', 64),
            ...$attributes,
        ]);
    }

    public function test_tokens_are_encrypted_at_rest_and_hidden(): void
    {
        $c = BrainConnection::create([
            ...$this->base(),
            'access_token' => 'secret-token',
            'refresh_token' => 'refresh-secret',
            'oauth_client_secret' => 'client-secret',
        ]);

        $raw = DB::table('brain_connections')->where('id', $c->id)->first();
        $this->assertStringNotContainsString('secret-token', $raw->access_token);
        $this->assertStringNotContainsString('refresh-secret', $raw->refresh_token);
        $this->assertStringNotContainsString('client-secret', $raw->oauth_client_secret);
        $this->assertSame('secret-token', $c->fresh()->access_token);
        $this->assertSame('refresh-secret', $c->fresh()->refresh_token);
        $this->assertSame('client-secret', $c->fresh()->oauth_client_secret);
        $this->assertArrayNotHasKey('access_token', $c->toArray());
        $this->assertArrayNotHasKey('refresh_token', $c->toArray());
        $this->assertArrayNotHasKey('oauth_client_secret', $c->toArray());
    }

    public function test_only_a_connected_connection_is_usable(): void
    {
        $c = BrainConnection::create($this->base());

        $this->assertSame(ConnectionStatus::Pending, $c->status);
        $this->assertSame(ConnectionStatus::Pending, $c->fresh()->status);

        foreach (ConnectionStatus::cases() as $status) {
            $c->update(['status' => $status]);
            $this->assertSame($status === ConnectionStatus::Connected, $c->fresh()->isUsable(), $status->value);
        }
    }

    public function test_a_new_tool_is_off_and_not_enabled(): void
    {
        $tool = $this->tool();

        foreach ([$tool, $tool->fresh()] as $subject) {
            $this->assertSame(ToolLevel::Off, $subject->level);
            $this->assertFalse($subject->isEnabled());
        }
    }

    public function test_a_missing_tool_is_not_enabled_whatever_its_level(): void
    {
        $tool = $this->tool();

        foreach (ToolLevel::cases() as $level) {
            $tool->update(['level' => $level, 'missing_at' => null]);
            $this->assertSame($level !== ToolLevel::Off, $tool->fresh()->isEnabled(), $level->value);

            $tool->update(['missing_at' => now()]);
            $this->assertFalse($tool->fresh()->isEnabled(), $level->value);
        }
    }

    public function test_for_owner_returns_only_that_owners_connections(): void
    {
        $mine = BrainConnection::create($this->base());
        BrainConnection::create($this->base(User::factory()->create()));

        $this->assertSame([$mine->id], BrainConnection::forOwner($this->owner->id)->pluck('id')->all());
    }

    public function test_the_shared_flag_is_true_only_for_the_owner_with_the_switch_on(): void
    {
        $this->withoutVite();
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        foreach ([
            [true, $this->owner, true],
            [true, $member, false],
            [false, $this->owner, false],
        ] as [$switch, $user, $expected]) {
            config(['netsendo.brain_tools.enabled' => $switch]);

            $this->actingAs($user)->get(route('license.index'))
                ->assertInertia(fn ($page) => $page->where('brainTools.enabled', $expected));
        }
    }

    public function test_the_licence_page_lists_brain_tools_only_when_the_switch_is_on(): void
    {
        $this->withoutVite();
        $all = config('netsendo.plans.GOLD.sections.ai');
        $without = array_values(array_diff($all, ['brain_external_tools']));
        $this->assertContains('brain_external_tools', $all);

        foreach ([[false, $without], [true, $all]] as [$switch, $expected]) {
            config(['netsendo.brain_tools.enabled' => $switch]);

            $this->actingAs($this->owner)->get(route('license.index'))
                ->assertInertia(fn ($page) => $page->where('plans.GOLD.sections.ai', $expected));
        }
    }

    public function test_the_host_is_read_from_the_address_without_port_path_or_query(): void
    {
        $connection = new BrainConnection(['url' => 'https://tools.example.com:8443/mcp?key=secret']);

        $this->assertSame('tools.example.com', $connection->host());
        $this->assertSame('', (new BrainConnection(['url' => 'nonsense']))->host());
    }
}
