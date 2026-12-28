<?php

namespace Tests\Feature;

use App\Models\CampaignPlan;
use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The campaign architect takes the ids of the lists a plan is built for. They must be
 * the signed-in user's own lists: the plan stores their names and subscriber counts,
 * and its export attaches the first one to the messages it creates. Both accounts hold
 * the same list; the other account's is the older one.
 */
class CampaignArchitectAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    private ContactList $theirs;

    private ContactList $mine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();

        $this->theirs = $this->listWithSubscriber($this->other, 'Their customers');
        $this->mine = $this->listWithSubscriber($this->owner, 'My customers');
    }

    private function listWithSubscriber(User $user, string $name): ContactList
    {
        $list = ContactList::factory()->create(['user_id' => $user->id, 'name' => $name]);
        $subscriber = Subscriber::factory()->create(['user_id' => $user->id, 'email' => 'anna@example.com']);
        $list->subscribers()->attach($subscriber->id, ['status' => 'active', 'subscribed_at' => now()]);

        return $list;
    }

    private function plan(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Spring sale',
            'industry' => 'ecommerce',
            'business_model' => 'b2c',
            'campaign_goal' => 'sales',
            'campaign_language' => 'en',
        ];
    }

    public function test_a_plan_cannot_be_created_for_another_accounts_list(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('campaign-architect.store'), $this->plan(['selected_lists' => [$this->mine->id, $this->theirs->id]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('selected_lists.1');

        $this->assertSame(0, CampaignPlan::count());
    }

    public function test_a_plan_is_created_for_the_users_own_list(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson(route('campaign-architect.store'), $this->plan(['selected_lists' => [$this->mine->id]]))
            ->assertOk();

        $plan = CampaignPlan::sole();
        $this->assertSame([$this->mine->id], $plan->selected_lists);
        $this->assertSame(['My customers'], array_column($plan->audience_snapshot['lists'] ?? [], 'name'));
        $response->assertJsonPath('plan.id', $plan->id);
    }

    public function test_a_plan_cannot_be_moved_to_another_accounts_list(): void
    {
        $plan = CampaignPlan::create($this->plan([
            'user_id' => $this->owner->id,
            'selected_lists' => [$this->mine->id],
            'status' => 'draft',
        ]));

        $this->actingAs($this->owner)
            ->putJson(route('campaign-architect.update', $plan), ['selected_lists' => [$this->theirs->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('selected_lists.0');

        $this->assertSame([$this->mine->id], $plan->refresh()->selected_lists);
    }

    public function test_the_audience_preview_does_not_count_another_accounts_list(): void
    {
        $this->actingAs($this->owner)
            ->getJson(route('api.campaign-architect.audience', ['list_ids' => [$this->theirs->id]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('list_ids.0');

        $this->actingAs($this->owner)
            ->getJson(route('api.campaign-architect.audience', ['list_ids' => [$this->mine->id]]))
            ->assertOk()
            ->assertJsonPath('total_subscribers', 1);
    }
}
