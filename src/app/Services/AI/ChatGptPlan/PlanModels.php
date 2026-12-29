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
     * Replaces the listed models with those of the account. When they cannot be had, everything
     * stays as it is. Models the user added stay, and so does a default model that is still
     * there; otherwise the first of the list becomes the default.
     *
     * @return bool whether the account's list was read
     */
    public function sync(AiIntegration $plan): bool
    {
        $listed = $this->client->models($plan);

        if ($listed === []) {
            return false;
        }

        DB::transaction(function () use ($plan, $listed) {
            $plan->models()->where('is_custom', false)->delete();
            $there = $plan->models()->pluck('model_id')->map($this->key(...))->all();

            foreach ($listed as $model) {
                // A model can be there once, and the user's own entry stays
                if (! in_array($key = $this->key($model['model_id']), $there, true)) {
                    // Not create(): the database may see two names as one where key() does not
                    $plan->models()->createOrFirst(
                        ['model_id' => $model['model_id']],
                        ['display_name' => $model['display_name'], 'is_custom' => false],
                    );
                    $there[] = $key;
                }
            }

            if (! in_array($this->key((string) $plan->default_model), $there, true)) {
                $plan->update(['default_model' => $listed[0]['model_id']]);
            }
        });

        $plan->unsetRelation('models');

        return true;
    }

    /** A model name as the unique index compares it: without regard to case and outer spaces. */
    private function key(string $model): string
    {
        return mb_strtolower(trim($model));
    }
}
