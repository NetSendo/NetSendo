<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\AiExecutionLog;
use App\Models\AiGoal;
use App\Models\ApiKey;
use App\Models\BrainOperatorTask;
use App\Models\BrainProject;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Attachments\AttachmentStore;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectRecognition;
use App\Services\Brain\VoiceTranscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Brain\Operator\Concerns\RunsOperatorTasks;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/** The chat learns its project from the request or from the model call it makes anyway. */
class ProjectRecognitionTest extends TestCase
{
    // RunsOperatorTasks brings ActivatesGold
    use RefreshDatabase, RunsOperatorTasks, WorksWithProjects;

    private const CLASSIFICATION = "Classify the user's intent";

    private const BLOCK = 'PROJECTS of this account';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->brainUser();
    }

    protected function tearDown(): void
    {
        // Whatever a test did, the process holds no project after it
        $held = CurrentProject::id();

        parent::tearDown();

        $this->assertNull($held);
    }

    // --- The classification names the project -------------------------------------------------

    public function test_a_new_conversation_takes_the_project_the_model_names_without_another_call(): void
    {
        $this->fakeModel([]);
        $this->chat('write a mail to GAPLI customers')->assertOk();
        $callsWithoutProjects = count($this->prompts);

        $gapli = $this->project('GAPLI', ['description' => 'Dropshipping']);
        $this->prompts = [];
        $this->fakeModel([self::CLASSIFICATION => $this->intent($gapli->id)]);

        $response = $this->chat('write a mail to GAPLI customers', ['force_new' => true])->assertOk()
            ->assertJsonPath('project.id', $gapli->id)->assertJsonPath('project.notice', 'adopted')->assertJsonPath('project.choice', 'auto');

        $this->assertStringContainsString("- id {$gapli->id}: GAPLI — Dropshipping", $this->promptWith(self::CLASSIFICATION));
        $this->assertNotNull($this->promptWith('--- PROJECT: GAPLI ---'));
        $this->assertCount($callsWithoutProjects, $this->prompts);
        $this->assertSame($gapli->id, AiConversation::find($response->json('conversation_id'))->brain_project_id);
    }

    public function test_an_automatic_conversation_moves_and_one_chosen_by_hand_does_not(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $this->fakeModel([self::CLASSIFICATION => $this->intent($b->id)]);

        $auto = $this->conversation(['brain_project_id' => $a->id]);
        $this->chat('now for B', ['conversation_id' => $auto->id])
            ->assertJsonPath('project.notice', 'moved')->assertJsonPath('project.id', $b->id)
            ->assertJsonPath('project.other', ['id' => $a->id, 'name' => 'A']);
        $this->assertSame($b->id, $auto->fresh()->brain_project_id);

        $manual = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual']);
        $this->chat('now for B', ['conversation_id' => $manual->id])
            ->assertJsonPath('project.notice', 'hint')->assertJsonPath('project.id', $a->id)
            ->assertJsonPath('project.other', ['id' => $b->id, 'name' => 'B']);
        $this->assertSame($a->id, $manual->fresh()->brain_project_id);
    }

    public function test_a_comparison_with_another_project_is_not_a_move(): void
    {
        [$a] = [$this->project('A'), $this->project('B')];
        $this->fakeModel([self::CLASSIFICATION => $this->intent($a->id)]);
        $conversation = $this->conversation(['brain_project_id' => $a->id]);

        $this->chat('and how does this look in B?', ['conversation_id' => $conversation->id])
            ->assertJsonPath('project.id', $a->id)->assertJsonPath('project.notice', null);

        $prompt = $this->promptWith(self::CLASSIFICATION);
        $this->assertStringContainsString("Current project of this conversation: A (id {$a->id})", $prompt);
        $this->assertStringContainsString('Comparing with another project or mentioning it is not a move.', $prompt);
    }

    public static function wrongIds(): array
    {
        return [
            'a foreign project' => ['foreign'], 'an unknown id' => [999999], 'a name' => ['GAPLI'], 'a negative number' => [-1],
            'a float' => [1.5], 'an empty array' => [[]], 'an array with an id' => ['own in an array'], 'true' => [true], 'null' => [null],
        ];
    }

    public function test_the_answer_in_a_project_is_written_from_its_description_rules_and_knowledge(): void
    {
        $gapli = $this->project('GAPLI', ['description' => 'Dropshipping for small shops', 'rules' => 'Always formal']);
        $netsendo = $this->project('NetSendo', ['rules' => 'Never formal']);
        $this->entry('Gapli offer', $gapli, 'products');
        $this->entry('Shared address', null);
        $this->entry('NetSendo pricing', $netsendo, 'products');
        $this->fakeModel([self::CLASSIFICATION => $this->intent($gapli->id)]);

        $this->chat('write a mail to our customers', ['conversation_id' => $this->conversation(['brain_project_id' => $gapli->id])->id])
            ->assertOk()->assertJsonPath('project.id', $gapli->id);

        $answers = array_values(array_diff($this->promptsWith('--- PROJECT: GAPLI ---'), $this->promptsWith(self::CLASSIFICATION)));
        $this->assertNotEmpty($answers);
        foreach (['What it sells and to whom: Dropshipping for small shops', 'Always formal', '[project: GAPLI] Gapli offer', '[shared] Shared address'] as $part) {
            $this->assertStringContainsString($part, $answers[0]);
        }
        // Nothing of the other project reaches any request of this message
        $this->assertSame([], $this->promptsWith('NetSendo pricing'));
        $this->assertSame([], $this->promptsWith('Never formal'));
    }

    public function test_a_conversation_chosen_by_hand_reads_a_named_project_with_its_label(): void
    {
        [$gapli, $netsendo] = [$this->project('GAPLI'), $this->project('NetSendo')];
        $this->entry('Gapli offer', $gapli, 'products');
        $this->entry('Pricing of the mailer', $netsendo, 'products');
        $this->fakeModel([self::CLASSIFICATION => $this->intent($netsendo->id)]);
        $conversation = $this->conversation(['brain_project_id' => $gapli->id, 'project_choice' => 'manual']);

        $this->chat('write the offer for NetSendo', ['conversation_id' => $conversation->id])
            ->assertJsonPath('project.notice', 'hint')->assertJsonPath('project.id', $gapli->id)
            ->assertJsonPath('project.other', ['id' => $netsendo->id, 'name' => 'NetSendo']);

        $this->assertSame($gapli->id, $conversation->fresh()->brain_project_id);
        $answers = array_values(array_diff($this->promptsWith('--- PROJECT: GAPLI ---'), $this->promptsWith(self::CLASSIFICATION)));
        $this->assertStringContainsString('[project: NetSendo] Pricing of the mailer', $answers[0] ?? '');
    }

    #[DataProvider('wrongIds')]
    public function test_a_wrong_project_id_from_the_model_is_ignored(mixed $id): void
    {
        $a = $this->project('A');
        $b = $this->project('GAPLI');
        $id = match ($id) {
            'foreign' => $this->foreignProject()->id,
            'own in an array' => [$b->id],
            default => $id,
        };
        $this->fakeModel([self::CLASSIFICATION => $this->intent($id)]);
        $conversation = $this->conversation(['brain_project_id' => $a->id]);

        $this->chat('hello', ['conversation_id' => $conversation->id])->assertOk()
            ->assertJsonPath('message', 'Brain answer')
            ->assertJsonPath('project.id', $a->id)->assertJsonPath('project.notice', null);

        $this->assertSame([$a->id, 'auto'], [$conversation->fresh()->brain_project_id, $conversation->fresh()->project_choice]);
    }

    public function test_an_answer_without_a_project_id_names_none(): void
    {
        $this->project('GAPLI');
        $this->fakeModel([self::CLASSIFICATION => '{"requires_agent": false, "intent": "question"}']);

        // The name stands in the message, but the model was asked and saw no project
        $this->chat('compare us with GAPLI please')->assertJsonPath('project.id', null)->assertJsonPath('project.notice', 'unrecognised');
    }

    public function test_an_archived_project_does_not_break_the_chat(): void
    {
        $a = $this->project('A', ['archived_at' => now()]);
        $this->project('B');
        $this->fakeModel([self::CLASSIFICATION => $this->intent($a->id)]);
        $conversation = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual']);

        $this->chat('hello', ['conversation_id' => $conversation->id])->assertOk()
            ->assertJsonPath('message', 'Brain answer')
            ->assertJsonPath('project.id', null)->assertJsonPath('project.notice', 'gone')
            ->assertJsonPath('project.other', ['id' => null, 'name' => 'A']);

        $this->assertStringContainsString('Current project of this conversation: none', $this->promptWith(self::CLASSIFICATION));
        $this->assertNull($this->promptWith('--- PROJECT:'));
    }

    public function test_a_project_deleted_while_the_model_names_it_does_not_break_the_answer(): void
    {
        $a = $this->project('A');
        $b = $this->project('B');
        $this->fakeModel([self::CLASSIFICATION => function () use ($b) {
            $this->deleteElsewhere($b);

            return $this->intent($b->id);
        }]);
        $conversation = $this->conversation(['brain_project_id' => $a->id]);

        $this->chat('for B', ['conversation_id' => $conversation->id])->assertOk()
            ->assertJsonPath('type', 'message')->assertJsonPath('message', 'Brain answer')
            ->assertJsonPath('project.id', $a->id)->assertJsonPath('project.notice', null);
    }

    public function test_a_project_deleted_while_the_answer_is_written_leaves_rows_without_one(): void
    {
        $a = $this->project('A');
        $this->fakeModel([
            self::CLASSIFICATION => $this->intent($a->id),
            '--- PROJECT: A ---' => function () use ($a) {
                $this->deleteElsewhere($a);

                return 'Written for A';
            },
        ]);
        $conversation = $this->conversation(['brain_project_id' => $a->id]);

        $this->chat('hello', ['conversation_id' => $conversation->id])->assertOk()->assertJsonPath('message', 'Written for A');

        $this->assertNull($conversation->fresh()->brain_project_id);
        $this->assertNull(AiExecutionLog::where('action', 'process_message')->sole()->brain_project_id);
    }

    // --- The text the model reads --------------------------------------------------------------

    public function test_the_block_lists_the_active_projects_of_the_account(): void
    {
        $gapli = $this->project("GAPLI\n[shop]", ['aliases' => ['gapli.com', "Gapli\nsklep"], 'description' => "Sells\n\n  to shops", 'sort_order' => 1]);
        $long = $this->project('Voxiora', ['description' => str_repeat('ż', 161), 'sort_order' => 2]);
        $plain = $this->project('Telofia', ['sort_order' => 3]);
        $this->project('Old one', ['archived_at' => now()]);
        $this->foreignProject();
        $recognition = app(ProjectRecognition::class);

        $expected = <<<TEXT
        PROJECTS of this account (separate businesses of the owner):
        - id {$gapli->id}: GAPLI (shop) (also: gapli.com, Gapli sklep) — Sells to shops
        - id {$long->id}: Voxiora — %s
        - id {$plain->id}: Telofia
        Current project of this conversation: %s
        Add to your JSON: "project_id": the id of the project this message is for, or null.
        Keep the current project unless the message is clearly for another one. Comparing with another project or mentioning it is not a move. A product named only as the tool to work in ("set up an autoresponder in NetSendo for the GAPLI list") is not the project.
        TEXT;
        $description = str_repeat('ż', 160);

        $this->assertSame(sprintf($expected, $description, 'none'), $recognition->promptBlock($this->user, $this->conversation()));
        $this->assertSame(
            sprintf($expected, $description, "GAPLI (shop) (id {$gapli->id})"),
            $recognition->promptBlock($this->user, $this->conversation(['brain_project_id' => $gapli->id])),
        );
        $this->assertSame('', $recognition->promptBlock($this->user, $this->conversation(['project_choice' => 'manual'])));
    }

    public function test_the_classification_ends_with_the_block(): void
    {
        $this->project('A');
        $this->fakeModel([self::CLASSIFICATION => $this->intent(null)]);
        $this->chat('hello');

        $block = app(ProjectRecognition::class)->promptBlock($this->user, $this->conversation());
        $this->assertStringEndsWith("contextual response.\n\n{$block}", $this->promptWith(self::CLASSIFICATION));
    }

    // --- The request chooses the project -------------------------------------------------------

    public function test_the_request_can_choose_the_project_and_refuses_a_foreign_one(): void
    {
        $a = $this->project('A');
        $this->fakeModel([self::CLASSIFICATION => $this->intent($a->id)]);

        $id = $this->chat('hello', ['project' => $a->id])->assertJsonPath('project.choice', 'manual')->json('conversation_id');
        $this->assertNotNull($this->promptWith('--- PROJECT: A ---'));

        $this->prompts = [];
        $this->chat('hello again', ['conversation_id' => $id, 'project' => 'none'])->assertOk()->assertJsonPath('project.id', null);
        $this->assertSame([null, 'manual'], [AiConversation::find($id)->brain_project_id, AiConversation::find($id)->project_choice]);
        $this->assertNotNull($this->promptWith(self::CLASSIFICATION));
        $this->assertNull($this->promptWith(self::BLOCK));

        $this->chat('hello', ['conversation_id' => $id, 'project' => 'auto'])->assertJsonPath('project.choice', 'auto');

        foreach (['brain.api.chat', 'brain.api.chat.stream'] as $route) {
            foreach ([$this->foreignProject()->id, 'A', 1.5, [$a->id]] as $wrong) {
                $this->postJson(route($route), ['message' => 'hello', 'project' => $wrong])->assertStatus(422)->assertJsonValidationErrors('project');
            }
        }
    }

    public function test_a_request_that_chooses_nothing_leaves_the_choice_alone(): void
    {
        $a = $this->project('A');
        $this->fakeModel([self::CLASSIFICATION => $this->intent(null)]);
        $conversation = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual']);

        foreach ([[], ['project' => null]] as $given) {
            $this->chat('hello', ['conversation_id' => $conversation->id, ...$given])->assertJsonPath('project.choice', 'manual')->assertJsonPath('project.id', $a->id);
        }

        $this->chat('hello', ['force_new' => true])->assertJsonPath('project.choice', 'auto')->assertJsonPath('project.id', null);
    }

    public function test_a_voice_message_takes_part_like_a_typed_one(): void
    {
        $this->activateGold();
        $a = $this->project('A');
        $this->fakeModel([self::CLASSIFICATION => $this->intent($a->id)]);
        $this->mock(VoiceTranscriptionService::class)->shouldReceive('transcribe')->andReturn('hello');
        $say = fn (array $extra = []) => $this->actingAs($this->user)->post(
            route('brain.api.chat.voice'),
            ['audio' => UploadedFile::fake()->create('voice.mp3', 5, 'audio/mpeg'), ...$extra],
            ['Accept' => 'application/json'],
        );

        $say(['force_new' => '1'])->assertOk()->assertJsonPath('project.id', $a->id)->assertJsonPath('project.notice', 'adopted');
        $say(['force_new' => '1', 'project' => (string) $a->id])->assertOk()->assertJsonPath('project.choice', 'manual')->assertJsonPath('project.id', $a->id);
        $say(['project' => (string) $this->foreignProject()->id])->assertStatus(422)->assertJsonValidationErrors('project');
    }

    public static function waysToEnd(): array
    {
        return ['deleted' => ['delete'], 'deleted by another process' => ['delete elsewhere'], 'archived by another process' => ['archive elsewhere']];
    }

    #[DataProvider('waysToEnd')]
    public function test_a_chosen_project_that_ends_while_the_stream_hands_over_is_told(string $way): void
    {
        $this->fakeStreams();
        $a = $this->project('A');
        $this->project('B');
        $this->fakeModel([self::CLASSIFICATION => function () use ($a, $way) {
            $this->end($a, $way);

            return json_encode(['requires_agent' => true, 'agent' => 'campaign', 'intent' => 'campaign', 'task_type' => 'campaign']);
        }]);

        $sent = $this->streamed('create a campaign', ['project' => $a->id]);

        $last = end($sent);
        $this->assertTrue($last['done']);
        $this->assertNotSame('', $sent[0]['delta']);
        $this->assertSame([null, 'auto', 'gone', ['id' => null, 'name' => 'A']], [
            $last['project']['id'], $last['project']['choice'], $last['project']['notice'], $last['project']['other'],
        ]);
        $conversation = AiConversation::sole();
        $this->assertSame([null, 'auto'], [$conversation->brain_project_id, $conversation->project_choice]);
    }

    #[DataProvider('waysToEnd')]
    public function test_a_chosen_project_that_ends_before_the_choice_counts_as_not_chosen(string $way): void
    {
        $this->activateGold();
        $b = $this->project('B');
        $this->fakeModel([self::CLASSIFICATION => $this->intent(null)]);
        $ending = null;
        // The transcription runs between the check of the request and the choice
        $this->mock(VoiceTranscriptionService::class)->shouldReceive('transcribe')->andReturnUsing(function () use (&$ending, $way) {
            $this->end($ending, $way);

            return 'hello';
        });
        $kept = $this->conversation(['brain_project_id' => $b->id, 'project_choice' => 'manual']);

        foreach ([['force_new' => '1', 'state' => [null, 'auto']], ['conversation_id' => $kept->id, 'state' => [$b->id, 'manual']]] as $i => $case) {
            $ending = $this->project("A{$i}");
            $state = $case['state'];
            unset($case['state']);

            $this->actingAs($this->user)->post(
                route('brain.api.chat.voice'),
                ['audio' => UploadedFile::fake()->create('voice.mp3', 5, 'audio/mpeg'), 'project' => (string) $ending->id, ...$case],
                ['Accept' => 'application/json'],
            )->assertOk()->assertJsonPath('message', 'Brain answer')
                ->assertJsonPath('project.id', $state[0])->assertJsonPath('project.choice', $state[1]);
        }
    }

    public function test_a_choice_is_applied_once_when_the_stream_hands_over(): void
    {
        $this->fakeStreams();
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $this->fakeModel([self::CLASSIFICATION => function () use ($b) {
            // The owner chooses again in another tab while the model answers
            app(ProjectRecognition::class)->choose(AiConversation::sole(), $this->user, $b->id);

            return json_encode(['requires_agent' => true, 'agent' => 'campaign', 'intent' => 'campaign', 'task_type' => 'campaign']);
        }]);

        $sent = $this->streamed('create a campaign', ['project' => $a->id]);

        $this->assertSame([$b->id, 'manual'], [end($sent)['project']['id'], end($sent)['project']['choice']]);
    }

    // --- Paths that ask no model ---------------------------------------------------------------

    public function test_a_short_follow_up_takes_a_named_project(): void
    {
        $gapli = $this->project('GAPLI');
        $this->fakeModel([]);
        $conversation = $this->conversation(['context' => ['awaiting_continuation' => true]]);

        $this->chat('for GAPLI please', ['conversation_id' => $conversation->id])
            ->assertJsonPath('project.id', $gapli->id)->assertJsonPath('project.notice', 'adopted');

        $this->assertNull($this->promptWith(self::CLASSIFICATION));
        $this->assertNotNull($this->promptWith('--- PROJECT: GAPLI ---'));
    }

    public function test_a_situation_analysis_runs_in_the_named_project(): void
    {
        $gapli = $this->project('GAPLI');
        $this->fakeModel([]);

        $this->chat('situation analysis of GAPLI')->assertOk()->assertJsonPath('project.id', $gapli->id);

        $this->assertNull($this->promptWith(self::CLASSIFICATION));
        $this->assertSame($gapli->id, AiExecutionLog::where('action', 'process_message')->sole()->brain_project_id);
    }

    public function test_a_failed_classification_leaves_the_name_in_the_message(): void
    {
        $gapli = $this->project('GAPLI');

        foreach (['no json at all', fn () => throw new RuntimeException('down')] as $i => $answer) {
            $this->fakeModel([self::CLASSIFICATION => $answer]);

            $this->chat("Is GAPLI doing well {$i}?", ['force_new' => true])->assertOk()
                ->assertJsonPath('message', 'Brain answer')
                ->assertJsonPath('project.id', $gapli->id)->assertJsonPath('project.notice', 'adopted');
        }
    }

    public function test_files_without_words_are_answered_and_settled(): void
    {
        Storage::fake('local');
        config(['netsendo.brain_attachments.enabled' => true]);
        $this->fakeStreams();
        $a = $this->project('A');
        $this->fakeModel([]);
        $photo = fn () => app(AttachmentStore::class)
            ->store($this->user, base_path('tests/Fixtures/brain-attachments/photo.jpg'), 'photo.jpg', 'web')->id;

        $this->chat('', ['attachments' => [$photo()], 'force_new' => true])->assertOk()
            ->assertJsonPath('message', 'Brain answer')->assertJsonPath('project.id', null)->assertJsonPath('project.notice', 'unrecognised');

        $sent = $this->streamed('', ['attachments' => [$photo()], 'force_new' => true, 'project' => $a->id]);
        $this->assertSame([$a->id, null], [end($sent)['project']['id'], end($sent)['project']['notice']]);
        $this->assertNull($this->promptWith(self::CLASSIFICATION));
    }

    public function test_an_answer_to_an_agent_keeps_the_flags_of_the_conversation_in_step(): void
    {
        $this->project('A');
        $this->fakeModel([]);
        $conversation = $this->conversation(['context' => [
            'pending_agent' => 'campaign', 'pending_intent' => ['agent' => 'campaign', 'intent' => 'a campaign'], 'project_gone' => 'Old',
        ]]);

        $this->chat('about shoes', ['conversation_id' => $conversation->id])->assertOk()->assertJsonPath('project.notice', 'gone');

        $context = $conversation->fresh()->context;
        $this->assertArrayNotHasKey('project_gone', $context);
        $this->assertArrayNotHasKey('pending_agent', $context);
        $this->assertNull($this->promptWith(self::CLASSIFICATION));
    }

    public function test_the_intent_an_agent_keeps_holds_no_project_id(): void
    {
        // Without a licence Brain only advises and asks for no details
        $this->activateGold();
        $a = $this->project('A');
        $this->fakeModel([self::CLASSIFICATION => json_encode([
            'requires_agent' => true, 'agent' => 'campaign', 'intent' => 'campaign', 'task_type' => 'campaign', 'project_id' => $a->id,
        ])]);

        $id = $this->chat('create a campaign')->assertOk()->assertJsonPath('type', 'info_request')
            ->assertJsonPath('project.id', $a->id)->json('conversation_id');

        $this->assertArrayNotHasKey('project_id', AiConversation::find($id)->context['pending_intent']);
    }

    // --- The operator --------------------------------------------------------------------------

    public function test_a_tool_task_starts_in_the_project_the_classification_named(): void
    {
        $this->useOperator();
        $a = $this->project('A');
        $this->fakeModel([self::CLASSIFICATION => json_encode([
            'requires_agent' => true, 'agent' => 'operator', 'intent' => 'mail', 'project_id' => $a->id,
        ])]);
        $this->model->then($this->says('Done for A.'));

        $this->chat('Check the mailbox of A', ['conversation_id' => $this->conversation->id])->assertOk()
            ->assertJsonPath('project.id', $a->id)->assertJsonPath('project.notice', 'adopted');

        $this->assertSame($a->id, BrainOperatorTask::sole()->brain_project_id);
        $this->assertCount(1, $this->promptsWith(self::CLASSIFICATION));

        // A reply to the operator is classified once as well, a fixed one not at all
        $b = $this->project('B');
        $this->prompts = [];
        $this->fakeModel([self::CLASSIFICATION => $this->intent($b->id)]);
        $this->model->then($this->says('Done for B.'));
        $this->chat('And what about the mailbox of B?', ['conversation_id' => $this->conversation->id])
            ->assertJsonPath('project.id', $b->id)->assertJsonPath('project.notice', 'moved');
        $this->assertCount(1, $this->promptsWith(self::CLASSIFICATION));

        $this->prompts = [];
        $this->model->then($this->says('Yes it is.'));
        $this->chat('yes', ['conversation_id' => $this->conversation->id])->assertJsonPath('project.id', $b->id)->assertJsonPath('project.notice', null);
        $this->assertSame([], $this->prompts);
        $this->assertSame([$a->id, $b->id, $b->id], BrainOperatorTask::orderBy('id')->pluck('brain_project_id')->all());
    }

    public function test_a_stop_word_ends_the_task_and_settles(): void
    {
        $this->useOperator();
        $a = $this->project('A');
        $this->conversation->update(['brain_project_id' => $a->id]);
        $this->fakeModel([self::CLASSIFICATION => json_encode(['requires_agent' => true, 'agent' => 'operator', 'intent' => 'mail'])]);
        $this->model->then($this->calls($this->mail()));
        $this->chat('Write to Anna', ['conversation_id' => $this->conversation->id])->assertJsonPath('operator_task.status', 'waiting_approval');

        $this->chat('stop', ['conversation_id' => $this->conversation->id])->assertOk()
            ->assertJsonPath('operator_task.status', 'stopped')->assertJsonPath('project.id', $a->id);
    }

    // --- Goals ---------------------------------------------------------------------------------

    public function test_goal_detection_names_the_project_where_no_classification_runs(): void
    {
        $this->activateGold();
        $a = $this->project('A');
        $this->fakeModel([
            'HIGH-LEVEL GOAL' => '{"is_goal": true, "title": "Grow", "confidence": 0.9, "project_id": '.$a->id.'}',
            'Decompose this goal' => '{"plans": []}',
        ]);

        $result = app(AgentOrchestrator::class)->processMessage('grow the A list to 1000 people', $this->user, 'api');

        $this->assertSame([$a->id, 'adopted'], [$result['project']['id'], $result['project']['notice']]);
        $this->assertSame($a->id, AiGoal::latest('id')->first()->brain_project_id);
        $this->assertStringContainsString(self::BLOCK, $this->promptWith('HIGH-LEVEL GOAL'));
        $this->assertNotNull($this->promptWith('--- PROJECT: A ---'));
        $this->assertNull($this->promptWith(self::CLASSIFICATION));
    }

    public function test_what_is_no_goal_takes_the_project_from_the_classification(): void
    {
        $this->activateGold();
        $a = $this->project('A');
        $this->fakeModel(['HIGH-LEVEL GOAL' => '{"is_goal": false, "project_id": null}', self::CLASSIFICATION => $this->intent($a->id)]);

        $result = app(AgentOrchestrator::class)->processMessage('how is A doing?', $this->user, 'api');

        $this->assertSame([$a->id, 'adopted'], [$result['project']['id'], $result['project']['notice']]);
        // Goal detection, classification, answer and title, as without projects
        $this->assertCount(4, $this->prompts);
    }

    public function test_a_goal_that_fails_is_settled_once(): void
    {
        $this->activateGold();
        $a = $this->project('A');
        $this->fakeModel([
            'HIGH-LEVEL GOAL' => '{"is_goal": true, "title": "Grow", "confidence": 0.9, "project_id": '.$a->id.'}',
            self::CLASSIFICATION => $this->intent($a->id),
        ]);
        AiGoal::creating(fn () => throw new RuntimeException('no goals'));

        $result = app(AgentOrchestrator::class)->processMessage('grow the A list to 1000 people', $this->user, 'api');

        // A second settling would find the project taken already and say nothing
        $this->assertSame([$a->id, 'adopted'], [$result['project']['id'], $result['project']['notice']]);
    }

    // --- The stream ----------------------------------------------------------------------------

    public function test_a_streamed_answer_logs_under_the_project_of_the_conversation(): void
    {
        $this->fakeStreams();
        $this->fakeModel([]);
        $a = $this->project('A');
        $conversation = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual']);

        $this->streamed('hello', ['conversation_id' => $conversation->id]);

        $this->assertSame([$a->id], AiExecutionLog::where('user_id', $this->user->id)->pluck('brain_project_id')->unique()->values()->all());
        $this->assertNotNull(AiExecutionLog::where('action', 'stream_message')->first());
        $this->assertNull(CurrentProject::id());
    }

    public function test_the_stream_tells_the_project_in_its_last_event_only(): void
    {
        $this->fakeStreams();
        $a = $this->project('A');
        $this->fakeModel([self::CLASSIFICATION => $this->intent($a->id)]);

        $plain = $this->chat('hello', ['force_new' => true])->json('project');
        $this->prompts = [];
        $sent = $this->streamed('hello', ['force_new' => true]);

        $last = array_pop($sent);
        $this->assertTrue($last['done']);
        $this->assertSame($plain, $last['project']);
        $this->assertNotEmpty($sent);
        foreach ($sent as $event) {
            $this->assertSame(['delta'], array_keys($event));
        }
        $this->assertNotNull($this->promptWith('--- PROJECT: A ---'));
        $this->assertCount(1, $this->promptsWith(self::CLASSIFICATION));
        $this->assertSame([$a->id], AiConversation::pluck('brain_project_id')->unique()->all());
    }

    public function test_a_request_the_stream_hands_over_is_settled_once(): void
    {
        $this->fakeStreams();
        $a = $this->project('A');
        $this->fakeModel([self::CLASSIFICATION => json_encode([
            'requires_agent' => true, 'agent' => 'campaign', 'intent' => 'campaign', 'task_type' => 'campaign', 'project_id' => $a->id,
        ])]);

        $sent = $this->streamed('create a campaign');
        $this->assertSame([$a->id, 'adopted'], [end($sent)['project']['id'], end($sent)['project']['notice']]);

        // The stream has classified a situation analysis before it hands it over
        $sent = $this->streamed('situation analysis', ['force_new' => true]);
        $this->assertSame([$a->id, 'adopted'], [end($sent)['project']['id'], end($sent)['project']['notice']]);
        $this->assertCount(2, $this->promptsWith(self::CLASSIFICATION));
    }

    public function test_a_stream_ends_in_its_project_when_the_conversation_has_moved_on(): void
    {
        $this->fakeStreams();
        $this->fakeModel([], 'A long enough answer');
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $conversation = $this->conversation(['brain_project_id' => $a->id]);

        CurrentProject::run($b, function () use ($b, $conversation) {
            $stream = app(AgentOrchestrator::class)->streamConversation('hello', $this->user, 'web', $conversation->id);
            $this->assertSame('A long', $stream->current());

            // Moved in another tab while the answer is still coming
            $conversation->fresh()->update(['brain_project_id' => $b->id]);
            while ($stream->valid()) {
                $stream->next();
            }

            $this->assertSame($b->id, CurrentProject::id());
        });

        $this->assertSame($a->id, AiExecutionLog::where('action', 'stream_message')->sole()->brain_project_id);
        $this->assertSame([$a->id], AiExecutionLog::where('user_id', $this->user->id)->pluck('brain_project_id')->unique()->values()->all());
        $this->assertSame($b->id, $conversation->fresh()->brain_project_id);
    }

    public function test_a_stream_the_reader_leaves_is_kept_in_the_project(): void
    {
        $this->fakeStreams();
        $this->fakeModel([], 'A long enough answer');
        $a = $this->project('A');
        $outer = $this->project('Outer');
        $conversation = $this->conversation(['brain_project_id' => $a->id]);

        CurrentProject::run($outer, function () use ($a, $outer, $conversation) {
            $stream = app(AgentOrchestrator::class)->streamConversation('hello', $this->user, 'web', $conversation->id);
            $this->assertSame($outer->id, CurrentProject::id());

            $this->assertSame('A long', $stream->current());
            unset($stream);

            $this->assertSame($outer->id, CurrentProject::id());
            $this->assertSame($a->id, AiExecutionLog::where('action', 'stream_message_partial')->sole()->brain_project_id);
        });
    }

    public function test_the_process_holds_no_project_after_an_error(): void
    {
        $a = $this->project('A');
        $this->fakeModel([self::CLASSIFICATION => $this->intent($a->id), '--- PROJECT: A ---' => fn () => throw new RuntimeException('down')]);

        // The decision was made before the answer broke, so it is still told
        $this->chat('hello')->assertOk()->assertJsonPath('type', 'error')->assertJsonPath('project.notice', 'adopted');
        $this->assertNull(CurrentProject::id());

        // What the orchestrator does not catch
        AiConversation::creating(fn () => throw new RuntimeException('no conversations'));
        try {
            app(AgentOrchestrator::class)->processMessage('hello', $this->user, 'web', null, true);
            $this->fail('Nothing was thrown.');
        } catch (RuntimeException) {
            $this->assertNull(CurrentProject::id());
        }
    }

    // --- Conversations ------------------------------------------------------------------------

    public function test_conversations_tell_their_project_and_hide_the_flags(): void
    {
        $a = $this->project('A');
        $in = $this->spoken(['brain_project_id' => $a->id, 'project_choice' => 'manual', 'context' => [
            'kept' => 'yes', 'project_gone' => 'Old', 'project_unrecognised_told' => true, 'project_inherited' => true,
        ]]);
        $out = $this->spoken();

        $list = $this->actingAs($this->user)->getJson(route('brain.api.conversations'))->assertOk()->json('data');
        $rows = array_column($list, null, 'id');
        $this->assertSame([['id' => $a->id, 'name' => 'A'], 'manual'], [$rows[$in->id]['project'], $rows[$in->id]['project_choice']]);
        $this->assertSame([null, 'auto'], [$rows[$out->id]['project'], $rows[$out->id]['project_choice']]);
        $this->assertSame(['kept' => 'yes'], $rows[$in->id]['context']);

        $this->getJson(route('brain.api.conversations.show', $in->id))->assertOk()
            ->assertJsonPath('project', ['id' => $a->id, 'name' => 'A'])->assertJsonPath('project_choice', 'manual')
            ->assertJsonPath('context', ['kept' => 'yes']);
        $this->putJson(route('brain.api.conversations.update', $in->id), ['title' => 'New'])->assertOk()
            ->assertJsonPath('context', ['kept' => 'yes'])->assertJsonPath('title', 'New');

        // Only hidden, the next message still needs them
        $this->assertTrue($in->fresh()->context['project_inherited']);
    }

    public function test_conversations_are_filtered_by_project(): void
    {
        $a = $this->project('A');
        $old = $this->project('Old', ['archived_at' => now()]);
        $inA = $this->spoken(['brain_project_id' => $a->id]);
        $inOld = $this->spoken(['brain_project_id' => $old->id]);
        $none = $this->spoken();
        $this->actingAs($this->user);
        $ids = fn (string $query) => $this->getJson(route('brain.api.conversations').$query)->assertOk()->json('data.*.id');

        $this->assertEqualsCanonicalizing([$inA->id, $inOld->id, $none->id], $ids(''));
        $this->assertSame([$inA->id], $ids("?project={$a->id}"));
        $this->assertSame([$inOld->id], $ids("?project={$old->id}"));
        $this->assertSame([$none->id], $ids('?project=none'));

        foreach ([$this->foreignProject()->id, 999999, 'auto', '-1'] as $wrong) {
            $this->getJson(route('brain.api.conversations')."?project={$wrong}")->assertStatus(422)->assertJsonValidationErrors('project');
        }
    }

    public function test_a_conversation_is_moved_by_hand_with_or_without_a_title(): void
    {
        $a = $this->project('A');
        $conversation = $this->spoken(['title' => 'Kept']);
        $url = route('brain.api.conversations.update', $conversation->id);
        $this->actingAs($this->user);

        $this->putJson($url, ['project' => $a->id])->assertOk()->assertJsonPath('title', 'Kept')
            ->assertJsonPath('project', ['id' => $a->id, 'name' => 'A'])->assertJsonPath('project_choice', 'manual');
        $this->assertSame([$a->id, 'manual'], [$conversation->fresh()->brain_project_id, $conversation->fresh()->project_choice]);

        $this->putJson($url, ['title' => 'Both', 'project' => 'none'])->assertOk()->assertJsonPath('title', 'Both')
            ->assertJsonPath('project', null)->assertJsonPath('project_choice', 'manual');
        $this->putJson($url, ['project' => 'auto'])->assertOk()->assertJsonPath('project_choice', 'auto');

        $this->putJson($url, ['title' => 'Refused', 'project' => $this->foreignProject()->id])->assertStatus(422);
        $this->putJson($url, ['title' => '', 'project' => $a->id])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->putJson($url, ['project' => null])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->assertSame('Both', $conversation->fresh()->title);
    }

    // --- The public API ------------------------------------------------------------------------

    public function test_the_api_chooses_and_shows_projects(): void
    {
        $a = $this->project('A');
        $this->fakeModel([self::CLASSIFICATION => $this->intent(null)]);
        $key = $this->apiKey();

        $id = $this->postJson('/api/v1/brain/conversations', ['title' => 'T', 'project' => $a->id], $key)->assertCreated()
            ->assertJsonPath('project', ['id' => $a->id, 'name' => 'A'])->assertJsonPath('project_choice', 'manual')->json('id');
        $this->postJson('/api/v1/brain/conversations', [], $key)->assertCreated()
            ->assertJsonPath('project', null)->assertJsonPath('project_choice', 'auto');
        $this->postJson('/api/v1/brain/conversations', ['project' => $this->foreignProject()->id], $key)->assertStatus(422);

        $this->postJson('/api/v1/brain/chat', ['message' => 'hello', 'conversation_id' => $id], $key)->assertOk()->assertJsonPath('project.id', $a->id);
        $this->getJson("/api/v1/brain/conversations?project={$a->id}", $key)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.project.name', 'A');
        $this->getJson('/api/v1/brain/conversations?project=999999', $key)->assertStatus(422);
        $this->putJson("/api/v1/brain/conversations/{$id}", ['project' => 'none'], $key)->assertOk()->assertJsonPath('project', null);
    }

    public function test_the_api_of_an_account_without_active_projects_shows_none(): void
    {
        $this->project('Old', ['archived_at' => now()]);
        $this->fakeModel([]);
        $key = $this->apiKey();
        $conversation = $this->spoken(['channel' => 'api', 'context' => ['project_unrecognised_told' => true]]);

        $bodies = [
            $this->postJson('/api/v1/brain/conversations', ['title' => 'T'], $key)->assertCreated()->json(),
            $this->putJson("/api/v1/brain/conversations/{$conversation->id}", ['title' => 'New'], $key)->assertOk()->json(),
            $this->getJson("/api/v1/brain/conversations/{$conversation->id}", $key)->assertOk()->json(),
            // As before this parameter existed
            $this->getJson('/api/v1/brain/conversations?project=999999', $key)->assertOk()->json('data.0'),
            $this->postJson('/api/v1/brain/chat', ['message' => 'hello', 'conversation_id' => $conversation->id], $key)->assertOk()->json(),
        ];

        foreach ($bodies as $body) {
            $this->assertArrayNotHasKey('project', $body);
            $this->assertArrayNotHasKey('project_choice', $body);
            $this->assertArrayNotHasKey('project_unrecognised_told', $body['context'] ?? []);
        }
    }

    // --- Accounts apart -----------------------------------------------------------------------

    public function test_an_account_without_projects_sees_no_trace_of_them(): void
    {
        $this->project('A');
        $this->foreignProject();
        BrainProject::where('user_id', $this->user->id)->delete();
        app(ProjectDirectory::class)->forget();
        $this->fakeModel([]);

        $this->chat('hello')->assertOk()->assertJsonMissingPath('project');

        $this->assertNotEmpty($this->prompts);
        $this->assertNoTrace();
    }

    public function test_the_stream_of_an_account_without_projects_sees_no_trace_of_them(): void
    {
        $this->fakeStreams();
        $this->fakeModel([]);
        $this->streamed('hello');
        $callsBefore = count($this->prompts);

        $this->project('A');
        $this->foreignProject();
        BrainProject::where('user_id', $this->user->id)->delete();
        app(ProjectDirectory::class)->forget();
        $this->prompts = [];
        $sent = $this->streamed('hello', ['force_new' => true]);

        $this->assertTrue(end($sent)['done']);
        $this->assertArrayNotHasKey('project', end($sent));
        $this->assertGreaterThan(0, $callsBefore);
        $this->assertCount($callsBefore, $this->prompts);
        $this->assertNoTrace();
    }

    public function test_projects_of_another_account_reach_no_prompt_and_no_answer(): void
    {
        $this->project('A');
        $foreign = $this->foreignProject();
        $this->fakeModel([self::CLASSIFICATION => $this->intent($foreign->id)]);

        $response = $this->chat('a mail for Foreign')->assertOk()->assertJsonPath('project.id', null);

        $this->assertStringNotContainsString('"Foreign"', $response->getContent());
        $this->assertNull($this->promptWith("id {$foreign->id}: Foreign"));
        $this->assertNull($this->promptWith('--- PROJECT:'));
    }

    // --- Helpers -------------------------------------------------------------------------------

    private function intent(mixed $projectId): string
    {
        return json_encode(['requires_agent' => false, 'intent' => 'question', 'task_type' => 'general', 'project_id' => $projectId]);
    }

    /** @return list<string> */
    private function promptsWith(string $needle): array
    {
        return array_values(array_filter($this->prompts, fn (string $prompt) => str_contains($prompt, $needle)));
    }

    /** Another process deletes the project: what this one has read stays as it was. */
    private function deleteElsewhere(BrainProject $project): void
    {
        app(ProjectRecognition::class)->releaseConversations($project);
        BrainProject::whereKey($project->id)->delete();
    }

    private function end(BrainProject $project, string $way): void
    {
        match ($way) {
            'delete' => $project->delete(),
            'delete elsewhere' => $this->deleteElsewhere($project),
            'archive elsewhere' => BrainProject::whereKey($project->id)->update(['archived_at' => now()]),
        };
    }

    private function assertNoTrace(): void
    {
        foreach ([self::BLOCK, '--- PROJECT:', '[project:', '[shared]', '"project_id"', 'Foreign'] as $mark) {
            $this->assertNull($this->promptWith($mark), $mark);
        }
    }

    /** From here on the user of the test is the owner of a tool server with a scripted model. */
    private function useOperator(): void
    {
        $this->setUpOperator();
        $this->user = $this->owner;
        AiBrainSettings::getForUser($this->user->id)->update(['work_mode' => 'manual']);
    }

    /** A conversation with a message; without one it is not listed. */
    private function spoken(array $attributes = []): AiConversation
    {
        $conversation = $this->conversation(['last_activity_at' => now(), ...$attributes]);
        $conversation->addMessage('user', 'Hello');

        return $conversation;
    }

    private function apiKey(): array
    {
        return ['Authorization' => 'Bearer '.ApiKey::generate($this->user->id, 'Agent', ['brain:read', 'brain:write'])['key']];
    }
}
