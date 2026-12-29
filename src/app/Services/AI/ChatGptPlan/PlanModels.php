<?php

namespace App\Services\AI\ChatGptPlan;

use App\Models\AiIntegration;
use Illuminate\Support\Facades\DB;

/** Keeps the stored model list of the ChatGPT plan in step with what the account offers. */
final class PlanModels
{
    public function __construct(private readonly PlanClient $client)
    {
    }

    /**
     * Replaces the listed models with those of the account. When they cannot be had, the stored
     * ones stay as they are, and only a plan without any gets the configured ones. Models the
     * user added stay, and so does a default model that is still there; otherwise the first of
     * the list becomes the default.
     */
    public function sync(AiIntegration $plan): void
    {
        $listed = $this->client->models($plan);

        if ($listed === [] && $plan->models()->where('is_custom', false)->doesntExist()) {
            $listed = AiIntegration::getDefaultModels(AiIntegration::CHATGPT_PLAN);
        }

        if ($listed === []) {
            return;
        }

        DB::transaction(function () use ($plan, $listed) {
            $plan->models()->where('is_custom', false)->delete();
            $own = $plan->models()->pluck('model_id')->all();

            foreach ($listed as $model) {
                // A model can be there once, and the user's own entry stays
                if (! in_array($model['model_id'], $own, true)) {
                    $plan->models()->create([...$model, 'is_custom' => false]);
                }
            }

            if (! in_array($plan->default_model, [...$own, ...array_column($listed, 'model_id')], true)) {
                $plan->update(['default_model' => $listed[0]['model_id']]);
            }
        });

        $plan->unsetRelation('models');
    }
}
