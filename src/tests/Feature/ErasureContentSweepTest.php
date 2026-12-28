<?php

namespace Tests\Feature;

use App\Events\CrmContactReplied;
use App\Events\EmailClicked;
use App\Events\PageVisited;
use App\Events\PixelVisitorActive;
use App\Jobs\DispatchListWebhookJob;
use App\Jobs\DispatchWebhookJob;
use App\Jobs\ProcessCalendlyWebhook;
use App\Jobs\SendFunnelSmsJob;
use App\Jobs\SendWebinarEmail;
use App\Jobs\SweepErasedPerson;
use App\Jobs\SyncTaskToCalendar;
use App\Listeners\LeadScoringListener;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\CrmTask;
use App\Models\ErasureRequest;
use App\Models\Message;
use App\Models\MessageTrackedLink;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\WebinarRegistration;
use App\Services\Erasure\ContentSweep;
use App\Services\ErasureRequestService;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Logs, notifications and the like that mention an erased person are removed in the
 * background. Another account holds the same person, and somebody with a longer address
 * that ends the same way lives in the erased account.
 */
class ErasureContentSweepTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private const NEIGHBOUR = 'joanna@example.com';

    private const PHONE = '600100200';

    private User $other;

    private User $owner;

    private User $member;

    private Subscriber $theirs;

    private Subscriber $person;

    private Subscriber $members;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Http::fake();
        // The clean-up the erasure queues waits, so that the rows can be made before it runs
        config(['queue.default' => 'database']);

        $this->other = User::factory()->create();
        $this->theirs = $this->subscriber($this->other);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->person = $this->subscriber($this->owner);
        $this->members = $this->subscriber($this->member);
        DB::table('activity_logs')->delete();
    }

    private function subscriber(User $user, string $email = self::EMAIL, string $phone = self::PHONE): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email, 'phone' => $phone]);
    }

    private function erase(): ErasureRequest
    {
        return app(ErasureRequestService::class)->completeFromPanel($this->person, $this->owner);
    }

    private function sweep(ErasureRequest $request): ErasureRequest
    {
        SweepErasedPerson::dispatchSync($request->id, $request->fresh()->sweep_run);

        return $request->fresh();
    }

    private function insert(string $table, array $row): int
    {
        return DB::table($table)->insertGetId($row);
    }

    private function exists(string $table, int $id): bool
    {
        return DB::table($table)->where('id', $id)->exists();
    }

    private function notification(User $user, array $row = []): int
    {
        return $this->insert('notifications', $row + [
            'user_id' => $user->id,
            'title' => 'Note',
            'created_at' => now(),
        ]);
    }

    private function webhookLog(User $user, array $payload, array $row = []): int
    {
        return $this->insert('webhook_logs', $row + [
            'user_id' => $user->id,
            'event' => 'sms.sent',
            'url' => 'https://example.org/hook',
            'payload' => json_encode($payload),
            'created_at' => now(),
        ]);
    }

    private function apiLog(User $user, array $row): int
    {
        return $this->insert('api_request_logs', $row + [
            'user_id' => $user->id,
            'method' => 'GET',
            'endpoint' => 'api/v1/subscribers',
            'response_status' => 200,
            'created_at' => now(),
        ]);
    }

    private function task(User $user, array $attributes): CrmTask
    {
        return CrmTask::create($attributes + ['user_id' => $user->id, 'owner_id' => $user->id, 'title' => 'Meeting']);
    }

    private function audit(User $user, array $row = []): int
    {
        return $this->insert('campaign_audits', $row + ['user_id' => $user->id, 'created_at' => now()]);
    }

    private function auditIssue(User $user, array $row): int
    {
        return $this->insert('campaign_audit_issues', $row + [
            'campaign_audit_id' => $this->audit($user),
            'severity' => 'info',
            'category' => 'content',
            'issue_key' => 'long_subject',
            'message' => 'Long subject',
            'created_at' => now(),
        ]);
    }

    private function form(User $user): int
    {
        return $this->insert('subscription_forms', [
            'user_id' => $user->id,
            'contact_list_id' => ContactList::factory()->create(['user_id' => $user->id])->id,
            'name' => 'Form',
            'slug' => Str::random(12),
        ]);
    }

    /** A form's webhook, with the answer of the server it could not deliver to */
    private function formIntegration(User $user, string $email): int
    {
        return $this->insert('form_integrations', [
            'subscription_form_id' => $this->form($user),
            'name' => 'Hook',
            'last_error' => "HTTP 422: {\"email\":\"{$email}\"}",
            'last_triggered_at' => now(),
        ]);
    }

    private function formSubmission(User $user, string $email): int
    {
        return $this->insert('form_submissions', [
            'subscription_form_id' => $this->form($user),
            'status' => 'rejected',
            'submission_data' => json_encode(['email' => $email]),
            'created_at' => now(),
        ]);
    }

    private function ruleLog(User $user, string $email): int
    {
        $rule = $this->insert('automation_rules', [
            'user_id' => $user->id,
            'name' => 'Rule',
            'trigger_event' => 'subscriber_signup',
            'actions' => '[]',
        ]);

        return $this->insert('automation_rule_logs', [
            'automation_rule_id' => $rule,
            'trigger_event' => 'subscriber_signup',
            'trigger_data' => json_encode(['email' => $email]),
            'actions_executed' => '[]',
            'status' => 'success',
            'executed_at' => now(),
        ]);
    }

    private function webhook(User $user): int
    {
        return $this->insert('webhooks', [
            'user_id' => $user->id,
            'name' => 'Hook',
            'url' => 'https://example.org/hook',
            'secret' => 'secret',
            'events' => '[]',
        ]);
    }

    /** The job as the queue really serialises it, moved to the failed ones */
    private function failedJob(object $job): int
    {
        Queue::connection('database')->push($job);
        $queued = DB::table('jobs')->orderByDesc('id')->first();
        DB::table('jobs')->where('id', $queued->id)->delete();

        return $this->insert('failed_jobs', [
            'uuid' => Str::uuid()->toString(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => $queued->payload,
            'exception' => 'Failed',
            'failed_at' => now(),
        ]);
    }

    private function export(User $user, string $email, string $stamp = '2026_01_01_120000'): string
    {
        $list = ContactList::factory()->create(['user_id' => $user->id]);
        $path = "exports/export_subscribers_{$list->id}_{$stamp}.csv";
        Storage::disk('local')->put($path, "Email,First Name\n{$email},Jan\n");

        return $path;
    }

    /** @return array<string, array{0: string}> */
    public static function logs(): array
    {
        return collect([
            'notifications', 'webhook_logs', 'api_request_logs', 'activity_logs', 'ai_execution_logs',
            'ai_brain_activity_logs', 'form_submissions', 'automation_rule_logs', 'crm_tasks', 'failed_jobs',
            'exports', 'form_integrations', 'campaign_audits', 'campaign_audit_issues',
            'brain_connections',
        ])->mapWithKeys(fn (string $table) => [$table => [$table]])->all();
    }

    /**
     * A row of the user's about the address.
     *
     * @return \Closure(): bool whether the address is still there
     */
    private function row(string $table, User $user, string $email): \Closure
    {
        $text = "Write to {$email}.";

        $id = match ($table) {
            'notifications' => $this->notification($user, ['message' => $text]),
            'webhook_logs' => $this->webhookLog($user, ['data' => ['email' => $email]]),
            'api_request_logs' => $this->apiLog($user, ['endpoint' => 'api/v1/subscribers/by-email/'.rawurlencode($email)]),
            'activity_logs' => $this->insert($table, [
                'user_id' => $user->id, 'action' => 'list.updated',
                'properties' => json_encode(['name' => $text]), 'created_at' => now(),
            ]),
            'ai_execution_logs' => $this->insert($table, [
                'user_id' => $user->id, 'agent_type' => 'crm', 'action' => 'execute_step', 'status' => 'success',
                'input_data' => json_encode(['prompt' => $text]), 'tokens_input' => 7, 'created_at' => now(),
            ]),
            'ai_brain_activity_logs' => $this->insert($table, [
                'user_id' => $user->id, 'event_type' => 'agent_complete', 'status' => 'completed',
                'metadata' => json_encode(['note' => $text]), 'created_at' => now(),
            ]),
            'form_submissions' => $this->formSubmission($user, $email),
            'automation_rule_logs' => $this->ruleLog($user, $email),
            'crm_tasks' => $this->task($user, ['title' => $text])->id,
            'failed_jobs' => $this->failedJob(new DispatchWebhookJob($this->webhook($user), 'subscriber.created', ['email' => $email])),
            'exports' => $this->export($user, $email),
            'form_integrations' => $this->formIntegration($user, $email),
            'campaign_audits' => $this->audit($user, ['ai_summary' => $text]),
            'campaign_audit_issues' => $this->auditIssue($user, ['message' => $text]),
            'brain_connections' => $this->insert($table, [
                'user_id' => $user->id, 'name' => Str::random(8), 'url' => 'https://tools.example.org',
                'auth' => 'none', 'last_error' => "Server said: {$text}", 'created_at' => now(),
            ]),
        };

        return match ($table) {
            'exports' => fn () => Storage::disk('local')->exists($id),
            'ai_execution_logs' => fn () => DB::table($table)->where('id', $id)->whereNotNull('input_data')->exists(),
            'ai_brain_activity_logs' => fn () => DB::table($table)->where('id', $id)->whereNotNull('metadata')->exists(),
            'form_integrations' => fn () => DB::table($table)->where('id', $id)->whereNotNull('last_error')->exists(),
            'campaign_audits' => fn () => DB::table($table)->where('id', $id)->whereNotNull('ai_summary')->exists(),
            'brain_connections' => fn () => DB::table($table)->where('id', $id)->whereNotNull('last_error')->exists(),
            default => fn () => $this->exists($table, $id),
        };
    }

    #[DataProvider('logs')]
    public function test_each_log_of_the_account_loses_the_rows_about_the_person(string $table): void
    {
        $others = $this->row($table, $this->other, self::EMAIL);
        $owners = $this->row($table, $this->owner, self::EMAIL);
        $members = $this->row($table, $this->member, 'ANNA@Example.com');
        $neighbours = $this->row($table, $this->owner, self::NEIGHBOUR);
        $request = $this->erase();
        // The erasure writes activity rows of its own
        $before = $request->removed_counts;

        $request = $this->sweep($request);

        $this->assertFalse($owners(), 'owner');
        $this->assertFalse($members(), 'member');
        $this->assertTrue($others(), 'other account');
        $this->assertTrue($neighbours(), 'longer address');
        $this->assertNotNull($request->logs_cleaned_at);
        $this->assertNull($request->sweep_state);

        $area = ['form_submissions' => 'forms', 'exports' => 'files', 'crm_tasks' => 'crm'][$table] ?? 'logs';
        $added = ($request->removed_counts[$area] ?? 0) - ($before[$area] ?? 0);
        // The two subscriber rows of the person left an activity row each
        $this->assertSame($area === 'logs' ? 4 : 2, $added);
    }

    public function test_the_public_links_activity_without_a_user_goes(): void
    {
        $activity = fn (string $type, int $id) => $this->insert('activity_logs', [
            'user_id' => null, 'action' => 'subscriber.updated', 'model_type' => $type, 'model_id' => $id,
            'created_at' => now()->addDay(),
        ]);
        $message = Message::factory()->create(['user_id' => $this->owner->id, 'is_individual' => true]);
        $others = $activity(Subscriber::class, $this->theirs->id);
        $owners = $activity(Subscriber::class, $this->person->id);
        $members = $activity(Subscriber::class, $this->members->id);
        $mail = $activity(Message::class, $message->id);
        $list = $activity(ContactList::class, $this->person->id);
        $request = $this->eraseWithMessage($message->id);

        $this->sweep($request);

        $this->assertFalse($this->exists('activity_logs', $owners));
        $this->assertFalse($this->exists('activity_logs', $members));
        $this->assertFalse($this->exists('activity_logs', $mail));
        $this->assertTrue($this->exists('activity_logs', $others));
        $this->assertTrue($this->exists('activity_logs', $list));
    }

    public function test_audit_findings_about_a_one_to_one_mail_of_the_person_go(): void
    {
        $mail = Message::factory()->create(['user_id' => $this->owner->id, 'is_individual' => true]);
        $about = fn (User $user, string $type, int $id) => $this->auditIssue($user, [
            'message' => "Message 'For Anna' has no preheader", 'affected_type' => $type, 'affected_id' => $id,
        ]);
        $owners = $about($this->owner, 'message', $mail->id);
        $others = $about($this->other, 'message', $mail->id);
        $list = $about($this->owner, 'contact_list', $mail->id);
        $request = $this->eraseWithMessage($mail->id);

        $this->sweep($request);

        $this->assertFalse($this->exists('campaign_audit_issues', $owners));
        $this->assertTrue($this->exists('campaign_audit_issues', $others));
        $this->assertTrue($this->exists('campaign_audit_issues', $list));
    }

    /** As if the message had been one of the person's one-to-one mails */
    private function eraseWithMessage(int $messageId): ErasureRequest
    {
        $request = $this->erase();
        $state = $request->sweep_state;
        $state['message_ids'] = [$messageId];
        $request->update(['sweep_state' => $state]);

        return $request;
    }

    private function visit(User $user, array $row): int
    {
        return $this->insert('page_visits', $row + [
            'user_id' => $user->id, 'visitor_token' => Str::random(20), 'page_url' => 'https://shop.test/',
            'visited_at' => now(), 'created_at' => now(),
        ]);
    }

    private function pixelEvent(User $user, array $row): int
    {
        $device = $this->insert('subscriber_devices', [
            'user_id' => $user->id, 'visitor_token' => Str::random(20), 'device_fingerprint' => Str::random(20),
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        return $this->insert('pixel_events', $row + [
            'subscriber_device_id' => $device, 'user_id' => $user->id, 'event_type' => 'page_view',
            'page_url' => 'https://shop.test/', 'occurred_at' => now(), 'created_at' => now(),
        ]);
    }

    public function test_tracked_pages_that_hold_the_address_or_phone_are_removed_or_cut(): void
    {
        $shared = 'https://shop.test/offer?email='.urlencode(self::EMAIL).'&fname=Anna';
        $byPhone = 'https://shop.test/?phone='.self::PHONE;
        $neighbour = $this->subscriber($this->owner, self::NEIGHBOUR, '511222333')->id;
        $others = [$this->visit($this->other, ['page_url' => $shared]), $this->pixelEvent($this->other, ['page_url' => $shared])];
        $unlinked = [
            'page_visits' => [
                $this->visit($this->owner, ['page_url' => $shared]),
                $this->visit($this->member, ['referrer' => $byPhone]),
            ],
            'pixel_events' => [
                $this->pixelEvent($this->owner, ['referrer' => $shared]),
                $this->pixelEvent($this->owner, ['custom_data' => json_encode(['landing' => $shared])]),
            ],
        ];
        $harmless = $this->visit($this->owner, ['page_url' => 'https://shop.test/?email='.self::NEIGHBOUR]);
        $visit = $this->visit($this->owner, [
            'subscriber_id' => $neighbour, 'page_url' => "{$shared}#top", 'referrer' => 'https://mail.test/?q=1',
        ]);
        $event = $this->pixelEvent($this->owner, [
            'subscriber_id' => $neighbour, 'page_url' => 'https://shop.test/cart?id=7', 'referrer' => $byPhone,
            'custom_data' => json_encode(['cart' => ['url' => $shared, 'items' => 2], 'phone' => self::PHONE]),
        ]);
        $request = $this->erase();
        $later = $this->visit($this->owner, ['page_url' => $shared, 'created_at' => now()->addMinute()]);

        $request = $this->sweep($request);

        foreach ($unlinked as $table => $ids) {
            foreach ($ids as $id) {
                $this->assertFalse($this->exists($table, $id), $table);
            }
        }
        $this->assertTrue($this->exists('page_visits', $others[0]));
        $this->assertSame($shared, DB::table('pixel_events')->find($others[1])->page_url);
        $this->assertTrue($this->exists('page_visits', $harmless));
        $this->assertTrue($this->exists('page_visits', $later));
        $row = DB::table('page_visits')->find($visit);
        $this->assertSame(['https://shop.test/offer', 'https://mail.test/?q=1'], [$row->page_url, $row->referrer]);
        $row = DB::table('pixel_events')->find($event);
        $this->assertSame(['https://shop.test/cart?id=7', 'https://shop.test/'], [$row->page_url, $row->referrer]);
        $this->assertSame(['cart' => ['items' => 2]], json_decode($row->custom_data, true));
        $this->assertSame(6, $request->removed_counts['tracking']);
    }

    private function click(User $user, array $row): int
    {
        $program = $this->insert('affiliate_programs', ['user_id' => $user->id, 'name' => 'P', 'slug' => Str::random(12)]);

        return $this->insert('affiliate_clicks', $row + [
            'affiliate_id' => $this->insert('affiliates', [
                'program_id' => $program, 'email' => Str::random(8).'@partner.test', 'name' => 'Partner',
                'password' => 'x', 'referral_code' => Str::random(12),
            ]),
            'offer_id' => $this->insert('affiliate_offers', ['program_id' => $program, 'name' => 'Offer']),
            'created_at' => now(),
        ]);
    }

    public static function storedPhones(): array
    {
        return ['with a country code' => ['+48 600 100 200'], 'without' => ['600 100 200']];
    }

    #[DataProvider('storedPhones')]
    public function test_a_phone_with_spaces_that_data_sharing_wrote_into_an_address_is_found(string $phone): void
    {
        $this->person->update(['phone' => $phone]);
        $this->members->update(['phone' => $phone]);
        $url = (new MessageTrackedLink([
            'url' => 'https://shop.test/offer', 'share_data_enabled' => true, 'shared_fields' => ['fname', 'phone'],
        ]))->buildUrlWithSharedData($this->person);
        $neighbour = $this->subscriber($this->owner, self::NEIGHBOUR, '511222333')->id;
        $nobodys = $this->visit($this->owner, ['page_url' => $url]);
        $visit = $this->visit($this->owner, ['subscriber_id' => $neighbour, 'page_url' => $url]);
        $click = $this->click($this->owner, ['landing_url' => $url]);

        $this->sweep($this->erase());

        $this->assertFalse($this->exists('page_visits', $nobodys));
        $this->assertSame('https://shop.test/offer', DB::table('page_visits')->find($visit)->page_url);
        $this->assertSame('https://shop.test/offer', DB::table('affiliate_clicks')->find($click)->landing_url);
    }

    public function test_an_address_that_cutting_the_query_does_not_free_of_the_person_is_emptied(): void
    {
        $neighbour = $this->subscriber($this->owner, self::NEIGHBOUR, '511222333')->id;
        $visit = $this->visit($this->owner, [
            'subscriber_id' => $neighbour,
            'page_url' => 'https://'.self::EMAIL.'/x', 'referrer' => 'mailto:'.self::EMAIL,
        ]);
        $click = $this->click($this->owner, ['landing_url' => 'https://shop.test/u/'.rawurlencode(self::EMAIL)]);

        $this->sweep($this->erase());

        $row = DB::table('page_visits')->find($visit);
        $this->assertSame(['', ''], [$row->page_url, $row->referrer]);
        $this->assertSame('', DB::table('affiliate_clicks')->find($click)->landing_url);
    }

    public function test_a_page_title_that_names_the_person_goes_too(): void
    {
        $neighbour = $this->subscriber($this->owner, self::NEIGHBOUR, '511222333')->id;
        $title = ['page_title' => 'Order of '.self::EMAIL];
        $nobodys = [$this->visit($this->owner, $title), $this->pixelEvent($this->owner, $title)];
        $visit = $this->visit($this->owner, $title + ['subscriber_id' => $neighbour]);
        $event = $this->pixelEvent($this->owner, $title + ['subscriber_id' => $neighbour]);

        $this->sweep($this->erase());

        $this->assertFalse($this->exists('page_visits', $nobodys[0]));
        $this->assertFalse($this->exists('pixel_events', $nobodys[1]));

        foreach (['page_visits' => $visit, 'pixel_events' => $event] as $table => $id) {
            $row = DB::table($table)->find($id);
            $this->assertSame(['https://shop.test/', ''], [$row->page_url, $row->page_title]);
        }
    }

    public function test_an_affiliate_click_stays_without_the_query_of_its_addresses(): void
    {
        $url = 'https://shop.test/offer?ref=1&email='.urlencode(self::EMAIL);
        $others = $this->click($this->other, ['landing_url' => $url]);
        $mine = $this->click($this->owner, ['landing_url' => $url, 'referrer' => 'https://mail.test/read?to='.self::EMAIL.'#a']);
        $harmless = $this->click($this->member, ['landing_url' => 'https://shop.test/offer?ref=2']);

        $request = $this->sweep($this->erase());

        $row = DB::table('affiliate_clicks')->find($mine);
        $this->assertSame(['https://shop.test/offer', 'https://mail.test/read'], [$row->landing_url, $row->referrer]);
        $this->assertSame($url, DB::table('affiliate_clicks')->find($others)->landing_url);
        $this->assertSame('https://shop.test/offer?ref=2', DB::table('affiliate_clicks')->find($harmless)->landing_url);
        // The click, and the two activity entries of the subscribers
        $this->assertSame(3, $request->removed_counts['logs']);
    }

    public function test_an_sms_webhook_log_is_found_by_the_persons_number(): void
    {
        $sms = fn (User $user, array $data) => $this->webhookLog($user, ['event' => 'sms.sent', 'data' => $data]);
        $others = $sms($this->other, ['subscriber_id' => $this->theirs->id, 'phone' => '+48 600 100 200']);
        $byId = $sms($this->owner, ['subscriber_id' => $this->person->id]);
        $byNestedId = $sms($this->member, ['subscriber' => ['id' => $this->members->id]]);
        $byPhone = $sms($this->owner, ['phone' => '+48 (600) 100-200']);
        $inUrl = $this->apiLog($this->owner, ['endpoint' => 'api/v1/sms/by-phone/%2B48600100200']);
        $longer = $sms($this->owner, ['phone' => '1600100200345']);
        $bare = $sms($this->owner, ['message_id' => $this->person->id]);
        $request = $this->erase();

        $this->sweep($request);

        foreach ([$byId, $byNestedId, $byPhone] as $gone) {
            $this->assertFalse($this->exists('webhook_logs', $gone));
        }
        $this->assertFalse($this->exists('api_request_logs', $inUrl));
        foreach ([$others, $longer, $bare] as $kept) {
            $this->assertTrue($this->exists('webhook_logs', $kept));
        }
    }

    public function test_the_persons_own_rows_after_signing_up_again_do_not_keep_their_phone(): void
    {
        $byPhone = $this->webhookLog($this->owner, ['data' => ['phone' => self::PHONE]]);
        $request = $this->erase();
        $this->travel(5)->seconds();
        $this->subscriber($this->owner, 'Anna@Example.com');
        WebinarRegistration::create([
            'webinar_id' => $this->insert('webinars', [
                'user_id' => $this->owner->id, 'name' => 'W', 'slug' => 'w', 'type' => 'auto',
            ]),
            'email' => self::EMAIL, 'phone' => self::PHONE,
        ]);

        $this->sweep($request);

        $this->assertFalse($this->exists('webhook_logs', $byPhone));
    }

    public function test_a_phone_shared_with_another_person_is_not_searched_for(): void
    {
        $this->subscriber($this->member, self::NEIGHBOUR, '+48 600-100-200');
        $webinar = $this->insert('webinars', [
            'user_id' => $this->owner->id, 'name' => 'W', 'slug' => 'w', 'type' => 'auto',
        ]);
        $this->person->update(['phone' => '600100200']);
        $this->members->update(['phone' => '700100200']);
        WebinarRegistration::create([
            'webinar_id' => $webinar, 'email' => 'somebody@example.com', 'phone' => '700 100 200',
        ]);
        $shared = $this->webhookLog($this->owner, ['data' => ['phone' => '600100200']]);
        $registered = $this->webhookLog($this->owner, ['data' => ['phone' => '700100200']]);
        $request = $this->erase();

        $this->sweep($request);

        $this->assertTrue($this->exists('webhook_logs', $shared));
        $this->assertTrue($this->exists('webhook_logs', $registered));
    }

    public function test_the_note_about_a_task_of_the_person_goes(): void
    {
        $contact = CrmContact::createFromSubscriber($this->person);
        $task = $this->task($this->owner, ['crm_contact_id' => $contact->id, 'title' => 'Call']);
        $note = fn (User $user, array $data) => $this->notification($user, [
            'message' => 'Call Anna', 'data' => json_encode($data),
        ]);
        $others = $note($this->other, ['contact_id' => $contact->id]);
        $byContact = $note($this->owner, ['contact_id' => $contact->id]);
        $byTask = $note($this->member, ['task_id' => $task->id]);
        $bySubscriber = $note($this->owner, ['subscriber_id' => $this->members->id]);
        $unrelated = $note($this->owner, ['deal_id' => $contact->id]);
        $request = $this->erase();

        $this->sweep($request);

        foreach ([$byContact, $byTask, $bySubscriber] as $gone) {
            $this->assertFalse($this->exists('notifications', $gone));
        }
        $this->assertTrue($this->exists('notifications', $others));
        $this->assertTrue($this->exists('notifications', $unrelated));
    }

    public function test_a_guest_is_cut_from_somebody_elses_meeting_and_the_meeting_stays(): void
    {
        $meeting = fn (User $user) => $this->task($user, [
            'crm_contact_id' => CrmContact::createFromSubscriber($this->subscriber($user, self::NEIGHBOUR, '700700700'))->id,
            'title' => 'Demo with '.self::EMAIL,
            'attendee_emails' => [self::EMAIL, self::NEIGHBOUR],
            'attendees_data' => [['email' => 'Anna@Example.com', 'status' => 'accepted'], ['email' => self::NEIGHBOUR]],
            // As CrmTask::markConflict() writes it
            'conflict_data' => $this->conflict('Demo with '.self::EMAIL),
        ]);
        $others = $meeting($this->other);
        $owners = $meeting($this->owner);
        $request = $this->erase();

        $this->sweep($request);

        $owners->refresh();
        $this->assertSame([self::NEIGHBOUR], $owners->attendee_emails);
        $this->assertEquals([['email' => self::NEIGHBOUR]], $owners->attendees_data);
        $this->assertEquals($this->conflict('Demo with '.self::EMAIL), $owners->conflict_data);
        $this->assertSame('Demo with '.self::EMAIL, $owners->title);
        $this->assertSame([self::EMAIL, self::NEIGHBOUR], $others->refresh()->attendee_emails);
    }

    public function test_a_task_about_the_person_that_is_nobodys_goes_with_its_event(): void
    {
        $contact = CrmContact::createFromSubscriber($this->subscriber($this->owner, self::NEIGHBOUR, '700700700'));
        $deal = $this->insert('crm_deals', [
            'user_id' => $this->owner->id,
            'crm_pipeline_id' => $pipeline = $this->insert('crm_pipelines', ['user_id' => $this->owner->id, 'name' => 'P']),
            'crm_stage_id' => $this->insert('crm_stages', ['crm_pipeline_id' => $pipeline, 'name' => 'S']),
            'name' => 'Deal',
        ]);
        $others = $this->task($this->other, ['title' => 'Write to '.self::EMAIL]);
        $inTitle = $this->task($this->owner, ['title' => 'Write to '.self::EMAIL]);
        $inNotes = $this->task($this->member, [
            'notes' => self::EMAIL, 'google_calendar_event_id' => 'event-9', 'google_calendar_id' => 'work',
        ]);
        $onContact = $this->task($this->owner, ['crm_contact_id' => $contact->id, 'description' => self::EMAIL]);
        $onDeal = $this->task($this->owner, ['crm_deal_id' => $deal, 'description' => self::EMAIL]);
        $request = $this->erase();
        $state = $request->sweep_state;
        $state['attempts'] = 2;
        $request->update(['sweep_state' => $state]);

        app(ContentSweep::class)->run($request->fresh(), $request->sweep_state, INF);

        $this->assertNull($inTitle->fresh());
        $this->assertNull($inNotes->fresh());
        foreach ([$others, $onContact, $onDeal] as $kept) {
            $this->assertNotNull($kept->fresh());
        }
        $state = $request->fresh()->sweep_state;
        $this->assertSame(['event-9'], array_column($state['outside'], 'calendar_event_id'));
        $this->assertSame(0, $state['attempts']);
        $this->assertSame(0, $state['retry_at']);
    }

    public function test_a_loose_task_that_names_other_people_stays_without_the_persons_address(): void
    {
        $list = 'Send the March offers: '.self::EMAIL.', x'.self::EMAIL.', '.self::EMAIL.'.pl, Anna@Example.COM.';
        $task = $this->task($this->owner, [
            'title' => $list,
            'description' => "Link: https://shop.test/?e=anna%40example.com&x=1\n'".self::EMAIL."'",
            'notes' => 'Zażółć <'.self::EMAIL.'> 100%',
            'attendee_emails' => [self::EMAIL],
            'attendees_data' => [['email' => 'Anna@Example.com']],
            'google_calendar_event_id' => 'event-9',
            'zoom_meeting_id' => '123',
        ]);
        $request = $this->erase();
        $request->update(['removed_counts' => []]);

        $counts = $this->sweep($request)->removed_counts;

        $task->refresh();
        $this->assertSame('Send the March offers: […], x'.self::EMAIL.', '.self::EMAIL.'.pl, […].', $task->title);
        $this->assertSame("Link: https://shop.test/?e=[…]&x=1\n'[…]'", $task->description);
        $this->assertSame('Zażółć <[…]> 100%', $task->notes);
        $this->assertSame([], $task->attendee_emails);
        $this->assertSame([], $task->attendees_data);
        $this->assertSame('event-9', $task->google_calendar_event_id);
        $this->assertArrayNotHasKey('crm', $counts);
        // The task, and the activity row each of the two subscriber rows left
        $this->assertSame(3, $counts['logs']);
        $this->assertEmpty($request->fresh()->sweep_state['outside'] ?? []);
        Http::assertNothingSent();
    }

    /** @return array<string, mixed> both versions of a task, as CrmTask::markConflict() keeps them */
    private function conflict(string $text): array
    {
        return [
            'detected_at' => '2026-01-01T10:00:00.000000Z',
            'local' => ['title' => $text, 'description' => $text, 'due_date' => null],
            'remote' => ['title' => $text, 'description' => $text, 'due_date' => null, 'etag' => '"1"'],
        ];
    }

    public function test_the_calendar_version_of_a_conflict_does_not_bring_the_address_back(): void
    {
        $text = 'Offer for '.self::EMAIL.' and '.self::NEIGHBOUR;
        $task = $this->task($this->owner, [
            'title' => $text, 'description' => $text, 'has_conflict' => true, 'conflict_data' => $this->conflict($text),
        ]);
        $cleaned = 'Offer for […] and '.self::NEIGHBOUR;

        $this->sweep($this->erase());

        $task->refresh();
        $this->assertEquals($this->conflict($cleaned), $task->conflict_data);

        $task->resolveConflictWithRemote();

        $this->assertSame([$cleaned, $cleaned], [$task->fresh()->title, $task->fresh()->description]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function otherPeople(): array
    {
        return [
            'in the description' => [['description' => 'Also jan@example.org']],
            'a longer address in the notes' => [['notes' => 'joanna@example.com']],
            'on the guest list' => [['attendee_emails' => [self::NEIGHBOUR]]],
            'among the answers of guests' => [['attendees_data' => [['email' => self::NEIGHBOUR]]]],
        ];
    }

    #[DataProvider('otherPeople')]
    public function test_one_other_address_keeps_a_loose_task(array $attributes): void
    {
        $task = $this->task($this->owner, $attributes + ['title' => 'Write to '.self::EMAIL]);

        $this->sweep($this->erase());

        $this->assertSame('Write to […]', $task->fresh()->title);
    }

    public function test_a_deleted_task_counts_as_crm_and_a_trimmed_guest_list_as_logs(): void
    {
        $this->task($this->owner, ['title' => 'Write to '.self::EMAIL]);
        $this->task($this->member, ['notes' => self::EMAIL]);
        $this->task($this->owner, ['attendee_emails' => [self::EMAIL, self::NEIGHBOUR]]);
        $request = $this->erase();
        $request->update(['removed_counts' => []]);

        $counts = $this->sweep($request)->removed_counts;

        $this->assertSame(2, $counts['crm']);
        // The guest list, and the activity row each of the two subscriber rows left
        $this->assertSame(3, $counts['logs']);
    }

    public function test_a_trimmed_guest_list_alone_adds_no_crm_count(): void
    {
        $this->task($this->owner, ['attendee_emails' => [self::EMAIL, self::NEIGHBOUR]]);
        $request = $this->erase();
        $request->update(['removed_counts' => []]);

        $this->assertArrayNotHasKey('crm', $this->sweep($request)->removed_counts);
    }

    public function test_brain_logs_lose_their_text_and_keep_their_token_counts(): void
    {
        $log = $this->insert('ai_execution_logs', [
            'user_id' => $this->owner->id, 'agent_type' => 'crm', 'action' => 'execute_step', 'status' => 'error',
            'input_data' => json_encode(['prompt' => 'Mail '.self::EMAIL]), 'output_data' => json_encode(['ok' => true]),
            'error_message' => 'No mailbox', 'tokens_input' => 7, 'tokens_output' => 9, 'created_at' => now(),
        ]);
        $request = $this->erase();

        $this->sweep($request);

        $row = DB::table('ai_execution_logs')->find($log);
        $this->assertNull($row->input_data);
        $this->assertNull($row->output_data);
        $this->assertNull($row->error_message);
        $this->assertEquals(7, $row->tokens_input);
        $this->assertEquals(9, $row->tokens_output);
    }

    public function test_a_rejected_form_submission_is_found_by_its_content(): void
    {
        $others = $this->formSubmission($this->other, self::EMAIL);
        $rejected = $this->formSubmission($this->member, 'Anna@Example.com');
        $request = $this->erase();

        $request = $this->sweep($request);

        $this->assertFalse($this->exists('form_submissions', $rejected));
        $this->assertTrue($this->exists('form_submissions', $others));
        $this->assertSame(1, $request->removed_counts['forms']);
    }

    public function test_failed_jobs_of_the_person_go_and_the_same_text_of_account_x_stays(): void
    {
        $sms = fn (Subscriber $subscriber) => $this->failedJob(new SendFunnelSmsJob($subscriber, 'Hi', $subscriber->user_id));
        $reply = fn (CrmContact $contact) => $this->failedJob(new CallQueuedListener(
            LeadScoringListener::class,
            'handleContactReplied',
            [new CrmContactReplied($contact, subject: 'Re: offer', excerpt: 'Yes')],
        ));
        $theirContact = CrmContact::createFromSubscriber($this->theirs);
        $contact = CrmContact::createFromSubscriber($this->person);
        $hook = fn (User $user, string $email) => $this->failedJob(
            new DispatchWebhookJob($this->webhook($user), 'subscriber.created', ['email' => $email]),
        );

        $kept = [$sms($this->theirs), $reply($theirContact), $hook($this->other, self::EMAIL), $hook($this->owner, self::NEIGHBOUR)];
        // These go
        $sms($this->person);
        $sms($this->members);
        $reply($contact);
        $hook($this->owner, self::EMAIL);
        $request = $this->erase();

        $this->sweep($request);

        $this->assertSame($kept, DB::table('failed_jobs')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    private function registration(User $user, string $email): WebinarRegistration
    {
        $webinar = $this->insert('webinars', ['user_id' => $user->id, 'name' => 'Webinar', 'slug' => Str::random(12)]);

        return WebinarRegistration::findOrFail($this->insert('webinar_registrations', [
            'webinar_id' => $webinar, 'email' => $email, 'access_token' => Str::random(32), 'created_at' => now(),
        ]));
    }

    public function test_a_failed_webinar_mail_task_sync_or_tracking_job_of_the_person_goes(): void
    {
        $mail = fn (User $user, string $email) => $this->failedJob(
            new SendWebinarEmail($this->registration($user, $email), SendWebinarEmail::TYPE_REPLAY, 1),
        );
        $sync = fn (Subscriber $subscriber) => $this->failedJob(new SyncTaskToCalendar(
            $this->task($this->owner, ['crm_contact_id' => CrmContact::createFromSubscriber($subscriber)->id]),
            'update',
        ));
        $neighbour = $this->subscriber($this->owner, self::NEIGHBOUR, '511222333');
        $scoring = fn (string $method, object $event) => $this->failedJob(
            new CallQueuedListener(LeadScoringListener::class, $method, [$event]),
        );
        $click = fn (Subscriber $subscriber) => $scoring(
            'handleEmailClicked',
            new EmailClicked(1, $subscriber->id, 'https://shop.test/'),
        );
        $page = 'https://shop.test/?email='.urlencode(self::EMAIL);
        $visit = fn (User $user, string $url) => $scoring('handlePageVisited', new PageVisited(999999, $url, $user->id));
        $live = fn (User $user, string $url) => $this->failedJob(
            new BroadcastEvent(new PixelVisitorActive($user->id, 'token', $url, null, 'desktop', null, 1)),
        );

        $kept = [
            $mail($this->other, self::EMAIL), $mail($this->owner, self::NEIGHBOUR),
            $sync($neighbour),
            $click($this->theirs),
            $visit($this->other, $page), $visit($this->owner, 'https://shop.test/'),
            $live($this->other, $page), $live($this->owner, 'https://shop.test/'),
        ];
        // These go
        $mail($this->owner, self::EMAIL);
        $sync($this->person);
        $click($this->person);
        $visit($this->owner, $page);
        $live($this->member, 'https://shop.test/?phone='.self::PHONE);
        $request = $this->erase();

        $this->sweep($request);

        $this->assertSame($kept, $this->failedJobIds());
    }

    public function test_a_failed_calendly_booking_of_the_person_goes(): void
    {
        $integration = fn (User $user) => $this->insert('calendly_integrations', ['user_id' => $user->id]);
        [$theirs, $mine] = [$integration($this->other), $integration($this->owner)];
        $booking = fn (int $integration, array $invitee) => $this->failedJob(
            new ProcessCalendlyWebhook(['event' => 'invitee.created', 'payload' => $invitee], $integration),
        );

        $kept = [
            $booking($theirs, ['email' => self::EMAIL]),
            $booking($mine, ['email' => self::NEIGHBOUR]),
        ];
        // These go
        $booking($mine, ['email' => 'Anna@Example.com', 'name' => 'Anna']);
        $booking($mine, ['text_reminder_number' => '+48 600 100 200']);
        $request = $this->erase();
        $this->travel(1)->minutes();
        $kept[] = $booking($mine, ['email' => self::EMAIL]);

        $this->sweep($request);

        $this->assertSame($kept, $this->failedJobIds());
    }

    /** @return array<string, mixed> webhook data as the listeners build it */
    private function webhookData(Subscriber $subscriber): array
    {
        return [
            'subscriber' => ['id' => $subscriber->id, 'email' => $subscriber->email, 'phone' => $subscriber->phone],
            'subscribed_at' => now(),
        ];
    }

    private function listOf(User $user): int
    {
        return ContactList::factory()->create(['user_id' => $user->id])->id;
    }

    public function test_failed_list_webhooks_of_the_person_go(): void
    {
        $job = fn (User $user, array $data) => $this->failedJob(
            new DispatchListWebhookJob($this->listOf($user), 'subscriber.unsubscribed', $data),
        );
        $theirs = $job($this->other, $this->webhookData($this->theirs));
        $neighbours = $job($this->owner, ['email' => self::NEIGHBOUR]);
        $job($this->member, $this->webhookData($this->members));
        $job($this->owner, ['email' => self::EMAIL]);
        $request = $this->erase();

        $this->sweep($request);

        $this->assertSame([$theirs, $neighbours], $this->failedJobIds());
    }

    public function test_a_failed_webhook_with_the_old_id_of_the_person_goes_whenever_it_was_queued(): void
    {
        $hook = $this->webhook($this->owner);
        $theirs = $this->failedJob(new DispatchWebhookJob($this->webhook($this->other), 'sms.sent', ['subscriber_id' => $this->person->id]));
        $somebody = $this->failedJob(new DispatchWebhookJob($hook, 'sms.sent', ['subscriber_id' => $this->theirs->id]));
        $request = $this->erase();
        $this->travel(1)->minutes();
        $this->failedJob(new DispatchWebhookJob($hook, 'sms.sent', ['subscriber_id' => $this->person->id, 'content' => 'Hi']));
        $this->failedJob(new DispatchWebhookJob($hook, 'subscriber.deleted', ['subscriber' => ['id' => $this->members->id]]));

        $this->sweep($request);

        $this->assertSame([$theirs, $somebody], $this->failedJobIds());
    }

    public function test_a_failed_webhook_is_found_by_the_persons_phone(): void
    {
        $job = fn (User $user) => $this->failedJob(
            new DispatchWebhookJob($this->webhook($user), 'sms.queued', ['phone' => '+48 600-100-200']),
        );
        $theirs = $job($this->other);
        $job($this->owner);
        $request = $this->erase();
        $this->travel(1)->minutes();
        $later = $job($this->owner);

        $this->sweep($request);

        $this->assertSame([$theirs, $later], $this->failedJobIds());
    }

    public function test_the_age_of_a_failed_webhook_is_when_it_was_queued(): void
    {
        $job = fn () => new DispatchWebhookJob($this->webhook($this->owner), 'subscriber.created', ['email' => self::EMAIL]);
        $queuedBefore = $this->failedJob($job());
        DB::table('failed_jobs')->where('id', $queuedBefore)->update(['failed_at' => now()->addSeconds(30)]);
        $request = $this->erase();
        $this->travel(1)->minutes();
        $queuedAfter = $this->failedJob($job());
        DB::table('failed_jobs')->where('id', $queuedAfter)->update(['failed_at' => now()->subHour()]);

        $this->sweep($request);

        $this->assertSame([$queuedAfter], $this->failedJobIds());
    }

    public function test_a_failed_webhook_without_a_queuing_time_is_as_old_as_its_failure(): void
    {
        $job = function (string $failedAt) {
            $id = $this->failedJob(new DispatchWebhookJob($this->webhook($this->owner), 'email.queued', ['email' => self::EMAIL]));
            $payload = json_decode(DB::table('failed_jobs')->where('id', $id)->value('payload'), true);
            unset($payload['createdAt']);
            DB::table('failed_jobs')->where('id', $id)->update(['payload' => json_encode($payload), 'failed_at' => $failedAt]);

            return $id;
        };
        $job(now()->subMinute()->toDateTimeString());
        $later = $job(now()->addHour()->toDateTimeString());
        $request = $this->erase();

        $this->sweep($request);

        $this->assertSame([$later], $this->failedJobIds());
    }

    public function test_a_damaged_failed_job_does_not_hold_up_the_clean_up(): void
    {
        $damaged = function (array $data) {
            $id = $this->failedJob(new DispatchWebhookJob($this->webhook($this->owner), 'sms.sent', $data));
            $payload = json_decode(DB::table('failed_jobs')->where('id', $id)->value('payload'), true);
            $payload['data']['command'] = substr($payload['data']['command'], 0, -20);
            DB::table('failed_jobs')->where('id', $id)->update(['payload' => json_encode($payload)]);

            return $id;
        };
        $unreadable = $damaged(['email' => self::EMAIL]);
        $this->failedJob(new DispatchWebhookJob($this->webhook($this->owner), 'sms.sent', ['email' => self::EMAIL]));
        $byModel = $this->failedJob(new SendFunnelSmsJob($this->person, 'Hi', $this->owner->id));
        $payload = json_decode(DB::table('failed_jobs')->where('id', $byModel)->value('payload'), true);
        $payload['data']['command'] = substr($payload['data']['command'], 0, -5);
        DB::table('failed_jobs')->where('id', $byModel)->update(['payload' => json_encode($payload)]);

        $request = $this->sweep($this->erase());

        $this->assertSame([$unreadable], $this->failedJobIds());
        $this->assertNotNull($request->logs_cleaned_at);
    }

    /** @return array<int, int> */
    private function failedJobIds(): array
    {
        return DB::table('failed_jobs')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_a_window_is_read_in_pieces_and_a_run_out_of_time_continues_inside_it(): void
    {
        foreach (range(1, 250) as $number) {
            $this->notification($this->owner, ['message' => self::EMAIL]);
        }
        $request = $this->erase();
        // The first batch is the one before the tables
        $state = app(ContentSweep::class)->run($request, $request->sweep_state, 0);

        foreach ([100, 200, 250] as $removed) {
            $state = app(ContentSweep::class)->run($request->fresh(), $state, 0);

            $this->assertSame($removed, $request->fresh()->removed_counts['logs']);
            $this->assertSame(250 - $removed, DB::table('notifications')->where('message', self::EMAIL)->count());
        }

        $this->assertSame('webhook_logs', $state['cursor']['step']);
    }

    public function test_a_run_with_an_outdated_cursor_removes_and_counts_nothing(): void
    {
        $note = $this->notification($this->owner, ['message' => self::EMAIL]);
        $request = $this->erase();
        $outdated = $request->sweep_state;
        // Another run has moved on meanwhile
        $request->update(['sweep_state' => ['cursor' => ['step' => 'webhook_logs']] + $outdated]);
        $counts = $request->fresh()->removed_counts;

        $state = app(ContentSweep::class)->run($request->fresh(), $outdated, 0);

        $this->assertSame(['step' => 'webhook_logs'], $state['cursor']);
        $this->assertTrue($this->exists('notifications', $note));
        $this->assertEquals($counts, $request->fresh()->removed_counts);
    }

    public function test_an_export_that_cannot_be_read_is_logged_with_the_request_number(): void
    {
        $path = $this->export($this->owner, self::EMAIL);
        $request = $this->erase();
        $disk = Storage::disk('local');
        Storage::set('local', \Mockery::mock($disk)->makePartial()->shouldReceive('readStream')->andReturn(null)->getMock());
        $warnings = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$warnings) {
            $warnings[] = $line->context;
        });

        $this->sweep($request);

        $this->assertSame([['erasure_request_id' => $request->id, 'path' => $path]], $warnings);
    }

    public function test_an_export_with_the_person_goes_and_an_export_without_stays(): void
    {
        $others = $this->export($this->other, self::EMAIL);
        $with = $this->export($this->member, self::EMAIL);
        $without = $this->export($this->owner, self::NEIGHBOUR);
        $request = $this->erase();

        $request = $this->sweep($request);

        Storage::disk('local')->assertMissing($with);
        Storage::disk('local')->assertExists([$others, $without]);
        $this->assertSame(1, $request->removed_counts['files']);
        $this->assertNotNull($request->logs_cleaned_at);
    }

    public function test_an_export_that_cannot_be_deleted_is_counted_only_once_it_is_gone(): void
    {
        $path = $this->export($this->owner, self::EMAIL);
        $log = $this->notification($this->owner, ['message' => self::EMAIL]);
        $request = $this->erase();
        $disk = Storage::disk('local');
        Storage::set('local', \Mockery::mock($disk)->makePartial()->shouldReceive('delete')->andReturn(false)->getMock());

        $request = $this->sweep($request);

        $this->assertFalse($this->exists('notifications', $log), 'the tables are cleaned anyway');
        $this->assertArrayNotHasKey('files', $request->removed_counts);
        $this->assertNull($request->logs_cleaned_at);

        Storage::set('local', $disk);
        $request = $this->sweep($request);

        Storage::disk('local')->assertMissing($path);
        $this->assertSame(1, $request->removed_counts['files']);
        $this->assertNotNull($request->logs_cleaned_at);
    }

    public function test_rows_written_after_the_erasure_stay(): void
    {
        $request = $this->erase();
        $this->travel(1)->minutes();
        $note = $this->notification($this->owner, ['message' => self::EMAIL.' signed up', 'data' => json_encode(['email' => self::EMAIL])]);
        $log = $this->webhookLog($this->owner, ['data' => ['email' => self::EMAIL, 'phone' => self::PHONE]]);
        $task = $this->task($this->owner, ['title' => self::EMAIL, 'attendee_emails' => [self::EMAIL]]);
        $export = $this->export($this->owner, self::EMAIL, now()->format('Y_m_d_His'));
        $submission = $this->formSubmission($this->owner, self::EMAIL);

        $this->sweep($request);

        $this->assertTrue($this->exists('notifications', $note));
        $this->assertTrue($this->exists('webhook_logs', $log));
        $this->assertSame([self::EMAIL], $task->fresh()->attendee_emails);
        Storage::disk('local')->assertExists($export);
        $this->assertTrue($this->exists('form_submissions', $submission));
    }

    public function test_the_cutoff_of_an_earlier_erasure_is_the_limit(): void
    {
        $old = $this->notification($this->owner, ['message' => self::EMAIL, 'created_at' => now()->subYear()]);
        $newer = $this->notification($this->owner, ['message' => self::EMAIL, 'created_at' => now()->subDay()]);
        $request = $this->erase();
        $request->update(['cutoff_at' => now()->subWeek()]);

        $this->sweep($request);

        $this->assertFalse($this->exists('notifications', $old));
        $this->assertTrue($this->exists('notifications', $newer));
    }

    public function test_the_sweep_continues_from_the_saved_place_and_counts_once(): void
    {
        // Two windows of notifications, with rows about the person in both
        $first = $this->notification($this->owner, ['message' => self::EMAIL]);
        $second = $this->notification($this->owner, ['id' => $first + 12000, 'message' => self::EMAIL]);
        $kept = $this->notification($this->owner, ['id' => $first + 12001, 'message' => self::NEIGHBOUR]);
        $this->webhookLog($this->owner, ['data' => ['email' => self::EMAIL]]);
        $this->export($this->owner, self::EMAIL);
        $this->export($this->member, self::EMAIL);
        $request = $this->erase();

        $state = $request->sweep_state;
        $runs = 0;

        while (! ($state['cursor']['done'] ?? false)) {
            $state = app(ContentSweep::class)->run($request->fresh(), $state, 0);
            $this->assertLessThan(60, ++$runs);
        }

        $request->refresh();
        $this->assertGreaterThan(10, $runs);
        $this->assertFalse($this->exists('notifications', $second));
        $this->assertTrue($this->exists('notifications', $kept));
        // Two notifications, one webhook log, and the two activity rows of the erasure
        $this->assertSame(5, $request->removed_counts['logs']);
        $this->assertCount(2, $request->sweep_state['files']);

        $request = $this->sweep($request);

        $this->assertSame(5, $request->removed_counts['logs']);
        $this->assertSame(2, $request->removed_counts['files']);
        $this->assertNotNull($request->logs_cleaned_at);
    }

    public function test_conversations_with_brain_are_counted_and_not_deleted(): void
    {
        $conversation = fn (User $user, array $row = []) => $this->insert('ai_conversations', $row + ['user_id' => $user->id]);
        $message = fn (int $id, string $text) => $this->insert('ai_conversation_messages', [
            'ai_conversation_id' => $id, 'role' => 'user', 'content' => $text,
        ]);
        $message($conversation($this->other), 'About '.self::EMAIL);
        $titled = $conversation($this->owner, ['title' => 'Reply to '.self::EMAIL]);
        $message($titled, self::EMAIL);
        $message($conversation($this->member), 'Write to '.self::EMAIL);
        $message($conversation($this->owner), 'Write to '.self::NEIGHBOUR);
        $request = app(ErasureRequestService::class)->addManual($this->owner, self::EMAIL);

        $this->assertSame(2, app(ErasureRequestService::class)->preview($request)['brain_conversations']);

        $request = $this->sweep($this->erase());

        $this->assertSame(2, $request->brain_mentions);
        $this->assertSame(4, DB::table('ai_conversations')->count());
        $this->assertSame(4, DB::table('ai_conversation_messages')->count());
    }
}
