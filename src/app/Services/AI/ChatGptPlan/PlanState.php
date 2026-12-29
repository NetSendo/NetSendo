<?php

namespace App\Services\AI\ChatGptPlan;

use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\NotificationService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Changes the state of the ChatGPT plan and tells people about it in the panel. The state
 * changes with a conditional update, so of many calls that learn the same thing at the same
 * time only one notifies.
 */
final class PlanState
{
    private const URL = '/settings/ai-integrations';

    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /**
     * Why the connected plan does not answer now, as the sentence for the user. Null when it works
     * and when it is not meant to: none connected, the installation's switch or the row turned off.
     */
    public static function obstacle(): ?PlanException
    {
        $plan = AiIntegration::chatGptPlanEnabled() ? AiIntegration::chatGptPlan() : null;

        return match (true) {
            ! $plan?->is_active, $plan->planWorks() => null,
            $plan->plan_reason !== null => new PlanRefused($plan->plan_reason),
            $plan->plan_status === AiIntegration::PLAN_LIMITED => new PlanLimitReached($plan->plan_limited_until),
            default => new PlanSignInRequired,
        };
    }

    /** The plan answered: a limit, or whatever else kept it waiting, is over. */
    public function working(AiIntegration $plan): void
    {
        $changed = $this->update($plan, fn (Builder $row) => $row->where('plan_status', AiIntegration::PLAN_LIMITED), [
            'plan_status' => AiIntegration::PLAN_CONNECTED,
            'plan_reason' => null,
            'plan_limited_until' => null,
        ]);

        if ($changed) {
            $this->notify($plan, 'info', fn (string $locale): array => [
                __('ai.chatgpt_plan.notifications.working_title', [], $locale),
                __('ai.chatgpt_plan.notifications.working_message', [], $locale),
            ]);
        }
    }

    /** The usage limit is used up. Without a time (or with one already gone) it is tried again in a while. */
    public function limited(AiIntegration $plan, ?CarbonInterface $until): void
    {
        $known = $until !== null && $until->isFuture();
        // A query stores the time as it is written, so it has to be in the application's time zone
        $until = $known
            ? Carbon::instance($until)->setTimezone(config('app.timezone'))
            : now()->addMinutes((int) config('netsendo.ai.chatgpt_plan.limit_retry_minutes'));

        if (! $this->wait($plan, $until, null)) {
            return;
        }

        $this->notify($plan, 'warning', fn (string $locale, User $user): array => [
            __('ai.chatgpt_plan.notifications.limited_title', [], $locale),
            ($known
                ? __('ai.chatgpt_plan.notifications.limited_until_message', [
                    'time' => $until->copy()->setTimezone($user->timezone ?? config('app.timezone'))->format('Y-m-d H:i T'),
                ], $locale)
                : __('ai.chatgpt_plan.notifications.limited_message', [], $locale)).' '.$this->successor($locale),
        ]);
    }

    /** OpenAI does not accept connections from this server: the plan is tried again in a while. */
    public function blocked(AiIntegration $plan): void
    {
        $until = now()->addMinutes((int) config('netsendo.ai.chatgpt_plan.limit_retry_minutes'));

        if ($this->wait($plan, $until, AiIntegration::PLAN_BLOCKED)) {
            $this->warn($plan, 'blocked');
        }
    }

    /** The account has no such access: the plan rests until somebody signs in with another one. */
    public function notIncluded(AiIntegration $plan): void
    {
        if ($this->needSignIn($plan, AiIntegration::PLAN_NOT_INCLUDED)) {
            $this->warn($plan, 'not_included');
        }
    }

    /** The sign-in is gone: the plan rests until somebody signs in with a code again. */
    public function signInAgain(AiIntegration $plan): void
    {
        if ($this->needSignIn($plan, null)) {
            $this->warn($plan, 'sign_in');
        }
    }

    /**
     * The plan waits until a time. While it waits for one reason already, another one only makes
     * the wait longer; when it was tried again after its wait, the new reason counts.
     *
     * @return bool whether people should hear about it
     */
    private function wait(AiIntegration $plan, CarbonInterface $until, ?string $reason): bool
    {
        // Not from sign_in_required: a late answer must not hide that a sign-in is needed
        $changed = $this->update($plan, fn (Builder $row) => $row->where(fn (Builder $state) => $state
            ->where('plan_status', AiIntegration::PLAN_CONNECTED)
            ->orWhere(fn (Builder $tried) => $tried
                ->where('plan_status', AiIntegration::PLAN_LIMITED)
                ->where('plan_limited_until', '<=', now())
                ->where(fn (Builder $other) => $reason === null
                    ? $other->whereNotNull('plan_reason')
                    : $other->whereNull('plan_reason')->orWhere('plan_reason', '!=', $reason)))), [
                        'plan_status' => AiIntegration::PLAN_LIMITED,
                        'plan_reason' => $reason,
                        'plan_limited_until' => $until,
                    ]);

        if (! $changed) {
            $this->update($plan, fn (Builder $row) => $row
                ->where('plan_status', AiIntegration::PLAN_LIMITED)
                ->where(fn (Builder $time) => $time
                    ->whereNull('plan_limited_until')
                    ->orWhere('plan_limited_until', '<', $until)), ['plan_limited_until' => $until]);
        }

        return $changed;
    }

    /** @return bool whether people should hear about it */
    private function needSignIn(AiIntegration $plan, ?string $reason): bool
    {
        return $this->update($plan, fn (Builder $row) => $row->where('plan_status', '!=', AiIntegration::PLAN_SIGN_IN), [
            'plan_status' => AiIntegration::PLAN_SIGN_IN,
            'plan_reason' => $reason,
            'plan_limited_until' => null,
        ]);
    }

    /** Tells what happened and who works for Brain instead. */
    private function warn(AiIntegration $plan, string $text): void
    {
        $this->notify($plan, 'warning', fn (string $locale): array => [
            __("ai.chatgpt_plan.notifications.{$text}_title", [], $locale),
            __("ai.chatgpt_plan.notifications.{$text}_message", [], $locale).' '.$this->successor($locale),
        ]);
    }

    /**
     * @param  callable(Builder): Builder  $from  the rows the change applies to
     * @return bool whether this call changed the row
     */
    private function update(AiIntegration $plan, callable $from, array $values): bool
    {
        if ($from(AiIntegration::whereKey($plan->id))->update($values) === 0) {
            return false;
        }

        $plan->refresh();

        return true;
    }

    /** Who works for Brain now, asked after the state has changed. */
    private function successor(string $locale): string
    {
        $next = app(AiService::class)->getDefaultIntegration();

        return $next === null
            ? __('ai.chatgpt_plan.notifications.nobody_takes_over', [], $locale)
            : __('ai.chatgpt_plan.notifications.taken_over_by', ['name' => $next->name], $locale);
    }

    /**
     * Tells the person who connected the plan or, when that account is gone, every administrator.
     *
     * @param  'info'|'warning'  $type
     * @param  callable(string, User): array{string, string}  $text  the title and the message in a language
     */
    private function notify(AiIntegration $plan, string $type, callable $text): void
    {
        $users = $plan->connected_by !== null ? User::whereKey($plan->connected_by)->get() : collect();

        if ($users->isEmpty()) {
            $users = User::whereNull('admin_user_id')->get();
        }

        foreach ($users as $user) {
            [$title, $message] = $text(AiBrainSettings::getForUser($user->id)->resolveLanguage($user), $user);

            $this->notifications->{$type}($user->id, $title, $message, self::URL);
        }
    }
}
