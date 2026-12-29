<?php

namespace Tests\Feature\Brain;

use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Services\Brain\Agents\ListAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A list step that names a list works on the members of that list. A subscriber belongs to
 * a list through `contact_list_subscriber`; the `subscribers` table has no list column.
 */
class ListAgentListFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private ContactList $newsletter;

    private ContactList $customers;

    private Subscriber $bouncedOnNewsletter;

    private Subscriber $activeOnNewsletter;

    private Subscriber $bouncedOnCustomers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->newsletter = ContactList::create(['user_id' => $this->user->id, 'name' => 'Newsletter', 'type' => 'email']);
        $this->customers = ContactList::create(['user_id' => $this->user->id, 'name' => 'Customers', 'type' => 'email']);

        $this->bouncedOnNewsletter = $this->subscriber('bounced-newsletter@example.com', 'bounced', $this->newsletter);
        $this->activeOnNewsletter = $this->subscriber('active-newsletter@example.com', 'active', $this->newsletter);
        $this->bouncedOnCustomers = $this->subscriber('bounced-customers@example.com', 'bounced', $this->customers);
    }

    private function subscriber(string $email, string $status, ContactList $list): Subscriber
    {
        $subscriber = Subscriber::create([
            'user_id' => $list->user_id, 'email' => $email, 'status' => $status, 'is_active_global' => true,
        ]);
        $subscriber->contactLists()->attach($list->id, ['status' => 'active', 'subscribed_at' => now()]);

        return $subscriber;
    }

    /** Run one step of the list agent and return the step as it was left. */
    private function runStep(string $actionType, array $config): AiActionPlanStep
    {
        $plan = AiActionPlan::create([
            'user_id' => $this->user->id,
            'agent_type' => 'list',
            'intent' => 'list_management',
            'title' => 'List work',
            'plan_data' => ['steps' => []],
            'work_mode' => 'autonomous',
            'status' => 'approved',
            'total_steps' => 1,
        ]);
        $step = AiActionPlanStep::create([
            'ai_action_plan_id' => $plan->id,
            'step_order' => 1,
            'action_type' => $actionType,
            'title' => 'Step',
            'config' => $config,
        ]);

        app(ListAgent::class)->execute($plan, $this->user);

        return $step->fresh();
    }

    public function test_cleaning_bounced_addresses_of_one_list_leaves_the_other_lists_alone(): void
    {
        $step = $this->runStep('clean_bounced', ['list_id' => $this->newsletter->id]);

        $this->assertSame('completed', $step->status, (string) $step->error_message);
        $this->assertSame(1, $step->result['cleaned_count']);
        $this->assertSame('unsubscribed', $this->bouncedOnNewsletter->fresh()->status);
        $this->assertSame('active', $this->activeOnNewsletter->fresh()->status);
        $this->assertSame('bounced', $this->bouncedOnCustomers->fresh()->status);
    }

    public function test_tagging_the_subscribers_of_one_list_leaves_the_other_lists_alone(): void
    {
        $step = $this->runStep('tag_subscribers', ['list_id' => $this->newsletter->id, 'tag_name' => 'newsletter-readers']);

        $this->assertSame('completed', $step->status, (string) $step->error_message);
        $this->assertSame(2, $step->result['tagged_count']);

        $tag = Tag::where('user_id', $this->user->id)->where('name', 'newsletter-readers')->firstOrFail();
        $this->assertEqualsCanonicalizing(
            [$this->bouncedOnNewsletter->id, $this->activeOnNewsletter->id],
            $tag->subscribers()->pluck('subscribers.id')->all(),
        );
    }

    public function test_tagging_without_a_list_tags_every_subscriber_once(): void
    {
        $first = $this->runStep('tag_subscribers', ['tag_name' => 'everyone']);

        $this->assertSame('completed', $first->status, (string) $first->error_message);
        $this->assertSame(3, $first->result['tagged_count']);

        // Subscribers who already carry the tag are not counted, or tagged, a second time
        $second = $this->runStep('tag_subscribers', ['tag_name' => 'everyone']);

        $this->assertSame('completed', $second->status, (string) $second->error_message);
        $this->assertSame(0, $second->result['tagged_count']);
        $this->assertSame(3, Tag::where('name', 'everyone')->firstOrFail()->subscribers()->count());
    }

    public function test_a_list_of_another_account_gives_the_step_nothing_to_work_on(): void
    {
        $other = User::factory()->create();
        $foreignList = ContactList::create(['user_id' => $other->id, 'name' => 'Foreign', 'type' => 'email']);
        $stranger = $this->subscriber('stranger@example.com', 'bounced', $foreignList);

        $step = $this->runStep('clean_bounced', ['list_id' => $foreignList->id]);

        $this->assertSame('completed', $step->status, (string) $step->error_message);
        $this->assertSame(0, $step->result['cleaned_count']);
        $this->assertSame('bounced', $stranger->fresh()->status);
        $this->assertSame('bounced', $this->bouncedOnNewsletter->fresh()->status);
    }
}
