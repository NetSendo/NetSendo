<?php

namespace Tests\Feature;

use App\Models\ErasureRequest;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\ErasureRequestService;
use App\Services\SubscriberErasureService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The panel tab with the account's erasure requests, for the account owner only. Another
 * account holds the same person and a request for the same address, its rows are the older
 * ones, and it is never shown or touched.
 */
class ErasureRequestPanelTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private Subscriber $theirs;

    private ErasureRequest $theirRequest;

    private User $owner;

    private User $member;

    private Subscriber $owners;

    private Subscriber $members;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->freezeSecond();

        $this->other = User::factory()->create();
        $this->theirs = $this->person($this->other);
        $this->theirRequest = $this->request(['user_id' => $this->other->id, 'note' => 'Their note']);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->owners = $this->person($this->owner);
        $this->members = $this->person($this->member);
    }

    private function person(User $user): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => self::EMAIL]);
    }

    /** An open request of the owner's account, unless the attributes say otherwise */
    private function request(array $attributes = []): ErasureRequest
    {
        return ErasureRequest::create($attributes + [
            'user_id' => $this->owner->id ?? null,
            'email' => self::EMAIL,
            'source' => ErasureRequest::SOURCE_MANUAL,
            'status' => ErasureRequest::STATUS_OPEN,
            'requested_at' => now(),
        ]);
    }

    /** The props of the tab as the owner sees it */
    private function tab(array $query = []): array
    {
        $props = [];
        $this->actingAs($this->owner)->get(route('erasure-requests.index', $query))->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $page->component('ErasureRequests/Index', false);
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    /** @return array<int, string> the addresses on the tab, in order */
    private function addresses(array $query = []): array
    {
        return array_column($this->tab($query)['requests']['data'], 'email');
    }

    private function sharedCount(string $url): int
    {
        $count = null;
        $this->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$count) {
            $count = $page->toArray()['props']['erasureRequests']['open'];
        });

        return $count;
    }

    private function assertErased(Subscriber $subscriber): void
    {
        $this->assertNull(Subscriber::withTrashed()->find($subscriber->id));
    }

    private function assertKept(Subscriber $subscriber): void
    {
        $this->assertNotNull(Subscriber::find($subscriber->id));
    }

    /** @return \ArrayObject<int, MessageLogged> filled with every log line from now on */
    private function recordLog(): \ArrayObject
    {
        $lines = new \ArrayObject();
        Event::listen(MessageLogged::class, fn (MessageLogged $line) => $lines->append($line));

        return $lines;
    }

    private function lineNamed(\ArrayObject $lines, string $message): MessageLogged
    {
        $found = array_values(array_filter(
            $lines->getArrayCopy(),
            fn (MessageLogged $line) => $line->message === $message,
        ));
        $this->assertCount(1, $found, "one log line \"{$message}\"");

        return $found[0];
    }

    private function assertNoAddressIn(\ArrayObject $lines): void
    {
        foreach ($lines as $line) {
            $this->assertStringNotContainsStringIgnoringCase(
                self::EMAIL,
                $line->message . json_encode($line->context),
            );
        }
    }

    public function test_the_owner_sees_the_requests_of_their_account_only(): void
    {
        $mine = $this->request();

        foreach (['open', 'all'] as $tab) {
            $props = $this->tab(['tab' => $tab, 'search' => 'anna']);
            $this->assertSame([$mine->id], array_column($props['requests']['data'], 'id'));
            $this->assertSame(['open' => 1, 'done' => 0, 'all' => 1], $props['counts']);
        }
    }

    public function test_a_team_member_is_refused_on_every_route(): void
    {
        $request = $this->request();
        $this->actingAs($this->member);

        $this->get(route('erasure-requests.index'))->assertForbidden();
        $this->post(route('erasure-requests.store'), ['email' => 'jan@example.com'])->assertForbidden();
        $this->get(route('erasure-requests.preview', $request))->assertForbidden();
        $this->post(route('erasure-requests.erase', $request))->assertForbidden();
        $this->post(route('erasure-requests.dismiss', $request), ['reason' => 'No'])->assertForbidden();

        $this->assertSame(2, ErasureRequest::unfinished()->count());
        $this->assertSame(2, ErasureRequest::count());
        $this->assertKept($this->members);
        $this->assertKept($this->owners);
    }

    public function test_a_guest_is_sent_to_the_login_page(): void
    {
        $request = $this->request();

        $this->get(route('erasure-requests.index'))->assertRedirect(route('login'));
        $this->post(route('erasure-requests.store'), ['email' => 'jan@example.com'])->assertRedirect(route('login'));
        $this->get(route('erasure-requests.preview', $request))->assertRedirect(route('login'));
        $this->post(route('erasure-requests.erase', $request))->assertRedirect(route('login'));
        $this->post(route('erasure-requests.dismiss', $request), ['reason' => 'No'])->assertRedirect(route('login'));

        $this->assertKept($this->owners);
    }

    public function test_the_tabs_split_waiting_and_finished_requests_and_count_them(): void
    {
        $day = fn (int $daysAgo) => ['requested_at' => now()->subDays($daysAgo)];
        $this->request(['email' => 'awaiting@example.com', 'status' => ErasureRequest::STATUS_AWAITING] + $day(1));
        $this->request(['email' => 'completed@example.com', 'status' => ErasureRequest::STATUS_COMPLETED] + $day(4));
        $this->request(['email' => 'dismissed@example.com', 'status' => ErasureRequest::STATUS_DISMISSED] + $day(3));
        $this->request(['email' => 'open@example.com'] + $day(2));

        $waiting = ['open@example.com', 'awaiting@example.com'];
        $finished = ['dismissed@example.com', 'completed@example.com'];

        $props = $this->tab();
        $this->assertSame(['tab' => 'open', 'search' => ''], $props['filters']);
        $this->assertSame(['open' => 2, 'done' => 2, 'all' => 4], $props['counts']);
        $this->assertSame($waiting, array_column($props['requests']['data'], 'email'));

        $this->assertSame($finished, $this->addresses(['tab' => 'done']));
        $this->assertSame(
            ['awaiting@example.com', 'open@example.com', ...$finished],
            $this->addresses(['tab' => 'all']),
        );

        // Anything else in the address bar opens the default tab
        foreach (['nonsense', ['done']] as $unknown) {
            $props = $this->tab(['tab' => $unknown]);
            $this->assertSame('open', $props['filters']['tab']);
            $this->assertSame($waiting, array_column($props['requests']['data'], 'email'));
        }
    }

    public function test_waiting_requests_come_oldest_first(): void
    {
        $newest = $this->request(['email' => 'c@example.com']);
        $oldest = $this->request(['email' => 'a@example.com', 'requested_at' => now()->subDays(9)]);
        $sameMoment = $this->request(['email' => 'd@example.com']);

        $this->assertSame(
            [$oldest->id, $newest->id, $sameMoment->id],
            array_column($this->tab()['requests']['data'], 'id'),
        );
        $this->assertSame(
            [$sameMoment->id, $newest->id, $oldest->id],
            array_column($this->tab(['tab' => 'all'])['requests']['data'], 'id'),
        );
    }

    public function test_the_list_has_thirty_requests_a_page_and_its_links_keep_the_filters(): void
    {
        foreach (range(1, 31) as $number) {
            $this->request(['email' => "person{$number}@example.com"]);
        }

        $requests = $this->tab(['tab' => 'all', 'search' => 'person'])['requests'];

        $this->assertCount(30, $requests['data']);
        $this->assertSame(31, $requests['total']);
        $this->assertStringContainsString('tab=all', $requests['next_page_url']);
        $this->assertStringContainsString('search=person', $requests['next_page_url']);
        $this->assertCount(1, $this->addresses(['tab' => 'all', 'search' => 'person', 'page' => 2]));
    }

    public function test_search_finds_a_request_by_part_of_the_address(): void
    {
        $this->request(['email' => 'jan_nowak@example.com']);
        $this->request(['email' => 'janxnowak@example.com']);
        $this->request(['email' => 'łucja@example.com']);

        $this->assertSame(['jan_nowak@example.com', 'janxnowak@example.com'], $this->addresses(['search' => 'NOWAK@']));
        $this->assertSame(['łucja@example.com'], $this->addresses(['search' => 'ŁUC']));
        // The wildcards of LIKE, and the sign that escapes them, mean themselves
        $this->assertSame(['jan_nowak@example.com'], $this->addresses(['search' => 'n_n']));
        foreach (['%', '!', '\\'] as $sign) {
            $this->assertSame([], $this->addresses(['search' => $sign]));
        }

        $props = $this->tab(['search' => 'NOWAK@']);
        $this->assertSame('NOWAK@', $props['filters']['search']);
        $this->assertSame(['open' => 3, 'done' => 0, 'all' => 3], $props['counts']);

        $this->assertCount(3, $this->addresses(['search' => ['jan']]));
    }

    public function test_a_row_says_when_the_link_expired_and_how_many_days_are_left(): void
    {
        $this->travelTo('2026-12-27 10:00:00');
        $expired = $this->request([
            'source' => ErasureRequest::SOURCE_PREFERENCES,
            'status' => ErasureRequest::STATUS_AWAITING,
            'requested_at' => '2026-12-12 23:00:00',
            'confirmation_sent_at' => '2026-12-12 23:00:00',
        ]);
        $dueToday = $this->request(['requested_at' => '2026-11-27 18:00:00']);
        $overdue = $this->request(['requested_at' => '2026-11-25 09:00:00', 'note' => 'By phone']);
        $completed = $this->request([
            'status' => ErasureRequest::STATUS_COMPLETED,
            'requested_at' => '2026-10-01 09:00:00',
            'completed_at' => '2026-10-02 09:00:00',
            'completed_by' => $this->member->id,
            'removed_counts' => ['subscribers' => 2, 'crm_history' => 1],
        ]);
        $dismissed = $this->request([
            'status' => ErasureRequest::STATUS_DISMISSED,
            'requested_at' => '2026-12-01 09:00:00',
            'dismissed_at' => '2026-12-02 09:00:00',
            'note' => 'By mail',
            'dismiss_reason' => 'Not our client',
        ]);

        $rows = array_column($this->tab(['tab' => 'all'])['requests']['data'], null, 'id');

        $this->assertSame([
            'id' => $expired->id,
            'email' => self::EMAIL,
            'source' => 'preferences_page',
            'status' => 'awaiting_confirmation',
            'link_expired' => true,
            'requested_at' => '2026-12-12T23:00:00+00:00',
            'due_at' => '2027-01-12T23:00:00+00:00',
            'days_left' => 16,
            'overdue' => false,
            'completed_at' => null,
            'dismissed_at' => null,
            'completed_by' => null,
            'note' => null,
            'dismiss_reason' => null,
            'removed_counts' => null,
        ], $rows[$expired->id]);

        $this->assertSame(0, $rows[$dueToday->id]['days_left']);
        $this->assertFalse($rows[$dueToday->id]['overdue']);
        $this->assertFalse($rows[$dueToday->id]['link_expired']);

        $this->assertSame(-2, $rows[$overdue->id]['days_left']);
        $this->assertTrue($rows[$overdue->id]['overdue']);
        $this->assertSame('By phone', $rows[$overdue->id]['note']);

        $this->assertNull($rows[$completed->id]['days_left']);
        $this->assertFalse($rows[$completed->id]['overdue']);
        $this->assertSame('2026-10-02T09:00:00+00:00', $rows[$completed->id]['completed_at']);
        $this->assertSame($this->member->name, $rows[$completed->id]['completed_by']);
        $this->assertSame(['subscribers' => 2, 'crm_history' => 1], $rows[$completed->id]['removed_counts']);

        $this->assertNull($rows[$dismissed->id]['days_left']);
        $this->assertSame('2026-12-02T09:00:00+00:00', $rows[$dismissed->id]['dismissed_at']);
        $this->assertSame('By mail', $rows[$dismissed->id]['note']);
        $this->assertSame('Not our client', $rows[$dismissed->id]['dismiss_reason']);
    }

    public function test_the_owner_adds_a_request_by_hand(): void
    {
        $this->actingAs($this->owner)
            ->post(route('erasure-requests.store'), ['email' => 'Anna@Example.com', 'note' => 'By phone'])
            ->assertRedirect()
            ->assertSessionHas('success', __('erasure_requests.flash.added'));

        $request = ErasureRequest::where('user_id', $this->owner->id)->sole();
        $this->assertSame(self::EMAIL, $request->email);
        $this->assertSame(ErasureRequest::STATUS_OPEN, $request->status);
        $this->assertSame(ErasureRequest::SOURCE_MANUAL, $request->source);
        $this->assertSame('By phone', $request->note);
        $this->assertKept($this->owners);
    }

    public function test_an_invalid_address_is_rejected(): void
    {
        $this->actingAs($this->owner);

        foreach ([null, 'not an address', str_repeat('a', 250) . '@example.com'] as $email) {
            $this->post(route('erasure-requests.store'), ['email' => $email])->assertSessionHasErrors('email');
        }
        $this->post(route('erasure-requests.store'), ['email' => self::EMAIL, 'note' => str_repeat('a', 1001)])
            ->assertSessionHasErrors('note');

        $this->assertSame(0, ErasureRequest::where('user_id', $this->owner->id)->count());
    }

    public function test_adding_a_waiting_address_twice_keeps_one_request(): void
    {
        $waiting = $this->request(['note' => 'By phone']);

        $this->actingAs($this->owner)
            ->post(route('erasure-requests.store'), ['email' => 'ANNA@example.com', 'note' => 'Again'])
            ->assertRedirect()
            ->assertSessionHas('info', __('erasure_requests.flash.already_waiting'))
            ->assertSessionMissing('success');

        $this->assertSame($waiting->id, ErasureRequest::where('user_id', $this->owner->id)->sole()->id);
        $this->assertSame('By phone', $waiting->fresh()->note);
    }

    public function test_the_preview_counts_the_account_and_refuses_another_accounts_request(): void
    {
        $this->actingAs($this->owner);

        $this->getJson(route('erasure-requests.preview', $this->request()))
            ->assertOk()
            ->assertExactJson(['subscribers' => 2]);

        $this->getJson(route('erasure-requests.preview', $this->theirRequest))->assertNotFound();
    }

    public function test_the_button_erases_and_records_who_pressed_it(): void
    {
        $request = $this->request();
        $lines = $this->recordLog();

        $this->actingAs($this->owner)->post(route('erasure-requests.erase', $request))
            ->assertRedirect()
            ->assertSessionHas('success', __('erasure_requests.flash.erased'));

        $request->refresh();
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertSame($this->owner->id, $request->completed_by);
        $this->assertSame(2, $request->removed_counts['subscribers']);
        $this->assertErased($this->owners);
        $this->assertErased($this->members);
        $this->assertTrue(SuppressionList::isSuppressed($this->owner->id, self::EMAIL));

        $this->assertKept($this->theirs);
        $this->assertTrue($this->theirRequest->fresh()->isUnfinished());

        $this->assertSame(
            ['erasure_request_id' => $request->id, 'erased_by' => $this->owner->id],
            $this->lineNamed($lines, 'GDPR erasure request completed')->context,
        );
        $this->assertNoAddressIn($lines);
    }

    public function test_the_button_refuses_another_accounts_request(): void
    {
        $this->actingAs($this->owner)
            ->post(route('erasure-requests.erase', $this->theirRequest))
            ->assertNotFound();

        $this->assertTrue($this->theirRequest->fresh()->isUnfinished());
        $this->assertKept($this->theirs);
        $this->assertKept($this->owners);
    }

    public function test_the_button_on_a_finished_request_erases_nothing(): void
    {
        $lines = $this->recordLog();

        foreach ([ErasureRequest::STATUS_COMPLETED, ErasureRequest::STATUS_DISMISSED] as $status) {
            $finished = $this->request(['status' => $status]);
            $before = $finished->fresh()->getAttributes();

            $this->actingAs($this->owner)->post(route('erasure-requests.erase', $finished))
                ->assertRedirect()
                ->assertSessionHas('info', __('erasure_requests.flash.not_waiting'))
                ->assertSessionMissing('success');

            $this->assertSame($before, $finished->fresh()->getAttributes());
        }

        // The person signed up again after the request was closed
        $this->assertKept($this->owners);
        $this->assertKept($this->members);
        $this->assertCount(0, $lines);
    }

    public function test_a_failing_erasure_is_reported_without_the_address(): void
    {
        $request = $this->request();
        // A database error carries the address twice: from the driver and in the SQL
        $this->mock(SubscriberErasureService::class)
            ->shouldReceive('eraseAddress')
            ->andThrow(new QueryException(
                'mysql',
                'insert into suppression_list (email) values (?)',
                [self::EMAIL],
                new \PDOException("Duplicate entry '1-" . self::EMAIL . "' for key 'email'"),
            ));
        $lines = $this->recordLog();

        $this->actingAs($this->owner)->post(route('erasure-requests.erase', $request))
            ->assertRedirect()
            ->assertSessionHas('error', __('erasure_requests.flash.failed'))
            ->assertSessionMissing('success');

        $this->assertTrue($request->fresh()->isUnfinished());
        $this->assertKept($this->owners);
        $this->assertSame(
            [
                'erasure_request_id' => $request->id,
                'erased_by' => $this->owner->id,
                'error' => "Duplicate entry '1-[address]' for key 'email'",
            ],
            $this->lineNamed($lines, 'GDPR erasure request failed')->context,
        );
        $this->assertNoAddressIn($lines);
    }

    public function test_dismissing_needs_a_reason(): void
    {
        $request = $this->request(['note' => 'By phone']);
        $this->actingAs($this->owner);

        foreach ([[], ['note' => 'Wrong field'], ['reason' => str_repeat('a', 1001)]] as $input) {
            $this->post(route('erasure-requests.dismiss', $request), $input)->assertSessionHasErrors('reason');
        }
        $this->assertTrue($request->fresh()->isUnfinished());

        $this->post(route('erasure-requests.dismiss', $request), ['reason' => 'A mail scanner'])
            ->assertRedirect()
            ->assertSessionHas('success', __('erasure_requests.flash.dismissed'));

        $request->refresh();
        $this->assertSame(ErasureRequest::STATUS_DISMISSED, $request->status);
        $this->assertSame('A mail scanner', $request->dismiss_reason);
        $this->assertSame('By phone', $request->note);
        $this->assertKept($this->owners);
    }

    public function test_dismissing_a_finished_request_changes_nothing(): void
    {
        $finished = $this->request(['status' => ErasureRequest::STATUS_COMPLETED, 'completed_at' => now()]);
        $before = $finished->fresh()->getAttributes();

        $this->actingAs($this->owner)
            ->post(route('erasure-requests.dismiss', $finished), ['reason' => 'Too late'])
            ->assertRedirect()
            ->assertSessionHas('info', __('erasure_requests.flash.not_waiting'))
            ->assertSessionMissing('success');

        $this->assertSame($before, $finished->fresh()->getAttributes());
    }

    public function test_dismissing_refuses_another_accounts_request(): void
    {
        // Refused before the form is checked
        foreach ([['reason' => 'No'], []] as $input) {
            $this->actingAs($this->owner)
                ->post(route('erasure-requests.dismiss', $this->theirRequest), $input)
                ->assertNotFound();
        }

        $this->assertTrue($this->theirRequest->fresh()->isUnfinished());
    }

    public function test_every_panel_page_carries_the_count_of_waiting_requests(): void
    {
        $this->request();
        $this->request(['email' => 'jan@example.com', 'status' => ErasureRequest::STATUS_AWAITING]);
        $this->request(['email' => 'ewa@example.com', 'status' => ErasureRequest::STATUS_DISMISSED]);

        $this->assertSame(0, $this->sharedCount(route('login')));

        $this->actingAs($this->owner);
        $this->assertSame(2, $this->sharedCount(route('profile.edit')));

        $this->actingAs($this->member);
        $this->assertSame(0, $this->sharedCount(route('profile.edit')));
    }

    public function test_a_failing_count_does_not_break_the_page(): void
    {
        $this->mock(ErasureRequestService::class)
            ->shouldReceive('unfinishedCount')
            ->andThrow(new \RuntimeException('No such table'));

        $this->actingAs($this->owner);
        $this->assertSame(0, $this->sharedCount(route('profile.edit')));
    }

    public function test_the_flash_texts_exist_in_every_language(): void
    {
        foreach (['pl', 'en', 'de', 'es'] as $locale) {
            foreach (['added', 'already_waiting', 'erased', 'dismissed', 'not_waiting', 'failed'] as $key) {
                $this->assertTrue(app('translator')->hasForLocale("erasure_requests.flash.{$key}", $locale), "{$locale}: {$key}");
            }
        }
    }
}
