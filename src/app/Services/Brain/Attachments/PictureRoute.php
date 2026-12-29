<?php

namespace App\Services\Brain\Attachments;

use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use Illuminate\Support\Facades\Cache;

/**
 * Which models can be asked about pictures, and which of them turned pictures down lately.
 */
class PictureRoute
{
    /**
     * The chosen model, the Brain's stand-in, then the default model of every other provider.
     *
     * @return list<array{0: AiIntegration, 1: ?string}>
     */
    public function candidates(AiIntegration $chosen, ?string $model, AiBrainSettings $settings): array
    {
        $pairs = [[$chosen, $model]];

        if ($standIn = $settings->fallbackAi(null, null)) {
            $pairs[] = $standIn;
        }

        foreach (AiIntegration::usable()->configured()->planFirst()->get() as $integration) {
            $pairs[] = [$integration, null];
        }

        return collect($pairs)->unique(fn (array $pair) => self::key(...$pair))->values()->all();
    }

    public function remember(AiIntegration $integration, ?string $model): void
    {
        Cache::put(
            self::key($integration, $model),
            now()->getTimestamp(),
            now()->addHours((int) config('netsendo.brain_attachments.refusal_memory_hours')),
        );
    }

    /** The pair has just answered a request with pictures, so an earlier refusal was about something else */
    public function forget(AiIntegration $integration, ?string $model): void
    {
        Cache::forget(self::key($integration, $model));
    }

    public function refuses(AiIntegration $integration, ?string $model): bool
    {
        return Cache::has(self::key($integration, $model));
    }

    /** Whether the refusal is old enough to ask once more when nobody else is left */
    public function mayAskAgain(AiIntegration $integration, ?string $model): bool
    {
        $since = (int) Cache::get(self::key($integration, $model));

        return now()->getTimestamp() - $since >= 60 * (int) config('netsendo.brain_attachments.refusal_retry_minutes');
    }

    /** The same for a default model asked by its name and without one */
    public static function key(AiIntegration $integration, ?string $model): string
    {
        // Hashed, because a model name is free text and cache keys are not
        return 'brain_pictures_refused:'.$integration->id.':'.sha1((string) ($model ?: $integration->default_model));
    }
}
