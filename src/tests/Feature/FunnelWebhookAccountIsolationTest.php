<?php

namespace Tests\Feature;

use App\Models\Funnel;
use App\Models\FunnelGoalConversion;
use App\Models\FunnelStep;
use App\Models\FunnelSubscriber;
use App\Models\FunnelTask;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The public funnel webhooks know a person only by the address. Two accounts hold a subscriber
 * with the same address here, and the other account's row is the older one, so a lookup by the
 * address alone finds the wrong account's subscriber.
 */
class FunnelWebhookAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private Subscriber $theirs;

    private Funnel $theirFunnel;

    private Subscriber $mine;

    private Funnel $myFunnel;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->theirs, $this->theirFunnel] = $this->accountWithSubscriberAndFunnel();
        [$this->mine, $this->myFunnel] = $this->accountWithSubscriberAndFunnel();
    }

    /** @return array{Subscriber, Funnel} */
    private function accountWithSubscriberAndFunnel(): array
    {
        $user = User::factory()->create();

        return [
            Subscriber::factory()->create(['user_id' => $user->id, 'email' => self::EMAIL]),
            Funnel::factory()->active()->create(['user_id' => $user->id]),
        ];
    }

    private function enrol(Subscriber $subscriber, Funnel $funnel): FunnelSubscriber
    {
        $step = FunnelStep::factory()->create(['funnel_id' => $funnel->id]);

        return FunnelSubscriber::create([
            'funnel_id' => $funnel->id,
            'subscriber_id' => $subscriber->id,
            'current_step_id' => $step->id,
            'status' => FunnelSubscriber::STATUS_ACTIVE,
            'entered_at' => now(),
        ]);
    }

    /** @return array<int, array{int, int}> funnel id and subscriber id of every completed task */
    private function completedTasks(): array
    {
        return FunnelTask::orderBy('funnel_id')->get()->map(fn (FunnelTask $task) => [$task->funnel_id, $task->subscriber_id])->all();
    }

    public function test_a_goal_conversion_is_recorded_for_the_funnel_owners_subscriber(): void
    {
        $enrollment = $this->enrol($this->mine, $this->myFunnel);

        $this->postJson(route('funnel.goal.convert'), [
            'funnel_id' => $this->myFunnel->id,
            'subscriber_email' => self::EMAIL,
            'goal_type' => 'purchase',
            'goal_name' => 'Course bought',
            'value' => 99,
        ])->assertOk()->assertJson(['success' => true]);

        $conversion = FunnelGoalConversion::sole();
        $this->assertSame($this->mine->id, $conversion->subscriber_id);
        $this->assertSame($enrollment->id, $conversion->funnel_subscriber_id);
    }

    public function test_a_goal_conversion_for_an_address_the_funnels_account_does_not_have_is_not_found(): void
    {
        $this->mine->forceDelete();

        $this->postJson(route('funnel.goal.convert'), [
            'funnel_id' => $this->myFunnel->id,
            'subscriber_email' => self::EMAIL,
            'goal_type' => 'purchase',
            'goal_name' => 'Course bought',
        ])->assertNotFound()->assertJson(['success' => false, 'error' => 'Subscriber not found']);

        $this->assertSame(0, FunnelGoalConversion::count());
    }

    public function test_a_task_named_with_a_funnel_id_is_completed_for_that_funnels_own_subscriber(): void
    {
        $this->postJson(route('funnel.task.complete'), [
            'task_id' => 'quiz-1',
            'subscriber_email' => self::EMAIL,
            'funnel_id' => $this->myFunnel->id,
        ])->assertOk()->assertJsonPath('data.funnels_affected', 1);

        $this->assertSame([[$this->myFunnel->id, $this->mine->id]], $this->completedTasks());
    }

    public function test_a_task_named_with_a_funnel_slug_is_completed_for_that_funnels_own_subscriber(): void
    {
        $this->postJson(route('funnel.task.complete'), [
            'task_id' => 'quiz-1',
            'subscriber_email' => self::EMAIL,
            'funnel_slug' => $this->myFunnel->slug,
        ])->assertOk();

        $this->assertSame([[$this->myFunnel->id, $this->mine->id]], $this->completedTasks());
    }

    public function test_a_task_is_not_completed_in_a_funnel_whose_account_does_not_have_the_address(): void
    {
        $this->mine->forceDelete();

        $this->postJson(route('funnel.task.complete'), [
            'task_id' => 'quiz-1',
            'subscriber_email' => self::EMAIL,
            'funnel_id' => $this->myFunnel->id,
        ])->assertNotFound()->assertJson(['error' => 'subscriber_not_found']);

        $this->assertSame([], $this->completedTasks());
    }

    public function test_a_task_without_a_funnel_is_completed_in_each_accounts_funnel_for_its_own_subscriber(): void
    {
        $this->enrol($this->theirs, $this->theirFunnel);
        $this->enrol($this->mine, $this->myFunnel);

        $this->postJson(route('funnel.task.complete'), [
            'task_id' => 'quiz-1',
            'subscriber_email' => self::EMAIL,
        ])->assertOk()->assertJsonPath('data.funnels_affected', 2);

        $this->assertSame(
            [[$this->theirFunnel->id, $this->theirs->id], [$this->myFunnel->id, $this->mine->id]],
            $this->completedTasks()
        );
    }

    public function test_the_task_status_of_a_funnel_is_read_from_that_funnels_own_subscriber(): void
    {
        FunnelTask::markCompleted($this->myFunnel->id, $this->mine->id, 'quiz-1', ['score' => 8]);

        $this->getJson(route('funnel.task.status', [
            'task_id' => 'quiz-1',
            'subscriber_email' => self::EMAIL,
            'funnel_id' => $this->myFunnel->id,
        ]))->assertOk()->assertJsonPath('data.completed', true)->assertJsonPath('data.metadata.score', 8);

        // The other account's funnel has the same person, who has not done the task
        $this->getJson(route('funnel.task.status', [
            'task_id' => 'quiz-1',
            'subscriber_email' => self::EMAIL,
            'funnel_id' => $this->theirFunnel->id,
        ]))->assertOk()->assertJsonPath('data.completed', false);
    }

    public function test_the_task_status_without_a_funnel_finds_the_task_of_any_account_with_the_address(): void
    {
        FunnelTask::markCompleted($this->myFunnel->id, $this->mine->id, 'quiz-1');

        $this->getJson(route('funnel.task.status', [
            'task_id' => 'quiz-1',
            'subscriber_email' => self::EMAIL,
        ]))->assertOk()->assertJsonPath('data.completed', true);
    }
}
