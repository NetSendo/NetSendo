<?php

namespace Tests\Feature;

use App\Events\SubscriberSignedUp;
use App\Jobs\SendEmailJob;
use App\Models\ContactList;
use App\Models\Funnel;
use App\Models\FunnelStep;
use App\Models\FunnelSubscriber;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Funnels\FunnelExecutionService;
use App\Services\Funnels\FunnelRetryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * A funnel step names an email and, for some actions, a list. The builder stored the
 * ids as sent, and the runner used them as stored: another account's email went out
 * through that account's mailbox, and subscribers were put on its list. Both accounts
 * hold the same rows; the other account's are the older ones.
 */
class FunnelStepAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    private Message $theirMessage;

    private Message $myMessage;

    private ContactList $theirList;

    private ContactList $myList;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Event::fake([SubscriberSignedUp::class]);
        Bus::fake([SendEmailJob::class]);

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();

        $this->theirMessage = Message::factory()->create(['user_id' => $this->other->id, 'subject' => 'Their private offer']);
        $this->myMessage = Message::factory()->create(['user_id' => $this->owner->id, 'subject' => 'My offer']);

        $this->theirList = ContactList::factory()->create(['user_id' => $this->other->id, 'name' => 'Customers']);
        $this->myList = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Customers']);
    }

    private function funnel(): Funnel
    {
        return Funnel::create([
            'user_id' => $this->owner->id,
            'name' => 'Welcome',
            'status' => Funnel::STATUS_ACTIVE,
            'trigger_type' => Funnel::TRIGGER_MANUAL,
        ]);
    }

    private function subscriber(): Subscriber
    {
        return Subscriber::create([
            'user_id' => $this->owner->id,
            'email' => 'jan@example.com',
            'status' => 'active',
            'is_active_global' => true,
        ]);
    }

    private function enrollment(FunnelStep $step, Subscriber $subscriber): FunnelSubscriber
    {
        // One enrollment per funnel and subscriber: a second step continues it
        return FunnelSubscriber::updateOrCreate([
            'funnel_id' => $step->funnel_id,
            'subscriber_id' => $subscriber->id,
        ], [
            'current_step_id' => $step->id,
            'status' => FunnelSubscriber::STATUS_ACTIVE,
            'entered_at' => now(),
            'steps_completed' => 0,
            'data' => [],
        ]);
    }

    private function runStep(FunnelStep $step, Subscriber $subscriber): FunnelSubscriber
    {
        $enrollment = $this->enrollment($step, $subscriber);

        app(FunnelExecutionService::class)->processNextStep($enrollment);

        return $enrollment->fresh();
    }

    private function emailNode(array $data): array
    {
        return [
            'id' => 'node-1',
            'type' => FunnelStep::TYPE_EMAIL,
            'position' => ['x' => 250, 'y' => 100],
            'data' => $data + ['name' => 'Email'],
        ];
    }

    public function test_the_builder_refuses_another_accounts_email_in_a_step(): void
    {
        $funnel = $this->funnel();

        foreach ([
            ['message_id' => $this->theirMessage->id],
            ['message_id' => $this->myMessage->id, 'retry_message_id' => $this->theirMessage->id],
            ['condition_config' => ['message_id' => $this->theirMessage->id]],
        ] as $data) {
            $this->actingAs($this->owner)
                ->put(route('funnels.update', $funnel), ['nodes' => [$this->emailNode($data)]])
                ->assertSessionHasErrors('nodes');
        }

        $this->assertSame(0, $funnel->steps()->count());

        // A new funnel is not left behind without its steps either
        $this->actingAs($this->owner)
            ->post(route('funnels.store'), [
                'name' => 'Second',
                'trigger_type' => 'manual',
                'nodes' => [$this->emailNode(['message_id' => $this->theirMessage->id])],
            ])
            ->assertSessionHasErrors('nodes');

        $this->assertSame(1, Funnel::count());
    }

    public function test_the_builder_saves_a_step_with_the_users_own_email(): void
    {
        $funnel = $this->funnel();

        $this->actingAs($this->owner)
            ->put(route('funnels.update', $funnel), ['nodes' => [$this->emailNode([
                'message_id' => $this->myMessage->id,
                'retry_message_id' => $this->myMessage->id,
            ])]])
            ->assertSessionHasNoErrors();

        $step = $funnel->steps()->sole();
        $this->assertSame($this->myMessage->id, $step->message_id);
        $this->assertSame($this->myMessage->id, $step->retry_message_id);
    }

    public function test_a_step_holding_another_accounts_email_sends_nothing(): void
    {
        // Stored before the builder checked it
        $step = $this->funnel()->steps()->create([
            'type' => FunnelStep::TYPE_EMAIL,
            'message_id' => $this->theirMessage->id,
            'order' => 1,
        ]);

        $enrollment = $this->runStep($step, $this->subscriber());

        Bus::assertNotDispatched(SendEmailJob::class);
        $this->assertNull(collect($enrollment->getHistory())->firstWhere('action', 'email_queued'));
    }

    public function test_a_step_with_the_users_own_email_sends_it(): void
    {
        $step = $this->funnel()->steps()->create([
            'type' => FunnelStep::TYPE_EMAIL,
            'message_id' => $this->myMessage->id,
            'order' => 1,
        ]);

        $this->runStep($step, $this->subscriber());

        Bus::assertDispatched(SendEmailJob::class, 1);
    }

    public function test_a_reminder_is_never_another_accounts_email(): void
    {
        $step = $this->funnel()->steps()->create([
            'type' => FunnelStep::TYPE_CONDITION,
            'condition_type' => 'email_opened',
            'condition_config' => ['message_id' => $this->theirMessage->id],
            'message_id' => $this->theirMessage->id,
            'retry_enabled' => true,
            'retry_message_id' => $this->theirMessage->id,
            'order' => 1,
        ]);

        $sent = app(FunnelRetryService::class)->sendRetry($this->enrollment($step, $this->subscriber()), $step);

        $this->assertFalse($sent);
        Bus::assertNotDispatched(SendEmailJob::class);
    }

    public function test_a_step_never_puts_a_subscriber_on_another_accounts_list(): void
    {
        $funnel = $this->funnel();
        $subscriber = $this->subscriber();
        $subscriber->contactLists()->attach($this->myList->id, ['status' => 'active', 'subscribed_at' => now()->subDay()]);

        $copy = $funnel->steps()->create([
            'type' => FunnelStep::TYPE_ACTION,
            'action_type' => FunnelStep::ACTION_COPY_TO_LIST,
            'action_config' => ['list_id' => $this->theirList->id],
            'order' => 1,
        ]);
        $move = $funnel->steps()->create([
            'type' => FunnelStep::TYPE_ACTION,
            'action_type' => FunnelStep::ACTION_MOVE_TO_LIST,
            'action_config' => ['list_id' => $this->theirList->id, 'from_list_id' => $this->myList->id],
            'order' => 2,
        ]);

        $this->runStep($copy, $subscriber);
        $moved = $this->runStep($move, $subscriber);

        $this->assertSame(0, $this->theirList->subscribers()->count());
        $this->assertSame([$this->myList->id], $subscriber->contactLists()->pluck('contact_lists.id')->all());
        $this->assertSame(
            'Target list not found',
            collect($moved->getHistory())->firstWhere('action', 'list_move_skipped')['details']['reason'] ?? null
        );
        Event::assertNotDispatched(SubscriberSignedUp::class);
    }

    public function test_a_step_copies_a_subscriber_to_the_users_own_list(): void
    {
        $second = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Buyers']);
        $subscriber = $this->subscriber();

        $copy = $this->funnel()->steps()->create([
            'type' => FunnelStep::TYPE_ACTION,
            'action_type' => FunnelStep::ACTION_COPY_TO_LIST,
            'action_config' => ['list_id' => $second->id],
            'order' => 1,
        ]);

        $this->runStep($copy, $subscriber);

        $this->assertSame([$second->id], $subscriber->contactLists()->pluck('contact_lists.id')->all());
    }
}
