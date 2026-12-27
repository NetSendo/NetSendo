<?php

namespace Tests\Feature;

use App\Models\CrmCompany;
use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ids posted to the CRM (company, owner) must name rows of the signed-in account.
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
}
