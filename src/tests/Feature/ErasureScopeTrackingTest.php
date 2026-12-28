<?php

namespace Tests\Feature;

use App\Models\AutomationRule;
use App\Models\AutomationRuleLog;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\ErasureRequest;
use App\Models\FormSubmission;
use App\Models\PageVisit;
use App\Models\PixelEvent;
use App\Models\Subscriber;
use App\Models\SubscriberDevice;
use App\Models\SubscriptionForm;
use App\Models\User;
use App\Services\ErasureRequestService;
use App\Services\SubscriberErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Erasing a person removes their form submissions, automation logs and everything the tracking
 * collected about them, and leaves other people and other accounts alone.
 */
class ErasureScopeTrackingTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private Subscriber $theirs;

    private User $owner;

    private User $member;

    private Subscriber $owners;

    private Subscriber $members;

    private Subscriber $jan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->theirs = $this->person($this->other, self::EMAIL);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->owners = $this->person($this->owner, self::EMAIL);
        $this->members = $this->person($this->member, self::EMAIL);
        $this->jan = $this->person($this->owner, 'jan@example.com');
    }

    private function person(User $user, string $email): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email]);
    }

    /** @return array<string, int> */
    private function erase(): array
    {
        return app(SubscriberErasureService::class)->eraseAddress($this->owner->id, self::EMAIL)['removed'];
    }

    private function device(User $user, ?Subscriber $subscriber, string $token, string $mark = 'x'): SubscriberDevice
    {
        return SubscriberDevice::create([
            'user_id' => $user->id,
            'subscriber_id' => $subscriber?->id,
            'visitor_token' => $token,
            'device_fingerprint' => "fp-{$mark}",
            'ip_address' => "ip-{$mark}",
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    private function event(SubscriberDevice $device, ?Subscriber $subscriber, string $mark = 'x', int $minutesAgo = 0): PixelEvent
    {
        return PixelEvent::create([
            'subscriber_device_id' => $device->id,
            'subscriber_id' => $subscriber?->id,
            'user_id' => $device->user_id,
            'event_type' => PixelEvent::TYPE_PAGE_VIEW,
            'page_url' => "https://shop.test/{$mark}",
            'ip_address' => "ip-{$mark}",
            'occurred_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    private function visit(User $user, ?Subscriber $subscriber, ?string $token, string $mark = 'x'): PageVisit
    {
        return PageVisit::create([
            'user_id' => $user->id,
            'subscriber_id' => $subscriber?->id,
            'visitor_token' => $token,
            'page_url' => "https://shop.test/{$mark}",
            'ip_address' => "ip-{$mark}",
            'visited_at' => now(),
        ]);
    }

    private function submission(User $user, Subscriber $subscriber): FormSubmission
    {
        $form = SubscriptionForm::create([
            'user_id' => $user->id,
            'contact_list_id' => ContactList::factory()->create(['user_id' => $user->id])->id,
            'name' => 'Newsletter',
            'slug' => Str::random(20),
        ]);

        return FormSubmission::create([
            'subscription_form_id' => $form->id,
            'subscriber_id' => $subscriber->id,
            'submission_data' => ['email' => $subscriber->email],
        ]);
    }

    private function automationLog(User $user, Subscriber $subscriber): AutomationRuleLog
    {
        return AutomationRuleLog::create([
            'automation_rule_id' => AutomationRule::factory()->create(['user_id' => $user->id])->id,
            'subscriber_id' => $subscriber->id,
            'trigger_event' => 'subscriber_signup',
            'actions_executed' => [],
            'status' => AutomationRuleLog::STATUS_SUCCESS,
        ]);
    }

    private function assertStored(SubscriberDevice|PixelEvent|PageVisit|FormSubmission|AutomationRuleLog $row, ?Subscriber $subscriber): void
    {
        $stored = $row::find($row->getKey());

        $this->assertNotNull($stored, class_basename($row) . ' is gone');
        $this->assertSame($subscriber?->id, $stored->subscriber_id);
    }

    private function assertGone(SubscriberDevice|PixelEvent|PageVisit|FormSubmission|AutomationRuleLog ...$rows): void
    {
        foreach ($rows as $row) {
            $this->assertNull($row::find($row->getKey()), class_basename($row) . " {$row->getKey()} is still there");
        }
    }

    public function test_form_submissions_and_automation_logs_go_with_the_person(): void
    {
        $theirSubmission = $this->submission($this->other, $this->theirs);
        $theirLog = $this->automationLog($this->other, $this->theirs);
        $jansSubmission = $this->submission($this->owner, $this->jan);
        $jansLog = $this->automationLog($this->owner, $this->jan);
        $rows = [
            $this->submission($this->owner, $this->owners),
            $this->submission($this->member, $this->members),
            $this->automationLog($this->owner, $this->owners),
            $this->automationLog($this->member, $this->members),
        ];

        $removed = $this->erase();

        $this->assertSame(2, $removed['forms']);
        $this->assertSame(2, $removed['automations']);
        $this->assertGone(...$rows);
        $this->assertStored($theirSubmission, $this->theirs);
        $this->assertStored($theirLog, $this->theirs);
        $this->assertStored($jansSubmission, $this->jan);
        $this->assertStored($jansLog, $this->jan);
    }

    public function test_visits_devices_and_events_go_with_the_person(): void
    {
        $theirDevice = $this->device($this->other, $this->theirs, 'token-x');
        $theirEvent = $this->event($theirDevice, $this->theirs);
        $theirVisit = $this->visit($this->other, $this->theirs, 'token-x');

        $owners = $this->device($this->owner, $this->owners, 'token-owner', 'anna');
        $members = $this->device($this->member, $this->members, 'token-member', 'anna');
        $this->event($owners, $this->owners, 'anna');
        $this->event($owners, null, 'anna');
        $this->event($members, $this->members, 'anna');
        $this->visit($this->owner, $this->owners, 'token-owner', 'anna');
        $this->visit($this->member, $this->members, null, 'anna');

        $removed = $this->erase();

        // 2 devices, 3 events, 2 visits
        $this->assertSame(7, $removed['tracking']);
        $this->assertSame(0, SubscriberDevice::where('ip_address', 'ip-anna')->orWhere('device_fingerprint', 'fp-anna')->count());
        $this->assertSame(0, PixelEvent::where('ip_address', 'ip-anna')->orWhere('page_url', 'https://shop.test/anna')->count());
        $this->assertSame(0, PageVisit::where('ip_address', 'ip-anna')->orWhere('page_url', 'https://shop.test/anna')->count());
        $this->assertStored($theirDevice, $this->theirs);
        $this->assertStored($theirEvent, $this->theirs);
        $this->assertStored($theirVisit, $this->theirs);
    }

    public function test_visits_from_before_the_person_was_known_go_too(): void
    {
        $theirVisit = $this->visit($this->other, null, 'token-device');
        $theirDevice = $this->device($this->other, null, 'token-device');
        $theirEvent = $this->event($theirDevice, null);
        $theirOtherVisit = $this->visit($this->other, null, 'token-visit');

        // One token is known from a device only, the other from a visit only
        $this->device($this->owner, $this->owners, 'token-device');
        $this->visit($this->member, $this->members, 'token-visit');

        $earlierByDevice = $this->visit($this->member, null, 'token-device');
        $earlierByVisit = $this->visit($this->owner, null, 'token-visit');
        $anonymousDevice = $this->device($this->owner, null, 'token-visit');
        $anonymousEvent = $this->event($anonymousDevice, null);

        $this->erase();

        $this->assertGone($earlierByDevice, $earlierByVisit, $anonymousDevice, $anonymousEvent);
        $this->assertStored($theirVisit, null);
        $this->assertStored($theirDevice, null);
        $this->assertStored($theirEvent, null);
        $this->assertStored($theirOtherVisit, null);
    }

    public function test_events_of_another_person_on_a_shared_device_stay(): void
    {
        $shared = $this->device($this->owner, $this->owners, 'token-shared');
        $annas = $this->event($shared, $this->owners);
        $beforeSignIn = $this->event($shared, null);
        $first = $this->event($shared, $this->jan);
        $second = $this->event($shared, $this->jan);
        $anonymous = $this->device($this->owner, null, 'token-shared');
        $onAnonymous = $this->event($anonymous, $this->jan);

        $removed = $this->erase();

        $this->assertSame(2, $removed['tracking'], 'a device handed over is not a deleted one');
        $this->assertGone($annas, $beforeSignIn);
        $this->assertStored($first, $this->jan);
        $this->assertStored($second, $this->jan);
        $this->assertStored($shared, $this->jan);
        $this->assertStored($anonymous, $this->jan);
        $this->assertStored($onAnonymous, $this->jan);
    }

    public function test_a_shared_device_goes_to_whoever_used_it_last(): void
    {
        $ewa = $this->person($this->owner, 'ewa@example.com');
        $shared = $this->device($this->owner, $this->owners, 'token-shared');
        $this->event($shared, $this->jan, minutesAgo: 10);
        $this->event($shared, $ewa, minutesAgo: 60);

        $this->erase();

        $this->assertStored($shared, $this->jan);
    }

    public function test_events_of_the_person_on_somebody_elses_device_go(): void
    {
        $jans = $this->device($this->owner, $this->jan, 'token-jan');
        $annas = $this->event($jans, $this->owners);
        $his = $this->event($jans, $this->jan);
        $unsigned = $this->event($jans, null);

        $removed = $this->erase();

        $this->assertSame(1, $removed['tracking']);
        $this->assertGone($annas);
        $this->assertStored($jans, $this->jan);
        $this->assertStored($his, $this->jan);
        $this->assertStored($unsigned, null);
    }

    public function test_an_unowned_visit_from_another_persons_device_stays(): void
    {
        $jans = $this->device($this->owner, $this->jan, 'token-jan');
        $annas = $this->visit($this->owner, $this->owners, 'token-jan');
        $unowned = $this->visit($this->owner, null, 'token-jan');

        $removed = $this->erase();

        $this->assertSame(1, $removed['tracking']);
        $this->assertGone($annas);
        $this->assertStored($unowned, null);
        $this->assertStored($jans, $this->jan);
    }

    public function test_the_preview_counts_what_the_erasure_then_removes(): void
    {
        CrmContact::createFromSubscriber($this->owners)->logActivity('note', 'Call back', [], $this->owner->id);
        $this->submission($this->owner, $this->owners);
        $this->automationLog($this->member, $this->members);
        $shared = $this->device($this->owner, $this->owners, 'token-shared');
        $this->event($shared, $this->owners);
        $this->event($shared, $this->jan);
        $own = $this->device($this->member, $this->members, 'token-own');
        $this->event($own, null);
        $this->visit($this->owner, null, 'token-own');
        $request = ErasureRequest::create([
            'user_id' => $this->owner->id,
            'email' => self::EMAIL,
            'source' => ErasureRequest::SOURCE_MANUAL,
            'status' => ErasureRequest::STATUS_OPEN,
            'requested_at' => now(),
        ]);

        $counted = app(ErasureRequestService::class)->preview($request)['counts'];

        $this->assertSame(
            ['subscribers' => 2, 'crm' => 1, 'messages' => 0, 'forms' => 1, 'webinars' => 0,
                'calendly' => 0, 'tracking' => 4, 'automations' => 1, 'cards' => 0],
            $counted,
        );
        $this->assertSame($counted, $this->erase());
    }

    public function test_an_anonymous_visitor_is_not_touched(): void
    {
        // An empty token of the person's own visit must not match other visits without one
        $this->visit($this->owner, $this->owners, '');
        $blank = $this->visit($this->owner, null, '');
        $none = $this->visit($this->owner, null, null);
        $visit = $this->visit($this->owner, null, 'token-stranger');
        $device = $this->device($this->owner, null, 'token-stranger');
        $event = $this->event($device, null);

        $removed = $this->erase();

        $this->assertSame(1, $removed['tracking']);
        $this->assertStored($blank, null);
        $this->assertStored($none, null);
        $this->assertStored($visit, null);
        $this->assertStored($device, null);
        $this->assertStored($event, null);
    }
}
