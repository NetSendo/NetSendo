<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\AiBrainSettings;
use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\BrainOperatorSettings;
use App\Models\BrainOperatorTask;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\AI\Tools\ToolCall;
use App\Services\Brain\Operator\CallGate;
use App\Services\Brain\Operator\DailyCounters;
use App\Services\Brain\Operator\Decision;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\OperatorMode;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\ResolvedTool;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Operator\Concerns\MakesOperatorRecords;
use Tests\TestCase;

class CallGateTest extends TestCase
{
    use MakesOperatorRecords, RefreshDatabase;

    private const PROFILE = [
        'recipients' => ['to', 'cc'], 'subject' => 'subject', 'text' => 'text', 'html' => null, 'reply_to' => null,
        'no_email_recipient' => false,
    ];

    private User $owner;

    private BrainConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->connection = BrainConnection::create([
            'user_id' => $this->owner->id, 'name' => 'Mail', 'url' => 'https://tools.example.com/mcp',
            'auth' => 'none', 'status' => ConnectionStatus::Connected,
        ]);
        $this->live(OperatorMode::Auto);
    }

    /** What the owner has set now, next to what the task was started with. */
    private function live(OperatorMode $mode, bool $dryRun = false): void
    {
        BrainOperatorSettings::updateOrCreate(['user_id' => $this->owner->id], ['mode' => $mode]);
        AiBrainSettings::getForUser($this->owner->id)->update(['preferences' => ['dry_run_mode' => $dryRun]]);
    }

    private function tool(ToolLevel $level, array $attributes = []): BrainConnectionTool
    {
        return $this->connection->tools()->create([
            'name' => 'mail_tool', 'definition_hash' => str_repeat('a', 64), 'level' => $level,
            'send_profile' => $level === ToolLevel::Send ? self::PROFILE : null, ...$attributes,
        ]);
    }

    private function resolved(BrainConnectionTool $tool): ResolvedTool
    {
        return new ResolvedTool('c1_mail_tool', ResolvedTool::EXTERNAL, $tool->id, null, $tool->level, 'Mail · mail_tool');
    }

    private function builtIn(string $key = 'find_person'): ResolvedTool
    {
        return new ResolvedTool("ns_{$key}", ResolvedTool::INTERNAL, null, $key, ToolLevel::Read, "NetSendo · {$key}");
    }

    private function running(array $attributes = []): BrainOperatorTask
    {
        return $this->operatorTask($this->owner, ['status' => TaskStatus::Running, 'mode' => OperatorMode::Auto, ...$attributes]);
    }

    private function decide(
        BrainConnectionTool|ResolvedTool|null $tool,
        array $arguments = [],
        ?BrainOperatorTask $task = null,
        ?string $invalid = null,
    ): Decision {
        return app(CallGate::class)->decide(
            $task ?? $this->running(),
            $tool instanceof BrainConnectionTool ? $this->resolved($tool) : $tool,
            new ToolCall('call_1', 'c1_mail_tool', $arguments, $invalid),
        );
    }

    private function assertRefused(string $reason, Decision $decision): void
    {
        $this->assertSame([Decision::REFUSE, $reason], [$decision->kind, $decision->reason]);
        $this->assertNotEmpty($decision->message);
    }

    private function limits(array $limits): void
    {
        BrainOperatorSettings::updateOrCreate(['user_id' => $this->owner->id], ['limits' => $limits]);
    }

    private function person(array $attributes = [], ?User $owner = null): Subscriber
    {
        return Subscriber::factory()->create([
            'user_id' => ($owner ?? $this->owner)->id, 'email' => 'anna@example.com',
            'status' => 'active', 'is_active_global' => true, ...$attributes,
        ]);
    }

    public function test_the_kill_switch_stops_connected_tools_only(): void
    {
        BrainOperatorSettings::updateOrCreate(['user_id' => $this->owner->id], ['stopped' => true]);

        $this->assertRefused('stopped', $this->decide($this->tool(ToolLevel::Read)));
        $this->assertSame(Decision::EXECUTE, $this->decide($this->builtIn(), ['query' => 'anna'])->kind);
        $this->assertRefused('unknown_tool', $this->decide(null));
    }

    public function test_a_tool_that_is_not_on_today_is_refused(): void
    {
        $tool = $this->tool(ToolLevel::Read);
        $resolved = $this->resolved($tool);
        $this->assertSame(Decision::EXECUTE, $this->decide($resolved)->kind);

        $tool->update(['level' => ToolLevel::Off]);
        $this->assertRefused('tool_off', $this->decide($resolved));

        $tool->update(['level' => ToolLevel::Read, 'missing_at' => now()]);
        $this->assertRefused('tool_off', $this->decide($resolved));

        $tool->update(['missing_at' => null]);
        $this->connection->update(['paused_at' => now()]);
        $this->assertRefused('tool_off', $this->decide($resolved));

        $this->connection->update(['paused_at' => null, 'status' => ConnectionStatus::NeedsReauth]);
        $this->assertRefused('tool_off', $this->decide($resolved));

        $this->connection->update(['status' => ConnectionStatus::Connected]);
        $strangersTask = $this->operatorTask(User::factory()->create(), ['status' => TaskStatus::Running]);
        $this->assertRefused('tool_off', $this->decide($resolved, task: $strangersTask));

        $tool->delete();
        $this->assertRefused('tool_off', $this->decide($resolved));
        $this->assertRefused('tool_off', $this->decide($this->builtIn('gone')));
    }

    #[DataProvider('changedLevels')]
    public function test_a_tool_whose_level_has_changed_is_refused_for_the_rest_of_the_task(ToolLevel $before, ToolLevel $now): void
    {
        $tool = $this->tool($before, ['input_schema' => ['type' => 'object', 'required' => ['a']]]);
        $resolved = $this->resolved($tool);
        $tool->update(['level' => $now]);

        // Named before the bad arguments
        $this->assertRefused('tool_changed', $this->decide($resolved));

        $tool->update(['level' => ToolLevel::Off]);
        $this->assertRefused('tool_off', $this->decide($resolved));
    }

    public static function changedLevels(): array
    {
        return [
            'raised' => [ToolLevel::Read, ToolLevel::Destructive],
            'lowered' => [ToolLevel::Send, ToolLevel::Read],
        ];
    }

    public function test_bad_arguments_are_refused_with_the_first_three_errors(): void
    {
        $tool = $this->tool(ToolLevel::Read, ['input_schema' => ['type' => 'object', 'required' => ['a', 'b', 'c', 'd']]]);

        $decision = $this->decide($tool);
        $this->assertRefused('bad_arguments', $decision);
        $this->assertStringContainsString('a: is required; b: is required; c: is required', $decision->message);
        $this->assertStringNotContainsString('d:', $decision->message);

        $unreadable = $this->decide($tool, invalid: 'The arguments are not JSON');
        $this->assertRefused('bad_arguments', $unreadable);
        $this->assertStringContainsString('The arguments are not JSON', $unreadable->message);

        $this->assertRefused('bad_arguments', $this->decide($this->builtIn()));
    }

    public function test_arguments_can_be_a_hundred_thousand_characters_long(): void
    {
        $tool = $this->tool(ToolLevel::Read);
        $around = strlen('{"text":""}');

        $this->assertSame(Decision::EXECUTE, $this->decide($tool, ['text' => str_repeat('ż', 100_000 - $around)])->kind);
        $this->assertRefused('bad_arguments', $this->decide($tool, ['text' => str_repeat('ż', 100_001 - $around)]));
    }

    public function test_a_tool_that_is_off_is_named_before_its_bad_arguments(): void
    {
        $tool = $this->tool(ToolLevel::Off, ['input_schema' => ['type' => 'object', 'required' => ['a']]]);

        $this->assertRefused('tool_off', $this->decide($tool, invalid: 'not JSON'));
    }

    public function test_the_task_has_a_limit_of_calls(): void
    {
        $tool = $this->tool(ToolLevel::Read);

        $this->assertSame(Decision::EXECUTE, $this->decide($tool, task: $this->running(['calls_count' => 29]))->kind);
        $this->assertRefused('task_limit', $this->decide($tool, task: $this->running(['calls_count' => 30])));
    }

    public function test_the_thirty_first_message_of_a_day_is_refused(): void
    {
        $tool = $this->tool(ToolLevel::Send);
        $task = $this->running();
        $sent = ['level' => ToolLevel::Send, 'executed_at' => now()];

        for ($i = 0; $i < 29; $i++) {
            $this->toolCall($task, $sent);
        }

        $this->assertSame(Decision::EXECUTE, $this->decide($tool, ['to' => 'new@example.com'], $task)->kind);

        $this->toolCall($task, $sent);
        $this->assertRefused('daily_limit', $this->decide($tool, ['to' => 'new@example.com'], $task));
        $this->assertRefused('daily_limit', $this->decide(
            $tool, ['to' => 'new@example.com'], $this->running(['mode' => OperatorMode::Approval]),
        ));

        $this->travelTo(now()->addDay());
        $this->assertSame(Decision::EXECUTE, $this->decide($tool, ['to' => 'new@example.com'], $task)->kind);
    }

    #[DataProvider('dailyLimits')]
    public function test_every_level_has_its_own_daily_limit(ToolLevel $level, string $limit): void
    {
        $tool = $this->tool($level);
        $this->limits([$limit => 0]);

        $this->assertRefused('daily_limit', $this->decide($tool));

        foreach ([ToolLevel::Read, ToolLevel::Write, ToolLevel::Send, ToolLevel::Destructive] as $other) {
            if ($other !== $level) {
                $tool->update(['level' => $other]);
                $this->assertSame(Decision::EXECUTE, $this->decide($tool)->kind);
            }
        }
    }

    public static function dailyLimits(): array
    {
        return [
            [ToolLevel::Send, 'daily_sends'],
            [ToolLevel::Write, 'daily_changes'],
            [ToolLevel::Destructive, 'daily_irreversible'],
        ];
    }

    public function test_only_calls_made_today_for_this_account_are_counted(): void
    {
        $task = $this->running();
        $made = ['level' => ToolLevel::Send, 'executed_at' => now()];

        $this->toolCall($task, $made);
        $this->toolCall($task, ['outcome' => CallOutcome::Approved] + $made);
        $this->toolCall($task, ['level' => ToolLevel::Write] + $made);
        $this->toolCall($task, ['executed_at' => now()->startOfDay()->subSecond()] + $made);
        $this->toolCall($task, ['executed_at' => null] + $made);
        $this->toolCall($this->operatorTask(User::factory()->create()), $made);

        foreach ([CallOutcome::Pending, CallOutcome::Rejected, CallOutcome::Refused, CallOutcome::Expired, CallOutcome::DryRun] as $outcome) {
            $this->toolCall($task, ['outcome' => $outcome] + $made);
        }

        $this->operatorTask($this->owner, ['created_at' => now()->startOfDay()->subSecond()]);

        $counters = app(DailyCounters::class);
        $this->assertSame(2, $counters->used($this->owner->id, 'sends'));
        $this->assertSame(1, $counters->used($this->owner->id, 'changes'));
        $this->assertSame(0, $counters->used($this->owner->id, 'irreversible'));
        $this->assertSame(1, $counters->used($this->owner->id, 'tasks'));
    }

    public function test_six_recipients_of_one_message_are_too_many(): void
    {
        $tool = $this->tool(ToolLevel::Send);
        $to = ['a@example.com', 'b@example.com', 'c@example.com'];

        $this->assertRefused('too_many_recipients', $this->decide($tool, ['to' => $to, 'cc' => 'd@example.com, e@example.com; f@example.com']));

        // The same address twice is one recipient
        $this->assertSame(Decision::EXECUTE, $this->decide($tool, ['to' => $to, 'cc' => 'd@example.com, e@example.com, A@Example.com'])->kind);
    }

    #[DataProvider('blocks')]
    public function test_a_blocked_recipient_is_refused(string $reason, array $person): void
    {
        $this->person($person);

        $decision = $this->decide($this->tool(ToolLevel::Send), ['to' => 'new@example.com', 'cc' => 'Anna@Example.com']);

        $this->assertRefused('recipient_blocked', $decision);
        $this->assertStringContainsString('anna@example.com', $decision->message);
        $this->assertStringContainsString($reason, $decision->message);
    }

    public static function blocks(): array
    {
        return [
            'asked not to be written to' => ['do not contact', ['do_not_contact_at' => '2026-01-01 10:00:00']],
            'bounced' => ['bounced', ['status' => 'bounced']],
            'deleted' => ['deleted', ['deleted_at' => '2026-01-01 10:00:00']],
            'stored in capitals' => ['bounced', ['status' => 'bounced', 'email' => 'ANNA@example.com']],
        ];
    }

    public function test_an_address_on_the_suppression_list_is_refused_also_without_a_person(): void
    {
        $tool = $this->tool(ToolLevel::Send);
        SuppressionList::suppress($this->owner->id, 'anna@example.com');

        $this->assertRefused('recipient_blocked', $this->decide($tool, ['to' => 'anna@example.com']));

        $this->person();
        $this->assertRefused('recipient_blocked', $this->decide($tool, ['to' => 'anna@example.com']));
    }

    public function test_an_address_outside_the_base_passes_and_is_marked(): void
    {
        $tool = $this->tool(ToolLevel::Send);
        $this->person();
        $this->person(['email' => 'stranger@example.com', 'status' => 'bounced'], User::factory()->create());

        $known = $this->decide($tool, ['to' => 'anna@example.com']);
        $this->assertSame([Decision::EXECUTE, false], [$known->kind, $known->outsideBase]);

        $mixed = $this->decide($tool, ['to' => ['anna@example.com', 'stranger@example.com']]);
        $this->assertSame([Decision::EXECUTE, true], [$mixed->kind, $mixed->outsideBase]);

        $asked = $this->decide($tool, ['to' => 'stranger@example.com'], $this->running(['mode' => OperatorMode::Approval]));
        $this->assertSame([Decision::ASK, true], [$asked->kind, $asked->outsideBase]);
    }

    #[DataProvider('domainSpellings')]
    public function test_the_spellings_of_an_international_domain_are_one_address(string $stored, string $to): void
    {
        $tool = $this->tool(ToolLevel::Send);
        $person = $this->person(['email' => $stored, 'status' => 'bounced']);
        $this->assertRefused('recipient_blocked', $this->decide($tool, ['to' => $to]));

        $person->update(['status' => 'active']);
        $known = $this->decide($tool, ['to' => $to]);
        $this->assertSame([Decision::EXECUTE, false], [$known->kind, $known->outsideBase]);

        SuppressionList::suppress($this->owner->id, $stored);
        $this->assertRefused('recipient_blocked', $this->decide($tool, ['to' => $to]));

        $person->forceDelete();
        $this->assertRefused('recipient_blocked', $this->decide($tool, ['to' => $to]));
    }

    public static function domainSpellings(): array
    {
        $ascii = 'ola@'.idn_to_ascii('żółw.pl');

        return [
            'stored in Unicode, sent in ASCII' => ['ola@żółw.pl', $ascii],
            'stored in ASCII, sent in Unicode' => [$ascii, 'ola@żółw.pl'],
            'sent with a full-width letter' => ['anna@example.com', 'anna@ｅxample.com'],
            'sharp s' => ['ola@straße.de', 'ola@straße.de'],
        ];
    }

    public function test_the_spellings_of_a_domain_count_as_one_recipient(): void
    {
        $this->limits(['recipients_per_message' => 1]);

        $decision = $this->decide($this->tool(ToolLevel::Send), ['to' => ['ola@żółw.pl', 'ola@'.idn_to_ascii('żółw.pl')]]);

        $this->assertSame(Decision::EXECUTE, $decision->kind);
    }

    #[DataProvider('commonFields')]
    public function test_common_recipient_fields_outside_the_profile_are_read(string $field, array $schema): void
    {
        $this->person(['status' => 'bounced']);
        $tool = $this->tool(ToolLevel::Send, [
            'send_profile' => ['recipients' => ['to']] + self::PROFILE, 'input_schema' => $schema,
        ]);
        $arguments = ['to' => 'bob@example.com'];

        $this->assertRefused('recipient_blocked', $this->decide($tool, [$field => 'anna@example.com'] + $arguments));
        $this->assertRefused('bad_arguments', $this->decide($tool, [$field => 'Anna'] + $arguments));

        $five = array_map(fn (int $i) => "p{$i}@example.com", range(1, 5));
        $this->assertRefused('too_many_recipients', $this->decide($tool, [$field => $five] + $arguments));
    }

    public static function commonFields(): array
    {
        return [
            'declared' => ['bcc', ['type' => 'object', 'properties' => ['bcc' => ['type' => ['string', 'array']]]]],
            'not declared' => ['cc', []],
            'with a capital letter' => ['To', []],
        ];
    }

    #[DataProvider('spellings')]
    public function test_a_blocked_recipient_is_found_however_it_is_written(mixed $to): void
    {
        $this->person(['status' => 'bounced']);

        $this->assertRefused('recipient_blocked', $this->decide($this->tool(ToolLevel::Send), ['to' => $to]));
    }

    public static function spellings(): array
    {
        return [
            'with a name' => ['Anna <anna@example.com>'],
            'with a comma in the name' => ['"Nowak, Anna" <anna@example.com>'],
            'second in a text' => ["bob@example.com;\n anna@example.com"],
            'list of texts' => [['bob@example.com', ' ANNA@example.com ']],
            'object' => [['name' => 'Anna', 'email' => 'anna@example.com']],
            'list of objects' => [[['address' => 'bob@example.com'], ['address' => 'anna@example.com', 'name' => 'Anna']]],
            'nested object' => [[['emailAddress' => ['address' => 'anna@example.com']]]],
        ];
    }

    #[DataProvider('unreadableRecipients')]
    public function test_recipients_that_cannot_be_read_are_refused(mixed $to): void
    {
        $decision = $this->decide($this->tool(ToolLevel::Send), ['to' => $to]);

        $this->assertRefused('bad_arguments', $decision);
        $this->assertStringContainsString('to: ', $decision->message);
    }

    public static function unreadableRecipients(): array
    {
        return [
            'a name' => ['Anna'],
            'a quoted name part' => ['"anna"@example.com'],
            'a comment' => ['anna(x)@example.com'],
            'a dot at the end' => ['anna@example.com.'],
            'a hidden character' => ["anna\u{200B}@example.com"],
            'a scheme' => ['mailto:anna@example.com'],
            'a number' => [[7]],
            'an object without an address' => [[['id' => 7]]],
            'an address as a key' => [['anna@example.com' => 'Anna', 'email' => 'bob@example.com']],
            'escaped quotes around a recipient' => ['"\\"", anna@example.com, "\\"" <bob@example.org>'],
            'escaped quotes around twenty' => ['"\\"", '.implode(', ', array_map(fn (int $i) => "p{$i}@example.com", range(1, 20))).', "\\"" <bob@example.org>'],
            'an address as a name' => ['anna@example.com <bob@example.org>'],
            'an address in a quoted name' => ['"x, anna@example.com" <bob@example.org>'],
            'a full-width at sign' => ['anna＠example.com'],
            'a small at sign' => ['anna﹫example.com'],
            'a full-width at sign next to an address' => [['email' => 'bob@example.com', 'copy' => 'anna＠example.com']],
            'a full-width at sign in a key' => [['email' => 'bob@example.com', 'anna＠example.com' => 1]],
            'a domain that cannot be converted' => ['anna@-example-.com'],
            'one good and one not' => ['bob@example.com, Anna'],
        ];
    }

    public function test_a_tool_without_an_email_recipient_is_not_checked_for_addresses(): void
    {
        $this->person(['status' => 'bounced']);
        $tool = $this->tool(ToolLevel::Send, ['send_profile' => ['recipients' => ['to'], 'no_email_recipient' => true] + self::PROFILE]);

        $decision = $this->decide($tool, ['to' => '#sales']);

        $this->assertSame([Decision::EXECUTE, false], [$decision->kind, $decision->outsideBase]);
    }

    #[DataProvider('modes')]
    public function test_the_level_and_the_mode_decide(ToolLevel $level, OperatorMode $mode, string $expected, string $dry): void
    {
        $tool = $this->tool($level);
        $this->live($mode);

        $this->assertSame($expected, $this->decide($tool, task: $this->running(['mode' => $mode]))->kind);
        $this->assertSame($dry, $this->decide($tool, task: $this->running(['mode' => $mode, 'dry_run' => true]))->kind);
    }

    public static function modes(): iterable
    {
        foreach (OperatorMode::cases() as $mode) {
            yield "read, {$mode->value}" => [ToolLevel::Read, $mode, Decision::EXECUTE, Decision::EXECUTE];

            foreach ([ToolLevel::Write, ToolLevel::Send, ToolLevel::Destructive] as $level) {
                $expected = $mode === OperatorMode::Auto ? Decision::EXECUTE : Decision::ASK;

                yield "{$level->value}, {$mode->value}" => [$level, $mode, $expected, Decision::DRY_RUN];
            }
        }
    }

    /** A stricter setting reaches the tasks that go on, a looser one only the tasks started after it. */
    #[DataProvider('settingsChangedSinceTheStart')]
    public function test_the_stricter_of_the_task_and_the_settings_counts(array $started, array $now, string $expected): void
    {
        $task = $this->running(['mode' => $started[0], 'dry_run' => $started[1]]);
        $this->live(...$now);

        $this->assertSame($expected, $this->decide($this->tool(ToolLevel::Write), task: $task)->kind);
        $this->assertSame(Decision::EXECUTE, $this->decide($this->tool(ToolLevel::Read, ['name' => 'mail_read']), task: $task)->kind);
    }

    public static function settingsChangedSinceTheStart(): array
    {
        [$auto, $approval] = [OperatorMode::Auto, OperatorMode::Approval];

        return [
            'back to approval' => [[$auto, false], [$approval, false], Decision::ASK],
            'to full automatic' => [[$approval, false], [$auto, false], Decision::ASK],
            'simulation on, full automatic' => [[$auto, false], [$auto, true], Decision::DRY_RUN],
            'simulation on, approval' => [[$approval, false], [$approval, true], Decision::DRY_RUN],
            'simulation off' => [[$auto, true], [$auto, false], Decision::DRY_RUN],
        ];
    }
}
