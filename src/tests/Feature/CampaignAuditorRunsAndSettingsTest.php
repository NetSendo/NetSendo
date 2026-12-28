<?php

namespace Tests\Feature;

use App\Models\AiIntegration;
use App\Models\CampaignAudit;
use App\Models\Message;
use App\Models\User;
use App\Services\CampaignAdvisorService;
use App\Services\CampaignAuditorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * The advisor's settings, its quick wins and audits that end before they finish.
 */
class CampaignAuditorRunsAndSettingsTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;

    private const SETTINGS = [
        'weekly_improvement_target' => 3,
        'recommendation_count' => 7,
        'auto_prioritize' => true,
        'focus_areas' => [],
        'analysis_language' => 'pl',
    ];

    private User $user;

    private AiIntegration $default;

    private AiIntegration $chosen;

    /** @var list<string> the models the AI was called with */
    private array $models = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateGold();
        $this->user = User::factory()->create();
        $integration = fn (string $model) => AiIntegration::create([
            'provider' => 'openai', 'name' => $model, 'api_key' => 'sk-test', 'default_model' => $model, 'is_active' => true,
        ]);
        $this->default = $integration('gpt-4o-mini');
        $this->chosen = $integration('gpt-4o');

        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => function (Request $request) {
            $this->models[] = $request->data()['model'];

            return Http::response(['choices' => [['message' => ['content' => '[]']]]]);
        }]);
    }

    // --- Settings ------------------------------------------------------------------------------

    public function test_the_chosen_ai_model_is_saved_and_the_whole_audit_uses_it(): void
    {
        $this->saveSettings(['ai_integration_id' => $this->chosen->id])
            ->assertOk()
            ->assertJsonPath('settings.ai_integration_id', $this->chosen->id);
        $this->actingAs($this->user)->getJson(route('campaign-auditor.advisor.settings'))
            ->assertJsonPath('settings.ai_integration_id', $this->chosen->id);

        $this->auditWithAllAiSteps();

        // The analysis of the subjects, the growth recommendations and the summary
        $this->assertSame(['gpt-4o', 'gpt-4o', 'gpt-4o'], $this->models);
    }

    public function test_the_default_model_can_be_chosen_again(): void
    {
        $this->saveSettings(['ai_integration_id' => $this->chosen->id]);
        $this->saveSettings(['ai_integration_id' => null])->assertJsonPath('settings.ai_integration_id', null);

        $this->auditWithAllAiSteps();

        $this->assertSame(['gpt-4o-mini'], array_values(array_unique($this->models)));
    }

    public function test_a_model_that_was_switched_off_gives_way_to_the_default_one(): void
    {
        $this->saveSettings(['ai_integration_id' => $this->chosen->id]);
        $this->chosen->update(['is_active' => false]);

        $this->auditWithAllAiSteps();

        $this->assertSame(['gpt-4o-mini'], array_values(array_unique($this->models)));
    }

    /** The form keeps sending the model it was opened with. */
    public function test_a_deleted_model_does_not_stop_the_settings_from_being_saved(): void
    {
        $deleted = $this->chosen->id;
        $this->chosen->delete();

        $this->saveSettings(['ai_integration_id' => $deleted])
            ->assertOk()
            ->assertJsonPath('settings.ai_integration_id', null)
            ->assertJsonPath('settings.recommendation_count', 7);
    }

    /** The audit page and the profile have a form each, and neither has all the fields. */
    public function test_a_form_without_a_field_leaves_its_saved_value(): void
    {
        $this->saveSettings(['ai_integration_id' => $this->chosen->id, 'audit_lookback_days' => 90]);

        $this->saveSettings(['recommendation_count' => 3])
            ->assertJsonPath('settings.ai_integration_id', $this->chosen->id)
            ->assertJsonPath('settings.audit_lookback_days', 90)
            ->assertJsonPath('settings.recommendation_count', 3);
    }

    // --- Quick wins ----------------------------------------------------------------------------

    public function test_a_quick_win_is_given_once_however_many_messages_need_it(): void
    {
        $this->messagesWithoutPreheaderAndPersonalization();

        $audit = $this->audit($this->user);
        $quickWins = $audit->recommendations->where('type', 'quick_win')->pluck('title');

        $this->assertCount(3, $audit->issues->where('issue_key', 'no_personalization'));
        $this->assertEqualsCanonicalizing([
            __('recommendations.no_automation.title', [], 'en'),
            __('recommendations.no_personalization.title', [], 'en'),
            __('recommendations.missing_preheader.title', [], 'en'),
        ], $quickWins->all());
    }

    // --- Audits that end before they finish ------------------------------------------------------

    public function test_an_audit_stopped_by_a_php_error_is_failed_and_the_next_one_runs(): void
    {
        $this->partialMock(CampaignAdvisorService::class, fn (MockInterface $advisor) => $advisor
            ->shouldReceive('generateRecommendations')->once()->andThrow(new \TypeError('Broken')));

        $audit = app(CampaignAuditorService::class)->runAudit($this->user, CampaignAudit::TYPE_QUICK);

        $this->assertSame(CampaignAudit::STATUS_FAILED, $audit->status);
        $this->assertSame(['error' => 'Broken'], $audit->summary);
        $this->assertNotNull($audit->completed_at);

        $this->app->forgetInstance(CampaignAdvisorService::class);
        $this->startAudit()->assertOk()->assertJsonPath('success', true);
    }

    public function test_an_audit_whose_process_died_stops_blocking_the_account(): void
    {
        $died = $this->runningAudit($this->user, minutesAgo: 16);
        $others = $this->runningAudit(User::factory()->create(), minutesAgo: 16);

        $this->startAudit()->assertOk()->assertJsonPath('success', true);

        $this->assertSame(CampaignAudit::STATUS_FAILED, $died->fresh()->status);
        $this->assertNotNull($died->fresh()->completed_at);
        $this->assertSame(CampaignAudit::STATUS_RUNNING, $others->fresh()->status);
    }

    public function test_an_audit_still_at_work_blocks_a_second_one_of_the_same_account_only(): void
    {
        $running = $this->runningAudit($this->user, minutesAgo: 5);

        $this->startAudit()->assertStatus(400)->assertJsonPath('success', false);
        $this->assertSame(CampaignAudit::STATUS_RUNNING, $running->fresh()->status);

        $this->startAudit(User::factory()->create())->assertOk()->assertJsonPath('success', true);
    }

    // --- Helpers -------------------------------------------------------------------------------

    private function saveSettings(array $settings)
    {
        return $this->actingAs($this->user)
            ->putJson(route('campaign-auditor.advisor.settings.update'), [...self::SETTINGS, ...$settings]);
    }

    private function startAudit(?User $user = null)
    {
        return $this->actingAs($user ?? $this->user)->postJson(route('campaign-auditor.run'), ['type' => 'quick']);
    }

    private function audit(User $user): CampaignAudit
    {
        return app(CampaignAuditorService::class)->runAudit($user->fresh());
    }

    private function auditWithAllAiSteps(): void
    {
        // The AI looks at the subjects only when there are three or more
        $this->messagesWithoutPreheaderAndPersonalization();
        $this->audit($this->user);
    }

    private function messagesWithoutPreheaderAndPersonalization(): void
    {
        Message::factory()->count(3)->create([
            'user_id' => $this->user->id, 'type' => 'broadcast', 'channel' => 'email', 'status' => 'sent',
            'subject' => 'News', 'content' => '<p>Hello</p>', 'preheader' => null,
        ]);
    }

    private function runningAudit(User $user, int $minutesAgo): CampaignAudit
    {
        $this->travel(-$minutesAgo)->minutes();
        $audit = CampaignAudit::create([
            'user_id' => $user->id, 'status' => CampaignAudit::STATUS_RUNNING, 'started_at' => now(),
        ]);
        $this->travelBack();

        return $audit;
    }
}
