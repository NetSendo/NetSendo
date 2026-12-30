<?php

namespace Tests\Feature;

use App\Jobs\DispatchWebhookJob;
use App\Jobs\ProcessCalendlyWebhook;
use App\Jobs\SendFunnelSmsJob;
use App\Jobs\SendWebinarEmail;
use App\Jobs\SweepErasedPerson;
use App\Models\BrainOperatorTask;
use App\Models\ContactIntelligenceRecord;
use App\Models\CrmContact;
use App\Models\ErasureRequest;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\WebinarRegistration;
use App\Services\Erasure\AddressMatcher;
use App\Services\Erasure\PersonalDataMap;
use App\Services\Erasure\PhoneMatcher;
use App\Services\ErasureRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The promise of an erasure, checked on the whole database: the person has a row in every
 * table that may hold them, and afterwards only what PersonalDataMap keeps still names them.
 */
class ErasureLeavesNothingTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'ptaszek.7731@example.test';

    private const NAME = 'Kanarek';

    private const PHONE = '+48600771337';

    private const IP = '203.0.113.77';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Http::fake();
    }

    public function test_after_the_erasure_only_the_kept_tables_mention_the_person(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create(['admin_user_id' => $owner->id]);

        $before = $this->dump();
        [$subscriber, $rows, $neighbours] = $this->everythingAbout($owner);
        [, $members] = $this->everythingAbout($member);
        $this->salesTo($owner, $rows['crm_contacts'][0]);

        foreach (array_keys(PersonalDataMap::ERASED + PersonalDataMap::SWEPT) as $table) {
            $this->assertNotEmpty(
                array_diff($this->dump()[$table], $before[$table]),
                "The person has no row in {$table}: add one to everythingAbout().",
            );
        }

        $this->eraseByPerson($subscriber);

        $this->assertOnlyKeptTablesMentionThePerson();

        foreach ([$rows, $members] as $own) {
            $this->assertGone($own);
        }
        $this->assertStay($neighbours);
    }

    public function test_the_other_account_is_identical_before_and_after(): void
    {
        $other = User::factory()->create();
        [, $others] = $this->everythingAbout($other);
        $this->salesTo($other, $others['crm_contacts'][0]);
        $this->blockedAndRequested($other);
        $theirs = $this->dump();
        $counts = $this->rowsOf($other);

        $owner = User::factory()->create();
        [$subscriber, , $neighbours] = $this->everythingAbout($owner);

        $this->eraseByPerson($subscriber);

        $this->assertStay($neighbours);
        $this->assertUnchanged($theirs);
        $this->assertSame($counts, $this->rowsOf($other));
    }

    public function test_the_same_holds_for_an_erasure_started_by_a_team_member(): void
    {
        $other = User::factory()->create();
        $this->everythingAbout($other);
        $theirs = $this->dump();
        $counts = $this->rowsOf($other);

        $owner = User::factory()->create();
        $member = User::factory()->create(['admin_user_id' => $owner->id]);
        [, $owners, $neighbours] = $this->everythingAbout($owner);
        [$subscriber, $rows] = $this->everythingAbout($member);
        $this->salesTo($owner, $owners['crm_contacts'][0]);

        $request = app(ErasureRequestService::class)->completeFromPanel($subscriber, $member);
        $this->finishCleanUp($request);

        // X's rows name the person and stay, so they are left out of the search
        $this->assertOnlyKeptTablesMentionThePerson($theirs);
        $this->assertGone($owners);
        $this->assertGone($rows);
        $this->assertStay($neighbours);
        $this->assertUnchanged($theirs);
        $this->assertSame($counts, $this->rowsOf($other));
    }

    private function eraseByPerson(Subscriber $subscriber): void
    {
        $service = app(ErasureRequestService::class);

        $this->finishCleanUp($service->completeByPerson($service->recordRequest($subscriber)));
    }

    /** The queue of the tests runs a job at once, but not the run that would follow it */
    private function finishCleanUp(ErasureRequest $request): void
    {
        for ($run = 0; $run < 5 && ! $request->refresh()->logs_cleaned_at; $run++) {
            SweepErasedPerson::dispatchSync($request->id, $request->sweep_run);
        }

        $this->assertNotNull($request->logs_cleaned_at, 'The clean-up did not finish.');
        $this->assertNull($request->sweep_state);
    }

    /**
     * @param  array<string, array<int, string>>  $except  rows that are not searched
     */
    private function assertOnlyKeptTablesMentionThePerson(array $except = []): void
    {
        $address = new AddressMatcher(self::EMAIL);
        $phone = new PhoneMatcher([ltrim(self::PHONE, '+')]);
        $found = [];

        foreach ($this->dump() as $table => $rows) {
            foreach (array_diff($rows, $except[$table] ?? []) as $row) {
                foreach (json_decode($row, true) as $column => $value) {
                    $value = (string) $value;
                    $what = array_filter([
                        'address' => $address->mentionedIn($value),
                        'name' => stripos($value, self::NAME) !== false,
                        'phone' => $phone->mentionedIn($value),
                        'IP' => str_contains($value, self::IP),
                    ]);

                    if ($what) {
                        $found[$table]["{$column}: ".implode(', ', array_keys($what))] = true;
                    }
                }
            }
        }

        $this->assertSame([], array_map(array_keys(...), array_diff_key($found, PersonalDataMap::KEPT)));
        // What is kept is still there, which also shows that the search sees the person
        $this->assertEqualsCanonicalizing(array_keys(PersonalDataMap::KEPT), array_keys($found));
    }

    /** @param  array<string, array<int, int>>  $rows  table => ids of the person's own rows */
    private function assertGone(array $rows): void
    {
        foreach ($rows as $table => $ids) {
            // These stay, without their text: logs of the AI for the token counts, a form's integration
            if (in_array($table, ['ai_execution_logs', 'ai_brain_activity_logs', 'form_integrations', 'campaign_audits', 'brain_connections', 'brain_operator_tasks', 'brain_tool_calls', 'affiliate_clicks'], true)) {
                continue;
            }

            $this->assertSame(0, DB::table($table)->whereIn('id', $ids)->count(), "Rows of the person are left in {$table}.");
        }
    }

    /** @param  array<string, array<int, int>>  $rows  table => ids */
    private function assertStay(array $rows): void
    {
        foreach ($rows as $table => $ids) {
            $this->assertSame(count($ids), DB::table($table)->whereIn('id', $ids)->count(), "A neighbour lost rows of {$table}.");
        }
    }

    /** @param  array<string, array<int|string, string>>  $rows  an earlier dump() */
    private function assertUnchanged(array $rows): void
    {
        $now = $this->dump();

        foreach ($rows as $table => $before) {
            $this->assertSame($before, array_intersect_key($now[$table], $before), "{$table} changed.");
        }
    }

    /** @return array<string, array<int|string, string>> every row of every table, as JSON, by id where it has one */
    private function dump(): array
    {
        $dump = [];

        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as ['name' => $table]) {
            if ($table === 'migrations' || str_starts_with($table, 'sqlite_')) {
                continue;
            }

            $dump[$table] = DB::table($table)->get()
                ->mapWithKeys(function (object $row) {
                    $json = json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

                    return [$row->id ?? $json => $json];
                })
                ->sortKeys()
                ->all();
        }

        return $dump;
    }

    /** @return array<string, int> how many rows each table with a user_id holds for the user */
    private function rowsOf(User $user): array
    {
        $counts = [];

        foreach (array_keys($this->dump()) as $table) {
            if (Schema::hasColumn($table, 'user_id')) {
                $counts[$table] = DB::table($table)->where('user_id', $user->id)->count();
            }
        }

        return $counts;
    }

    /**
     * The person in one user's account, with a row in every table that may hold them.
     *
     * @return array{0: Subscriber, 1: array<string, array<int, int>>} the subscriber, and the ids of the
     *                                                                 person's own rows by table
     */
    private function everythingAbout(User $user): array
    {
        $own = [];
        $add = function (string $table, array $row) use (&$own): int {
            return $own[$table][] = $this->insert($table, $row);
        };

        $u = $user->id;
        $now = now()->format('Y-m-d H:i:s');
        $at = ['created_at' => $now];
        $text = sprintf('%s, %s, %s from %s', self::NAME, self::EMAIL, '+48 600 771 337', self::IP);
        $data = json_encode(['email' => self::EMAIL, 'first_name' => self::NAME, 'phone' => self::PHONE, 'ip' => self::IP]);
        $seen = ['ip_address' => self::IP, 'user_agent' => 'Browser of '.self::NAME];

        $subscriber = Subscriber::factory()->create([
            'user_id' => $u, 'email' => self::EMAIL, 'first_name' => self::NAME, 'last_name' => self::NAME,
            'phone' => self::PHONE,
        ] + $seen);
        $s = $subscriber->id;
        $own['subscribers'][] = $s;

        // Lists, tags, fields and campaigns
        $list = $this->insert('contact_lists', ['user_id' => $u, 'name' => 'List']);
        $add('contact_list_subscriber', ['contact_list_id' => $list, 'subscriber_id' => $s]);
        $tag = $this->insert('tags', ['user_id' => $u, 'name' => Str::random(8)]);
        $add('subscriber_tag', ['subscriber_id' => $s, 'tag_id' => $tag]);
        $field = $this->insert('custom_fields', ['user_id' => $u, 'name' => Str::random(8), 'label' => 'Nick']);
        $add('subscriber_field_values', ['subscriber_id' => $s, 'custom_field_id' => $field, 'value' => self::NAME]);
        $campaign = $this->insert('messages', ['user_id' => $u, 'subject' => 'News']);
        $sent = ['message_id' => $campaign, 'subscriber_id' => $s];
        $add('email_opens', $sent + $seen + ['opened_at' => $now]);
        $add('email_clicks', $sent + $seen + ['url' => 'https://shop.test', 'clicked_at' => $now]);
        $add('email_read_sessions', $sent + $seen + ['session_id' => Str::random(8), 'started_at' => $now]);
        $add('message_queue_entries', $sent + ['error_message' => $text]);

        // Funnels and automations
        $funnel = $this->insert('funnels', ['user_id' => $u, 'name' => 'Funnel', 'slug' => Str::random(12)]);
        $step = $this->insert('funnel_steps', ['funnel_id' => $funnel]);
        $walk = $add('funnel_subscribers', ['funnel_id' => $funnel, 'subscriber_id' => $s, 'data' => $data]);
        $add('funnel_step_retries', [
            'funnel_subscriber_id' => $walk, 'funnel_step_id' => $step, 'attempt_number' => 1, 'sent_at' => $now,
        ]);
        $add('funnel_tasks', [
            'funnel_id' => $funnel, 'subscriber_id' => $s, 'task_id' => 'call', 'completed_at' => $now,
            'metadata' => $data,
        ]);
        $test = $this->insert('funnel_ab_tests', ['funnel_id' => $funnel, 'split_step_id' => $step, 'name' => 'Test']);
        $variant = $this->insert('funnel_ab_variants', ['ab_test_id' => $test, 'name' => 'A']);
        $walked = ['funnel_subscriber_id' => $walk, 'subscriber_id' => $s];
        $add('funnel_ab_enrollments', $walked + ['ab_test_id' => $test, 'variant_id' => $variant, 'events' => $data]);
        $add('funnel_goal_conversions', $walked + [
            'funnel_id' => $funnel, 'funnel_step_id' => $step, 'goal_name' => 'Buy', 'goal_type' => 'purchase',
            'metadata' => $data, 'converted_at' => $now,
        ]);
        $rule = $this->insert('automation_rules', [
            'user_id' => $u, 'name' => 'Rule', 'trigger_event' => 'subscriber_signup', 'actions' => '[]',
        ]);
        $add('automation_inactivity_marks', ['automation_rule_id' => $rule, 'subscriber_id' => $s]);
        $log = [
            'automation_rule_id' => $rule, 'trigger_event' => 'subscriber_signup', 'trigger_data' => $data,
            'actions_executed' => '[]', 'status' => 'success', 'executed_at' => $now,
        ];
        $add('automation_rule_logs', $log + ['subscriber_id' => $s]);
        $add('automation_rule_logs', $log);

        // CRM
        $contact = $add('crm_contacts', ['subscriber_id' => $s, 'user_id' => $u]);
        $sequence = $this->insert('crm_follow_up_sequences', ['user_id' => $u, 'name' => 'Sequence']);
        $add('crm_follow_up_enrollments', [
            'sequence_id' => $sequence, 'crm_contact_id' => $contact, 'started_at' => $now, 'metadata' => $data,
        ]);
        $add('lead_score_history', [
            'crm_contact_id' => $contact, 'event_type' => 'email_opened', 'points_change' => 1,
            'score_before' => 0, 'score_after' => 1, 'metadata' => $data,
        ] + $at);
        $add('message_crm_contact', ['message_id' => $campaign, 'crm_contact_id' => $contact]);
        $add('excluded_crm_contact_message', ['message_id' => $campaign, 'crm_contact_id' => $contact]);
        $add('crm_activities', [
            'user_id' => $u, 'subject_type' => CrmContact::class, 'subject_id' => $contact,
            'type' => 'note', 'content' => $text,
        ]);
        $add('crm_tasks', [
            'user_id' => $u, 'crm_contact_id' => $contact, 'title' => 'Call '.self::NAME, 'description' => $text,
            'attendee_emails' => json_encode([self::EMAIL]),
        ] + $at);
        // Somebody else's meeting, which the person is a guest of
        $neighbour = Subscriber::factory()->create(['user_id' => $u, 'email' => Str::random(8).'@example.test']);
        $neighbourContact = $this->insert('crm_contacts', ['subscriber_id' => $neighbour->id, 'user_id' => $u]);
        $neighbours = [
            'subscribers' => [$neighbour->id],
            'crm_contacts' => [$neighbourContact],
            'crm_tasks' => [$this->insert('crm_tasks', [
                'user_id' => $u, 'crm_contact_id' => $neighbourContact, 'title' => 'Demo',
                'attendee_emails' => json_encode([self::EMAIL]),
            ] + $at)],
            // A forwarded link: the neighbour opened a page that holds the person's address
            'page_visits' => [$this->insert('page_visits', [
                'user_id' => $u, 'subscriber_id' => $neighbour->id, 'visitor_token' => Str::random(20),
                'page_url' => 'https://shop.test/?email='.self::EMAIL, 'visited_at' => $now,
            ] + $at)],
        ];

        // One-to-one mail
        $mail = $add('messages', ['user_id' => $u, 'subject' => 'For '.self::NAME, 'content' => $text, 'is_individual' => true]);
        $add('message_queue_entries', ['message_id' => $mail, 'subscriber_id' => $s]);
        $add('message_attachments', [
            'message_id' => $mail, 'user_id' => $u, 'original_name' => self::NAME.'.pdf',
            'stored_path' => 'attachments/'.Str::random(12), 'size' => 1,
        ]);
        $add('message_translations', ['message_id' => $mail, 'language' => 'de', 'subject' => self::NAME, 'content' => $text]);
        $add('message_tracked_links', [
            'message_id' => $mail, 'url' => 'https://shop.test/?email='.self::EMAIL, 'url_hash' => Str::random(32),
        ]);
        $thread = $add('direct_threads', ['user_id' => $u, 'subscriber_id' => $s, 'subject' => 'For '.self::NAME]);
        $add('direct_thread_messages', [
            'direct_thread_id' => $thread, 'direction' => 'outbound', 'status' => 'sent', 'message_id' => $mail,
            'body' => $text,
        ]);
        $add('direct_thread_messages', [
            'direct_thread_id' => $thread, 'direction' => 'inbound', 'status' => 'received', 'body' => $text,
        ]);

        // One sent without a thread, and what the campaign audit found in it
        $alone = $add('messages', ['user_id' => $u, 'subject' => 'Hello '.self::NAME, 'is_individual' => true]);
        $add('message_queue_entries', ['message_id' => $alone, 'subscriber_id' => $s]);

        // Forms
        $form = $this->insert('subscription_forms', [
            'user_id' => $u, 'contact_list_id' => $list, 'name' => 'Form', 'slug' => Str::random(12),
        ]);
        $submission = ['subscription_form_id' => $form, 'submission_data' => $data] + $seen + $at;
        $add('form_submissions', $submission + ['subscriber_id' => $s]);
        $add('form_submissions', $submission + ['status' => 'rejected']);
        $add('form_integrations', [
            'subscription_form_id' => $form, 'name' => 'Hook', 'type' => 'webhook',
            'last_error' => 'HTTP 422: '.$data, 'last_triggered_at' => $now,
        ]);

        // Webinars
        $webinar = $this->insert('webinars', ['user_id' => $u, 'name' => 'Webinar', 'slug' => Str::random(12)]);
        $registration = $add('webinar_registrations', [
            'webinar_id' => $webinar, 'subscriber_id' => $s, 'email' => self::EMAIL, 'first_name' => self::NAME,
            'phone' => self::PHONE, 'access_token' => Str::random(32),
        ] + $seen);
        $said = $add('webinar_chat_messages', [
            'webinar_id' => $webinar, 'registration_id' => $registration, 'sender_name' => self::NAME,
            'message' => $text,
        ]);
        $add('webinar_chat_reactions', ['webinar_id' => $webinar, 'registration_id' => $registration]);
        $add('webinar_analytics', [
            'webinar_id' => $webinar, 'registration_id' => $registration, 'event_type' => 'registration',
        ] + $seen + $at);
        $add('auto_webinar_chat_scripts', [
            'webinar_id' => $webinar, 'source_message_id' => $said, 'show_at_seconds' => 1,
            'sender_name' => self::NAME, 'message_text' => $text,
        ]);

        // Calendly
        $integration = $this->insert('calendly_integrations', ['user_id' => $u]);
        $add('calendly_events', [
            'calendly_integration_id' => $integration, 'user_id' => $u, 'calendly_event_uri' => Str::random(20),
            'subscriber_id' => $s, 'invitee_email' => self::EMAIL, 'invitee_name' => self::NAME,
            'raw_payload' => $data, 'start_time' => $now, 'end_time' => $now,
        ] + $at);

        // Tracking
        $token = Str::random(20);
        $device = $add('subscriber_devices', [
            'user_id' => $u, 'subscriber_id' => $s, 'visitor_token' => $token, 'first_seen_at' => $now,
            'last_seen_at' => $now,
        ] + $seen);
        $page = 'https://shop.test/?email='.self::EMAIL;
        $add('pixel_events', [
            'subscriber_device_id' => $device, 'subscriber_id' => $s, 'user_id' => $u, 'event_type' => 'page_view',
            'page_url' => $page, 'ip_address' => self::IP, 'occurred_at' => $now,
        ]);
        $add('page_visits', [
            'user_id' => $u, 'subscriber_id' => $s, 'visitor_token' => $token, 'page_url' => $page,
            'visited_at' => $now,
        ] + $seen);

        $program = $this->insert('affiliate_programs', ['user_id' => $u, 'name' => 'Program', 'slug' => Str::random(12)]);
        $add('affiliate_clicks', [
            'affiliate_id' => $this->insert('affiliates', [
                'program_id' => $program, 'email' => Str::random(8).'@partner.test', 'name' => 'Partner',
                'password' => 'x', 'referral_code' => Str::random(12),
            ]),
            'offer_id' => $this->insert('affiliate_offers', ['program_id' => $program, 'name' => 'Offer']),
            'landing_url' => $page, 'created_at' => $now,
        ]);

        // Business cards
        $scan = $add('cardintel_scans', ['user_id' => $u, 'file_path' => 'cards/'.Str::random(12), 'raw_text' => $text] + $at);
        $add('cardintel_extractions', ['scan_id' => $scan, 'fields_json' => $data, 'confidence_json' => '{}']);
        $add('cardintel_context', ['scan_id' => $scan, 'signals_json' => $data]);
        $add('cardintel_enrichment', ['scan_id' => $scan, 'website_summary' => $text]);
        $add('cardintel_actions', ['scan_id' => $scan, 'action_type' => 'send_email', 'payload_json' => $data]);
        $add('contact_intelligence_records', [
            'user_id' => $u, 'contact_key' => ContactIntelligenceRecord::createContactKey(self::EMAIL, null),
            'latest_scan_id' => $scan, 'crm_contact_id' => $contact, 'merged_profile_json' => $data,
        ] + $at);

        // What did not get paid
        $add('sales_reaction_items', [
            'user_id' => $u, 'source' => 'stripe', 'kind' => 'payment_failed', 'external_key' => Str::random(20),
            'subscriber_id' => $s, 'customer_email' => self::EMAIL, 'customer_name' => self::NAME,
        ] + $at);

        // Logs
        $add('notifications', ['user_id' => $u, 'title' => 'Note', 'message' => $text] + $at);
        $add('webhook_logs', [
            'user_id' => $u, 'event' => 'subscriber.created', 'url' => 'https://example.org/hook', 'payload' => $data,
        ] + $at);
        $add('api_request_logs', [
            'user_id' => $u, 'method' => 'POST', 'endpoint' => 'api/v1/subscribers', 'request_body' => $data,
            'response_status' => 200,
        ] + $at);
        $add('activity_logs', [
            'user_id' => $u, 'action' => 'subscriber.created', 'model_type' => Subscriber::class, 'model_id' => $s,
            'properties' => $data,
        ] + $seen + $at);
        $add('ai_execution_logs', [
            'user_id' => $u, 'agent_type' => 'crm', 'action' => 'execute_step', 'status' => 'success',
            'input_data' => $data,
        ] + $at);
        $add('ai_brain_activity_logs', [
            'user_id' => $u, 'event_type' => 'agent_complete', 'status' => 'completed', 'metadata' => $data,
        ] + $at);
        $audit = $add('campaign_audits', ['user_id' => $u, 'ai_summary' => $text] + $at);
        $add('campaign_audit_issues', [
            'campaign_audit_id' => $audit, 'severity' => 'info', 'category' => 'content', 'issue_key' => 'long_subject',
            'message' => $text,
        ] + $at);
        $add('brain_connections', [
            'user_id' => $u, 'name' => Str::random(8), 'url' => 'https://tools.example.org', 'auth' => 'none',
            'last_error' => $text,
        ] + $at);
        // The rest of the content is encrypted, where the search of this test cannot see it
        $task = BrainOperatorTask::create([
            'user_id' => $u, 'mode' => 'approval', 'status' => 'completed', 'tool_scope' => [], 'instruction' => $text,
            'transcript' => [['role' => 'user', 'content' => $text]], 'summary' => $text,
        ]);
        $own['brain_operator_tasks'][] = $task->id;
        $own['brain_tool_calls'][] = $task->calls()->create([
            'user_id' => $u, 'tool_name' => 'Mail', 'model_name' => 'c1_mail', 'level' => 'send', 'round' => 1,
            'provider_call_id' => 'call_1', 'arguments' => ['to' => self::EMAIL], 'result' => $text,
            'outcome' => 'approved', 'note' => $text,
        ])->id;
        // No text names the person: the finding goes because its mail does
        $add('campaign_audit_issues', [
            'campaign_audit_id' => $audit, 'severity' => 'info', 'category' => 'content',
            'issue_key' => 'missing_preheader', 'message' => 'A message has no preheader',
            'affected_type' => 'message', 'affected_id' => $alone,
        ] + $at);
        // Columns a mention can stand in alone
        $link = 'https://example.org/hook?email='.self::EMAIL;
        $webhookLog = ['user_id' => $u, 'event' => 'subscriber.created', 'url' => 'https://example.org/hook', 'payload' => '{}'];
        $add('webhook_logs', ['url' => $link] + $webhookLog + $at);
        $add('webhook_logs', $webhookLog + ['response_body' => $data] + $at);
        $add('api_request_logs', [
            'user_id' => $u, 'method' => 'GET', 'endpoint' => 'api/v1/subscribers/by-email/'.self::EMAIL,
            'response_status' => 200,
        ] + $at);
        $add('ai_execution_logs', [
            'user_id' => $u, 'agent_type' => 'crm', 'action' => 'execute_step', 'status' => 'success',
            'output_data' => $data,
        ] + $at);
        // Visits and events that name no subscriber
        $add('page_visits', [
            'user_id' => $u, 'visitor_token' => Str::random(20), 'page_url' => $page, 'visited_at' => $now,
        ] + $at);
        $add('pixel_events', [
            'subscriber_device_id' => $this->insert('subscriber_devices', [
                'user_id' => $u, 'visitor_token' => Str::random(20), 'first_seen_at' => $now, 'last_seen_at' => $now,
            ]),
            'user_id' => $u, 'event_type' => 'page_view', 'page_url' => $page, 'occurred_at' => $now,
        ] + $at);
        $add('failed_jobs', $this->failedJob(new ProcessCalendlyWebhook(
            ['event' => 'invitee.created', 'payload' => json_decode($data, true)],
            $integration,
        )));
        $add('failed_jobs', $this->failedJob(
            new SendWebinarEmail(WebinarRegistration::findOrFail($registration), SendWebinarEmail::TYPE_REPLAY, 1),
        ));
        $hook = $this->insert('webhooks', [
            'user_id' => $u, 'name' => 'Hook', 'url' => 'https://example.org/hook', 'secret' => 'secret',
            'events' => '[]',
        ]);
        $add('failed_jobs', $this->failedJob(new DispatchWebhookJob($hook, 'subscriber.created', json_decode($data, true))));
        $add('failed_jobs', $this->failedJob(new SendFunnelSmsJob($subscriber, $text, $u)));

        return [$subscriber, $own, $neighbours];
    }

    /** What an erasure keeps of a sale to the person */
    private function salesTo(User $user, int $contactId): void
    {
        $u = $user->id;
        $now = now()->format('Y-m-d H:i:s');
        $sale = ['user_id' => $u, 'customer_email' => self::EMAIL, 'customer_name' => self::NAME, 'amount' => 100];

        $this->insert('stripe_transactions', $sale);
        $this->insert('stripe_subscriptions', [
            'user_id' => $u, 'stripe_subscription_id' => 'sub_'.Str::random(12), 'customer_email' => self::EMAIL,
            'customer_name' => self::NAME, 'status' => 'active', 'amount' => 100, 'currency' => 'PLN',
            'livemode' => false, 'state_as_of' => $now,
            'stripe_connection_id' => $this->insert('stripe_connections', [
                'user_id' => $u, 'name' => 'Stripe', 'webhook_key' => Str::random(40),
            ]),
        ]);
        $this->insert('polar_transactions', $sale + ['metadata' => json_encode(['address' => self::EMAIL])]);
        $this->insert('tpay_transactions', $sale);
        $this->insert('revenue_events', $sale + ['source' => 'stripe', 'source_id' => Str::random(8), 'occurred_at' => $now]);

        $program = $this->insert('affiliate_programs', ['user_id' => $u, 'name' => 'Program', 'slug' => Str::random(12)]);
        $this->insert('affiliate_conversions', [
            'affiliate_id' => $this->insert('affiliates', [
                'program_id' => $program, 'email' => Str::random(8).'@partner.test', 'name' => 'Partner',
                'password' => 'x', 'referral_code' => Str::random(12),
            ]),
            'offer_id' => $this->insert('affiliate_offers', ['program_id' => $program, 'name' => 'Offer']),
            'customer_email' => self::EMAIL, 'customer_name' => self::NAME,
        ]);

        $pipeline = $this->insert('crm_pipelines', ['user_id' => $u, 'name' => 'Sales']);
        $company = $this->insert('crm_companies', ['user_id' => $u, 'name' => 'Company', 'notes' => self::EMAIL]);
        $this->insert('crm_deals', [
            'user_id' => $u, 'crm_pipeline_id' => $pipeline, 'crm_company_id' => $company, 'crm_contact_id' => $contactId,
            'crm_stage_id' => $this->insert('crm_stages', ['crm_pipeline_id' => $pipeline, 'name' => 'Won']),
            'name' => 'Order of '.self::NAME,
        ]);
    }

    /** The blocklist and the register, as another account already has them */
    private function blockedAndRequested(User $user): void
    {
        $now = now()->format('Y-m-d H:i:s');

        $this->insert('suppression_list', ['user_id' => $user->id, 'email' => self::EMAIL, 'suppressed_at' => $now]);
        $this->insert('erasure_requests', [
            'user_id' => $user->id, 'email' => self::EMAIL, 'source' => 'manual', 'status' => 'open',
            'requested_at' => $now,
        ]);
    }

    /** @return array<string, mixed> the row of a job as the queue really serialises it */
    private function failedJob(object $job): array
    {
        Queue::connection('database')->push($job);
        $queued = DB::table('jobs')->orderByDesc('id')->first();
        DB::table('jobs')->where('id', $queued->id)->delete();

        return [
            'uuid' => Str::uuid()->toString(), 'connection' => 'database', 'queue' => 'default',
            'payload' => $queued->payload, 'exception' => 'Failed', 'failed_at' => now(),
        ];
    }

    private function insert(string $table, array $row): int
    {
        return DB::table($table)->insertGetId($row);
    }
}
