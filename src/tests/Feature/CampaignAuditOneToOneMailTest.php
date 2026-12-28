<?php

namespace Tests\Feature;

use App\Models\AiIntegration;
use App\Models\Message;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\CampaignAuditorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $prompts = [];
        $this->mock(AiService::class, function (MockInterface $ai) use (&$prompts) {
            $ai->shouldReceive('getDefaultIntegration')->andReturn(new AiIntegration);
            $ai->shouldReceive('generateContent')->andReturnUsing(function (string $prompt) use (&$prompts) {
                $prompts[] = $prompt;

                return '[]';
            });
        });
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
        $this->assertStringContainsString('News one', implode("\n", $prompts));
        $this->assertStringNotContainsString('Kanarek', implode("\n", $prompts));
    }
}
