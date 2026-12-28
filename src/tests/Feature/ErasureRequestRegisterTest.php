<?php

namespace Tests\Feature;

use App\Models\ErasureRequest;
use App\Models\Notification;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\ErasureRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The register of erasure requests belongs to the account owner, whichever team member holds
 * the subscriber row. Another account holds the same person too, its rows are the older ones,
 * and its register stays its own.
 */
class ErasureRequestRegisterTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private Subscriber $theirs;

    private User $owner;

    private User $member;

    private Subscriber $members;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->theirs = $this->person($this->other, self::EMAIL);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->members = $this->person($this->member, self::EMAIL);
    }

    private function person(User $user, string $email): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email]);
    }

    private function service(): ErasureRequestService
    {
        return app(ErasureRequestService::class);
    }

    private function registerOf(User $user)
    {
        return ErasureRequest::where('user_id', $user->id)->get();
    }

    public function test_a_request_from_the_preferences_page_is_registered_on_the_account_owner(): void
    {
        $this->freezeSecond();

        $this->assertSame($this->owner->id, $this->service()->ownerIdFor($this->members));

        $request = $this->service()->recordRequest($this->members)->fresh();

        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame(self::EMAIL, $request->email);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, $request->status);
        $this->assertSame(ErasureRequest::SOURCE_PREFERENCES, $request->source);
        $this->assertEquals(now(), $request->requested_at);
        $this->assertEquals(now(), $request->confirmation_sent_at);
        $this->assertSame(1, ErasureRequest::count());
        $this->assertCount(0, $this->registerOf($this->other));
    }

    public function test_the_owner_is_notified_without_the_address(): void
    {
        $this->service()->recordRequest($this->members);

        $this->assertSame(1, Notification::count());
        $notification = Notification::sole();

        $this->assertSame($this->owner->id, $notification->user_id);
        $this->assertSame(__('notifications.erasure_request_new', [], 'en'), $notification->title);
        $this->assertStringNotContainsStringIgnoringCase(self::EMAIL, $notification->title);
        $this->assertStringNotContainsStringIgnoringCase(self::EMAIL, $notification->message);
        // Without a host: the person may have asked on a public address that is not the panel's
        $this->assertSame('/erasure-requests', $notification->action_url);
    }

    public function test_the_notification_is_in_the_owners_language(): void
    {
        $this->owner->update(['locale' => 'pl']);
        app()->setLocale('en');

        $this->service()->recordRequest($this->members);

        $notification = Notification::sole();
        $this->assertSame('Nowa prośba o usunięcie danych', $notification->title);
        $this->assertSame(
            'Osoba z Twojej bazy poprosiła o usunięcie danych. Szczegóły są w zakładce Prośby o usunięcie.',
            $notification->message
        );
        $this->assertSame('en', app()->getLocale());
    }

    public function test_an_owner_without_a_language_is_not_notified_in_the_visitors_language(): void
    {
        $this->owner->update(['locale' => null]);
        // The public request speaks the subscriber's language
        app()->setLocale('pl');

        $this->service()->recordRequest($this->members);

        $this->assertSame('New data erasure request', Notification::sole()->title);
    }

    public function test_a_repeated_request_keeps_one_entry_the_first_date_and_one_notification(): void
    {
        $this->freezeSecond();
        $first = $this->service()->recordRequest($this->members)->fresh();

        $this->travel(2)->days();
        $again = $this->service()->recordRequest($this->members)->fresh();

        $this->assertSame($first->id, $again->id);
        $this->assertCount(1, $this->registerOf($this->owner));
        $this->assertEquals($first->requested_at, $again->requested_at);
        $this->assertEquals(now(), $again->confirmation_sent_at);
        $this->assertSame(1, Notification::count());
    }

    public function test_a_request_whose_mail_was_not_sent_waits_for_the_owner(): void
    {
        $their = $this->service()->recordRequest($this->theirs);
        $request = $this->service()->recordRequest($this->members);

        $returned = $this->service()->confirmationNotSent($request);

        $this->assertSame($request->id, $returned->id);
        $this->assertSame(ErasureRequest::STATUS_OPEN, $request->fresh()->status);
        $this->assertNull($request->fresh()->confirmation_sent_at);
        $this->assertSame(1, $this->service()->unfinishedCount($this->owner->id));
        $this->assertSame(ErasureRequest::STATUS_AWAITING, $their->fresh()->status);
    }

    public function test_a_request_finished_before_its_mail_failed_stays_finished(): void
    {
        $stale = $this->service()->recordRequest($this->members);
        $this->service()->completeByPerson(ErasureRequest::findOrFail($stale->id));
        $before = $stale->fresh()->getAttributes();
        $this->assertTrue($stale->isUnfinished());

        $returned = $this->service()->confirmationNotSent($stale);

        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $returned->status);
        $this->assertSame($before, $stale->fresh()->getAttributes());
    }

    public function test_the_same_address_in_another_letter_case_is_the_same_request(): void
    {
        $first = $this->service()->addManual($this->owner, 'Anna@Example.COM');
        $second = $this->service()->recordRequest($this->members);
        $third = $this->service()->addManual($this->owner, 'ANNA@EXAMPLE.COM');

        $this->assertSame(self::EMAIL, $first->fresh()->email);
        $this->assertSame([$first->id, $first->id], [$second->id, $third->id]);
        $this->assertCount(1, $this->registerOf($this->owner));
    }

    public function test_a_subscriber_address_in_mixed_case_is_stored_lowercase_and_matched(): void
    {
        $mixed = $this->person($this->owner, 'Anna@Example.com');
        $this->assertSame('Anna@Example.com', $mixed->fresh()->email);

        $first = $this->service()->recordRequest($mixed);
        $this->assertSame(self::EMAIL, $first->fresh()->email);

        $this->assertSame($first->id, $this->service()->recordRequest($this->members)->id);
        $this->assertSame($first->id, $this->service()->recordRequest($mixed)->id);
        $this->assertCount(1, $this->registerOf($this->owner));
    }

    public function test_spaces_around_an_address_do_not_make_another_request(): void
    {
        $padded = $this->person($this->owner, ' Anna@Example.com ');
        $this->assertSame(' Anna@Example.com ', $padded->fresh()->email);

        $first = $this->service()->recordRequest($padded);
        $this->assertSame(self::EMAIL, $first->fresh()->email);

        $this->assertSame($first->id, $this->service()->recordRequest($this->members)->id);
        $this->assertSame($first->id, $this->service()->addManual($this->owner, ' ANNA@example.com')->id);
        $this->assertCount(1, $this->registerOf($this->owner));
    }

    public function test_an_address_that_differs_only_by_an_accent_is_another_request(): void
    {
        $accented = $this->service()->addManual($this->owner, 'josé@example.com');
        $plain = $this->service()->addManual($this->owner, 'jose@example.com');

        $this->assertTrue($plain->wasRecentlyCreated);
        $this->assertNotSame($accented->id, $plain->id);
        $this->assertCount(2, $this->registerOf($this->owner));
    }

    public function test_a_new_request_after_a_finished_one_is_a_new_entry(): void
    {
        $first = $this->service()->recordRequest($this->members);
        $this->service()->dismiss($first, 'Asked by mistake');

        $second = $this->service()->recordRequest($this->members);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, $second->status);
        $this->assertCount(2, $this->registerOf($this->owner));
        $this->assertSame(2, Notification::count());
    }

    public function test_a_request_the_owner_adds_waits_as_open(): void
    {
        $this->freezeSecond();

        // A team member adds it: the entry still belongs to the account owner
        $request = $this->service()->addManual($this->member, self::EMAIL, 'Phone call')->fresh();

        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame(ErasureRequest::STATUS_OPEN, $request->status);
        $this->assertSame(ErasureRequest::SOURCE_MANUAL, $request->source);
        $this->assertSame('Phone call', $request->note);
        $this->assertEquals(now(), $request->requested_at);
        $this->assertNull($request->confirmation_sent_at);
        $this->assertSame(0, Notification::count());
    }

    public function test_adding_an_address_that_already_waits_opens_the_waiting_entry(): void
    {
        $their = $this->service()->recordRequest($this->theirs);
        $waiting = $this->service()->recordRequest($this->members);

        $returned = $this->service()->addManual($this->owner, self::EMAIL, 'Phone call');

        $this->assertFalse($returned->wasRecentlyCreated);
        $this->assertSame($waiting->id, $returned->id);
        $request = $this->registerOf($this->owner)->sole();
        $this->assertSame(ErasureRequest::STATUS_OPEN, $request->status);
        $this->assertSame('Phone call', $request->note);
        $this->assertSame(ErasureRequest::SOURCE_PREFERENCES, $request->source);
        $this->assertEquals($waiting->requested_at, $request->requested_at);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, $their->fresh()->status);
        $this->assertNull($their->fresh()->note);
    }

    public function test_a_note_for_a_waiting_request_goes_under_the_one_it_has(): void
    {
        $request = $this->service()->addManual($this->owner, self::EMAIL, 'Phone call');

        $this->service()->addManual($this->owner, self::EMAIL);
        $this->assertSame('Phone call', $request->fresh()->note);

        $this->service()->addManual($this->owner, self::EMAIL, 'Asked again by email');
        $this->assertSame("Phone call\nAsked again by email", $request->fresh()->note);
        $this->assertCount(1, $this->registerOf($this->owner));
    }

    public function test_dismissing_closes_the_request_and_keeps_the_reason(): void
    {
        $this->freezeSecond();
        $request = $this->service()->recordRequest($this->members);

        $this->service()->dismiss($request, 'Not our contact');
        $request = $request->fresh();

        $this->assertSame(ErasureRequest::STATUS_DISMISSED, $request->status);
        $this->assertEquals(now(), $request->dismissed_at);
        $this->assertSame('Not our contact', $request->dismiss_reason);
        $this->assertNull($request->note);
        $this->assertNotNull(Subscriber::find($this->members->id));
    }

    public function test_dismissing_keeps_the_note_of_a_request_added_by_hand(): void
    {
        $request = $this->service()->addManual($this->owner, self::EMAIL, 'Phone call');

        $this->service()->dismiss($request, 'Not our contact');
        $request = $request->fresh();

        $this->assertSame('Phone call', $request->note);
        $this->assertSame('Not our contact', $request->dismiss_reason);
    }

    public function test_dismissing_a_request_finished_meanwhile_changes_nothing(): void
    {
        $stale = $this->service()->addManual($this->owner, self::EMAIL);
        ErasureRequest::whereKey($stale->id)->update(['status' => ErasureRequest::STATUS_COMPLETED, 'completed_at' => now()]);

        $returned = $this->service()->dismiss($stale, 'Too late');

        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $returned->status);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $stale->fresh()->status);
        $this->assertNull($stale->fresh()->dismissed_at);
        $this->assertNull($stale->fresh()->dismiss_reason);
    }

    public function test_a_finished_request_cannot_be_dismissed(): void
    {
        $completed = $this->service()->addManual($this->owner, self::EMAIL);
        $completed->update(['status' => ErasureRequest::STATUS_COMPLETED, 'completed_at' => now()]);

        $returned = $this->service()->dismiss($completed, 'Too late');

        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $returned->status);
        $this->assertNull($returned->fresh()->dismissed_at);
        $this->assertNull($returned->fresh()->dismiss_reason);
    }

    public function test_the_deadline_is_one_month_after_the_request(): void
    {
        $this->travelTo(Carbon::parse('2026-01-31 12:00:00'));
        $request = $this->service()->addManual($this->owner, self::EMAIL);

        $this->assertSame('2026-02-28 12:00:00', $request->dueAt()->toDateTimeString());
        // dueAt() leaves the request date alone
        $this->assertSame('2026-01-31 12:00:00', $request->requested_at->toDateTimeString());

        $this->travelTo(Carbon::parse('2026-02-28 11:59:59'));
        $this->assertFalse($request->isOverdue());

        $this->travelTo(Carbon::parse('2026-02-28 12:00:01'));
        $this->assertTrue($request->isOverdue());

        $this->service()->dismiss($request, 'Done elsewhere');
        $this->assertFalse($request->isOverdue());
    }

    public function test_the_link_counts_as_expired_after_24_hours(): void
    {
        $this->freezeSecond();
        $request = $this->service()->recordRequest($this->members);
        $manual = $this->service()->addManual($this->owner, 'jan@example.com');

        $this->travel(24)->hours();
        $this->assertFalse($request->linkExpired());

        $this->travel(1)->seconds();
        $this->assertTrue($request->linkExpired());
        $this->assertFalse($manual->linkExpired());

        $this->service()->dismiss($request, 'No answer');
        $this->assertFalse($request->linkExpired());
    }

    public function test_the_count_of_unfinished_requests_is_per_account(): void
    {
        $this->service()->recordRequest($this->theirs);
        $this->service()->recordRequest($this->members);
        $this->service()->addManual($this->owner, 'jan@example.com');
        $closed = $this->service()->addManual($this->owner, 'ola@example.com');
        $this->service()->dismiss($closed, 'Duplicate');

        $this->assertSame(2, $this->service()->unfinishedCount($this->owner->id));
        $this->assertSame(1, $this->service()->unfinishedCount($this->other->id));
        $this->assertSame([$closed->id], ErasureRequest::finished()->pluck('id')->all());
        $this->assertSame(3, ErasureRequest::unfinished()->count());
    }
}
