<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\AiBrainSettings;
use App\Models\BrainOperatorSettings;
use App\Models\User;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\OperatorMode;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\PersonHashes;
use App\Services\Erasure\AddressMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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

    /** @return array<string, array{string}> */
    public static function longTexts(): array
    {
        $run = 'x@'.str_repeat('a.', 9000).'b';
        $longRun = 'x@'.str_repeat('a.', 300000).'b';

        return [
            'a long dotted run before the address' => ["{$run} anna@example.com"],
            'a long dotted run after the address' => ["anna@example.com {$run}"],
            'a very long run before the address' => ["{$longRun} anna@example.com"],
            'a run without an at sign' => [str_repeat('a.', 300000).' anna@example.com '.str_repeat('/a', 300000)],
            'many at signs' => [str_repeat('@', 500000).' anna@example.com '.str_repeat('a@', 200000)],
            'two megabytes of letters outside ASCII' => [str_repeat('zażółć ', 100000).'anna@example.com'.str_repeat(' gęślą', 100000)],
        ];
    }

    #[DataProvider('longTexts')]
    public function test_a_long_text_does_not_hide_an_address(string $text): void
    {
        $this->assertTrue((new AddressMatcher('anna@example.com'))->mentionedIn($text));

        $jit = ini_get('pcre.jit');

        try {
            foreach (['1', '0'] as $setting) {
                ini_set('pcre.jit', $setting);
                $this->assertContains(PersonHashes::of('anna@example.com'), PersonHashes::in($text), "pcre.jit={$setting}");
            }
        } finally {
            ini_set('pcre.jit', $jit);
        }
    }

    /** @return array<string, array{string, string}> an address, and a text that holds it */
    public static function unusualPlaces(): array
    {
        $long = str_repeat('a', 200).'@example.com';

        return [
            'a long name' => [$long, "To: {$long}"],
            'a slash in the name' => ['jan/anna@example.com', 'To: jan/anna@example.com'],
            'after a slash' => ['anna@example.com', 'jan/anna@example.com'],
            'a host without a dot' => ['anna@localhost', 'To: anna@localhost'],
            'a dot and a dash behind' => ['anna@example.com', 'anna@example.com.-- Regards'],
            'a loose accent behind' => ['anna@example.com', "anna@example.com\u{301}"],
            'a name in quotation marks' => ['"anna nowak"@example.com', 'To: "Anna Nowak"@example.com'],
            'a numeric host' => ['anna@[192.0.2.1]', 'To: anna@[192.0.2.1]'],
            'escaped three times' => ['anna@example.com', 'anna%252540example.com'],
        ];
    }

    #[DataProvider('unusualPlaces')]
    public function test_the_hashes_hold_what_the_address_matcher_finds(string $email, string $text): void
    {
        $this->assertTrue((new AddressMatcher($email))->mentionedIn($text));
        $this->assertContains(PersonHashes::of($email), PersonHashes::in($text));
        $this->assertContains(PersonHashes::of($email), PersonHashes::in(['message' => [['text' => $text]]]));
        $this->assertContains(PersonHashes::of($email), PersonHashes::in([$text => true]));
    }

    /** Names of 248 characters where an address can begin at every other one */
    private function crowdedText(int $bytes): string
    {
        $text = '';

        for ($i = 0; strlen($text) < $bytes; $i++) {
            $text .= str_repeat('a/', 124)."@h{$i}.co ";
        }

        return $text;
    }

    public function test_a_text_with_too_many_addresses_counts_as_naming_everyone(): void
    {
        $text = $this->crowdedText(600_000);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->assertSame(['*'], PersonHashes::in($text));
        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);

        $task = $this->operatorTask($this->owner, ['transcript' => [['role' => 'tool', 'content' => $text]]]);
        $this->assertSame(['*'], $task->fresh()->person_hashes);
    }

    public function test_the_limit_itself_is_still_listed(): void
    {
        $addresses = fn (int $count) => implode(' ', array_map(fn (int $i) => "user{$i}@example.com", range(1, $count)));

        $this->assertCount(PersonHashes::LIMIT, PersonHashes::in($addresses(PersonHashes::LIMIT).' user1@example.com'));
        $this->assertSame(['*'], PersonHashes::in($addresses(PersonHashes::LIMIT + 1)));
    }

    public function test_a_failed_search_stops_the_save(): void
    {
        $task = $this->operatorTask($this->owner);
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');

        try {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '1');
            $task->update(['instruction' => 'Write to anna@example.com']);
            $this->fail('The content was stored without its hashes.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('anna', $e->getMessage());
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }

        $this->assertSame('Check the mailbox', $task->fresh()->instruction);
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
