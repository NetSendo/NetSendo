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
            $plan->plan_status === AiIntegration::PLAN_LIMITED => new PlanLimitReached($plan->plan_limited_until),
            default => new PlanSignInRequired,
        };
    }

    /** The plan answered: a limit that was in effect is over. */
    public function working(AiIntegration $plan): void
    {
        $changed = $this->update($plan, fn (Builder $row) => $row->where('plan_status', AiIntegration::PLAN_LIMITED), [
            'plan_status' => AiIntegration::PLAN_CONNECTED,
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

        // Not from sign_in_required: a late answer must not hide that a sign-in is needed
        $changed = $this->update($plan, fn (Builder $row) => $row->where('plan_status', AiIntegration::PLAN_CONNECTED), [
            'plan_status' => AiIntegration::PLAN_LIMITED,
            'plan_limited_until' => $until,
        ]);

        if (! $changed) {
            $this->update($plan, fn (Builder $row) => $row
                ->where('plan_status', AiIntegration::PLAN_LIMITED)
                ->where(fn (Builder $time) => $time
                    ->whereNull('plan_limited_until')
                    ->orWhere('plan_limited_until', '<', $until)), ['plan_limited_until' => $until]);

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

    /** The sign-in is gone: the plan rests until somebody signs in with a code again. */
    public function signInAgain(AiIntegration $plan): void
    {
        $changed = $this->update($plan, fn (Builder $row) => $row->where('plan_status', '!=', AiIntegration::PLAN_SIGN_IN), [
            'plan_status' => AiIntegration::PLAN_SIGN_IN,
            'plan_limited_until' => null,
        ]);

        if ($changed) {
            $this->notify($plan, 'warning', fn (string $locale): array => [
                __('ai.chatgpt_plan.notifications.sign_in_title', [], $locale),
                __('ai.chatgpt_plan.notifications.sign_in_message', [], $locale).' '.$this->successor($locale),
            ]);
        }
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
