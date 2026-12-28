<?php

namespace Tests\Feature\DirectMail;

use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\Mail\DirectMail\RecipientPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecipientPolicyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private RecipientPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->policy = app(RecipientPolicy::class);
    }

    private function subscriber(array $attributes = [], string $listStatus = 'active'): Subscriber
    {
        $subscriber = Subscriber::factory()->create(['user_id' => $this->user->id] + $attributes);
        $list = ContactList::factory()->create(['user_id' => $this->user->id]);
        $subscriber->contactLists()->attach($list->id, ['status' => $listStatus]);

        return $subscriber;
    }

    public function test_active_subscribed_person_passes_in_both_modes(): void
    {
        $s = $this->subscriber();

        $check = $this->policy->check($s, 'manual');

        $this->assertFalse($check->blocked);
        $this->assertNull($check->reason);
        $this->assertSame([], $check->warnings);
        $this->assertFalse($this->policy->check($s, 'agent')->blocked);
    }

    public function test_a_deleted_person_is_blocked_in_both_modes(): void
    {
        $s = $this->subscriber();
        $s->delete();

        foreach (['manual', 'agent'] as $mode) {
            $check = $this->policy->check($s, $mode);

            $this->assertSame('deleted', $check->reason);
            $this->assertSame([], $check->warnings);
        }
    }

    public function test_bounced_is_blocked_in_both_modes(): void
    {
        $s = $this->subscriber(['status' => Subscriber::STATUS_BOUNCED]);

        $this->assertSame('bounced', $this->policy->check($s, 'manual')->reason);
        $this->assertSame('bounced', $this->policy->check($s, 'agent')->reason);
        $this->assertSame(
            ['blocked' => true, 'reason' => 'bounced', 'warnings' => []],
            $this->policy->check($s, 'manual')->toArray()
        );

        // Bounced wins when the address is on the suppression list as well
        SuppressionList::suppress($this->user->id, $s->email);

        $this->assertSame('bounced', $this->policy->check($s, 'manual')->reason);
    }

    public function test_suppressed_is_blocked_in_both_modes(): void
    {
        $s = $this->subscriber();
        SuppressionList::suppress($this->user->id, $s->email);

        $this->assertSame('suppressed', $this->policy->check($s, 'manual')->reason);
        $this->assertSame('suppressed', $this->policy->check($s, 'agent')->reason);
    }

    public function test_unsubscribed_person_is_a_warning_for_a_human_and_a_block_for_the_agent(): void
    {
        $s = $this->subscriber(['status' => Subscriber::STATUS_UNSUBSCRIBED]);

        $check = $this->policy->check($s, 'manual');

        $this->assertFalse($check->blocked);
        $this->assertContains('not_active', $check->warnings);
        $this->assertSame('not_active', $this->policy->check($s, 'agent')->reason);
    }

    public function test_a_switched_off_person_is_not_active(): void
    {
        $s = $this->subscriber(['is_active_global' => false]);

        $this->assertSame(['not_active'], $this->policy->check($s, 'manual')->warnings);
        $this->assertSame('not_active', $this->policy->check($s, 'agent')->reason);
    }

    public function test_do_not_contact_warns_a_human_and_blocks_the_agent(): void
    {
        $s = $this->subscriber();
        $s->setDoNotContact(true);

        $this->assertTrue($s->isDoNotContact());
        $this->assertContains('do_not_contact', $this->policy->check($s, 'manual')->warnings);
        $this->assertSame('do_not_contact', $this->policy->check($s, 'agent')->reason);
        $this->assertSame('owner', $s->fresh()->do_not_contact_source);
        $this->assertNotNull($s->fresh()->do_not_contact_at);

        $s->setDoNotContact(false);

        $this->assertFalse($s->fresh()->isDoNotContact());
        $this->assertNull($s->fresh()->do_not_contact_source);
    }

    public function test_person_without_an_active_list_is_a_warning_for_a_human(): void
    {
        $s = $this->subscriber([], 'unsubscribed');

        $this->assertSame(['no_active_subscription'], $this->policy->check($s, 'manual')->warnings);
        // For the agent the subscription rule belongs to its own gate
        $this->assertFalse($this->policy->check($s, 'agent')->blocked);

        $s->update(['status' => Subscriber::STATUS_UNSUBSCRIBED]);
        $s->setDoNotContact(true, Subscriber::DNC_SOURCE_FOOTER);

        $this->assertSame(
            ['not_active', 'do_not_contact', 'no_active_subscription'],
            $this->policy->check($s, 'manual')->warnings
        );
    }

    public function test_deleted_crm_contact_blocks_only_the_agent(): void
    {
        $s = $this->subscriber();
        CrmContact::createFromSubscriber($s)->delete();

        $this->assertFalse($this->policy->check($s, 'manual')->blocked);
        $this->assertSame('crm_contact_deleted', $this->policy->check($s, 'agent')->reason);
    }

    public function test_another_accounts_suppression_does_not_block(): void
    {
        $s = $this->subscriber();
        SuppressionList::suppress(User::factory()->create()->id, $s->email);

        $this->assertFalse($this->policy->check($s, 'manual')->blocked);
    }
}
