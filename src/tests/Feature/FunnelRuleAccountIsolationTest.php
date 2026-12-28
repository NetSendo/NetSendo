<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\Funnel;
use App\Models\FunnelTemplate;
use App\Models\SubscriptionForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A funnel takes the id of the list or the form that triggers it. Both must be the
 * signed-in user's own rows: the funnel pages load them whole. Both accounts hold the
 * same rows; the other account's are the older ones.
 */
class FunnelRuleAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    private ContactList $theirList;

    private ContactList $myList;

    private SubscriptionForm $theirForm;

    private SubscriptionForm $myForm;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();

        $this->theirList = ContactList::factory()->create(['user_id' => $this->other->id, 'name' => 'Newsletter']);
        $this->myList = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Newsletter']);
        $this->theirForm = $this->form($this->other, $this->theirList);
        $this->myForm = $this->form($this->owner, $this->myList);
    }

    private function form(User $user, ContactList $list): SubscriptionForm
    {
        return SubscriptionForm::create([
            'user_id' => $user->id,
            'contact_list_id' => $list->id,
            'name' => 'Signup form',
            'slug' => Str::random(12),
        ]);
    }

    public function test_a_funnel_cannot_be_created_on_another_accounts_list_or_form(): void
    {
        $this->actingAs($this->owner)
            ->post(route('funnels.store'), ['name' => 'Welcome', 'trigger_type' => 'list_signup', 'trigger_list_id' => $this->theirList->id])
            ->assertSessionHasErrors('trigger_list_id');

        $this->actingAs($this->owner)
            ->post(route('funnels.store'), ['name' => 'Welcome', 'trigger_type' => 'form_submit', 'trigger_form_id' => $this->theirForm->id])
            ->assertSessionHasErrors('trigger_form_id');

        $this->assertSame(0, Funnel::count());
    }

    public function test_a_funnel_is_created_on_the_users_own_list_and_form(): void
    {
        $this->actingAs($this->owner)
            ->post(route('funnels.store'), [
                'name' => 'Welcome',
                'trigger_type' => 'form_submit',
                'trigger_list_id' => $this->myList->id,
                'trigger_form_id' => $this->myForm->id,
            ])
            ->assertSessionHasNoErrors();

        $funnel = Funnel::sole();
        $this->assertSame($this->owner->id, $funnel->user_id);
        $this->assertSame($this->myList->id, $funnel->trigger_list_id);
        $this->assertSame($this->myForm->id, $funnel->trigger_form_id);
    }

    public function test_a_funnel_cannot_be_moved_to_another_accounts_list_or_form(): void
    {
        $funnel = Funnel::factory()->create([
            'user_id' => $this->owner->id,
            'trigger_type' => Funnel::TRIGGER_LIST_SIGNUP,
            'trigger_list_id' => $this->myList->id,
            'trigger_form_id' => $this->myForm->id,
        ]);

        $this->actingAs($this->owner)
            ->put(route('funnels.update', $funnel), ['trigger_list_id' => $this->theirList->id])
            ->assertSessionHasErrors('trigger_list_id');

        $this->actingAs($this->owner)
            ->put(route('funnels.update', $funnel), ['trigger_form_id' => $this->theirForm->id])
            ->assertSessionHasErrors('trigger_form_id');

        $funnel->refresh();
        $this->assertSame($this->myList->id, $funnel->trigger_list_id);
        $this->assertSame($this->myForm->id, $funnel->trigger_form_id);
    }

    public function test_a_funnel_from_a_template_starts_only_on_the_users_own_list(): void
    {
        $template = FunnelTemplate::create([
            'user_id' => null,
            'name' => 'Welcome series',
            'slug' => 'welcome-series',
            'category' => 'welcome',
            'structure' => ['trigger_type' => 'list_signup', 'nodes' => [], 'edges' => []],
            'is_public' => true,
        ]);

        $this->actingAs($this->owner)
            ->post(route('funnel-templates.use', $template), ['name' => 'Welcome', 'trigger_list_id' => $this->theirList->id])
            ->assertSessionHasErrors('trigger_list_id');
        $this->assertSame(0, Funnel::count());

        $this->actingAs($this->owner)
            ->post(route('funnel-templates.use', $template), ['name' => 'Welcome', 'trigger_list_id' => $this->myList->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->myList->id, Funnel::sole()->trigger_list_id);
    }
}
