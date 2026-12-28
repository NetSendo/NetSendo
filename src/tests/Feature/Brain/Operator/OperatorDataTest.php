<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\AiBrainSettings;
use App\Models\BrainOperatorSettings;
use App\Models\User;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\OperatorMode;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\PersonHashes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Operator\Concerns\MakesOperatorRecords;
use Tests\TestCase;

class OperatorDataTest extends TestCase
{
    use MakesOperatorRecords, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
    }

    public function test_the_content_of_a_task_is_encrypted_at_rest(): void
    {
        $transcript = [['role' => 'user', 'content' => 'visible-transcript']];
        $task = $this->operatorTask($this->owner, [
            'instruction' => 'visible-instruction', 'transcript' => $transcript,
            'model' => 'some-model', 'ai_integration_id' => 7,
        ]);

        $raw = DB::table('brain_operator_tasks')->find($task->id);
        $this->assertStringNotContainsString('visible-instruction', $raw->instruction);
        $this->assertStringNotContainsString('visible-transcript', $raw->transcript);

        $stored = $task->fresh();
        $this->assertSame('visible-instruction', $stored->instruction);
        $this->assertSame($transcript, $stored->transcript);
        $this->assertSame([['name' => 'c1_list']], $stored->tool_scope);
        $this->assertSame(TaskStatus::Completed, $stored->status);
        $this->assertSame(OperatorMode::Approval, $stored->mode);
        $this->assertSame('chat', $stored->source);
        $this->assertSame(['some-model', 7], [$stored->model, $stored->ai_integration_id]);
        $this->assertSame([0, 0, 0, 0, 0, false], [
            $stored->rounds, $stored->calls_count, $stored->tokens_input, $stored->tokens_output, $stored->work_ms,
            $stored->dry_run,
        ]);
    }

    public function test_the_content_of_a_call_is_encrypted_at_rest(): void
    {
        $call = $this->toolCall($this->operatorTask($this->owner), [
            'arguments' => ['subject' => 'visible-argument'], 'result' => 'visible-result',
        ]);

        $raw = DB::table('brain_tool_calls')->find($call->id);
        $this->assertStringNotContainsString('visible-argument', $raw->arguments);
        $this->assertStringNotContainsString('visible-result', $raw->result);

        $stored = $call->fresh();
        $this->assertSame(['subject' => 'visible-argument'], $stored->arguments);
        $this->assertSame('visible-result', $stored->result);
        $this->assertSame(CallOutcome::Auto, $stored->outcome);
        $this->assertTrue($stored->task->calls->contains($call));
    }

    public function test_a_new_account_asks_and_uses_the_default_limits(): void
    {
        $settings = BrainOperatorSettings::forOwner($this->owner->id);

        $this->assertFalse($settings->exists);
        $this->assertSame(OperatorMode::Approval, $settings->mode());
        $this->assertFalse($settings->isStopped());
        $this->assertSame(30, $settings->limit('daily_sends'));

        $settings->fill(['limits' => ['daily_sends' => 5]])->save();

        $stored = BrainOperatorSettings::forOwner($this->owner->id);
        $this->assertTrue($stored->exists);
        $this->assertSame(OperatorMode::Approval, $stored->mode());
        $this->assertSame(5, $stored->limit('daily_sends'));
        $this->assertSame(200, $stored->limit('daily_changes'));
        $this->assertSame(30, BrainOperatorSettings::forOwner(User::factory()->create()->id)->limit('daily_sends'));
    }

    public function test_a_limit_set_to_zero_stays_zero(): void
    {
        $settings = BrainOperatorSettings::forOwner($this->owner->id)->fill(['limits' => ['daily_sends' => 0]]);

        $this->assertSame(0, $settings->limit('daily_sends'));
    }

    /** @return array<string, array{string, array<int, string>}> */
    public static function texts(): array
    {
        return [
            'none' => ['no address, only 5 @ 10', []],
            'end of a sentence' => ['Write to Anna@Example.com.', ['anna@example.com']],
            'quoted' => ["'anna@example.com' <jan@example.com>", ['anna@example.com', 'jan@example.com']],
            'a longer address' => ['joanna@example.com', ['joanna@example.com']],
            'an apostrophe' => ["o'anna@example.com", ["o'anna@example.com"]],
            'JSON inside JSON' => [json_encode(['text' => json_encode("Hi\nanna@example.com")]), ['anna@example.com']],
            'a page address' => ['https://shop.test/?email=anna%40example.com', ['anna@example.com']],
        ];
    }

    #[DataProvider('texts')]
    public function test_the_hashes_name_every_address_in_the_text(string $text, array $addresses): void
    {
        $expected = array_map(
            fn (string $email) => hash_hmac('sha256', $email, config('app.key')),
            $addresses,
        );
        $found = PersonHashes::in($text);

        $this->assertSame([], array_values(array_diff($expected, $found)));

        if ($text === 'joanna@example.com' || str_starts_with($text, "o'") || ! $addresses) {
            $this->assertCount(count($addresses), $found);
        }
    }

    public function test_the_hashes_follow_the_stored_content(): void
    {
        $task = $this->operatorTask($this->owner);
        $this->assertNull($task->fresh()->person_hashes);

        $task->update(['transcript' => [['role' => 'tool', 'content' => 'From: Anna@example.com']]]);
        $this->assertSame([PersonHashes::of('anna@example.com')], $task->fresh()->person_hashes);

        $call = $this->toolCall($task, ['arguments' => ['to' => 'anna@example.com']]);
        $call->update(['result' => 'Copy sent to jan@example.com']);
        $this->assertEqualsCanonicalizing(
            [PersonHashes::of('anna@example.com'), PersonHashes::of('jan@example.com')],
            $call->fresh()->person_hashes,
        );
    }

    public function test_work_with_tools_has_a_model_of_its_own(): void
    {
        $this->assertArrayHasKey('tools', AiBrainSettings::MODEL_ROUTING_TASKS);

        foreach (['en', 'pl', 'de', 'es'] as $locale) {
            $texts = json_decode(file_get_contents(resource_path("js/locales/{$locale}.json")), true);
            $this->assertNotEmpty($texts['brain']['task']['tools'] ?? null, $locale);
        }
    }

    public function test_the_settings_page_offers_that_model_only_when_the_switch_is_on(): void
    {
        $this->withoutVite();

        foreach ([true, false] as $switch) {
            config(['netsendo.brain_tools.enabled' => $switch]);

            $this->actingAs($this->owner)->get(route('brain.settings'))->assertInertia(fn ($page) => $switch
                ? $page->where('modelRoutingTasks.tools', 'brain.task.tools')
                : $page->missing('modelRoutingTasks.tools')->has('modelRoutingTasks.conversation'));
        }
    }
}
