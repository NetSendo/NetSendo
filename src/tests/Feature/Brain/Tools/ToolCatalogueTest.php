<?php

namespace Tests\Feature\Brain\Tools;

use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\User;
use App\Services\Brain\Tools\Data\SyncReport;
use App\Services\Brain\Tools\Data\ToolDefinition;
use App\Services\Brain\Tools\Enums\ToolLevel;
use App\Services\Brain\Tools\LevelSuggester;
use App\Services\Brain\Tools\SendProfile;
use App\Services\Brain\Tools\ToolCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ToolCatalogueTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private ToolCatalogue $catalogue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->catalogue = app(ToolCatalogue::class);
    }

    private function connection(?User $user = null): BrainConnection
    {
        return BrainConnection::create([
            'user_id' => ($user ?? $this->owner)->id,
            'name' => 'CRM server',
            'url' => 'https://tools.example.com/mcp',
            'auth' => 'oauth',
        ]);
    }

    private function definition(string $name, array $properties = [], ?string $description = 'Does a thing', array $annotations = []): ToolDefinition
    {
        return new ToolDefinition(
            name: $name,
            description: $description,
            inputSchema: ['type' => 'object', 'properties' => array_fill_keys($properties, ['type' => 'string'])],
            annotations: $annotations,
        );
    }

    private function sync(BrainConnection $connection, ToolDefinition ...$tools): SyncReport
    {
        return $this->catalogue->sync($connection, $tools);
    }

    private function tool(BrainConnection $connection, string $name): BrainConnectionTool
    {
        return $connection->tools()->where('name', $name)->firstOrFail();
    }

    private function row(BrainConnectionTool $tool, string $level, array $extra = []): array
    {
        return ['id' => $tool->id, 'level' => $level, 'definition_hash' => $tool->definition_hash, ...$extra];
    }

    private function profile(array $attributes = []): array
    {
        return [
            'recipients' => ['to'],
            'subject' => null,
            'text' => null,
            'html' => null,
            'reply_to' => null,
            'no_email_recipient' => false,
            ...$attributes,
        ];
    }

    /** A JSON column does not keep the order of object keys (MySQL sorts them its own way). */
    private function assertStoredProfile(array $expected, BrainConnectionTool $tool): void
    {
        $stored = $tool->fresh()->send_profile;
        ksort($expected);
        ksort($stored);

        $this->assertSame($expected, $stored);
    }

    /** @return list<string> keys of the validation errors */
    private function reviewErrors(BrainConnection $connection, array $rows): array
    {
        try {
            $this->catalogue->saveReview($connection, $rows);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                $this->assertStringStartsNotWith('brain.', $messages[0]);
            }

            return array_keys($e->errors());
        }

        return [];
    }

    public static function levels(): array
    {
        return [
            'read only hint' => [['readOnlyHint' => true], 'mail_list', 'read'],
            'send by name' => [[], 'mail_send', 'send'],
            'not destructive' => [['destructiveHint' => false], 'write_file', 'write'],
            'destructive' => [['destructiveHint' => true], 'delete_file', 'destructive'],
            'no hints' => [[], 'write_file', 'destructive'],
            'read only wins over the name' => [['readOnlyHint' => true], 'send_report', 'read'],
            'camel case' => [[], 'sendMessage', 'send'],
            'send even when destructive' => [['destructiveHint' => true], 'mail_send', 'send'],
            'send even when not destructive' => [['destructiveHint' => false], 'blog.publish', 'send'],
            'dash' => [[], 'thread-reply', 'send'],
            'capital run' => [[], 'SMSNotify', 'send'],
            'only whole words' => [['destructiveHint' => false], 'postpone_task', 'write'],
            'string is not a hint' => [['readOnlyHint' => 'true'], 'mail_list', 'destructive'],
        ];
    }

    #[DataProvider('levels')]
    public function test_level_suggestions(array $annotations, string $name, string $expected): void
    {
        $suggested = (new LevelSuggester)->suggest($this->definition($name, annotations: $annotations));

        $this->assertSame(ToolLevel::from($expected), $suggested);
    }

    public function test_send_profile_is_suggested_from_plain_field_names(): void
    {
        $schema = $this->definition('mail_send', ['to', 'cc', 'bcc', 'subject', 'text', 'html', 'reply_to_id', 'other'])->inputSchema;

        $profile = SendProfile::suggest($schema);

        $this->assertSame([
            'recipients' => ['to', 'cc', 'bcc'],
            'subject' => 'subject',
            'text' => 'text',
            'html' => 'html',
            'reply_to' => 'reply_to_id',
            'no_email_recipient' => false,
        ], $profile);
        $this->assertTrue(SendProfile::fits($profile, $schema));
        $this->assertFalse(SendProfile::fits($profile, $this->definition('mail_send', ['to'])->inputSchema));
    }

    public function test_no_send_profile_without_a_recipient_field(): void
    {
        $this->assertNull(SendProfile::suggest($this->definition('mail_send', ['subject', 'text'])->inputSchema));
        $this->assertNull(SendProfile::suggest([]));
        $this->assertNull(SendProfile::suggest(['properties' => 'to']));
        $this->assertFalse(SendProfile::fits($this->profile(), ['properties' => 'to']));
        $this->assertFalse(SendProfile::fits($this->profile(['recipients' => [['to']]]), ['properties' => ['to' => []]]));
        $this->assertFalse(SendProfile::fits($this->profile(['subject' => ['to']]), ['properties' => ['to' => []]]));
    }

    public function test_new_tools_arrive_switched_off_with_a_suggestion(): void
    {
        $connection = $this->connection();

        $report = $this->sync($connection, new ToolDefinition(
            name: 'mail_list',
            title: str_repeat('ż', 300),
            description: 'Lists mail',
            inputSchema: ['type' => 'object'],
            annotations: ['readOnlyHint' => true],
        ));

        $tool = $this->tool($connection, 'mail_list');
        $this->assertSame(['mail_list'], $report->added);
        $this->assertSame(0, $report->skipped);
        $this->assertSame(ToolLevel::Off, $tool->level);
        $this->assertSame(ToolLevel::Read, $tool->suggested_level);
        $this->assertSame(str_repeat('ż', 191), $tool->title);
        $this->assertSame('Lists mail', $tool->description);
        $this->assertSame(['type' => 'object'], $tool->input_schema);
        $this->assertSame(['readOnlyHint' => true], $tool->annotations);
        $this->assertNull($tool->send_profile);
        $this->assertNull($tool->changed_at);
        $this->assertNotNull($connection->fresh()->tools_synced_at);
    }

    public function test_a_changed_definition_keeps_the_level_and_remembers_the_old_one(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('find', description: 'Old'));
        $this->catalogue->saveReview($connection, [$this->row($this->tool($connection, 'find'), 'read')]);

        $report = $this->sync($connection, $this->definition('find', description: 'New'));

        $tool = $this->tool($connection, 'find');
        $this->assertSame(['find'], $report->changed);
        $this->assertSame([], $report->switchedOff);
        $this->assertSame(ToolLevel::Read, $tool->level);
        $this->assertSame('New', $tool->description);
        $this->assertNotNull($tool->changed_at);
        $this->assertSame('Old', $tool->previous_definition['description']);
    }

    public function test_a_second_change_before_a_review_keeps_the_reviewed_definition(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('find', description: 'A'));
        $this->sync($connection, $this->definition('find', description: 'B'));
        $since = $this->tool($connection, 'find')->changed_at;
        $this->travel(1)->hours();

        $report = $this->sync($connection, $this->definition('find', description: "B'"));

        $tool = $this->tool($connection, 'find');
        $this->assertSame(['find'], $report->changed);
        $this->assertSame("B'", $tool->description);
        $this->assertSame('A', $tool->previous_definition['description']);
        $this->assertEquals($since, $tool->changed_at);
    }

    public function test_a_definition_changed_back_has_nothing_left_to_review(): void
    {
        $connection = $this->connection();
        // A number such as 1.0 does not survive storage as written.
        $original = new ToolDefinition('find', description: 'A', inputSchema: ['maximum' => 1.0]);
        $this->sync($connection, $original);
        $this->sync($connection, $this->definition('find', description: 'B'));

        $report = $this->sync($connection, $original);

        $tool = $this->tool($connection, 'find');
        $this->assertSame('A', $tool->description);
        $this->assertNull($tool->changed_at);
        $this->assertNull($tool->previous_definition);
        // Nor anything to tell the owner about.
        $this->assertSame([], $report->changed);
    }

    public function test_the_same_definition_in_another_key_order_is_not_a_change(): void
    {
        $connection = $this->connection();
        $this->sync($connection, new ToolDefinition('find', 'Find', 'Finds', ['type' => 'object', 'properties' => []], ['a' => 1, 'b' => 2]));

        $report = $this->sync($connection, new ToolDefinition('find', 'Search', 'Finds', ['properties' => [], 'type' => 'object'], ['b' => 2, 'a' => 1]));

        $tool = $this->tool($connection, 'find');
        $this->assertSame([], $report->changed);
        $this->assertSame([], $report->added);
        $this->assertNull($tool->changed_at);
        $this->assertSame('Search', $tool->title);
    }

    public function test_a_send_tool_whose_profile_no_longer_fits_is_switched_off(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('mail_send', ['to', 'text']), $this->definition('sms_send', ['to']));
        $this->catalogue->saveReview($connection, [
            $this->row($this->tool($connection, 'mail_send'), 'send', ['send_profile' => $this->profile()]),
            $this->row($this->tool($connection, 'sms_send'), 'send', ['send_profile' => $this->profile()]),
        ]);

        $report = $this->sync($connection, $this->definition('mail_send', ['recipient', 'text']), $this->definition('sms_send', ['to', 'text']));

        $this->assertSame(['mail_send'], $report->switchedOff);
        $this->assertSame(ToolLevel::Off, $this->tool($connection, 'mail_send')->level);
        $this->assertSame(ToolLevel::Send, $this->tool($connection, 'sms_send')->level);
    }

    public function test_a_tool_gone_from_the_server_is_marked_missing_and_comes_back(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('find'));
        $this->catalogue->saveReview($connection, [$this->row($this->tool($connection, 'find'), 'read')]);

        $report = $this->sync($connection);
        $since = $this->tool($connection, 'find')->missing_at;

        $this->assertSame(['find'], $report->missing);
        $this->assertNotNull($since);

        $this->travel(1)->hours();
        $report = $this->sync($connection);

        $this->assertSame([], $report->missing);
        $this->assertEquals($since, $this->tool($connection, 'find')->missing_at);

        $report = $this->sync($connection, $this->definition('find'));

        $tool = $this->tool($connection, 'find');
        $this->assertNull($tool->missing_at);
        $this->assertNull($tool->changed_at);
        $this->assertSame(ToolLevel::Read, $tool->level);
        $this->assertSame([], $report->added);
    }

    public function test_a_switched_off_tool_that_disappears_is_deleted_and_returns_as_new(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('find'));

        $report = $this->sync($connection);

        $this->assertSame([], $report->missing);
        $this->assertSame(0, $connection->tools()->count());
        $this->assertSame(['find'], $this->sync($connection, $this->definition('find'))->added);
    }

    public function test_a_server_renaming_its_tools_does_not_grow_the_table(): void
    {
        $connection = $this->connection();

        foreach (range(1, 5) as $round) {
            $this->sync($connection, $this->definition("a_{$round}"), $this->definition("b_{$round}"));

            $this->assertSame(2, $connection->tools()->count());
        }
    }

    public function test_hostile_lists_do_not_break_the_sync(): void
    {
        $connection = $this->connection();
        $deep = [];
        for ($i = 0; $i < 150; $i++) {
            $deep = ['a' => $deep];
        }

        $report = $this->sync(
            $connection,
            $this->definition(''),
            $this->definition(str_repeat('n', 200)),
            $this->definition('dup', description: 'first'),
            $this->definition('dup', description: 'second'),
            $this->definition('huge', description: str_repeat('x', 70_000)),
            new ToolDefinition('deep', inputSchema: $deep),
            new ToolDefinition('infinite', inputSchema: ['maximum' => INF]),
            ...array_map(fn (int $i) => $this->definition("tool_{$i}"), range(1, 500)),
        );

        $this->assertSame(200, $connection->tools()->count());
        $this->assertCount(200, $report->added);
        $this->assertSame(507 - 200, $report->skipped);
        $this->assertSame('first', $this->tool($connection, 'dup')->description);
        $this->assertSame(0, $connection->tools()->whereIn('name', ['', 'huge', 'deep', 'infinite'])->count());
    }

    public function test_a_tool_the_catalogue_refuses_is_treated_as_gone(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('find', description: 'Old'), $this->definition('unused'));
        $this->catalogue->saveReview($connection, [$this->row($this->tool($connection, 'find'), 'read')]);

        $huge = str_repeat('ż', 40_000);
        $report = $this->sync($connection, $this->definition('find', description: $huge), $this->definition('unused', description: $huge));

        $tool = $this->tool($connection, 'find');
        $this->assertSame(2, $report->skipped);
        $this->assertSame(['find'], $report->missing);
        $this->assertSame(1, $connection->tools()->count());
        $this->assertNotNull($tool->missing_at);
        $this->assertSame('Old', $tool->description);
    }

    public function test_names_differing_only_by_case_are_different_tools(): void
    {
        $connection = $this->connection();

        $report = $this->sync($connection, $this->definition('find'), $this->definition('Find'));

        $this->assertSame(['find', 'Find'], $report->added);
        $this->assertSame(2, $connection->tools()->count());
    }

    public function test_names_the_database_holds_equal_are_skipped(): void
    {
        // MySQL ignores trailing spaces even in a binary collation; make sqlite do the same.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX tools_name_padded ON brain_connection_tools (brain_connection_id, rtrim(name))');
        }
        $connection = $this->connection();

        $report = $this->sync($connection, $this->definition('find'), $this->definition('find '), $this->definition('other'));

        $this->assertSame(['find', 'other'], $report->added);
        $this->assertSame(1, $report->skipped);
        $this->assertSame(2, $connection->tools()->count());
    }

    public function test_saving_the_review_enables_tools_and_clears_the_changed_mark(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('find', description: 'Old'));
        $this->sync($connection, $this->definition('find', description: 'New'));

        $this->catalogue->saveReview($connection, [$this->row($this->tool($connection, 'find'), 'write')]);

        $tool = $this->tool($connection, 'find');
        $this->assertSame(ToolLevel::Write, $tool->level);
        $this->assertNotNull($tool->reviewed_at);
        $this->assertNull($tool->changed_at);
        $this->assertNull($tool->previous_definition);
        $this->assertSame(1, $this->catalogue->enabledCount($this->owner->id));
    }

    public function test_a_review_of_a_definition_that_changed_meanwhile_is_refused(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('find', description: 'A'), $this->definition('other'));
        $seen = $this->tool($connection, 'find');
        $this->sync($connection, $this->definition('find', description: 'B'), $this->definition('other'));
        $changedAt = $this->tool($connection, 'find')->changed_at;

        $errors = $this->reviewErrors($connection, [
            $this->row($seen, 'read'),
            $this->row($this->tool($connection, 'other'), 'read'),
        ]);

        $tool = $this->tool($connection, 'find');
        $this->assertSame(['tools.0.definition_hash'], $errors);
        $this->assertEquals($changedAt, $tool->changed_at);
        $this->assertSame('A', $tool->previous_definition['description']);
        $this->assertSame(ToolLevel::Off, $tool->level);
        $this->assertNull($tool->reviewed_at);
        $this->assertSame(ToolLevel::Off, $this->tool($connection, 'other')->level);
    }

    public function test_a_review_row_without_the_definition_hash_is_refused(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('find'));
        $id = $this->tool($connection, 'find')->id;

        $this->assertSame(['tools.0.definition_hash'], $this->reviewErrors($connection, [['id' => $id, 'level' => 'read']]));
        $this->assertSame(ToolLevel::Off, $this->tool($connection, 'find')->level);
    }

    public function test_a_tool_of_another_connection_cannot_be_saved(): void
    {
        $mine = $this->connection();
        $theirs = $this->connection(User::factory()->create());
        $this->sync($mine, $this->definition('find'));
        $this->sync($theirs, $this->definition('find'));

        $errors = $this->reviewErrors($mine, [
            $this->row($this->tool($mine, 'find'), 'read'),
            $this->row($this->tool($theirs, 'find'), 'read'),
        ]);

        $this->assertSame(['tools.1.id'], $errors);
        $this->assertSame(ToolLevel::Off, $this->tool($mine, 'find')->level);
        $this->assertSame(ToolLevel::Off, $this->tool($theirs, 'find')->level);
    }

    public function test_an_unknown_level_is_refused(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('find'));
        $tool = $this->tool($connection, 'find');

        $this->assertSame(['tools.0.level'], $this->reviewErrors($connection, [$this->row($tool, 'admin')]));
        $this->assertSame(['tools.0.level'], $this->reviewErrors($connection, [$this->row($tool, 'read', ['level' => ['read']])]));
    }

    public function test_send_needs_a_fitting_profile_or_the_no_recipient_mark(): void
    {
        $connection = $this->connection();
        $this->sync($connection, $this->definition('mail_send', ['to']));
        $tool = $this->tool($connection, 'mail_send');

        foreach ([
            [],
            ['send_profile' => null],
            ['send_profile' => $this->profile(['recipients' => []])],
            ['send_profile' => $this->profile(['recipients' => ['email']])],
            ['send_profile' => $this->profile(['subject' => 'subject'])],
        ] as $extra) {
            $this->assertSame(['tools.0.send_profile'], $this->reviewErrors($connection, [$this->row($tool, 'send', $extra)]));
        }
        $this->assertSame(ToolLevel::Off, $tool->fresh()->level);

        $this->catalogue->saveReview($connection, [$this->row($tool, 'send', ['send_profile' => ['no_email_recipient' => true, 'junk' => 'x']])]);
        $this->assertStoredProfile($this->profile(['recipients' => [], 'no_email_recipient' => true]), $tool);

        $this->catalogue->saveReview($connection, [$this->row($tool, 'send', ['send_profile' => $this->profile()])]);
        $this->assertStoredProfile($this->profile(), $tool);

        // A row without the key keeps the stored profile.
        $this->catalogue->saveReview($connection, [$this->row($tool, 'send')]);
        $this->assertStoredProfile($this->profile(), $tool);
        $this->assertSame(ToolLevel::Send, $tool->fresh()->level);
    }

    public function test_the_account_limit_counts_tools_of_all_connections(): void
    {
        $a = $this->connection();
        $b = $this->connection();
        $this->sync($a, ...array_map(fn (int $i) => $this->definition("a_{$i}"), range(1, 39)));
        $this->sync($b, $this->definition('b_1'), $this->definition('b_2'));
        $this->catalogue->saveReview($a, $a->tools->map(fn ($tool) => $this->row($tool, 'read'))->all());
        // Missing tools and unusable connections still count; another account does not.
        $this->sync($a);
        $other = $this->connection(User::factory()->create());
        $this->sync($other, $this->definition('c_1'));
        $this->catalogue->saveReview($other, [$this->row($this->tool($other, 'c_1'), 'read')]);
        $this->assertSame(39, $this->catalogue->enabledCount($this->owner->id));

        $first = $this->tool($b, 'b_1');
        $second = $this->tool($b, 'b_2');

        $this->assertSame(['tools'], $this->reviewErrors($b, [$this->row($first, 'read'), $this->row($second, 'read')]));
        $this->assertSame(39, $this->catalogue->enabledCount($this->owner->id));

        $this->assertSame([], $this->reviewErrors($b, [$this->row($first, 'read'), $this->row($second, 'off')]));
        $this->assertSame([], $this->reviewErrors($b, [$this->row($first, 'write')]));
        $this->assertSame(40, $this->catalogue->enabledCount($this->owner->id));
    }
}
