<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\User;
use App\Services\AI\Tools\ToolSpec;
use App\Services\Brain\Operator\Internal\InternalTools;
use App\Services\Brain\Operator\Toolbox;
use App\Services\Brain\Operator\ToolboxBuilder;
use App\Services\Brain\Operator\ToolNamer;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Brain\Operator\Concerns\MakesOperatorRecords;
use Tests\TestCase;

class ToolboxTest extends TestCase
{
    use MakesOperatorRecords, RefreshDatabase;

    private const NAME = '/^[a-z][a-z0-9_]{0,63}$/';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
    }

    private function connect(?User $user = null, array $attributes = []): BrainConnection
    {
        return BrainConnection::create([
            'user_id' => ($user ?? $this->owner)->id, 'name' => 'Mail', 'url' => 'https://tools.example.com/mcp',
            'auth' => 'none', 'status' => ConnectionStatus::Connected, ...$attributes,
        ]);
    }

    private function tool(BrainConnection $connection, string $name, array $attributes = []): BrainConnectionTool
    {
        return $connection->tools()->create([
            'name' => $name, 'definition_hash' => str_repeat('a', 64), 'level' => ToolLevel::Read, ...$attributes,
        ]);
    }

    private function toolbox(): Toolbox
    {
        return app(ToolboxBuilder::class)->forChat($this->owner);
    }

    /** @return string[] */
    private function names(Toolbox $toolbox): array
    {
        return array_map(fn (ToolSpec $spec) => $spec->name, $toolbox->specs());
    }

    /** @return string[] */
    private function externalNames(Toolbox $toolbox): array
    {
        return array_values(array_filter($this->names($toolbox), fn (string $name) => str_starts_with($name, 'c')));
    }

    public function test_names_are_safe_for_every_provider(): void
    {
        $this->assertSame('c7_mail_list', ToolNamer::name('c7', 'Mail.List', []));

        $long = str_repeat('mail.list-', 12);
        $this->assertSame(120, strlen($long));
        $name = ToolNamer::name('c7', $long, []);
        $this->assertSame(64, strlen($name));
        $this->assertStringEndsWith('_'.substr(sha1($long), 0, 6), $name);

        foreach ([$long, 'wyślij pocztę', '7', '', '邮件', "a\nb"] as $toolName) {
            $this->assertMatchesRegularExpression(self::NAME, ToolNamer::name('c7', $toolName, []));
        }
    }

    public function test_a_name_already_taken_gets_an_ending(): void
    {
        $second = ToolNamer::name('c7', 'mail_list', ['c7_mail_list']);
        $this->assertSame('c7_mail_list_'.substr(sha1('mail_list'), 0, 6), $second);

        // A server can offer a tool named like the ending, too
        $third = ToolNamer::name('c7', 'mail_list', ['c7_mail_list', $second]);
        $this->assertNotContains($third, ['c7_mail_list', $second]);
        $this->assertMatchesRegularExpression(self::NAME, $third);
    }

    public function test_tools_whose_names_differ_in_a_replaced_character_stay_apart(): void
    {
        $connection = $this->connect();
        $dot = $this->tool($connection, 'mail.list');
        $underscore = $this->tool($connection, 'mail_list');
        $toolbox = $this->toolbox();

        $names = $this->externalNames($toolbox);
        $this->assertCount(2, array_unique($names));
        $this->assertEqualsCanonicalizing(
            [$dot->id, $underscore->id],
            array_map(fn (string $name) => $toolbox->resolve($name)->connectionToolId, $names),
        );
    }

    public function test_a_tool_of_a_connection_is_shown_and_resolved(): void
    {
        $schema = ['type' => 'object', 'properties' => ['to' => ['type' => 'string']], 'required' => ['to']];
        $connection = $this->connect();
        $tool = $this->tool($connection, 'mail_send', [
            'level' => ToolLevel::Send, 'description' => str_repeat('ż', 1200), 'input_schema' => $schema,
        ]);
        $toolbox = $this->toolbox();
        $name = "c{$connection->id}_mail_send";

        $spec = collect($toolbox->specs())->firstWhere('name', $name);
        $this->assertSame(str_repeat('ż', 1000), $spec->description);
        // A database may keep the keys of an object in another order
        $this->assertEquals($schema, $spec->schema);

        $resolved = $toolbox->resolve($name);
        $this->assertSame('external', $resolved->kind);
        $this->assertSame($tool->id, $resolved->connectionToolId);
        $this->assertNull($resolved->internalKey);
        $this->assertSame(ToolLevel::Send, $resolved->level);
        $this->assertSame('Mail · mail_send', $resolved->label);
        $this->assertNull($toolbox->resolve('mail_send'));
    }

    public function test_the_label_fits_the_call_record(): void
    {
        $this->tool($this->connect(attributes: ['name' => str_repeat('ż', 120)]), str_repeat('a', 150));
        $toolbox = $this->toolbox();

        $this->assertSame(191, mb_strlen($toolbox->resolve($this->externalNames($toolbox)[0])->label));
    }

    public function test_the_built_in_tools_are_always_there(): void
    {
        $toolbox = $this->toolbox();

        $this->assertFalse($toolbox->isEmpty());
        $this->assertSame(
            ['ns_find_person', 'ns_person_card', 'ns_person_threads', 'ns_search_knowledge', 'ns_list_offers'],
            $this->names($toolbox),
        );

        $resolved = $toolbox->resolve('ns_find_person');
        $this->assertSame('internal', $resolved->kind);
        $this->assertSame('find_person', $resolved->internalKey);
        $this->assertNull($resolved->connectionToolId);
        $this->assertSame('NetSendo · find_person', $resolved->label);

        foreach (app(InternalTools::class)->all() as $tool) {
            $this->assertSame(ToolLevel::Read, $tool->level());
            $this->assertInstanceOf($tool::class, app(InternalTools::class)->find($tool->key()));
            $this->assertMatchesRegularExpression(self::NAME, $tool->spec()->name);
        }
        $this->assertNull(app(InternalTools::class)->find('nothing'));
    }

    public function test_only_tools_that_may_be_used_are_in(): void
    {
        $usable = $this->connect();
        $this->tool($usable, 'on');
        $this->tool($usable, 'off', ['level' => ToolLevel::Off]);
        $this->tool($usable, 'gone', ['missing_at' => now()]);
        $this->tool($this->connect(attributes: ['paused_at' => now()]), 'paused');
        $this->tool($this->connect(attributes: ['status' => ConnectionStatus::NeedsReauth]), 'signed_out');
        $this->tool($this->connect(User::factory()->create()), 'foreign');
        $this->tool($this->connect(User::factory()->create(['admin_user_id' => $this->owner->id])), 'member');

        $this->assertSame(["c{$usable->id}_on"], $this->externalNames($this->toolbox()));
    }

    public function test_the_order_does_not_depend_on_when_tools_were_added(): void
    {
        [$first, $second] = [$this->connect(), $this->connect()];
        $this->tool($second, 'a');
        $this->tool($first, 'b');
        $this->tool($first, 'a');
        $this->tool($first, 'B');

        $names = $this->externalNames($this->toolbox());
        $this->assertSame(["c{$first->id}_b", "c{$first->id}_a"], array_slice($names, 0, 2));
        $this->assertStringStartsWith("c{$first->id}_b_", $names[2]);
        $this->assertSame("c{$second->id}_a", $names[3]);
    }

    public function test_the_set_of_a_task_survives_storage_unchanged(): void
    {
        $connection = $this->connect();
        $this->tool($connection, 'no_schema');
        $this->tool($connection, 'empty', ['input_schema' => ['type' => 'object', 'properties' => []]]);
        $tool = $this->tool($connection, 'typed', [
            'description' => 'Reads ż',
            'input_schema' => ['type' => 'object', 'required' => ['n'], 'properties' => [
                'n' => ['type' => 'number', 'default' => 1.0, 'maximum' => 0.1],
                '0' => ['type' => 'string'],
            ]],
        ]);
        $toolbox = $this->toolbox();
        $task = $this->operatorTask($this->owner, ['tool_scope' => $toolbox->toArray()]);

        // The list shown to the model is the one from the start, whatever the server offers now
        $tool->update(['description' => 'Changed', 'level' => ToolLevel::Off]);
        $restored = Toolbox::fromArray($task->fresh()->tool_scope);

        $this->assertSame(serialize($toolbox->specs()), serialize($restored->specs()));
        $this->assertSame($toolbox->toArray(), $restored->toArray());
        foreach ($this->names($toolbox) as $name) {
            $this->assertEquals($toolbox->resolve($name), $restored->resolve($name));
        }
        $this->assertSame(ToolLevel::Read, $restored->resolve("c{$connection->id}_typed")->level);
    }

    /** MySQL keeps a json column with its keys in an order of its own; a schema must not notice. */
    public function test_the_set_survives_a_database_that_reorders_keys(): void
    {
        $this->tool($this->connect(), 'typed', ['input_schema' => [
            'type' => 'object', 'required' => ['n'], 'properties' => ['n' => ['type' => 'number']],
        ]]);
        $toolbox = $this->toolbox();
        $sorted = array_map(function (array $tool) {
            ksort($tool);

            return $tool;
        }, $toolbox->toArray());
        foreach ($sorted as $tool) {
            // Nothing nested that the database could put in another order
            $this->assertSame([], array_filter($tool, is_array(...)));
        }

        $this->assertSame(serialize($toolbox->specs()), serialize(Toolbox::fromArray($sorted)->specs()));
    }

    public function test_an_empty_set(): void
    {
        $toolbox = Toolbox::fromArray([]);

        $this->assertTrue($toolbox->isEmpty());
        $this->assertSame([], $toolbox->specs());
        $this->assertNull($toolbox->resolve('ns_find_person'));
    }
}
