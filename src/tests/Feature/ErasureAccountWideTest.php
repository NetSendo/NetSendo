<?php

namespace Tests\Feature;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\Erasure\ErasureScope;
use App\Services\SubscriberErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The right to be forgotten covers the whole account: a subscriber row belongs to one user,
 * so the same person can sit under the account owner and under any team member. Another
 * account holds the same person too, its rows are the older ones, and it is never touched.
 */
class ErasureAccountWideTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private Subscriber $theirs;

    private User $owner;

    private User $member;

    private Subscriber $owners;

    private Subscriber $members;

    private Subscriber $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->theirs = $this->person($this->other, self::EMAIL);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->owners = $this->person($this->owner, self::EMAIL);
        $this->members = $this->person($this->member, self::EMAIL);
        $this->colleague = $this->person($this->owner, 'jan@example.com');
    }

    private function person(User $user, string $email): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email]);
    }

    private function service(): SubscriberErasureService
    {
        return app(SubscriberErasureService::class);
    }

    private function contactWithHistory(Subscriber $subscriber): CrmContact
    {
        $contact = CrmContact::createFromSubscriber($subscriber);

        $contact->logActivity('note', 'Asked for a discount, call back on Monday', [], $subscriber->user_id);
        $contact->logActivity('email', 'Sent: Your offer', ['subject' => 'Your offer'], $subscriber->user_id);
        $contact->logActivity('email_reply', 'Thanks, I will think about it', [], $subscriber->user_id);

        return $contact;
    }

    private function historyOf(CrmContact ...$contacts): int
    {
        return CrmActivity::where('subject_type', (new CrmContact)->getMorphClass())
            ->whereIn('subject_id', array_map(fn (CrmContact $contact) => $contact->id, $contacts))
            ->count();
    }

    private function assertErased(Subscriber $subscriber): void
    {
        $this->assertNull(Subscriber::withTrashed()->find($subscriber->id));
    }

    private function assertKept(Subscriber $subscriber): void
    {
        $this->assertNotNull(Subscriber::find($subscriber->id));
    }

    public function test_erasing_an_address_removes_it_from_the_owner_and_every_team_member(): void
    {
        $counts = $this->service()->eraseAddress($this->owner->id, self::EMAIL)['removed'];

        $this->assertSame(2, $counts['subscribers']);
        $this->assertErased($this->owners);
        $this->assertErased($this->members);
        $this->assertKept($this->theirs);
        $this->assertKept($this->colleague);
    }

    public function test_the_address_goes_on_the_blocklist_of_every_user_of_the_account(): void
    {
        $this->service()->eraseAddress($this->owner->id, self::EMAIL);

        $this->assertEqualsCanonicalizing(
            [$this->owner->id, $this->member->id],
            SuppressionList::where('email', self::EMAIL)->where('reason', 'gdpr_erasure')->pluck('user_id')->all(),
        );
        $this->assertSame(2, SuppressionList::count(), 'no entry for the other account');
    }

    public function test_the_address_is_matched_whatever_its_letter_case(): void
    {
        $this->members->update(['email' => 'Anna@Example.com']);

        $counts = $this->service()->eraseAddress($this->owner->id, 'ANNA@example.com')['removed'];

        $this->assertSame(2, $counts['subscribers']);
        $this->assertErased($this->members);
        $this->assertKept($this->theirs);
        $this->assertSame([self::EMAIL], SuppressionList::pluck('email')->unique()->values()->all());
    }

    public function test_an_address_stored_with_spaces_around_it_is_found_and_erased(): void
    {
        $this->theirs->update(['email' => ' Anna@Example.com ']);
        $this->members->update(['email' => ' Anna@Example.com ']);
        $this->assertSame(' Anna@Example.com ', $this->members->fresh()->email);

        $this->assertCount(2, $this->service()->findSubscribers($this->owner->id, self::EMAIL));
        $removed = $this->service()->eraseAddress($this->owner->id, ' Anna@example.com')['removed'];

        $this->assertSame(2, $removed['subscribers']);
        $this->assertNull(Subscriber::withTrashed()->find($this->members->id));
        $this->assertNull(Subscriber::withTrashed()->find($this->owners->id));
        $this->assertNotNull(Subscriber::find($this->theirs->id));
        $this->assertSame(
            [self::EMAIL],
            SuppressionList::where('user_id', $this->owner->id)->pluck('email')->all(),
        );
    }

    public function test_a_subscriber_in_the_trash_is_erased_too(): void
    {
        $this->members->delete();
        $this->theirs->delete();

        $counts = $this->service()->eraseAddress($this->owner->id, self::EMAIL)['removed'];

        $this->assertSame(2, $counts['subscribers']);
        $this->assertErased($this->members);
        $this->assertNotNull(Subscriber::withTrashed()->find($this->theirs->id));
    }

    public function test_an_address_unknown_to_the_account_is_only_blocklisted(): void
    {
        $counts = $this->service()->eraseAddress($this->owner->id, 'nobody@example.com')['removed'];

        $this->assertSame(array_fill_keys(ErasureScope::AREAS, 0), $counts);
        $this->assertTrue(SuppressionList::isSuppressed($this->owner->id, 'nobody@example.com'));
        $this->assertSame(4, Subscriber::count());
    }

    public function test_the_count_of_deleted_crm_history_is_returned(): void
    {
        $theirContact = $this->contactWithHistory($this->theirs);
        $ownersContact = $this->contactWithHistory($this->owners);
        $membersContact = $this->contactWithHistory($this->members);

        $this->assertSame(6, $this->historyOf($ownersContact, $membersContact));

        $counts = $this->service()->eraseAddress($this->owner->id, self::EMAIL)['removed'];

        $this->assertSame(6, $counts['crm']);
        $this->assertSame(0, $this->historyOf($ownersContact, $membersContact));
        $this->assertSame(3, $this->historyOf($theirContact), 'the other account keeps its history');
    }

    public function test_an_address_that_differs_only_by_an_accent_is_another_person(): void
    {
        $theirs = $this->person($this->other, 'jose@example.com');
        $accented = $this->person($this->member, 'josé@example.com');
        $plain = $this->person($this->owner, 'jose@example.com');

        $counts = $this->service()->eraseAddress($this->owner->id, 'jose@example.com')['removed'];

        $this->assertSame(1, $counts['subscribers']);
        $this->assertErased($plain);
        $this->assertKept($accented);
        $this->assertKept($theirs);

        // Compared in PHP: a MySQL "where email" would treat both spellings as one
        foreach ([$this->owner, $this->member] as $user) {
            $this->assertSame(
                ['jose@example.com'],
                SuppressionList::where('user_id', $user->id)->pluck('email')->all(),
            );
        }
    }

    public function test_finding_the_accounts_rows_for_an_address_deletes_nothing(): void
    {
        $this->members->delete();

        $found = $this->service()->findSubscribers($this->owner->id, 'ANNA@example.com');

        $this->assertEqualsCanonicalizing([$this->owners->id, $this->members->id], $found->modelKeys());
        $this->assertSame(4, Subscriber::withTrashed()->count());
        $this->assertSame(0, SuppressionList::count());
    }

    public function test_an_address_stored_with_a_tab_around_it_is_not_reported_as_the_same_address(): void
    {
        $this->assertSame("\tanna@example.com", SubscriberErasureService::normaliseAddress("\tanna@example.com"));
        $this->assertSame(self::EMAIL, SubscriberErasureService::normaliseAddress(' Anna@example.com '));
    }
}
