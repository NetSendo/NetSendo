<?php

namespace Tests\Feature;

use App\Models\AiIntegration;
use App\Models\AutomationRule;
use App\Models\CampaignAudit;
use App\Models\CampaignRecommendation;
use App\Models\ContactList;
use App\Models\Message;
use App\Models\User;
use App\Services\CampaignAuditorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * The advisor's growth recommendations, from the prompt to the audit page. The AI provider is
 * real, only its HTTP answer is faked.
 */
class CampaignAdvisorGrowthRecommendationsTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;

    private const REFERRALS = [
        'title' => 'Launch a referral program',
        'description' => 'Your readers can bring you new ones.',
        'expected_impact' => 6.5,
        'effort_level' => 'high',
        'priority' => 7,
        'category' => 'revenue',
        'action_steps' => ['Pick a reward', 'Add the link to the footer'],
    ];

    private const WELCOME = [
        'title' => 'Build a welcome series',
        'description' => 'New contacts read the most in their first week.',
        'expected_impact' => 5.0,
        'effort_level' => 'medium',
        'priority' => 6,
        'category' => 'automation',
        'action_steps' => ['Write three mails'],
    ];

    private User $user;

    private string $answer = '[]';

    private int $status = 200;

    /** @var list<string> the prompts the AI was given */
    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->activateGold();
        $this->user = User::factory()->create();
        AiIntegration::create([
            'provider' => 'openai', 'name' => 'OpenAI', 'api_key' => 'sk-test',
            'default_model' => 'gpt-4o-mini', 'is_active' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.openai.com/*' => function (Request $request) {
                $prompt = $request->data()['messages'][0]['content'];
                $this->prompts[] = $prompt;

                // The summary of the audit is another call to the same AI
                return str_contains($prompt, 'growth-focused recommendations')
                    ? Http::response(['choices' => [['message' => ['content' => $this->answer]]]], $this->status)
                    : Http::response(['choices' => [['message' => ['content' => 'Summary']]]]);
            },
            'api.nbp.pl/*' => Http::response([]),
        ]);

        // The page sorts issues with MySQL's FIELD()
        if (DB::getDriverName() === 'sqlite') {
            $pdo = DB::connection()->getPdo();
            $field = fn ($value, ...$list) => (int) array_search($value, [null, ...$list], true);
            method_exists($pdo, 'createFunction')
                ? $pdo->createFunction('FIELD', $field)
                : $pdo->sqliteCreateFunction('FIELD', $field);
        }
    }

    public function test_growth_recommendations_are_saved_and_shown_on_the_audit_page(): void
    {
        $this->answer = json_encode([self::REFERRALS, self::WELCOME]);

        $this->actingAs($this->user)
            ->postJson(route('campaign-auditor.run'), ['type' => 'full'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['title' => 'Launch a referral program', 'type' => 'growth']);

        $saved = CampaignRecommendation::growth()->orderByDesc('priority')->get();
        $this->assertSame(['Launch a referral program', 'Build a welcome series'], $saved->pluck('title')->all());
        $this->assertSame('6.50', $saved[0]->expected_impact);
        $this->assertSame('high', $saved[0]->effort_level);
        $this->assertSame('revenue', $saved[0]->category);
        $this->assertSame(['Pick a reward', 'Add the link to the footer'], $saved[0]->action_steps);

        $this->actingAs($this->user)
            ->get(route('campaign-auditor.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('CampaignAuditor/Index')
                ->where('latestAudit.recommendations', fn ($shown) => collect($shown)
                    ->where('type', 'growth')->pluck('title')->all() === ['Launch a referral program', 'Build a welcome series']));
    }

    public function test_the_prompt_describes_only_the_account_of_the_audit(): void
    {
        ContactList::factory()->count(2)->create(['user_id' => $this->user->id]);
        AutomationRule::factory()->count(3)->create(['user_id' => $this->user->id]);
        $other = User::factory()->create();
        ContactList::factory()->create(['user_id' => $other->id]);
        AutomationRule::factory()->create(['user_id' => $other->id]);
        Message::factory()->create(['user_id' => $other->id, 'channel' => 'sms']);

        $this->audit($this->user);
        $this->audit($other);

        [$mine, $theirs] = $this->growthPrompts();
        $this->assertStringContainsString("- Contact lists: 2\n- Automations: 3\n- Uses SMS: no\n", $mine);
        $this->assertStringContainsString("- Contact lists: 1\n- Automations: 1\n- Uses SMS: yes\n", $theirs);
    }

    public function test_another_account_does_not_see_the_recommendations(): void
    {
        $this->answer = json_encode([self::REFERRALS]);
        $audit = $this->audit($this->user);
        $other = User::factory()->create();

        $this->assertCount(1, $audit->recommendations->where('type', 'growth'));
        $this->actingAs($other)->get(route('campaign-auditor.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('latestAudit', null));
        $this->actingAs($other)->getJson(route('campaign-auditor.recommendations', $audit))->assertForbidden();
    }

    public function test_an_ai_error_leaves_the_other_recommendations(): void
    {
        $this->status = 500;

        $this->assertOnlyTheOtherRecommendationsAreSaved($this->audit($this->user));
    }

    /** @return array<string, array{string}> */
    public static function unusableAnswers(): array
    {
        return [
            'no JSON' => ['I cannot help with that.'],
            'an empty answer' => [''],
            'an answer cut off by the length limit' => ['[{"title": "Launch a referral program", "action_steps": ["Pick a reward"], "descr'],
            'a list of texts' => ['["Launch a referral program", "Build a welcome series"]'],
            'a recommendation without a description' => ['[{"title": "Launch a referral program"}]'],
            'a title that is not a text' => ['[{"title": ["Launch"], "description": "Your readers can bring you new ones."}]'],
        ];
    }

    #[DataProvider('unusableAnswers')]
    public function test_an_unusable_ai_answer_leaves_the_other_recommendations(string $answer): void
    {
        $this->answer = $answer;

        $this->assertOnlyTheOtherRecommendationsAreSaved($this->audit($this->user));
    }

    /** @return array<string, array{string}> */
    public static function answerShapes(): array
    {
        $one = json_encode(self::REFERRALS);

        return [
            'a code fence' => ["```json\n[{$one}]\n```"],
            'a sentence around it' => ["Here is my advice:\n[{$one}]\nGood luck!"],
            'a single recommendation without the list' => [$one],
            'the list inside an object' => ["{\"recommendations\": [{$one}]}"],
        ];
    }

    #[DataProvider('answerShapes')]
    public function test_a_recommendation_is_read_from_every_shape_models_answer_in(string $answer): void
    {
        $this->answer = $answer;

        $growth = $this->audit($this->user)->recommendations->where('type', 'growth');

        $this->assertSame(['Launch a referral program'], $growth->pluck('title')->values()->all());
        $this->assertSame(['Pick a reward', 'Add the link to the footer'], $growth->first()->action_steps);
    }

    public function test_a_broken_recommendation_does_not_take_the_good_one_with_it(): void
    {
        $this->answer = json_encode([['title' => 'No description'], self::WELCOME]);

        $growth = $this->audit($this->user)->recommendations->where('type', 'growth');

        $this->assertSame(['Build a welcome series'], $growth->pluck('title')->values()->all());
    }

    /**
     * MySQL refuses a value that does not fit its column, and the refusal would stop the saving
     * of the recommendations that come after it.
     */
    public function test_values_outside_the_advisors_scales_are_brought_into_them(): void
    {
        $this->answer = json_encode([
            [
                'title' => str_repeat('ą', 300),
                'description' => 'Your readers can bring you new ones.',
                'expected_impact' => '1500%',
                'effort_level' => 'Medium-to-high',
                'priority' => 400,
                'category' => 'revenue|content|automation|segmentation',
                'action_steps' => 'Pick a reward',
            ],
            [
                'title' => 'Build a welcome series',
                'description' => 'New contacts read the most in their first week.',
                'expected_impact' => 'significant',
                'effort_level' => 'High',
                'priority' => 'urgent',
                'category' => 'Automation',
                'action_steps' => ['Write three mails', ['nested'], 2],
            ],
        ]);

        [$first, $second] = $this->audit($this->user)->recommendations
            ->where('type', 'growth')->sortByDesc('priority')->values()->all();

        $this->assertSame(255, mb_strlen($first->title));
        $this->assertSame('10.00', $first->expected_impact);
        $this->assertSame('medium', $first->effort_level);
        $this->assertSame(10, $first->priority);
        $this->assertNull($first->category);
        $this->assertSame(['Pick a reward'], $first->action_steps);

        $this->assertSame('5.00', $second->expected_impact);
        $this->assertSame('high', $second->effort_level);
        $this->assertSame(5, $second->priority);
        $this->assertSame('automation', $second->category);
        $this->assertSame(['Write three mails', '2'], $second->action_steps);
    }

    private function audit(User $user): CampaignAudit
    {
        return app(CampaignAuditorService::class)->runAudit($user);
    }

    /** @return list<string> */
    private function growthPrompts(): array
    {
        return array_values(array_filter($this->prompts, fn ($prompt) => str_contains($prompt, 'growth-focused recommendations')));
    }

    /** An account without automations gets the rule-based advice to set them up. */
    private function assertOnlyTheOtherRecommendationsAreSaved(CampaignAudit $audit): void
    {
        $this->assertCount(1, $this->growthPrompts());
        $this->assertSame(CampaignAudit::STATUS_COMPLETED, $audit->status);
        $this->assertSame(
            [__('recommendations.no_automation.title', [], 'en')],
            $audit->recommendations->pluck('title')->all(),
        );
    }
}
