<?php

namespace Tests\Feature\Brain;

use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Services\Brain\Agents\SegmentationAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The segmentation agent counts and lists the tags of the account it works for, on an
 * installation with more than one account as well.
 */
class SegmentationAgentTagScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** Prompts sent to the fake AI provider, in order. */
    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $other = User::factory()->create();

        $integration = AiIntegration::create([
            'provider' => 'anthropic', 'name' => 'Anthropic', 'api_key' => 'a-test',
            'default_model' => 'claude-sonnet-4-5', 'is_active' => true,
        ]);
        AiBrainSettings::getForUser($this->user->id)->update([
            'preferred_integration_id' => $integration->id,
            'preferred_model' => 'claude-sonnet-4-5',
        ]);

        Http::fake([
            'api.anthropic.com/*' => function (Request $request) {
                $this->prompts[] = $request['messages'][0]['content'] ?? '';

                return Http::response([
                    'content' => [['type' => 'text', 'text' => 'Segment advice']],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                ]);
            },
        ]);

        $vip = Tag::create(['name' => 'own-vip', 'user_id' => $this->user->id]);
        Tag::create(['name' => 'own-newsletter', 'user_id' => $this->user->id]);
        $reader = Subscriber::create([
            'user_id' => $this->user->id, 'email' => 'reader@example.com', 'status' => 'active', 'is_active_global' => true,
        ]);
        $reader->tags()->attach($vip->id);

        $foreign = Tag::create(['name' => 'other-account-wholesale', 'user_id' => $other->id]);
        Tag::create(['name' => 'other-account-leads', 'user_id' => $other->id]);
        Tag::create(['name' => 'other-account-partners', 'user_id' => $other->id]);
        $stranger = Subscriber::create([
            'user_id' => $other->id, 'email' => 'stranger@example.com', 'status' => 'active', 'is_active_global' => true,
        ]);
        $stranger->tags()->attach($foreign->id);
    }

    private function agent(): SegmentationAgent
    {
        return app(SegmentationAgent::class);
    }

    /** Run one step of the segmentation agent and return what it reports. */
    private function runStep(string $actionType, array $config = []): string
    {
        $plan = AiActionPlan::create([
            'user_id' => $this->user->id,
            'agent_type' => 'segmentation',
            'intent' => 'segmentation',
            'title' => 'Tags',
            'plan_data' => ['steps' => []],
            'work_mode' => 'autonomous',
            'status' => 'approved',
            'total_steps' => 1,
        ]);
        AiActionPlanStep::create([
            'ai_action_plan_id' => $plan->id,
            'step_order' => 1,
            'action_type' => $actionType,
            'title' => 'Step',
            'config' => $config,
        ]);

        return $this->agent()->execute($plan, $this->user)['message'];
    }

    public function test_advice_counts_the_tags_of_the_account(): void
    {
        $this->agent()->advise(['intent' => 'How should I segment my list?'], $this->user);

        $this->assertCount(1, $this->prompts);
        $this->assertStringContainsString('- Tags: 2,', $this->prompts[0]);
    }

    public function test_the_tag_distribution_lists_the_tags_of_the_account(): void
    {
        $message = $this->runStep('analyze_tag_distribution');

        $this->assertStringContainsString('**own-vip**: 1', $message);
        $this->assertStringContainsString('**own-newsletter**: 0', $message);
        $this->assertStringNotContainsString('other-account', $message);
    }

    public function test_segment_suggestions_are_based_on_the_tags_of_the_account(): void
    {
        $this->runStep('suggest_segments');

        $this->assertCount(1, $this->prompts);
        $this->assertStringContainsString('Existing tags: own-vip: 1, own-newsletter: 0', $this->prompts[0]);
        $this->assertStringNotContainsString('other-account', $this->prompts[0]);
    }
}
