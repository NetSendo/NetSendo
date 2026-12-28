<?php

namespace Tests\Feature;

use App\Models\AiConversation;
use App\Models\CrmContact;
use App\Models\CrmTask;
use App\Models\ErasureRequest;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\Erasure\ErasureScope;
use App\Services\ErasureRequestService;
use App\Services\SubscriberErasureService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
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
                $page->component('ErasureRequests/Index');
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
        $this->request(['user_id' => $this->other->id, 'status' => ErasureRequest::STATUS_COMPLETED]);
        $waiting = $this->request();
        $finished = $this->request(['status' => ErasureRequest::STATUS_DISMISSED]);

        $expected = [
            'open' => [$waiting->id],
            'done' => [$finished->id],
            'all' => [$finished->id, $waiting->id],
        ];
        foreach ($expected as $tab => $ids) {
            $props = $this->tab(['tab' => $tab, 'search' => 'anna']);
            $this->assertSame($ids, array_column($props['requests']['data'], 'id'));
            $this->assertSame(['open' => 1, 'done' => 1, 'all' => 2], $props['counts']);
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

    public function test_closing_the_only_request_of_the_last_page_leads_to_the_page_before(): void
    {
        foreach (range(1, 31) as $number) {
            $last = $this->request(['email' => "person{$number}@example.com"]);
        }

        $this->actingAs($this->owner)
            ->from(route('erasure-requests.index', ['tab' => 'open', 'search' => 'person', 'page' => 2]))
            ->followingRedirects()
            ->post(route('erasure-requests.dismiss', $last), ['reason' => 'A mail scanner'])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('requests.current_page', 1)
                ->has('requests.data', 30)
                ->where('filters', ['tab' => 'open', 'search' => 'person'])
                ->where('flash.success', __('erasure_requests.flash.dismissed')));
    }

    public function test_a_page_past_the_end_leads_to_the_last_one(): void
    {
        foreach (range(1, 31) as $number) {
            $this->request(['email' => "person{$number}@example.com"]);
        }
        $this->actingAs($this->owner);

        $this->get(route('erasure-requests.index', ['tab' => 'all', 'search' => 'person', 'page' => 9]))
            ->assertRedirect(route('erasure-requests.index', ['tab' => 'all', 'search' => 'person', 'page' => 2]));

        // An empty tab has a first page and stays on it
        $this->get(route('erasure-requests.index', ['tab' => 'done', 'page' => 2]))
            ->assertRedirect(route('erasure-requests.index', ['tab' => 'done', 'page' => 1]));
        $this->assertSame([], $this->addresses(['tab' => 'done', 'page' => 1]));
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
            'removed_counts' => ['subscribers' => 2, 'crm' => 1],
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
            'confirmed_by_person' => false,
            'note' => null,
            'dismiss_reason' => null,
            'removed_counts' => null,
            'logs_pending' => false,
            'cutoff_at' => null,
            'brain_mentions' => null,
            'external_failed' => 0,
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
        $this->assertEquals(['subscribers' => 2, 'crm' => 1], $rows[$completed->id]['removed_counts']);

        $this->assertNull($rows[$dismissed->id]['days_left']);
        $this->assertSame('2026-12-02T09:00:00+00:00', $rows[$dismissed->id]['dismissed_at']);
        $this->assertSame('By mail', $rows[$dismissed->id]['note']);
        $this->assertSame('Not our client', $rows[$dismissed->id]['dismiss_reason']);
    }

    public function test_an_erasure_by_a_removed_user_is_not_put_down_to_the_person(): void
    {
        $service = app(ErasureRequestService::class);
        $byMember = $service->completeFromPanel($this->members, $this->member);
        $this->member->delete();

        $person = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'jan@example.com']);
        $byPerson = $service->completeByPerson($service->recordRequest($person));

        $rows = array_column($this->tab(['tab' => 'done'])['requests']['data'], null, 'id');

        $this->assertNull($rows[$byMember->id]['completed_by']);
        $this->assertFalse($rows[$byMember->id]['confirmed_by_person']);
        $this->assertNull($rows[$byPerson->id]['completed_by']);
        $this->assertTrue($rows[$byPerson->id]['confirmed_by_person']);
    }

    public function test_the_days_left_are_counted_in_the_owners_time_zone(): void
    {
        // 23:30 UTC on the 27th is already the 28th in Warsaw, where it is still the 27th now
        $this->travelTo('2026-12-27 10:00:00');
        $request = $this->request(['requested_at' => '2026-11-27 23:30:00']);

        $daysLeft = fn () => array_column($this->tab()['requests']['data'], 'days_left', 'id')[$request->id];

        $this->owner->update(['timezone' => 'Europe/Warsaw']);
        $this->assertSame(1, $daysLeft());

        // Without a time zone of their own, the application's
        $this->owner->update(['timezone' => null]);
        $this->assertSame(0, $daysLeft());
    }

    public function test_the_page_gets_the_time_zone_the_days_are_counted_in(): void
    {
        config(['app.timezone' => 'America/New_York']);

        // The second one is an old name. A PHP that reads the time zones of its system may
        // not have the old names; there the page falls back to the application's zone.
        $known = timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC);

        foreach (['Europe/Warsaw', 'Europe/Kiev'] as $timezone) {
            $this->owner->update(['timezone' => $timezone]);
            $this->assertSame(
                in_array($timezone, $known, true) ? $timezone : 'America/New_York',
                $this->tab()['timezone']
            );
        }

        $this->owner->update(['timezone' => null]);
        $this->assertSame('America/New_York', $this->tab()['timezone']);
    }

    public function test_an_unknown_time_zone_in_the_profile_does_not_break_the_page(): void
    {
        // 02:00 UTC on the 28th is still the 27th in New York, the application's zone here
        config(['app.timezone' => 'America/New_York']);
        $this->travelTo('2026-12-27 18:00:00');
        $this->request(['requested_at' => '2026-11-28 02:00:00']);
        $this->owner->update(['timezone' => 'nie/ma']);

        $props = $this->tab();

        $this->assertSame(0, $props['requests']['data'][0]['days_left']);
        $this->assertSame('America/New_York', $props['timezone']);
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
        $this->assertSame("By phone\nAgain", $waiting->fresh()->note);
    }

    /** A database error carries the address twice: from the driver and in the SQL */
    private function databaseError(): QueryException
    {
        return new QueryException(
            'mysql',
            'select * from subscribers where email = ?',
            [self::EMAIL],
            new \PDOException("Lock wait timeout for '" . self::EMAIL . "'"),
        );
    }

    public function test_a_failed_add_says_the_request_was_not_added(): void
    {
        ErasureRequest::creating(fn () => throw $this->databaseError());
        $lines = $this->recordLog();

        $this->actingAs($this->owner)
            ->post(route('erasure-requests.store'), ['email' => 'Anna@Example.com', 'note' => 'By phone'])
            ->assertRedirect()
            ->assertSessionHas('error', __('erasure_requests.flash.not_added'))
            ->assertSessionMissing('success');

        foreach (['pl', 'en', 'de', 'es'] as $locale) {
            $this->assertNotSame(
                'erasure_requests.flash.not_added',
                trans()->get('erasure_requests.flash.not_added', [], $locale, false),
            );
        }
        $this->assertSame(0, ErasureRequest::where('user_id', $this->owner->id)->count());
        $this->assertSame(
            ['added_by' => $this->owner->id, 'error' => "Lock wait timeout for '[address]'"],
            $this->lineNamed($lines, 'GDPR erasure request not added')->context,
        );
        $this->assertNoAddressIn($lines);
    }

    public function test_a_failing_preview_answers_without_details_and_logs_no_address(): void
    {
        $request = $this->request();
        $this->mock(SubscriberErasureService::class)
            ->shouldReceive('findSubscribers')
            ->andThrow($this->databaseError());
        $lines = $this->recordLog();

        $this->actingAs($this->owner)
            ->getJson(route('erasure-requests.preview', $request))
            ->assertStatus(500)
            ->assertExactJson(['message' => 'Server Error']);

        $this->assertSame(
            ['erasure_request_id' => $request->id, 'error' => "Lock wait timeout for '[address]'"],
            $this->lineNamed($lines, 'GDPR erasure preview failed')->context,
        );
        $this->assertNoAddressIn($lines);
    }

    public function test_the_preview_counts_the_account_and_refuses_another_accounts_request(): void
    {
        $this->actingAs($this->owner);

        $this->getJson(route('erasure-requests.preview', $this->request()))
            ->assertOk()
            ->assertExactJson([
                'counts' => array_replace(array_fill_keys(ErasureScope::AREAS, 0), ['subscribers' => 2]),
                'brain_conversations' => 0,
                'own_address' => false,
            ]);

        $this->getJson(route('erasure-requests.preview', $this->theirRequest))->assertNotFound();
    }

    public function test_the_preview_gives_the_counts_by_area_and_the_brain_conversations(): void
    {
        $contact = CrmContact::create(['user_id' => $this->owner->id, 'subscriber_id' => $this->owners->id]);
        CrmTask::create(['user_id' => $this->owner->id, 'crm_contact_id' => $contact->id, 'title' => 'Call back']);
        foreach ([$this->other, $this->owner, $this->member] as $user) {
            $conversation = AiConversation::create(['user_id' => $user->id, 'title' => 'Write to ' . self::EMAIL]);
            $conversation->addMessage('user', 'What did ' . self::EMAIL . ' buy?');
        }

        $this->actingAs($this->owner)
            ->getJson(route('erasure-requests.preview', $this->request()))
            ->assertOk()
            ->assertExactJson([
                'counts' => array_replace(array_fill_keys(ErasureScope::AREAS, 0), ['subscribers' => 2, 'crm' => 1]),
                'brain_conversations' => 2,
                'own_address' => false,
            ]);
    }

    public function test_the_preview_says_that_the_address_is_one_of_the_accounts_own(): void
    {
        $this->member->update(['email' => 'Anna@Example.com']);

        $this->actingAs($this->owner)
            ->getJson(route('erasure-requests.preview', $this->request()))
            ->assertOk()
            ->assertJsonPath('own_address', true);
    }

    public function test_a_row_says_when_the_cleanup_runs_and_what_could_not_be_removed(): void
    {
        $completed = ['status' => ErasureRequest::STATUS_COMPLETED, 'completed_at' => now()];
        $pending = $this->request($completed);
        $cleaned = $this->request($completed + [
            'logs_cleaned_at' => now(),
            'brain_mentions' => 3,
            'external_failed' => 2,
        ]);
        $waiting = $this->request();
        $dismissed = $this->request(['status' => ErasureRequest::STATUS_DISMISSED, 'dismissed_at' => now()]);
        $unmentioned = $this->request($completed + ['logs_cleaned_at' => now(), 'brain_mentions' => 0]);

        $rows = array_column($this->tab(['tab' => 'all'])['requests']['data'], null, 'id');

        $this->assertSame(
            [$pending->id => true, $cleaned->id => false, $waiting->id => false, $dismissed->id => false],
            [
                $pending->id => $rows[$pending->id]['logs_pending'],
                $cleaned->id => $rows[$cleaned->id]['logs_pending'],
                $waiting->id => $rows[$waiting->id]['logs_pending'],
                $dismissed->id => $rows[$dismissed->id]['logs_pending'],
            ],
        );
        // Null until the clean-up has counted the conversations
        $this->assertNull($rows[$pending->id]['brain_mentions']);
        $this->assertSame(0, $rows[$unmentioned->id]['brain_mentions']);
        $this->assertSame(3, $rows[$cleaned->id]['brain_mentions']);
        $this->assertSame(2, $rows[$cleaned->id]['external_failed']);
        $this->assertSame(0, $rows[$pending->id]['external_failed']);
    }

    public function test_an_earlier_entry_says_what_it_is(): void
    {
        $this->travelTo('2026-12-27 10:00:00');
        $blocked = '2026-03-02 08:00:00';
        $done = $this->request([
            'email' => 'jan@example.com',
            'source' => ErasureRequest::SOURCE_EARLIER,
            'status' => ErasureRequest::STATUS_COMPLETED,
            'completed_at' => $blocked,
            'cutoff_at' => $blocked,
        ]);
        $open = $this->request(['source' => ErasureRequest::SOURCE_EARLIER, 'cutoff_at' => $blocked]);

        $rows = fn () => array_column($this->tab(['tab' => 'all'])['requests']['data'], null, 'id');

        foreach ([$done, $open] as $entry) {
            $this->assertSame('earlier', $rows()[$entry->id]['source']);
            $this->assertSame('2026-03-02T08:00:00+00:00', $rows()[$entry->id]['cutoff_at']);
        }

        // Erased with the button, it is an ordinary erasure from then on
        $this->actingAs($this->owner)->post(route('erasure-requests.erase', $open));
        $this->assertNull($rows()[$open->id]['cutoff_at']);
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
        $this->owner->update(['locale' => 'pl']);
        $this->actingAs($this->owner);

        // The field is called what the dialog calls it
        $this->post(route('erasure-requests.dismiss', $request))
            ->assertSessionHasErrors(['reason' => 'Pole powód jest wymagane.']);

        foreach ([[], ['note' => 'Wrong field'], ['reason' => str_repeat('a', 1001)]] as $input) {
            $this->post(route('erasure-requests.dismiss', $request), $input)->assertSessionHasErrors('reason');
        }
        $this->assertTrue($request->fresh()->isUnfinished());

        $this->post(route('erasure-requests.dismiss', $request), ['reason' => 'A mail scanner'])
            ->assertRedirect()
            ->assertSessionHas('success', __('erasure_requests.flash.dismissed', [], 'pl'));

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

    public function test_the_delete_dialog_of_the_subscriber_list_says_what_is_kept(): void
    {
        // What the erase dialog of this tab calls deals and the suppression list
        $kept = [
            'pl' => ['szanse sprzedaży', 'liście blokad'],
            'en' => ['deals', 'suppression list'],
            'de' => ['Verkaufschancen', 'Sperrliste'],
            'es' => ['tratos', 'lista de supresión'],
        ];
        $texts = [];

        foreach ($kept as $locale => $names) {
            $messages = json_decode(File::get(resource_path("js/locales/{$locale}.json")), true);
            $texts[$locale] = $messages['subscribers']['delete_modal'];

            foreach ($names as $name) {
                $this->assertStringContainsString($name, $messages['erasure_requests']['erase_dialog']['kept']);
                $this->assertStringContainsString($name, $texts[$locale]['gdpr_description']);
            }
        }

        $this->assertSame(
            'Trwale usuwa dane tej osoby z całego konta, także z list członków zespołu (prawo do bycia zapomnianym). Zostają płatności, szanse sprzedaży i adres na liście blokad.',
            $texts['pl']['gdpr_description'],
        );
        $this->assertSame([
            'Usuń trwale dane tej osoby z całego konta. Tej operacji nie da się cofnąć.',
            "Permanently erase this person's data from the whole account. This operation cannot be undone.",
            'Die Daten dieser Person endgültig aus dem gesamten Konto löschen. Dieser Vorgang kann nicht rückgängig gemacht werden.',
            'Eliminar definitivamente los datos de esta persona de toda la cuenta. Esta operación no se puede deshacer.',
        ], array_column($texts, 'gdpr_warning'));
    }

    public function test_the_flash_texts_and_field_names_exist_in_every_language(): void
    {
        $keys = [
            'flash.added', 'flash.already_waiting', 'flash.erased', 'flash.dismissed', 'flash.not_waiting', 'flash.failed', 'flash.not_added',
            'fields.email', 'fields.note', 'fields.reason',
        ];

        foreach (['pl', 'en', 'de', 'es'] as $locale) {
            foreach ($keys as $key) {
                $this->assertTrue(app('translator')->hasForLocale("erasure_requests.{$key}", $locale), "{$locale}: {$key}");
            }
        }
    }
}
