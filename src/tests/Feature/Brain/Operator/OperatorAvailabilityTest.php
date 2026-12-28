<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\BrainOperatorSettings;
use App\Models\Setting;
use App\Models\User;
use App\Services\Brain\Operator\OperatorAvailability;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

class OperatorAvailabilityTest extends TestCase
{
    use ActivatesGold, RefreshDatabase;

    private User $owner;

    private BrainConnection $connection;

    private BrainConnectionTool $tool;

    /** Everything is met; each test takes one thing away. */
    protected function setUp(): void
    {
        parent::setUp();

        config(['netsendo.brain_tools.enabled' => true]);
        $this->activateGold();

        $this->owner = User::factory()->create();
        $this->connection = $this->connect($this->owner);
        $this->tool = $this->connection->tools()->create([
            'name' => 'list_messages', 'definition_hash' => str_repeat('a', 64), 'level' => ToolLevel::Read,
        ]);
    }

    private function connect(User $user): BrainConnection
    {
        return BrainConnection::create([
            'user_id' => $user->id, 'name' => 'Mail', 'url' => 'https://tools.example.com/mcp', 'auth' => 'none',
            'status' => ConnectionStatus::Connected,
        ]);
    }

    private function assertReason(?string $reason, ?User $user = null, string $channel = 'web'): void
    {
        $availability = app(OperatorAvailability::class);

        $this->assertSame($reason, $availability->reason($user ?? $this->owner, $channel));
        $this->assertSame($reason === null, $availability->available($user ?? $this->owner, $channel));
    }

    public function test_it_is_available_when_everything_is_met(): void
    {
        $this->assertReason(null);
    }

    public function test_not_with_the_switch_off(): void
    {
        config(['netsendo.brain_tools.enabled' => false]);

        $this->assertReason('switched_off');
    }

    public function test_not_without_the_licence(): void
    {
        Setting::whereIn('key', ['license_key', 'license_plan'])->delete();

        $this->assertReason('no_licence');
    }

    public function test_not_for_a_team_member(): void
    {
        $this->assertReason('not_owner', User::factory()->create(['admin_user_id' => $this->owner->id]));
    }

    public function test_not_outside_the_panel(): void
    {
        foreach (['api', 'telegram', ''] as $channel) {
            $this->assertReason('channel', channel: $channel);
        }
    }

    public function test_not_while_stopped(): void
    {
        BrainOperatorSettings::forOwner($this->owner->id)->fill(['stopped' => true])->save();

        $this->assertReason('stopped');
    }

    public function test_not_with_every_tool_off(): void
    {
        $this->tool->update(['level' => ToolLevel::Off]);

        $this->assertReason('no_tools');
    }

    public function test_not_with_a_tool_the_server_no_longer_offers(): void
    {
        $this->tool->update(['missing_at' => now()]);

        $this->assertReason('no_tools');
    }

    public function test_not_when_the_connection_needs_signing_in(): void
    {
        $this->connection->update(['status' => ConnectionStatus::NeedsReauth]);

        $this->assertReason('no_tools');
    }

    public function test_not_when_the_connection_is_paused(): void
    {
        $this->assertFalse($this->connection->isPaused());
        $this->connection->update(['paused_at' => now()]);
        $this->assertTrue($this->connection->fresh()->isPaused());

        $this->assertReason('no_tools');
    }

    public function test_not_with_the_tools_of_another_account(): void
    {
        $this->assertReason('no_tools', User::factory()->create());
    }

    public function test_the_first_missing_thing_is_named(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->assertReason('not_owner', $member, 'api');

        BrainOperatorSettings::forOwner($this->owner->id)->fill(['stopped' => true])->save();
        $this->tool->delete();
        $this->assertReason('channel', channel: 'api');
        $this->assertReason('stopped');
    }
}
