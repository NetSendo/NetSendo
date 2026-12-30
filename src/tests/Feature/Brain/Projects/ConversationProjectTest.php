<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\AiConversation;
use App\Models\BrainProject;
use App\Models\User;
use App\Rules\BrainProjectChoice;
use App\Services\Brain\ConversationManager;
use App\Services\Brain\Projects\ProjectDecision;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectRecognition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/** How a conversation gets its project, and what the owner is told about it. */
class ConversationProjectTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    private ProjectRecognition $recognition;

    private ProjectDirectory $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['locale' => 'en']);
        $this->recognition = app(ProjectRecognition::class);
        $this->directory = app(ProjectDirectory::class);
    }

    public function test_an_archived_project_leaves_the_conversation(): void
    {
        $a = $this->project('A');
        $conversation = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual']);
        $a->update(['archived_at' => now()]);
        $this->directory->forget();

        $decision = $this->recognition->settle($conversation, $this->user, null, true, 'hello');

        $this->assertDecision($decision, $conversation, null, 'auto', 'gone', null, 'A');
    }

    public function test_the_rows_below_apply_to_the_message_after_the_project_is_gone(): void
    {
        $a = $this->project('A');
        $b = $this->project('B');
        $conversation = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual']);
        $a->update(['archived_at' => now()]);

        $first = $this->recognition->settle($conversation, $this->user, $b, true, 'for B');
        $this->assertDecision($first, $conversation, null, 'auto', 'gone', null, 'A');

        $second = $this->recognition->settle($conversation->fresh(), $this->user, $b, true, 'for B');
        $this->assertDecision($second, $conversation, $b, 'auto', 'adopted', null, null);
    }

    public function test_a_conversation_with_no_project_chosen_by_hand_stays_so(): void
    {
        $a = $this->project('A');
        $conversation = $this->conversation(['project_choice' => 'manual']);

        $decision = $this->recognition->settle($conversation, $this->user, $a, true, 'for A');

        $this->assertDecision($decision, $conversation, null, 'manual', null, null, null);
    }

    public function test_a_project_chosen_by_hand_stays_and_another_one_is_hinted(): void
    {
        $p = $this->project('P');
        $q = $this->project('Q');
        $conversation = $this->conversation(['brain_project_id' => $p->id, 'project_choice' => 'manual']);

        $decision = $this->recognition->settle($conversation, $this->user, $q, true, 'for Q');

        $this->assertDecision($decision, $conversation, $p, 'manual', 'hint', $q->id, 'Q');
    }

    public function test_a_project_chosen_by_hand_says_nothing_about_itself_or_about_nothing(): void
    {
        $p = $this->project('P');
        $conversation = $this->conversation(['brain_project_id' => $p->id, 'project_choice' => 'manual']);

        foreach ([$p, null] as $recognised) {
            $decision = $this->recognition->settle($conversation->fresh(), $this->user, $recognised, true, 'hello');

            $this->assertDecision($decision, $conversation, $p, 'manual', null, null, null);
        }
    }

    public function test_an_automatic_conversation_takes_the_recognised_project_and_says_so(): void
    {
        $q = $this->project('Q');
        $conversation = $this->conversation();

        $decision = $this->recognition->settle($conversation, $this->user, $q, true, 'for Q');

        $this->assertDecision($decision, $conversation, $q, 'auto', 'adopted', null, null);
    }

    public function test_an_automatic_conversation_moves_to_another_project_and_says_so(): void
    {
        $p = $this->project('P');
        $q = $this->project('Q');
        $conversation = $this->conversation(['brain_project_id' => $p->id]);

        $decision = $this->recognition->settle($conversation, $this->user, $q, true, 'for Q');

        $this->assertDecision($decision, $conversation, $q, 'auto', 'moved', $p->id, 'P');
    }

    public function test_an_automatic_conversation_stays_and_says_nothing(): void
    {
        $p = $this->project('P');
        $conversation = $this->conversation(['brain_project_id' => $p->id]);

        foreach ([$p, null] as $recognised) {
            $decision = $this->recognition->settle($conversation->fresh(), $this->user, $recognised, true, 'hello');

            $this->assertDecision($decision, $conversation, $p, 'auto', null, null, null);
        }
    }

    public function test_no_project_is_told_once_per_conversation(): void
    {
        $this->project('A');
        $conversation = $this->conversation(['context' => ['kept' => 'yes']]);

        $first = $this->recognition->settle($conversation, $this->user, null, true, 'hello');
        $this->assertDecision($first, $conversation, null, 'auto', 'unrecognised', null, null);

        $this->assertNull($this->recognition->settle($conversation->fresh(), $this->user, null, true, 'again')->notice);
        $this->assertEquals(['kept' => 'yes', 'project_unrecognised_told' => true], $conversation->fresh()->context);
    }

    public function test_without_a_model_a_single_named_project_is_taken_and_two_are_not(): void
    {
        $a = $this->project('GAPLI');
        $this->project('NetSendo');

        $this->assertSame($a->id, $this->recognition->settle($this->conversation(), $this->user, null, false, 'mail for gapli')->project?->id);
        $this->assertNull($this->recognition->settle($this->conversation(), $this->user, null, false, 'gapli and netsendo')->project);
    }

    public function test_a_name_in_the_message_does_not_move_a_conversation_that_has_a_project(): void
    {
        $p = $this->project('GAPLI');
        $this->project('NetSendo');
        $conversation = $this->conversation(['brain_project_id' => $p->id]);

        $decision = $this->recognition->settle($conversation, $this->user, null, false, 'mail for netsendo');

        $this->assertDecision($decision, $conversation, $p, 'auto', null, null, null);
    }

    public function test_a_name_in_the_message_is_not_read_when_a_model_was_asked(): void
    {
        $this->project('GAPLI');
        $conversation = $this->conversation();

        $decision = $this->recognition->settle($conversation, $this->user, null, true, 'mail for gapli');

        $this->assertDecision($decision, $conversation, null, 'auto', 'unrecognised', null, null);
    }

    public function test_an_account_without_projects_gets_no_decision(): void
    {
        $conversation = $this->conversation();
        $before = $conversation->fresh()->getAttributes();

        $this->assertNull($this->recognition->settle($conversation, $this->user, null, true, 'hello'));
        $this->assertSame($before, $conversation->fresh()->getAttributes());
    }

    public function test_projects_of_another_account_are_neither_recognised_nor_counted(): void
    {
        $foreign = $this->foreignProject();

        $this->assertNull($this->recognition->settle($this->conversation(), $this->user, $foreign, true, 'hello'));

        $own = $this->project('Own');
        $conversation = $this->conversation(['brain_project_id' => $own->id]);
        $decision = $this->recognition->settle($conversation, $this->user, $foreign, true, 'for Foreign');

        $this->assertDecision($decision, $conversation, $own, 'auto', null, null, null);
    }

    public function test_an_unchanged_conversation_is_not_written(): void
    {
        $p = $this->project('P');
        $id = $this->conversation(['brain_project_id' => $p->id, 'context' => ['b' => 1, 'a' => 2]])->id;
        $conversation = AiConversation::find($id);
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (str_starts_with(strtolower($query->sql), 'update')) {
                $writes[] = $query->sql;
            }
        });

        $this->recognition->settle($conversation, $this->user, $p, true, 'hello');

        $this->assertSame([], $writes);
    }

    public function test_deleting_a_project_puts_its_conversations_back_to_automatic(): void
    {
        $a = $this->project('A');
        $b = $this->project('B');
        $ids = [];
        foreach (['manual', 'auto', 'manual'] as $choice) {
            $ids[] = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => $choice, 'context' => ['kept' => 'yes']])->id;
        }
        $other = $this->conversation(['brain_project_id' => $b->id, 'project_choice' => 'manual']);

        $a->delete();

        foreach ($ids as $id) {
            $conversation = AiConversation::find($id);
            $this->assertNull($conversation->brain_project_id);
            $this->assertSame('auto', $conversation->project_choice);
            $this->assertEquals(['kept' => 'yes', 'project_gone' => 'A'], $conversation->context);
        }
        $this->assertSame([$b->id, 'manual', null], [$other->fresh()->brain_project_id, $other->fresh()->project_choice, $other->fresh()->context]);
    }

    public function test_a_deleted_project_is_told_once_and_then_the_automatic_rows_apply(): void
    {
        $a = $this->project('A');
        $b = $this->project('B');
        $conversation = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual', 'context' => ['kept' => 'yes']]);
        $a->delete();

        $first = $this->recognition->settle($conversation->fresh(), $this->user, $b, true, 'for B');
        $this->assertDecision($first, $conversation, null, 'auto', 'gone', null, 'A');
        $this->assertSame(['kept' => 'yes'], $conversation->fresh()->context);

        $second = $this->recognition->settle($conversation->fresh(), $this->user, $b, true, 'for B');
        $this->assertDecision($second, $conversation, $b, 'auto', 'adopted', null, null);
    }

    public function test_a_conversation_loaded_before_its_project_was_deleted_is_read_again(): void
    {
        $a = $this->project('A');
        $this->project('B');
        $id = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual', 'context' => ['kept' => 'yes']])->id;
        $stale = AiConversation::find($id);
        $a->delete();

        $first = $this->recognition->settle($stale, $this->user, null, true, 'hello');
        $this->assertDecision($first, $stale, null, 'auto', 'gone', null, 'A');
        $this->assertSame(['kept' => 'yes'], $stale->fresh()->context);

        $this->assertNotSame('gone', $this->recognition->settle($stale->fresh(), $this->user, null, true, 'again')->notice);
    }

    public function test_reading_again_keeps_other_unsaved_changes(): void
    {
        $a = $this->project('A');
        $conversation = $this->conversation(['brain_project_id' => $a->id]);
        $conversation->title = 'Unsaved';

        $this->recognition->settle($conversation, $this->user, $a, true, 'hello');

        $this->assertSame('Unsaved', $conversation->title);
    }

    public function test_deleting_the_only_project_in_the_panel_is_still_told(): void
    {
        $a = $this->project('A');
        $conversation = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual']);

        $this->actingAs($this->user)->deleteJson(route('brain.api.projects.destroy', $a->id))->assertOk();
        $this->assertSame('auto', $conversation->fresh()->project_choice);

        $decision = $this->recognition->settle($conversation->fresh(), $this->user, null, true, 'hello');
        $this->assertDecision($decision, $conversation, null, 'auto', 'gone', null, 'A');
        $this->assertNull($this->recognition->settle($conversation->fresh(), $this->user, null, true, 'again'));
    }

    public function test_a_new_choice_by_hand_drops_the_news_of_a_deleted_project(): void
    {
        $a = $this->project('A');
        $b = $this->project('B');
        $conversation = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual']);
        $a->delete();
        $conversation = $conversation->fresh();

        $this->recognition->choose($conversation, $this->user, $b->id);

        $decision = $this->recognition->settle($conversation->fresh(), $this->user, null, true, 'hello');
        $this->assertDecision($decision, $conversation, $b, 'manual', null, null, null);
    }

    public function test_choosing_sets_the_project_and_the_choice(): void
    {
        $a = $this->project('A');
        $b = $this->project('B');
        $conversation = $this->conversation();

        $this->recognition->choose($conversation, $this->user, $a->id);
        $this->assertStored($conversation, $a->id, 'manual');

        $this->recognition->choose($conversation, $this->user, 'auto');
        $this->assertStored($conversation, $a->id, 'auto');

        $this->recognition->choose($conversation, $this->user, (string) $b->id);
        $this->assertStored($conversation, $b->id, 'manual');

        $this->recognition->choose($conversation, $this->user, 'none');
        $this->assertStored($conversation, null, 'manual');
    }

    public function test_choosing_a_project_that_is_not_the_users_active_one_throws(): void
    {
        $archived = $this->project('Old', ['archived_at' => now()]);
        $conversation = $this->conversation();

        foreach ([$this->foreignProject()->id, $archived->id, 'abc', -1] as $id) {
            try {
                $this->recognition->choose($conversation, $this->user, $id);
                $this->fail("Chose {$id}");
            } catch (InvalidArgumentException) {
                $this->assertStored($conversation, null, 'auto');
            }
        }
    }

    public function test_the_rule_accepts_an_own_active_project_auto_and_none(): void
    {
        $a = $this->project('A');
        $archived = $this->project('Old', ['archived_at' => now()]);
        $foreign = $this->foreignProject();
        $this->actingAs($this->user);
        $passes = fn (mixed $value) => Validator::make(['project' => $value], ['project' => [new BrainProjectChoice]])->passes();

        foreach ([$a->id, (string) $a->id, 'auto', 'none'] as $value) {
            $this->assertTrue($passes($value), var_export($value, true));
        }

        foreach ([$archived->id, $foreign->id, -1, '-1', "{$a->id} apples", [$a->id], ['auto'], true, null, 1.5, 'AUTO'] as $value) {
            $this->assertFalse($passes($value), var_export($value, true));
        }
    }

    public function test_the_rule_reads_the_user_an_api_key_signed_in_on_the_request(): void
    {
        $a = $this->project('A');
        request()->setUserResolver(fn () => $this->user);

        $this->assertTrue(Validator::make(['project' => $a->id], ['project' => [new BrainProjectChoice]])->passes());
    }

    public function test_a_new_telegram_conversation_keeps_the_project_chosen_by_hand(): void
    {
        $a = $this->project('A');
        $this->conversation(['channel' => 'telegram', 'brain_project_id' => $a->id, 'project_choice' => 'manual', 'last_activity_at' => now()->subHours(5)]);

        $next = app(ConversationManager::class)->createNewConversation($this->user, 'telegram');

        $this->assertSame([$a->id, 'manual'], [$next->brain_project_id, $next->project_choice]);
        $this->assertStored($next, $a->id, 'manual');
        $first = $this->recognition->settle($next, $this->user, null, false, 'hello');
        $this->assertDecision($first, $next, $a, 'manual', 'inherited', null, null);
        $this->assertNull($this->recognition->settle($next->fresh(), $this->user, null, false, 'again')->notice);
        $this->assertNull(app(ConversationManager::class)->createNewConversation($this->user, 'web')->brain_project_id);
    }

    public function test_another_notice_stands_for_the_reminder(): void
    {
        $a = $this->project('A');
        $b = $this->project('B');
        $conversation = $this->conversation(['brain_project_id' => $a->id, 'project_choice' => 'manual', 'context' => ['project_inherited' => true]]);

        $this->assertSame('hint', $this->recognition->settle($conversation, $this->user, $b, true, 'for B')->notice);
        $this->assertNull($this->recognition->settle($conversation->fresh(), $this->user, null, true, 'again')->notice);
    }

    public function test_no_project_chosen_by_hand_is_inherited_without_a_reminder(): void
    {
        $this->project('A');
        $this->conversation(['channel' => 'telegram', 'project_choice' => 'manual', 'last_activity_at' => now()->subHours(5)]);

        $next = app(ConversationManager::class)->createNewConversation($this->user, 'telegram');

        $this->assertStored($next, null, 'manual');
        $this->assertNull($this->recognition->settle($next, $this->user, null, false, 'hello')->notice);
    }

    public function test_only_the_latest_telegram_conversation_of_the_user_is_inherited_from(): void
    {
        $a = $this->project('A');
        $manual = ['channel' => 'telegram', 'brain_project_id' => $a->id, 'project_choice' => 'manual'];
        $this->conversation([...$manual, 'last_activity_at' => now()->subHours(9)]);
        $this->conversation(['channel' => 'telegram', 'brain_project_id' => $a->id, 'last_activity_at' => now()->subHours(5)]);
        // Newer, but of another channel or of another account
        $this->conversation([...$manual, 'channel' => 'web', 'last_activity_at' => now()]);
        $foreign = $this->foreignProject();
        $this->conversation([...$manual, 'user_id' => $foreign->user_id, 'brain_project_id' => $foreign->id, 'last_activity_at' => now()]);

        $next = app(ConversationManager::class)->createNewConversation($this->user, 'telegram');

        $this->assertStored($next, null, 'auto');
        $this->assertNull($next->context);
    }

    public function test_an_archived_or_deleted_project_is_not_inherited(): void
    {
        foreach (['archive', 'delete'] as $end) {
            $project = $this->project($end);
            $this->conversation(['channel' => 'telegram', 'brain_project_id' => $project->id, 'project_choice' => 'manual', 'last_activity_at' => now()]);
            $end === 'delete' ? $project->delete() : $project->update(['archived_at' => now()]);

            $next = app(ConversationManager::class)->createNewConversation($this->user, 'telegram');

            $this->assertStored($next, null, 'auto');
            $this->assertNull($next->context);
            AiConversation::query()->delete();
        }
    }

    public function test_a_project_or_a_choice_given_to_a_new_conversation_wins(): void
    {
        $a = $this->project('A');
        $b = $this->project('B');
        $this->conversation(['channel' => 'telegram', 'brain_project_id' => $a->id, 'project_choice' => 'manual', 'last_activity_at' => now()->subHour()]);

        $this->assertStored($this->conversation(['channel' => 'telegram', 'brain_project_id' => $b->id]), $b->id, 'auto');
        $this->assertStored($this->conversation(['channel' => 'telegram', 'brain_project_id' => null]), null, 'auto');
        $this->assertStored($this->conversation(['channel' => 'telegram', 'project_choice' => 'auto']), null, 'auto');
    }

    public function test_the_notices_are_in_the_language_of_the_request(): void
    {
        $p = $this->project('Alpha');
        $q = $this->project('Beta');
        $expected = [
            'adopted' => ['Brain took this as project Alpha.', 'Brain przyjął projekt Alpha.'],
            'moved' => ['Brain moved to project Alpha.', 'Brain przeszedł do projektu Alpha.'],
            'unrecognised' => ['No project recognised, working on the whole account.', 'Nie rozpoznałem projektu, pracuję ogólnie.'],
            'hint' => ['This message looks like project Beta. The conversation is in project Alpha.', 'Ta wiadomość wygląda na projekt Beta. Rozmowa jest w projekcie Alpha.'],
            'gone' => ['Project Beta is no longer available, working on the whole account.', 'Projekt Beta nie jest już dostępny, pracuję ogólnie.'],
            'inherited' => ['Continuing in project Alpha.', 'Kontynuuję w projekcie Alpha.'],
        ];

        foreach ($expected as $notice => $texts) {
            foreach (['en', 'pl'] as $i => $locale) {
                app()->setLocale($locale);
                $decision = new ProjectDecision($p, 'auto', $notice, $q->id, 'Beta');

                $this->assertSame($texts[$i], $decision->toArray()['notice_text']);
            }

            foreach (['de', 'es'] as $locale) {
                app()->setLocale($locale);
                $text = (new ProjectDecision($p, 'auto', $notice, $q->id, 'Beta'))->toArray()['notice_text'];

                $this->assertStringNotContainsString('brain.projects', $text);
                $this->assertStringNotContainsString(':', $text);
            }
        }
    }

    public function test_a_decision_as_an_array(): void
    {
        $p = new BrainProject(['name' => 'Alpha']);
        $p->id = 7;

        $this->assertSame(
            ['id' => 7, 'name' => 'Alpha', 'choice' => 'auto', 'notice' => 'moved', 'notice_text' => 'Brain moved to project Alpha.', 'other' => ['id' => 9, 'name' => 'Beta']],
            (new ProjectDecision($p, 'auto', 'moved', 9, 'Beta'))->toArray(),
        );
        $this->assertSame(
            ['id' => null, 'name' => null, 'choice' => 'manual', 'notice' => null, 'notice_text' => null, 'other' => null],
            (new ProjectDecision(null, 'manual', null, null, null))->toArray(),
        );
    }

    private function assertDecision(
        ?ProjectDecision $decision,
        AiConversation $conversation,
        ?BrainProject $project,
        string $choice,
        ?string $notice,
        ?int $otherId,
        ?string $otherName,
    ): void {
        $this->assertNotNull($decision);
        $this->assertSame(
            [$project?->id, $choice, $notice, $otherId, $otherName],
            [$decision->project?->id, $decision->choice, $decision->notice, $decision->otherId, $decision->otherName],
        );
        $this->assertStored($conversation, $project?->id, $choice);
    }

    private function assertStored(AiConversation $conversation, ?int $projectId, string $choice): void
    {
        $stored = $conversation->fresh();

        $this->assertSame([$projectId, $choice], [$stored->brain_project_id, $stored->project_choice]);
    }
}
