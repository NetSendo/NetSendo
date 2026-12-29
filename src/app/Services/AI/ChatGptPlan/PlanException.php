<?php

namespace App\Services\AI\ChatGptPlan;

use App\Models\AiBrainSettings;
use App\Models\User;
use RuntimeException;

/**
 * The ChatGPT plan could not do what was asked. The message is a sentence for the user and never
 * holds a token. It is in the language of the application until speakTo() says whose it is.
 */
abstract class PlanException extends RuntimeException
{
    /** @param  int  $status  the HTTP status, 0 when there was no answer or it is not known */
    public function __construct(public readonly int $status = 0)
    {
        parent::__construct($this->sentence(null, auth()->user()?->timezone));
    }

    /** What happened, as a code. */
    abstract public function reason(): string;

    /** Whether the plan rests after this, so that the same request can be answered by the next provider. */
    abstract public function rests(): bool;

    abstract protected function sentence(?string $language, ?string $timezone): string;

    /**
     * Puts the message into the language and time zone of the user the work belongs to. Somebody
     * signed in to the panel keeps those of the page.
     *
     * @param  ?string  $language  when the text around the message is in a known one
     */
    public function speakTo(User $owner, ?string $language = null): static
    {
        $reader = auth()->user();
        $language ??= $reader !== null
            ? app()->getLocale()
            : AiBrainSettings::getForUser($owner->id)->resolveLanguage($owner);

        $this->message = $this->sentence($language, ($reader ?? $owner)->timezone);

        return $this;
    }
}
