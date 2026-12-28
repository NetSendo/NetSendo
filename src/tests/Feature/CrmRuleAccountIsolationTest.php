<?php

namespace Tests\Feature;

use App\Models\CrmCompany;
use App\Models\CalendlyIntegration;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmPipeline;
use App\Models\CrmStage;
use App\Models\CrmTask;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ids posted to the CRM (company, contact, deal, pipeline, stage, owner) must name rows
 * of the signed-in account.
 * Both accounts hold the same data; the other account's rows are the older ones.
 */
class CrmRuleAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $otherMember;

    private CrmCompany $theirCompany;

    private User $owner;

    private User $member;

    private CrmCompany $myCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->otherMember = User::factory()->create(['admin_user_id' => $this->other->id]);
        $this->theirCompany = CrmCompany::create(['user_id' => $this->other->id, 'name' => 'Acme']);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->myCompany = CrmCompany::create(['user_id' => $this->owner->id, 'name' => 'Acme']);
    }

    private function stageOf(User $accountOwner): CrmStage
    {
        $pipeline = CrmPipeline::create(['user_id' => $accountOwner->id, 'name' => 'Sales', 'is_default' => true]);

        return $pipeline->stages()->create(['name' => 'New', 'order' => 1]);
    }

    private function dealOf(User $accountOwner, CrmStage $stage): CrmDeal
    {
        return CrmDeal::create([
            'user_id' => $accountOwner->id,
            'crm_pipeline_id' => $stage->crm_pipeline_id,
            'crm_stage_id' => $stage->id,
            'owner_id' => $accountOwner->id,
            'name' => 'Website',
            'status' => 'open',
        ]);
    }

    private function taskOf(User $accountOwner, CrmContact $contact): CrmTask
    {
        return CrmTask::create([
            'user_id' => $accountOwner->id,
            'owner_id' => $accountOwner->id,
            'crm_contact_id' => $contact->id,
            'title' => 'Call',
            'type' => 'call',
            'status' => 'pending',
            'priority' => 'medium',
        ]);
    }

    private function contactOf(User $accountOwner): CrmContact
    {
        $subscriber = Subscriber::factory()->create(['user_id' => $accountOwner->id, 'email' => 'anna@example.com']);

        return CrmContact::create([
            'subscriber_id' => $subscriber->id,
            'user_id' => $accountOwner->id,
            'owner_id' => $accountOwner->id,
            'status' => 'lead',
        ]);
    }

    public function test_a_contact_cannot_be_created_in_another_accounts_company(): void
    {
        $this->actingAs($this->owner)
            ->post(route('crm.contacts.store'), [
                'email' => 'anna@example.com',
                'status' => 'lead',
                'crm_company_id' => $this->theirCompany->id,
            ])
            ->assertSessionHasErrors('crm_company_id');

        $this->assertSame(0, CrmContact::withTrashed()->count());
    }

    public function test_a_contact_is_created_in_the_accounts_own_company_also_by_a_team_member(): void
    {
        $this->actingAs($this->member)
            ->post(route('crm.contacts.store'), [
                'email' => 'anna@example.com',
                'status' => 'lead',
                'crm_company_id' => $this->myCompany->id,
            ])
            ->assertSessionHasNoErrors();

        $contact = CrmContact::sole();
        $this->assertSame($this->myCompany->id, $contact->crm_company_id);
        $this->assertSame($this->owner->id, $contact->user_id);
    }

    public function test_a_contact_cannot_be_created_with_an_owner_from_another_account(): void
    {
        foreach ([$this->other, $this->otherMember] as $foreignUser) {
            $this->actingAs($this->owner)
                ->post(route('crm.contacts.store'), [
                    'email' => 'anna@example.com',
                    'status' => 'lead',
                    'owner_id' => $foreignUser->id,
                ])
                ->assertSessionHasErrors('owner_id');
        }

        $this->assertSame(0, CrmContact::withTrashed()->count());
    }

    public function test_a_contact_owner_can_be_the_account_owner_or_one_of_its_team_members(): void
    {
        $this->actingAs($this->owner)
            ->post(route('crm.contacts.store'), [
                'email' => 'anna@example.com',
                'status' => 'lead',
                'owner_id' => $this->member->id,
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->member->id, CrmContact::sole()->owner_id);

        $this->actingAs($this->member)
            ->post(route('crm.contacts.store'), [
                'email' => 'jan@example.com',
                'status' => 'lead',
                'owner_id' => $this->owner->id,
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->owner->id, CrmContact::latest('id')->first()->owner_id);
    }

    public function test_a_contact_cannot_be_moved_to_another_accounts_company_or_owner(): void
    {
        $this->contactOf($this->other);
        $contact = $this->contactOf($this->owner);

        $this->actingAs($this->owner)
            ->put(route('crm.contacts.update', $contact), ['status' => 'lead', 'crm_company_id' => $this->theirCompany->id])
            ->assertSessionHasErrors('crm_company_id');

        $this->actingAs($this->owner)
            ->put(route('crm.contacts.update', $contact), ['status' => 'lead', 'owner_id' => $this->otherMember->id])
            ->assertSessionHasErrors('owner_id');

        $contact->refresh();
        $this->assertNull($contact->crm_company_id);
        $this->assertSame($this->owner->id, $contact->owner_id);
    }

    public function test_a_team_member_updates_a_contact_with_the_accounts_company_and_owner(): void
    {
        $contact = $this->contactOf($this->owner);

        $this->actingAs($this->member)
            ->put(route('crm.contacts.update', $contact), [
                'status' => 'client',
                'crm_company_id' => $this->myCompany->id,
                'owner_id' => $this->member->id,
            ])
            ->assertSessionHasNoErrors();

        $contact->refresh();
        $this->assertSame($this->myCompany->id, $contact->crm_company_id);
        $this->assertSame($this->member->id, $contact->owner_id);
        $this->assertSame('client', $contact->status);
    }

    public function test_a_deal_cannot_be_created_with_another_accounts_rows(): void
    {
        $theirStage = $this->stageOf($this->other);
        $theirContact = $this->contactOf($this->other);
        $myStage = $this->stageOf($this->owner);

        $valid = ['name' => 'Website', 'crm_pipeline_id' => $myStage->crm_pipeline_id, 'crm_stage_id' => $myStage->id];

        $foreign = [
            'crm_pipeline_id' => $theirStage->crm_pipeline_id,
            'crm_stage_id' => $theirStage->id,
            'crm_contact_id' => $theirContact->id,
            'crm_company_id' => $this->theirCompany->id,
            'owner_id' => $this->otherMember->id,
        ];

        foreach ($foreign as $field => $id) {
            $this->actingAs($this->owner)
                ->post(route('crm.deals.store'), [$field => $id] + $valid)
                ->assertSessionHasErrors($field);
        }

        $this->assertSame(0, CrmDeal::count());
        $this->assertSame(0, CrmActivity::count());
    }

    public function test_a_team_member_creates_a_deal_with_the_accounts_rows(): void
    {
        $this->stageOf($this->other);
        $this->contactOf($this->other);
        $myStage = $this->stageOf($this->owner);
        $myContact = $this->contactOf($this->owner);

        $this->actingAs($this->member)
            ->post(route('crm.deals.store'), [
                'name' => 'Website',
                'crm_pipeline_id' => $myStage->crm_pipeline_id,
                'crm_stage_id' => $myStage->id,
                'crm_contact_id' => $myContact->id,
                'crm_company_id' => $this->myCompany->id,
                'owner_id' => $this->member->id,
            ])
            ->assertSessionHasNoErrors();

        $deal = CrmDeal::sole();
        $this->assertSame($this->owner->id, $deal->user_id);
        $this->assertSame($myStage->id, $deal->crm_stage_id);
        $this->assertSame($myContact->id, $deal->crm_contact_id);
        $this->assertSame($this->myCompany->id, $deal->crm_company_id);
        $this->assertSame($this->member->id, $deal->owner_id);
    }

    public function test_a_deal_cannot_be_moved_to_another_accounts_stage(): void
    {
        $theirStage = $this->stageOf($this->other);
        $myStage = $this->stageOf($this->owner);
        $nextStage = $myStage->pipeline->stages()->create(['name' => 'Offer', 'order' => 2]);
        $deal = $this->dealOf($this->owner, $myStage);

        $this->actingAs($this->owner)
            ->put(route('crm.deals.updateStage', $deal), ['crm_stage_id' => $theirStage->id])
            ->assertSessionHasErrors('crm_stage_id');
        $this->assertSame($myStage->id, $deal->refresh()->crm_stage_id);

        $this->actingAs($this->member)
            ->put(route('crm.deals.updateStage', $deal), ['crm_stage_id' => $nextStage->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($nextStage->id, $deal->refresh()->crm_stage_id);
    }

    public function test_a_deal_cannot_be_updated_with_another_accounts_rows(): void
    {
        $theirContact = $this->contactOf($this->other);
        $myContact = $this->contactOf($this->owner);
        $deal = $this->dealOf($this->owner, $this->stageOf($this->owner));

        $foreign = [
            'crm_contact_id' => $theirContact->id,
            'crm_company_id' => $this->theirCompany->id,
            'owner_id' => $this->other->id,
        ];

        foreach ($foreign as $field => $id) {
            $this->actingAs($this->owner)
                ->put(route('crm.deals.update', $deal), ['name' => 'Website', $field => $id])
                ->assertSessionHasErrors($field);
        }

        $this->actingAs($this->member)
            ->put(route('crm.deals.update', $deal), [
                'name' => 'Website',
                'crm_contact_id' => $myContact->id,
                'crm_company_id' => $this->myCompany->id,
                'owner_id' => $this->member->id,
            ])
            ->assertSessionHasNoErrors();

        $deal->refresh();
        $this->assertSame($myContact->id, $deal->crm_contact_id);
        $this->assertSame($this->myCompany->id, $deal->crm_company_id);
        $this->assertSame($this->member->id, $deal->owner_id);
    }

    public function test_a_task_cannot_be_created_with_another_accounts_rows(): void
    {
        $theirContact = $this->contactOf($this->other);
        $theirDeal = $this->dealOf($this->other, $this->stageOf($this->other));
        $myContact = $this->contactOf($this->owner);

        $valid = ['title' => 'Call', 'type' => 'call', 'priority' => 'medium', 'crm_contact_id' => $myContact->id];

        $foreign = [
            'crm_contact_id' => $theirContact->id,
            'crm_deal_id' => $theirDeal->id,
            'owner_id' => $this->otherMember->id,
        ];

        foreach ($foreign as $field => $id) {
            $this->actingAs($this->owner)
                ->postJson(route('crm.tasks.store'), [$field => $id] + $valid)
                ->assertJsonValidationErrors($field);
        }

        $this->assertSame(0, CrmTask::count());
    }

    public function test_a_team_member_creates_a_task_with_the_accounts_rows(): void
    {
        $this->contactOf($this->other);
        $myContact = $this->contactOf($this->owner);
        $myDeal = $this->dealOf($this->owner, $this->stageOf($this->owner));

        $this->actingAs($this->member)
            ->postJson(route('crm.tasks.store'), [
                'title' => 'Call',
                'type' => 'call',
                'priority' => 'medium',
                'crm_contact_id' => $myContact->id,
                'crm_deal_id' => $myDeal->id,
                'owner_id' => $this->owner->id,
            ])
            ->assertOk();

        $task = CrmTask::sole();
        $this->assertSame($this->owner->id, $task->user_id);
        $this->assertSame($myContact->id, $task->crm_contact_id);
        $this->assertSame($myDeal->id, $task->crm_deal_id);
        $this->assertSame($this->owner->id, $task->owner_id);
    }

    public function test_a_task_cannot_be_updated_with_another_accounts_rows(): void
    {
        $theirContact = $this->contactOf($this->other);
        $theirDeal = $this->dealOf($this->other, $this->stageOf($this->other));
        $myContact = $this->contactOf($this->owner);
        $task = $this->taskOf($this->owner, $myContact);

        $foreign = [
            'crm_contact_id' => $theirContact->id,
            'crm_deal_id' => $theirDeal->id,
            'owner_id' => $this->other->id,
        ];

        foreach ($foreign as $field => $id) {
            $this->actingAs($this->owner)
                ->putJson(route('crm.tasks.update', $task), [$field => $id])
                ->assertJsonValidationErrors($field);
        }

        $this->actingAs($this->member)
            ->putJson(route('crm.tasks.update', $task), ['owner_id' => $this->member->id, 'crm_contact_id' => $myContact->id])
            ->assertOk();

        $task->refresh();
        $this->assertSame($myContact->id, $task->crm_contact_id);
        $this->assertNull($task->crm_deal_id);
        $this->assertSame($this->member->id, $task->owner_id);
    }

    public function test_the_default_owner_of_calendly_contacts_must_be_a_user_of_the_account(): void
    {
        $integration = CalendlyIntegration::create([
            'user_id' => $this->owner->id,
            'client_id' => 'client-id-for-tests',
            'client_secret' => 'client-secret-for-tests',
            'access_token' => 'token',
            'refresh_token' => 'refresh',
            'is_active' => true,
            'settings' => CalendlyIntegration::getDefaultSettings(),
        ]);

        $settings = CalendlyIntegration::getDefaultSettings();

        foreach ([$this->other, $this->otherMember] as $foreignUser) {
            $settings['crm']['default_owner_id'] = $foreignUser->id;

            $this->actingAs($this->owner)
                ->put(route('settings.calendly.settings', $integration), ['settings' => $settings])
                ->assertSessionHasErrors('settings.crm.default_owner_id');
        }
        $this->assertNull($integration->refresh()->getSetting('crm.default_owner_id'));

        $settings['crm']['default_owner_id'] = $this->member->id;

        $this->actingAs($this->owner)
            ->put(route('settings.calendly.settings', $integration), ['settings' => $settings])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->member->id, $integration->refresh()->getSetting('crm.default_owner_id'));
    }
}
