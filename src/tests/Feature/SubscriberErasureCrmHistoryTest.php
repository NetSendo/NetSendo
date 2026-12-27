<?php

namespace Tests\Feature;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Erasing a person (the right to be forgotten) removes the subscriber, and the database
 * removes the CRM contact with it. The contact's history hangs on a morph relation with no
 * foreign key, so it has to be deleted by hand: notes, call notes, mail subjects and reply
 * excerpts. Two accounts hold the same person here, the other account's rows are the older
 * ones, and only the erasing account's history may go.
 */
class SubscriberErasureCrmHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private CrmContact $theirContact;

    private User $owner;

    private Subscriber $subscriber;

    private CrmContact $contact;

    private CrmContact $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        [, $this->theirContact] = $this->personWithHistory($this->other, self::EMAIL);

        $this->owner = User::factory()->create();
        [$this->subscriber, $this->contact] = $this->personWithHistory($this->owner, self::EMAIL);
        [, $this->colleague] = $this->personWithHistory($this->owner, 'jan@example.com');
    }

    /** @return array{Subscriber, CrmContact} */
    private function personWithHistory(User $user, string $email): array
    {
        $subscriber = Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email]);
        $contact = CrmContact::createFromSubscriber($subscriber);

        $contact->logActivity('note', 'Asked for a discount, call back on Monday', [], $user->id);
        $contact->logActivity('email', 'Sent: Your offer', ['subject' => 'Your offer'], $user->id);
        $contact->logActivity('email_reply', 'Thanks, I will think about it', [], $user->id);

        return [$subscriber, $contact];
    }

    private function historyOf(CrmContact $contact): int
    {
        return CrmActivity::where('subject_type', $contact->getMorphClass())
            ->where('subject_id', $contact->id)
            ->count();
    }

    private function eraseFromThePanel(): void
    {
        $this->actingAs($this->owner)
            ->post(route('subscribers.advanced-delete', $this->subscriber), ['gdpr_forget' => true])
            ->assertSessionHasNoErrors();
    }

    private function eraseThroughTheConfirmationLink(): void
    {
        // Opening the link only shows a page; its button posts to the same address
        $this->post(URL::signedRoute(
            'subscriber.data.delete.confirm',
            ['subscriber' => $this->subscriber->id],
            now()->addHours(24),
        ));
    }

    private function assertOnlyTheErasedPersonsHistoryIsGone(): void
    {
        $this->assertNull(Subscriber::withTrashed()->find($this->subscriber->id), 'the subscriber is erased');
        $this->assertNull(CrmContact::withTrashed()->find($this->contact->id), 'the contact goes with the subscriber');

        $this->assertSame(0, $this->historyOf($this->contact), 'the erased person has no CRM history left');
        $this->assertSame(3, $this->historyOf($this->colleague), 'another contact of the same account keeps its history');
        $this->assertSame(3, $this->historyOf($this->theirContact), 'the same person on the other account is untouched');
    }

    public function test_erasing_a_person_from_the_panel_deletes_their_crm_history(): void
    {
        $this->eraseFromThePanel();

        $this->assertOnlyTheErasedPersonsHistoryIsGone();
    }

    public function test_erasing_a_person_through_the_confirmation_link_deletes_their_crm_history(): void
    {
        $this->eraseThroughTheConfirmationLink();

        $this->assertOnlyTheErasedPersonsHistoryIsGone();
    }

    public function test_the_crm_dashboard_feed_no_longer_shows_the_erased_person(): void
    {
        $this->eraseFromThePanel();

        $feed = CrmActivity::forUser($this->owner->id)->recent(15)->get();

        $this->assertCount(3, $feed);
        $this->assertSame([$this->colleague->id], $feed->pluck('subject_id')->unique()->values()->all());
    }

    public function test_erasure_deletes_the_history_of_a_contact_already_removed_from_the_crm(): void
    {
        // Removing a contact from the CRM only hides it; its row and its history stay until erasure
        $this->contact->delete();

        $this->eraseFromThePanel();

        $this->assertOnlyTheErasedPersonsHistoryIsGone();
    }

    public function test_a_plain_delete_keeps_the_history_because_the_person_can_be_restored(): void
    {
        $this->actingAs($this->owner)
            ->delete(route('subscribers.destroy', $this->subscriber));

        $this->assertSame(3, $this->historyOf($this->contact));
    }

    public function test_the_cleanup_removes_history_left_behind_by_earlier_erasures(): void
    {
        // What an erasure left before this fix: the contact row is gone, its history is not
        foreach ([$this->contact, $this->theirContact] as $erased) {
            DB::table('crm_contacts')->where('id', $erased->id)->delete();
        }
        $hidden = $this->personWithHistory($this->owner, 'ewa@example.com')[1];
        $hidden->delete();

        $this->runCleanup();

        $this->assertSame(0, $this->historyOf($this->contact), 'history of an erased contact is removed');
        $this->assertSame(0, $this->historyOf($this->theirContact), 'on every account');
        $this->assertSame(3, $this->historyOf($this->colleague), 'a living contact keeps its history');
        $this->assertSame(3, $this->historyOf($hidden), 'a contact that is only hidden can be restored with its history');
    }

    public function test_the_cleanup_leaves_the_history_of_deals_and_companies_alone(): void
    {
        DB::table('crm_contacts')->where('id', $this->contact->id)->delete();
        $onADeal = CrmActivity::create([
            'user_id' => $this->owner->id,
            'subject_type' => 'App\\Models\\CrmDeal',
            'subject_id' => $this->contact->id,
            'type' => 'note',
            'content' => 'Deal note',
        ]);

        $this->runCleanup();

        $this->assertNotNull($onADeal->fresh());
    }

    private function runCleanup(): void
    {
        $migration = glob(database_path('migrations/*_delete_crm_history_of_erased_contacts.php'));
        $this->assertCount(1, $migration, 'the cleanup migration exists');

        (require $migration[0])->up();
    }
}
