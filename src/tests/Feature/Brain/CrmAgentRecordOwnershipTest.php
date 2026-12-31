<?php

namespace Tests\Feature\Brain;

use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\CrmCompany;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmPipeline;
use App\Models\CrmStage;
use App\Models\CrmTask;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\Agents\CrmAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A deal or a task the CRM agent creates is linked only to records of the account it works
 * for: the contact, company and deal named in a plan step are looked up in that account.
 */
class CrmAgentRecordOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->other = User::factory()->create();

        $this->pipelineFor($this->user);
    }

    private function pipelineFor(User $owner): CrmStage
    {
        $pipeline = CrmPipeline::create(['user_id' => $owner->id, 'name' => 'Sales', 'is_default' => true]);

        return CrmStage::create(['crm_pipeline_id' => $pipeline->id, 'name' => 'New', 'order' => 1]);
    }

    private function contactOf(User $owner): CrmContact
    {
        $subscriber = Subscriber::create([
            'user_id' => $owner->id, 'email' => "contact-{$owner->id}@example.com",
            'status' => 'active', 'is_active_global' => true,
        ]);

        return CrmContact::createFromSubscriber($subscriber);
    }

    private function companyOf(User $owner): CrmCompany
    {
        return CrmCompany::create(['user_id' => $owner->id, 'name' => "Company of {$owner->id}"]);
    }

    private function dealOf(User $owner): CrmDeal
    {
        $stage = $owner->is($this->user)
            ? CrmStage::whereHas('pipeline', fn ($pipeline) => $pipeline->where('user_id', $owner->id))->firstOrFail()
            : $this->pipelineFor($owner);

        return CrmDeal::create([
            'user_id' => $owner->id, 'owner_id' => $owner->id, 'crm_pipeline_id' => $stage->crm_pipeline_id,
            'crm_stage_id' => $stage->id, 'name' => "Deal of {$owner->id}", 'value' => 100, 'currency' => 'PLN', 'status' => 'open',
        ]);
    }

    /** Run one step of the CRM agent and return the step as it was left. */
    private function runStep(string $actionType, array $config): AiActionPlanStep
    {
        $plan = AiActionPlan::create([
            'user_id' => $this->user->id,
            'agent_type' => 'crm',
            'intent' => 'crm',
            'title' => 'CRM work',
            'plan_data' => ['steps' => []],
            'work_mode' => 'autonomous',
            'status' => 'approved',
            'total_steps' => 1,
        ]);
        $step = AiActionPlanStep::create([
            'ai_action_plan_id' => $plan->id,
            'step_order' => 1,
            'action_type' => $actionType,
            'title' => 'Step',
            'config' => $config,
        ]);

        app(CrmAgent::class)->execute($plan, $this->user);

        return $step->fresh();
    }

    public function test_a_deal_is_linked_to_the_accounts_own_contact_and_company(): void
    {
        $contact = $this->contactOf($this->user);
        $company = $this->companyOf($this->user);

        $step = $this->runStep('create_deal', ['name' => 'Annual plan', 'contact_id' => $contact->id, 'company_id' => $company->id]);

        $this->assertSame('completed', $step->status, (string) $step->error_message);
        $deal = CrmDeal::findOrFail($step->result['deal_id']);
        $this->assertSame($this->user->id, $deal->user_id);
        $this->assertSame($contact->id, $deal->crm_contact_id);
        $this->assertSame($company->id, $deal->crm_company_id);
    }

    public function test_a_deal_is_not_linked_to_a_contact_or_company_of_another_account(): void
    {
        $contact = $this->contactOf($this->other);
        $company = $this->companyOf($this->other);

        $step = $this->runStep('create_deal', ['name' => 'Annual plan', 'contact_id' => $contact->id, 'company_id' => $company->id]);

        $this->assertSame('completed', $step->status, (string) $step->error_message);
        $deal = CrmDeal::findOrFail($step->result['deal_id']);
        $this->assertSame('Annual plan', $deal->name);
        $this->assertNull($deal->crm_contact_id);
        $this->assertNull($deal->crm_company_id);
    }

    public function test_a_deal_is_created_without_a_contact_that_does_not_exist(): void
    {
        $step = $this->runStep('create_deal', ['name' => 'Annual plan', 'contact_id' => 987654, 'company_id' => 987654]);

        $this->assertSame('completed', $step->status, (string) $step->error_message);
        $deal = CrmDeal::findOrFail($step->result['deal_id']);
        $this->assertNull($deal->crm_contact_id);
        $this->assertNull($deal->crm_company_id);
    }

    public function test_a_task_is_linked_to_the_accounts_own_contact_and_deal(): void
    {
        $contact = $this->contactOf($this->user);
        $deal = $this->dealOf($this->user);

        $step = $this->runStep('create_task', ['title' => 'Call back', 'contact_id' => $contact->id, 'deal_id' => $deal->id]);

        $this->assertSame('completed', $step->status, (string) $step->error_message);
        $task = CrmTask::findOrFail($step->result['task_id']);
        $this->assertSame($contact->id, $task->crm_contact_id);
        $this->assertSame($deal->id, $task->crm_deal_id);
    }

    public function test_a_task_is_not_linked_to_a_contact_or_deal_of_another_account(): void
    {
        $contact = $this->contactOf($this->other);
        $deal = $this->dealOf($this->other);

        $step = $this->runStep('create_task', ['title' => 'Call back', 'contact_id' => $contact->id, 'deal_id' => $deal->id]);

        $this->assertSame('completed', $step->status, (string) $step->error_message);
        $task = CrmTask::findOrFail($step->result['task_id']);
        $this->assertSame('Call back', $task->title);
        $this->assertNull($task->crm_contact_id);
        $this->assertNull($task->crm_deal_id);
    }
}
