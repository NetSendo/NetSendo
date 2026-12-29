<?php

namespace App\Services\Brain\Attachments;

use App\Models\AiBrainSettings;
use App\Services\AI\AiService;
use App\Services\AI\ChatGptPlan\PlanException;
use Closure;
use Exception;

/** Asks the models PictureAnswer names, one after another, until one of them answers. */
final class PictureWalk
{
    /** The stand-in of a resting plan is asked for once */
    private bool $stoodIn = false;

    public function __construct(
        private readonly AiService $aiService,
        private readonly AiBrainSettings $settings,
        private readonly PictureAnswer $answer,
    ) {}

    /**
     * A whole answer, or null when every model turned the pictures down and there is no text to
     * answer from.
     *
     * @param  Closure(): string  $prompt  read for each model, because the pictures may be dropped on the way
     * @param  array<string, mixed>  $options  without the pictures
     * @return array{text: string, tokens_input: int, tokens_output: int, cut: bool, model: string}|null
     *
     * @throws Exception the error of the last model asked, or the first one of a model asked twice
     */
    public function ask(Closure $prompt, array $options): ?array
    {
        while (true) {
            [$integration, $model] = [$this->answer->integration(), $this->answer->model()];

            try {
                // The provider itself: AiService would replace a resting plan without a word, and
                // a refusal of the pictures by the other one would be put down to the plan
                $result = $this->aiService->getProvider($integration)->generateTextWithUsage(
                    $prompt(),
                    $model,
                    [...$options, 'images' => $this->answer->images()],
                );
            } catch (Exception $e) {
                if ($this->asksAgain($e)) {
                    continue;
                }

                if ($this->answer->nothingReadsPictures()) {
                    return null;
                }

                throw $this->answer->failure($e);
            }

            $this->answer->answered();

            return [
                'text' => $result['text'],
                'tokens_input' => $result['tokens_input'] ?? 0,
                'tokens_output' => $result['tokens_output'] ?? 0,
                'cut' => $result['cut'] ?? false,
                // A provider may have used another model, or name it differently in usage records
                'model' => $result['model']
                    ?? $integration->usageModel($model ?: ($integration->default_model ?: null))
                    ?? 'unknown',
            ];
        }
    }

    /**
     * Whether a request that failed is made again, now with the pair and the pictures the answer
     * names: after a refusal of the pictures, after any error of a model only the pictures led to,
     * once without the pictures after an unclear error of the user's choice, and once for a plan
     * that rests.
     */
    public function asksAgain(Exception $e): bool
    {
        if ($this->answer->retryAfter($e)) {
            return true;
        }

        // The second try was the last one: the first error is what there is to say
        if ($this->answer->triedWithoutPictures()) {
            return false;
        }

        // A plan only the pictures led to gets no stand-in: that could be the model that refused them
        if ($this->stoodIn || ! $this->answer->isUsersChoice() || ! $e instanceof PlanException
            || ! $next = $this->aiService->standIn($e, $this->settings)) {
            return false;
        }

        $this->answer->follow(...$next);

        return $this->stoodIn = true;
    }
}
