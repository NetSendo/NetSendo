<?php

namespace Tests\Feature;

use App\Models\AiIntegration;
use App\Models\CampaignAuditIssue;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\EmailOpen;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\CampaignAdvisorService;
use App\Services\CampaignAuditorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * One-to-one mails are private letters, not campaigns: the audit does not read them.
 */
class CampaignAuditOneToOneMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_audit_neither_reports_nor_sends_to_the_ai_a_one_to_one_mail(): void
    {
        $prompts = $this->withAi();
        $user = User::factory()->create();
        $mail = fn (string $subject, bool $individual) => Message::factory()->create([
            'user_id' => $user->id, 'subject' => $subject, 'content' => 'BUY NOW!!! FREE!!!', 'status' => 'sent',
            'is_individual' => $individual, 'channel' => 'email',
        ]);
        foreach (['News one', 'News two', 'News three'] as $subject) {
            $mail($subject, false);
        }
        $private = $mail('Private letter to Kanarek', true);

        $audit = app(CampaignAuditorService::class)->runAudit($user);

        $this->assertSame(3, $audit->messages_analyzed);
        $this->assertNotEmpty($audit->issues->where('affected_type', 'message'));
        $this->assertNotContains($private->id, $audit->issues->where('affected_type', 'message')->pluck('affected_id'));
        $this->assertStringNotContainsString('Kanarek', $audit->issues->toJson());
        $this->assertStringContainsString('News one', $prompts->implode("\n"));
        $this->assertStringNotContainsString('Kanarek', $prompts->implode("\n"));
    }

    public function test_a_message_with_lists_or_contacts_of_its_own_is_a_campaign_whatever_its_mark(): void
    {
        $this->withoutAi();
        $user = User::factory()->create();
        $duplicate = fn () => Message::factory()->create([
            'user_id' => $user->id, 'status' => 'sent', 'is_individual' => true, 'channel' => 'email',
        ]);
        $duplicate()->contactLists()->attach(ContactList::factory()->create(['user_id' => $user->id]));
        $contact = CrmContact::createFromSubscriber(Subscriber::factory()->create(['user_id' => $user->id]));
        $duplicate()->crmContacts()->attach($contact);
        $duplicate();

        $audit = app(CampaignAuditorService::class)->runAudit($user);

        $this->assertSame(2, $audit->messages_analyzed);
    }

    public function test_texting_through_the_api_alone_counts_as_using_sms(): void
    {
        $this->withoutAi();
        $user = User::factory()->create();
        $list = ContactList::factory()->create(['user_id' => $user->id]);
        Subscriber::factory()->create(['user_id' => $user->id, 'phone' => '600100200'])
            ->contactLists()->attach($list);
        Message::factory()->create(['user_id' => $user->id, 'channel' => 'sms', 'is_individual' => true]);

        $audit = app(CampaignAuditorService::class)->runAudit($user);

        $this->assertNotContains(CampaignAuditIssue::ISSUE_SMS_MISSING, $audit->issues->pluck('issue_key'));
    }

    public function test_the_advisor_does_not_count_one_to_one_mails_in_the_open_rate(): void
    {
        $this->withoutAi();
        $user = User::factory()->create();
        $subscriber = Subscriber::factory()->create(['user_id' => $user->id]);
        $sent = function (bool $individual, int $daysAgo, bool $opened) use ($user, $subscriber) {
            $message = Message::factory()->create([
                'user_id' => $user->id, 'status' => 'sent', 'channel' => 'email', 'is_individual' => $individual,
                'created_at' => now()->subDays($daysAgo),
            ]);
            $message->queueEntries()->create(['subscriber_id' => $subscriber->id, 'status' => 'sent']);

            if ($opened) {
                EmailOpen::create(['message_id' => $message->id, 'subscriber_id' => $subscriber->id, 'opened_at' => now()]);
            }
        };

        for ($i = 0; $i < 3; $i++) {
            $sent(false, 5, true);
            $sent(false, 45, true);
            // Unread private letters of the last weeks
            $sent(true, 5, false);
        }

        $audit = app(CampaignAuditorService::class)->runAudit($user);
        $recommendations = app(CampaignAdvisorService::class)->generateRecommendations($audit);

        $this->assertNotContains(
            __('recommendations.declining_open_rate.title', [], 'en'),
            $recommendations->pluck('title'),
        );
    }

    private function withoutAi(): void
    {
        $this->mock(AiService::class, fn (MockInterface $ai) => $ai->shouldReceive('getDefaultIntegration')->andReturnNull());
    }

    /** @return Collection<int, string> the prompts the AI is given */
    private function withAi(): Collection
    {
        $prompts = collect();
        $this->mock(AiService::class, function (MockInterface $ai) use ($prompts) {
            $ai->shouldReceive('getDefaultIntegration')->andReturn(new AiIntegration);
            $ai->shouldReceive('generateContent')->andReturnUsing(function (string $prompt) use ($prompts) {
                $prompts->push($prompt);

                return '[]';
            });
        });

        return $prompts;
    }
}
