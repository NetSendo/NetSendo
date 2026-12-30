<?php

namespace App\Services\Brain\Attachments;

use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Services\AI\ImagesRefused;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One answer's walk over the models: when one turns the pictures down the next is asked, and
 * when all did, the text is answered alone.
 */
class PictureAnswer
{
    /** @var array{0: AiIntegration, 1: ?string} the pair to ask now */
    private array $current;

    /** @var array{0: AiIntegration, 1: ?string}|null the first pair that turned the pictures down */
    private ?array $refused = null;

    /** @var array{0: AiIntegration, 1: ?string}|null who answers for the chosen pair while its plan rests */
    private ?array $standIn = null;

    /** @var list<array{0: AiIntegration, 1: ?string}> */
    private array $untried = [];

    private bool $dropped = false;

    private bool $nothingReads = false;

    /** A pair the walk came to failed for another reason, so nobody knows whether it reads pictures */
    private bool $broken = false;

    /** What the user's choice said to the pictures before it was asked once more without them */
    private ?Throwable $firstError = null;

    /** @param  array{0: AiIntegration, 1: ?string}  $chosen */
    private function __construct(
        private readonly PictureRoute $route,
        private readonly array $chosen,
        private readonly ConversationFiles $files,
    ) {
        $this->current = $chosen;
    }

    public static function start(
        PictureRoute $route,
        AiIntegration $chosen,
        ?string $model,
        AiBrainSettings $settings,
        ConversationFiles $files,
    ): self {
        $answer = new self($route, [$chosen, $model], $files);

        if ($files->hasImages()) {
            $answer->untried = $route->candidates($chosen, $model, $settings);

            if ($route->refuses($chosen, $model)) {
                $answer->refused = $answer->chosen;
            }

            // With nobody else to ask the chosen one is asked again, because it may have changed: at
            // once when there is no text to answer from, else after a while
            if (! $answer->next() && $files->answerableWithoutImages && ! $route->mayAskAgain($chosen, $model)) {
                $answer->dropPictures();
            }
        }

        return $answer;
    }

    public function integration(): AiIntegration
    {
        return $this->current[0];
    }

    public function model(): ?string
    {
        return $this->current[1];
    }

    /** @return list<array{mime: string, data: string}> empty once the pictures were dropped */
    public function images(): array
    {
        return $this->dropped ? [] : $this->files->images;
    }

    /** The files have pictures, but the answer is asked for without them */
    public function picturesDropped(): bool
    {
        return $this->dropped;
    }

    /** True: call again with integration(), model() and images() */
    public function retryAfter(Throwable $e): bool
    {
        if ($this->images() === []) {
            return false;
        }

        if (ImagesRefused::matches($e)) {
            $this->turnedDown($e, remember: ImagesRefused::lasts($e));
            $this->refused ??= $this->current;
        } elseif ($this->isUsersChoice()) {
            return $this->tryWithoutPictures($e);
        } else {
            // Only the pictures led here: a broken candidate must not take the answer away
            $this->broken = true;
            Log::warning('Brain: a model asked only for the pictures failed and was passed over.', [
                ...$this->currentForLog(),
                'exception' => $e::class,
                'status' => ImagesRefused::status($e),
            ]);
        }

        if ($this->next()) {
            return true;
        }

        if ($this->files->answerableWithoutImages) {
            $this->dropPictures();

            return true;
        }

        $this->nothingReads = ! $this->broken;

        return false;
    }

    /** The user's choice failed for an unclear reason and was asked once more without the pictures */
    public function triedWithoutPictures(): bool
    {
        return $this->firstError !== null;
    }

    /** What to say about a walk that ends with $last: the second try may fail in its own way */
    public function failure(Throwable $last): Throwable
    {
        return $this->firstError ?? $last;
    }

    /** Every model turned the pictures down and there is no text to answer from */
    public function nothingReadsPictures(): bool
    {
        return $this->nothingReads;
    }

    /** The plan rests and its stand-in took over: no refusal, so nothing is said about it here */
    public function follow(AiIntegration $integration, ?string $model): void
    {
        if ($this->same($this->current, $this->chosen)) {
            $this->standIn = [$integration, $model];
        }

        $this->current = [$integration, $model];
        $this->forget($this->current);
    }

    /** The current pair has answered */
    public function answered(): void
    {
        if ($this->images() !== []) {
            $this->route->forget(...$this->current);
        } elseif ($this->firstError) {
            // Only the pictures were missing from the request that worked. A time-out or an outage may
            // have passed by itself, so the next request asks this pair with pictures again.
            $this->turnedDown($this->firstError, remember: ImagesRefused::lasts($this->firstError));
        }
    }

    /** Whether the pair asked now is the chosen one or the stand-in of its plan, not one only the pictures led to */
    public function isUsersChoice(): bool
    {
        return $this->same($this->current, $this->standIn ?? $this->chosen);
    }

    /** @return list<string> sentences in the user's language */
    public function notices(): array
    {
        $notices = $this->files->notices;

        if ($this->firstError) {
            $notices[] = __('brain.attachments.notice_chosen_without_pictures', ['from' => $this->modelName($this->current)]);
        } elseif ($this->dropped) {
            $notices[] = __('brain.attachments.notice_no_pictures');
        } elseif ($this->refused && ! $this->nothingReads && ! $this->same($this->current, $this->chosen)) {
            $notices[] = __('brain.attachments.notice_switched', [
                'from' => $this->modelName($this->refused),
                'to' => $this->modelName($this->current),
                'provider' => $this->current[0]->name,
            ]);
        }

        return $notices;
    }

    /** Moves to the next pair that is not known to turn pictures down */
    private function next(): bool
    {
        while ($pair = array_shift($this->untried)) {
            if (! $this->route->refuses(...$pair)) {
                $this->current = $pair;

                return true;
            }
        }

        return false;
    }

    /**
     * Some servers answer pictures with 404 or 500, and the pictures stay in the conversation: without
     * this every later message would fail the same way.
     */
    private function tryWithoutPictures(Throwable $e): bool
    {
        if (! $this->files->answerableWithoutImages || ! ImagesRefused::possible($e)) {
            return false;
        }

        $this->firstError = $e;
        $this->dropped = true;

        return true;
    }

    /** The current pair did not take the pictures. The error text was cleaned by the provider. */
    private function turnedDown(Throwable $e, bool $remember): void
    {
        if ($remember) {
            $this->route->remember(...$this->current);
        }

        Log::warning('Brain: a model turned the pictures down.', [
            ...$this->currentForLog(),
            'status' => ImagesRefused::status($e),
            'error' => mb_substr($e->getMessage(), 0, 200),
            'remembered' => $remember,
            'second_try' => $this->firstError !== null,
        ]);
    }

    /** @return array{integration_id: int, model: string} */
    private function currentForLog(): array
    {
        return ['integration_id' => $this->current[0]->id, 'model' => $this->modelName($this->current)];
    }

    private function dropPictures(): void
    {
        $this->dropped = true;
        $this->current = $this->standIn ?? $this->chosen;
    }

    private function forget(array $asked): void
    {
        $this->untried = array_values(array_filter($this->untried, fn (array $pair) => ! $this->same($pair, $asked)));
    }

    private function same(array $one, array $other): bool
    {
        return PictureRoute::key(...$one) === PictureRoute::key(...$other);
    }

    private function modelName(array $pair): string
    {
        [$integration, $model] = $pair;

        return $integration->usageModel($model ?: $integration->default_model) ?? $integration->name;
    }
}
