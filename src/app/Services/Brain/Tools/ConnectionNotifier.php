<?php

namespace App\Services\Brain\Tools;

use App\Models\AiBrainSettings;
use App\Models\BrainConnection;
use App\Services\Brain\Telegram\TelegramBotService;
use App\Services\Brain\Tools\Data\SyncReport;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells the account owner, in the panel and on Telegram, that a connection needs attention.
 * The names of connections and tools come from a remote server: they are sent as plain text.
 */
final class ConnectionNotifier
{
    private const URL = '/brain/tools';

    private const MAX_NAMES = 10;

    /** The longest message Telegram takes. */
    private const MAX_TELEGRAM_CHARS = 4096;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly TelegramBotService $telegram,
    ) {
    }

    public function needsLogin(BrainConnection $c): void
    {
        $this->send($c, fn (string $locale): array => [
            __('brain.tools.notifications.needs_login_title', [], $locale),
            __('brain.tools.notifications.needs_login_message', ['name' => $this->oneLine($c->name)], $locale),
        ]);
    }

    public function unreachable(BrainConnection $c): void
    {
        $this->send($c, fn (string $locale): array => [
            __('brain.tools.notifications.unreachable_title', [], $locale),
            __('brain.tools.notifications.unreachable_message', ['name' => $this->oneLine($c->name)], $locale),
        ]);
    }

    public function toolsChanged(BrainConnection $c, SyncReport $report): void
    {
        $this->send($c, function (string $locale) use ($c, $report): array {
            $lines = [__('brain.tools.notifications.tools_changed_message', ['name' => $this->oneLine($c->name)], $locale)];

            if ($report->changed !== []) {
                $lines[] = __('brain.tools.notifications.changed_tools', ['tools' => $this->names($report->changed, $locale)], $locale);
            }

            if ($report->switchedOff !== []) {
                $lines[] = __('brain.tools.notifications.switched_off_tools', ['tools' => $this->names($report->switchedOff, $locale)], $locale);
            }

            return [__('brain.tools.notifications.tools_changed_title', [], $locale), implode("\n", $lines)];
        });
    }

    /** @param  callable(string): array{string, string}  $text  the title and the message in a language */
    private function send(BrainConnection $c, callable $text): void
    {
        $settings = AiBrainSettings::getForUser($c->user_id);
        [$title, $message] = $text($settings->resolveLanguage($c->user));

        $this->notifications->warning($c->user_id, $title, $message, self::URL);

        if (! $settings->isTelegramConnected()) {
            return;
        }

        try {
            $this->telegram->sendMessage(
                $settings->telegram_chat_id,
                Str::limit("{$title}\n\n{$message}", self::MAX_TELEGRAM_CHARS - 3),
                parseMode: null,
            );
        } catch (Throwable $e) {
            // Its message may hold the address of the request, and with it the bot's token.
            Log::warning('Brain tools: a Telegram notification was not sent.', [
                'connection_id' => $c->id,
                'problem' => $e::class,
            ]);
        }
    }

    /** @param  list<string>  $names */
    private function names(array $names, string $locale): string
    {
        $listed = implode(', ', array_map($this->oneLine(...), array_slice($names, 0, self::MAX_NAMES)));
        $more = count($names) - self::MAX_NAMES;

        return $more > 0
            ? $listed.' '.__('brain.tools.notifications.and_more', ['count' => $more], $locale)
            : $listed;
    }

    /** Line breaks and control characters, also the invisible ones that turn text around, become spaces. */
    private function oneLine(string $name): string
    {
        return (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $name);
    }
}
