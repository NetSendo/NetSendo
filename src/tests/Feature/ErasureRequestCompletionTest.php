<?php

namespace Tests\Feature;

use App\Models\ErasureRequest;
use App\Models\Notification;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\Erasure\ErasureScope;
use App\Services\ErasureRequestService;
use App\Services\NotificationService;
use App\Services\SubscriberErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

/**
 * Closing an erasure request erases the person and records it, both or neither. Another
 * account holds the same person too, its rows are the older ones, and it is never touched.
 */
class ErasureRequestCompletionTest extends TestCase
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

    /** @return array<string, int> the counts of an erasure that found subscriber rows only */
    private function removed(int $subscribers): array
    {
        return array_replace(array_fill_keys(ErasureScope::AREAS, 0), ['subscribers' => $subscribers]);
    }

    /** The person asks on the preferences page and presses the button behind the emailed link */
    private function askAndConfirm(Subscriber $subscriber): ErasureRequest
    {
        return $this->service()->completeByPerson($this->service()->recordRequest($subscriber));
    }

    /** What the owner was told about finished erasures; a new request has a notification of its own */
    private function toldOfErasures()
    {
        return Notification::where('type', Notification::TYPE_SUCCESS)->get();
    }

    private function assertErased(Subscriber $subscriber): void
    {
        $this->assertNull(Subscriber::withTrashed()->find($subscriber->id));
    }

    private function assertKept(Subscriber $subscriber): void
    {
        $this->assertNotNull(Subscriber::find($subscriber->id));
    }

    /** What the erasure itself removed, without what the background job adds from the logs */
    private function atErasure(ErasureRequest $request): array
    {
        return array_diff_key($request->removed_counts, ['logs' => 0]);
    }

    public function test_confirmation_by_the_person_erases_and_closes_the_waiting_request(): void
    {
        $this->freezeSecond();
        $waiting = $this->service()->recordRequest($this->members);
        $requestedAt = now();

        $this->travel(2)->hours();
        $request = $this->service()->completeByPerson($waiting)->fresh();

        $this->assertErased($this->members);
        $this->assertSame($waiting->id, $request->id);
        $this->assertSame(1, ErasureRequest::count());
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertEquals($requestedAt, $request->requested_at);
        $this->assertEquals(now(), $request->confirmed_at);
        $this->assertEquals(now(), $request->completed_at);
        $this->assertNull($request->completed_by);
        $this->assertEquals($this->removed(1), $this->atErasure($request));
    }

    public function test_a_confirmation_erases_the_address_of_the_request_in_any_letter_case(): void
    {
        $waiting = $this->service()->recordRequest($this->members);
        $this->members->update(['email' => 'Anna@Example.com']);
        $corrected = $this->person($this->owner, 'ewa@example.com');

        $this->service()->completeByPerson($waiting);

        $this->assertErased($this->members);
        $this->assertKept($corrected);
        $this->assertSame([self::EMAIL], SuppressionList::pluck('email')->unique()->values()->all());
    }

    public function test_a_confirmation_after_a_dismissal_adds_a_completed_entry(): void
    {
        $this->freezeSecond();
        // The same person on the other account asked too; that request is not the one to close
        $their = $this->service()->recordRequest($this->theirs);
        $dismissed = $this->service()->recordRequest($this->members);
        $this->service()->dismiss($dismissed, 'A mail scanner');
        $before = $dismissed->fresh()->getAttributes();

        $this->travel(2)->hours();
        $request = $this->service()->completeByPerson($dismissed)->fresh();

        $this->assertErased($this->members);
        $this->assertSame($before, ErasureRequest::findOrFail($before['id'])->getAttributes());
        $this->assertNotSame($before['id'], $request->id);
        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame(self::EMAIL, $request->email);
        $this->assertSame(ErasureRequest::SOURCE_PREFERENCES, $request->source);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertEquals(now(), $request->requested_at);
        $this->assertEquals(now(), $request->confirmed_at);
        $this->assertNull($request->completed_by);
        $this->assertCount(1, $this->toldOfErasures());
        $this->assertTrue($their->fresh()->isUnfinished());
        $this->assertKept($this->theirs);
    }

    public function test_a_confirmation_after_a_dismissal_closes_the_request_that_waits_by_then(): void
    {
        $dismissed = $this->service()->recordRequest($this->members);
        $this->service()->dismiss($dismissed, 'A mail scanner');
        $waiting = $this->service()->addManual($this->owner, self::EMAIL, 'Phone call');

        $request = $this->service()->completeByPerson($dismissed)->fresh();

        $this->assertErased($this->members);
        $this->assertSame($waiting->id, $request->id);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertSame(ErasureRequest::SOURCE_MANUAL, $request->source);
        $this->assertSame('Phone call', $request->note);
        $this->assertNotNull($request->confirmed_at);
        $this->assertSame(ErasureRequest::STATUS_DISMISSED, ErasureRequest::findOrFail($dismissed->id)->status);
        $this->assertSame(2, ErasureRequest::count());
    }

    public function test_the_owner_is_told_that_the_person_was_erased(): void
    {
        $this->owner->update(['locale' => 'pl']);
        // The confirmation page speaks the subscriber's language
        app()->setLocale('en');

        $this->askAndConfirm($this->members);

        $notification = $this->toldOfErasures()->sole();
        $this->assertSame($this->owner->id, $notification->user_id);
        $this->assertSame('Dane osoby zostały usunięte', $notification->title);
        $this->assertSame(
            'Osoba potwierdziła prośbę i jej dane zostały usunięte. Wpis jest w zakładce Prośby o usunięcie.',
            $notification->message
        );
        $this->assertStringNotContainsStringIgnoringCase(self::EMAIL, $notification->title.$notification->message);
        $this->assertStringEndsWith('/erasure-requests', $notification->action_url);
    }

    public function test_the_owner_is_told_only_after_the_erasure_is_committed(): void
    {
        $waiting = $this->service()->recordRequest($this->members);
        $outside = DB::transactionLevel();
        $level = null;
        Notification::creating(function () use (&$level) {
            $level = DB::transactionLevel();
        });

        $this->service()->completeByPerson($waiting);

        $this->assertSame($outside, $level);
    }

    public function test_the_notification_texts_exist_in_every_language(): void
    {
        foreach (['notifications.erasure_request_completed', 'notifications.erasure_request_completed_message'] as $key) {
            $texts = array_map(fn (string $locale) => trans()->get($key, [], $locale, false), ['pl', 'en', 'de', 'es']);

            $this->assertNotContains($key, $texts);
            $this->assertCount(4, array_unique($texts));
        }
    }

    public function test_erasure_from_the_subscriber_list_is_registered_with_who_did_it(): void
    {
        $this->freezeSecond();
        $owners = $this->person($this->owner, self::EMAIL);

        $request = $this->service()->completeFromPanel($owners, $this->owner)->fresh();

        $this->assertErased($owners);
        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame(ErasureRequest::SOURCE_PANEL, $request->source);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertSame($this->owner->id, $request->completed_by);
        $this->assertEquals(now(), $request->requested_at);
        $this->assertEquals(now(), $request->completed_at);
        $this->assertNull($request->confirmed_at);
        $this->assertEquals($this->removed(2), $this->atErasure($request));
        $this->assertSame(0, Notification::count());
    }

    public function test_a_team_members_erasure_is_registered_on_the_owner_and_covers_the_owners_row(): void
    {
        $owners = $this->person($this->owner, self::EMAIL);

        $request = $this->service()->completeFromPanel($this->members, $this->member)->fresh();

        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame($this->member->id, $request->completed_by);
        $this->assertErased($owners);
        $this->assertErased($this->members);
    }

    public function test_erasure_from_the_list_closes_a_waiting_request_and_keeps_its_source(): void
    {
        $waiting = $this->service()->recordRequest($this->members);

        $this->service()->completeFromPanel($this->members, $this->member);
        $request = ErasureRequest::sole();

        $this->assertSame($waiting->id, $request->id);
        $this->assertSame(ErasureRequest::SOURCE_PREFERENCES, $request->source);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertSame($this->member->id, $request->completed_by);
        $this->assertNull($request->confirmed_at);
    }

    public function test_the_button_erases_and_closes_the_request(): void
    {
        $this->freezeSecond();
        $open = $this->service()->addManual($this->owner, self::EMAIL, 'Phone call');

        $returned = $this->service()->erase($open, $this->owner);
        $request = $open->fresh();

        $this->assertErased($this->members);
        $this->assertSame($open->id, $returned->id);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $returned->status);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertSame(ErasureRequest::SOURCE_MANUAL, $request->source);
        $this->assertSame('Phone call', $request->note);
        $this->assertEquals(now(), $request->completed_at);
        $this->assertSame($this->owner->id, $request->completed_by);
        $this->assertNull($request->confirmed_at);
        $this->assertEquals($this->removed(1), $this->atErasure($request));
        $this->assertSame(0, Notification::count());
    }

    public function test_the_button_on_an_address_not_in_the_database_blocklists_it(): void
    {
        $open = $this->service()->addManual($this->owner, 'nobody@example.com');

        $request = $this->service()->erase($open, $this->owner)->fresh();

        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertEquals($this->removed(0), $this->atErasure($request));
        $this->assertTrue(SuppressionList::isSuppressed($this->owner->id, 'nobody@example.com'));
        $this->assertFalse(SuppressionList::isSuppressed($this->other->id, 'nobody@example.com'));
        $this->assertKept($this->members);
    }

    public function test_pressing_the_button_twice_erases_once(): void
    {
        $this->freezeSecond();
        $request = $this->service()->addManual($this->owner, self::EMAIL);
        $this->service()->erase($request, $this->owner);
        $completedAt = now();

        $returning = $this->person($this->owner, self::EMAIL);
        $this->travel(1)->hours();
        $returned = $this->service()->erase($request, $this->member);

        $this->assertKept($returning);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $returned->status);
        $this->assertEquals($completedAt, $request->fresh()->completed_at);
        $this->assertSame($this->owner->id, $request->fresh()->completed_by);
    }

    public function test_the_button_on_an_old_copy_of_a_finished_request_erases_nothing(): void
    {
        $this->freezeSecond();
        $stale = $this->service()->addManual($this->owner, self::EMAIL);
        // Another tab closes the request; this copy still says it is open
        $this->service()->erase(ErasureRequest::findOrFail($stale->id), $this->owner);
        $completedAt = now();
        $this->assertTrue($stale->isUnfinished());

        $returning = $this->person($this->owner, self::EMAIL);
        $this->travel(1)->hours();
        $returned = $this->service()->erase($stale, $this->member);

        $this->assertKept($returning);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $returned->status);
        $this->assertEquals($completedAt, $stale->fresh()->completed_at);
        $this->assertSame($this->owner->id, $stale->fresh()->completed_by);
    }

    public function test_a_dismissed_request_is_not_erased(): void
    {
        $request = $this->service()->addManual($this->owner, self::EMAIL);
        $this->service()->dismiss($request, 'Not our contact');

        $this->service()->erase($request, $this->owner);

        $this->assertKept($this->members);
        $this->assertSame(ErasureRequest::STATUS_DISMISSED, $request->fresh()->status);
        $this->assertSame(0, SuppressionList::count());
    }

    public function test_a_second_confirmation_by_the_person_adds_no_entry_and_no_notification(): void
    {
        $this->freezeSecond();
        // A double click: both calls loaded the request before either completed it
        $copy = ErasureRequest::findOrFail($this->service()->recordRequest($this->members)->id);
        $first = $this->service()->completeByPerson(ErasureRequest::findOrFail($copy->id));
        $completedAt = now();
        $this->assertTrue($copy->isUnfinished());

        // The person signs up again: the old link must not erase them a second time
        $returning = $this->person($this->owner, self::EMAIL);
        $this->travel(1)->minutes();
        $second = $this->service()->completeByPerson($copy);

        $this->assertKept($returning);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ErasureRequest::count());
        $this->assertEquals($completedAt, $second->fresh()->completed_at);
        $this->assertSame(1, $second->fresh()->removed_counts['subscribers']);
        $this->assertCount(1, $this->toldOfErasures());
    }

    public function test_a_second_erasure_from_the_list_adds_no_entry(): void
    {
        $first = $this->service()->completeFromPanel($this->members, $this->member);
        $second = $this->service()->completeFromPanel($this->members, $this->owner);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ErasureRequest::count());
        $this->assertSame($this->member->id, $second->fresh()->completed_by);
        $this->assertSame(1, $second->fresh()->removed_counts['subscribers']);
    }

    public function test_an_erasure_from_the_list_covers_a_row_left_after_an_earlier_erasure(): void
    {
        $earlier = $this->askAndConfirm($this->members);
        $owners = $this->person($this->owner, self::EMAIL);
        $again = $this->person($this->member, self::EMAIL);
        // Somebody else removes the row after the dialog was opened; the owner's stays
        $again->forceDelete();

        $request = $this->service()->completeFromPanel($again, $this->member)->fresh();

        $this->assertErased($owners);
        $this->assertNotSame($earlier->id, $request->id);
        $this->assertSame(ErasureRequest::SOURCE_PANEL, $request->source);
        $this->assertSame(1, $request->removed_counts['subscribers']);
        $this->assertKept($this->theirs);
    }

    public function test_a_subscriber_already_gone_without_an_entry_is_still_registered(): void
    {
        // The other account's completed entry for the same address is not an answer here
        $their = $this->askAndConfirm($this->theirs);
        $this->members->forceDelete();

        $request = $this->service()->completeFromPanel($this->members, $this->member)->fresh();

        $this->assertNotSame($their->id, $request->id);
        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertEquals($this->removed(0), $this->atErasure($request));
        $this->assertTrue(SuppressionList::isSuppressed($this->owner->id, self::EMAIL));
    }

    public function test_a_failing_notification_does_not_undo_or_hide_the_erasure(): void
    {
        Exceptions::fake();
        $waiting = $this->service()->recordRequest($this->members);
        $this->mock(NotificationService::class)
            ->shouldReceive('create')
            ->andThrow(new \RuntimeException('Notification not saved'));

        $request = $this->service()->completeByPerson($waiting);

        $this->assertErased($this->members);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->fresh()->status);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'Notification not saved');
    }

    public function test_the_same_person_on_another_account_is_untouched(): void
    {
        $their = $this->service()->recordRequest($this->theirs);

        $this->askAndConfirm($this->members);
        $this->service()->completeFromPanel($this->person($this->owner, self::EMAIL), $this->owner);
        $this->service()->erase($this->service()->addManual($this->owner, self::EMAIL), $this->owner);

        $this->assertKept($this->theirs);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, $their->fresh()->status);
        $this->assertSame(1, ErasureRequest::where('user_id', $this->other->id)->count());
        $this->assertSame(0, SuppressionList::where('user_id', $this->other->id)->count());
    }

    public function test_a_failed_erasure_leaves_the_request_unfinished(): void
    {
        $waiting = $this->service()->recordRequest($this->members);
        Notification::query()->delete();

        $this->mock(SubscriberErasureService::class)
            ->shouldReceive('eraseAddress')
            ->andThrow(new \RuntimeException('Database went away'));

        try {
            $this->service()->completeByPerson($waiting);
            $this->fail('The failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('Database went away', $e->getMessage());
        }

        $request = $waiting->fresh();
        $this->assertSame(ErasureRequest::STATUS_AWAITING, $request->status);
        $this->assertNull($request->confirmed_at);
        $this->assertNull($request->completed_at);
        $this->assertSame(0, Notification::count());
    }

    public function test_when_the_result_cannot_be_recorded_nothing_is_erased(): void
    {
        $open = $this->service()->addManual($this->owner, self::EMAIL);
        ErasureRequest::updating(fn () => throw new \RuntimeException('Disk full'));

        try {
            $this->service()->erase($open, $this->owner);
            $this->fail('The failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('Disk full', $e->getMessage());
        }

        $this->assertKept($this->members);
        $this->assertSame(0, SuppressionList::count());
        $this->assertSame(ErasureRequest::STATUS_OPEN, $open->fresh()->status);
    }

    public function test_the_preview_counts_rows_of_the_whole_account(): void
    {
        $this->person($this->owner, self::EMAIL);
        $this->members->delete();
        $request = $this->service()->addManual($this->owner, self::EMAIL);

        $this->assertSame(['counts' => $this->removed(2), 'brain_conversations' => 0, 'own_address' => false], $this->service()->preview($request));
        $this->assertSame(3, Subscriber::withTrashed()->count(), 'the preview erases nothing');
    }
}
