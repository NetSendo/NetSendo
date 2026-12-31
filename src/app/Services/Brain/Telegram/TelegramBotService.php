<?php

namespace App\Services\Brain\Telegram;

use App\Jobs\ProcessTelegramAlbum;
use App\Models\AiBrainSettings;
use App\Models\AiPendingApproval;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Attachments\AttachmentRejected;
use App\Services\Brain\Attachments\AttachmentStore;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectLists;
use App\Services\Brain\VoiceTranscriptionService;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TelegramBotService
{
    /** Telegram sends the secret_token given in setWebhook with every update, in this header. */
    public const SECRET_HEADER = 'X-Telegram-Bot-Api-Secret-Token';

    /** Path of the webhook route (routes/api.php: api.telegram.webhook). */
    public const WEBHOOK_PATH = '/api/telegram/webhook';

    protected const ALLOWED_UPDATES = ['message', 'callback_query'];

    protected string $apiBase = 'https://api.telegram.org/bot';

    /** The largest file Telegram lets a bot download */
    protected const DOWNLOAD_LIMIT = 20 * 1024 * 1024;

    /** Characters of one message: Telegram takes 4,096 */
    protected const MESSAGE_LIMIT = 4000;

    /** Kinds of messages with something in them that Brain cannot read */
    protected const UNREADABLE_KINDS = ['video', 'animation', 'sticker', 'video_note', 'contact', 'location', 'poll'];

    /** What a file sent as a document may claim to be; the content decides in the end */
    protected const DOCUMENT_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** Seconds the parts of an album are waited for */
    protected const ALBUM_DELAY = 3;

    protected const FAILURE_REPLY = '❌ An error occurred. Please try again.';

    public function __construct(
        protected TelegramAuthService $authService,
    ) {}

    /**
     * Resolve the bot token for a given user (from DB) or fallback to config.
     */
    protected function resolveBotToken(?User $user = null): string
    {
        if ($user) {
            $settings = AiBrainSettings::getForUser($user->id);
            $token = $settings->getBotToken();
            if ($token) {
                return $token;
            }
        }

        return (string) config('services.telegram.bot_token');
    }

    // === Webhook authenticity ===

    /**
     * The secret_token a bot's webhook is registered with: derived from the bot token and the
     * APP_KEY, so it is known only to this instance and Telegram, and changes with either.
     */
    public static function webhookSecret(string $botToken): string
    {
        return hash_hmac('sha256', 'telegram-webhook|' . $botToken, (string) config('app.key'));
    }

    /** The webhook address of this instance (APP_URL). */
    public static function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/') . self::WEBHOOK_PATH;
    }

    /**
     * Whether a webhook request comes from Telegram through a bot this instance registered.
     *
     * The URL is public, so the secret is the only proof. A chat linked to an account must come
     * through the bot that serves that account: the secret of an account's own bot (which its
     * owner can learn by pointing the bot elsewhere) never speaks for another account's chat.
     * A chat not linked yet (/start, /connect) may come through any bot configured here.
     */
    public function isAuthenticUpdate(array $update, ?string $secret): bool
    {
        if ($secret === null || $secret === '') {
            return false;
        }

        $chatId = $update['message']['chat']['id'] ?? $update['callback_query']['message']['chat']['id'] ?? null;
        $user = is_scalar($chatId) ? $this->authService->findUserByChatId((string) $chatId) : null;

        if ($user) {
            $token = $this->resolveBotToken($user);

            return $token !== '' && hash_equals(self::webhookSecret($token), $secret);
        }

        foreach ($this->configuredBotTokens() as $token) {
            if (hash_equals(self::webhookSecret($token), $secret)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every bot token configured on this instance: TELEGRAM_BOT_TOKEN and the accounts' own bots.
     *
     * @return list<string>
     */
    protected function configuredBotTokens(): array
    {
        $tokens = [(string) config('services.telegram.bot_token')];

        AiBrainSettings::whereNotNull('telegram_bot_token')
            ->where('telegram_bot_token', '!=', '')
            ->select(['id', 'telegram_bot_token'])
            ->each(function (AiBrainSettings $settings) use (&$tokens) {
                // A token saved under an earlier APP_KEY cannot be read and serves no bot
                $tokens[] = (string) rescue(fn () => $settings->telegram_bot_token, '', false);
            });

        return array_values(array_unique(array_filter($tokens, fn (string $token) => $token !== '')));
    }

    /** Cache flag: this bot's webhook carries the secret it has now (see secureWebhooks). */
    protected function securedCacheKey(string $botToken): string
    {
        return 'telegram:webhook-secured:' . hash('sha256', self::webhookSecret($botToken));
    }

    /**
     * Resolve any available bot token from DB (for self-hosted with single instance).
     * Used as fallback when chat_id is not yet linked to any user.
     */
    protected function resolveAnyBotToken(): string
    {
        $settings = AiBrainSettings::whereNotNull('telegram_bot_token')
            ->where('telegram_bot_token', '!=', '')
            ->first();

        if ($settings) {
            return $settings->getBotToken() ?: '';
        }

        return (string) config('services.telegram.bot_token');
    }

    /**
     * Resolve the bot token from a Telegram chat_id (find linked user first).
     */
    protected function resolveBotTokenByChatId(string $chatId): string
    {
        $user = $this->authService->findUserByChatId($chatId);
        return $this->resolveBotToken($user);
    }

    /** The token the bot talks to this chat with. */
    protected function botTokenFor(string $chatId): string
    {
        return $this->resolveBotTokenByChatId($chatId) ?: $this->resolveAnyBotToken();
    }

    /**
     * Process an incoming webhook update from Telegram.
     */
    public function processUpdate(array $update): void
    {
        // The Telegram bot is part of Brain autonomy (GOLD). Without it every update gets a
        // short notice and nothing runs; the webhook still answers 200 so Telegram does not retry
        if (!app(\App\Services\LicenseService::class)->allows(\App\Licensing\Feature::BrainAutonomy)) {
            $chatId = $update['message']['chat']['id'] ?? $update['callback_query']['message']['chat']['id'] ?? null;
            // Only a chat linked to an account has a bot to answer with
            if ($chatId !== null && $this->authService->findUserByChatId((string) $chatId)) {
                try {
                    $this->sendMessage((string) $chatId, __('license.gating.requires_gold', [
                        'feature' => \App\Licensing\Feature::BrainAutonomy->label(),
                    ]));
                } catch (\Throwable $e) {
                    Log::warning('Telegram: GOLD notice not sent', ['error' => $e->getMessage()]);
                }
            }
            return;
        }

        if (isset($update['message'])) {
            $this->handleMessage($update['message']);
        } elseif (isset($update['callback_query'])) {
            $this->handleCallbackQuery($update['callback_query']);
        }
    }

    /**
     * Handle an incoming text message.
     */
    protected function handleMessage(array $message): void
    {
        $chatId = (string) $message['chat']['id'];
        $text = $message['text'] ?? '';
        $username = $message['from']['username'] ?? null;

        // Handle voice messages
        if (isset($message['voice']) || isset($message['audio'])) {
            $this->handleVoiceMessage($message);
            return;
        }

        // Before the text check: a file has a caption at most
        if (array_intersect_key($message, array_flip(['photo', 'document', ...self::UNREADABLE_KINDS]))) {
            $this->handleFileMessage($message);
            return;
        }

        if (empty($text)) {
            return;
        }

        // Handle commands
        if (str_starts_with($text, '/')) {
            $this->handleCommand($chatId, $text, $username);
            return;
        }

        // Find linked user
        $user = $this->authService->findUserByChatId($chatId);

        if (!$user) {
            $this->sendNotLinked($chatId);
            return;
        }

        // Set locale so __() translations resolve the user's language
        $this->setUserLocale($user);

        // Check if user requested a new conversation
        $forceNew = $this->consumeForceNewFlag($chatId);

        // Process through the Brain
        try {
            $orchestrator = app(AgentOrchestrator::class);
            $result = $orchestrator->processMessage($text, $user, 'telegram', forceNew: $forceNew);

            if ($forceNew) {
                $this->sendMessage($chatId, '🆕 ' . __('brain.telegram_new_conversation_started'));
            }

            $this->sendAnswer($chatId, $result);
        } catch (\Exception $e) {
            Log::error('Telegram message processing failed', [
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);
            $this->sendMessage($chatId, self::FAILURE_REPLY);
        }
    }

    /**
     * Sends what Brain answered, each thing to be said about files on a line of its own.
     *
     * @param  list<string>  $notes  sentences of the bot itself, said after Brain's notices
     */
    protected function sendAnswer(string $chatId, array $result, array $notes = []): void
    {
        // Notices name files, and an underscore in a name would make Telegram refuse the message
        $lines = array_map(self::escapeMarkdown(...), [...$result['notices'] ?? [], ...$notes]);

        if ($lines) {
            $result['message'] = implode("\n", [$result['message'] ?? 'Processed.', ...$lines]);
        }

        // Which project the answer is about comes before the answer; its name is the user's text
        if ($about = $result['project']['notice_text'] ?? null) {
            $result['message'] = self::escapeMarkdown(Str::squish($about))."\n".($result['message'] ?? 'Processed.');
        }

        if ($result['type'] === 'approval_request') {
            $this->sendApprovalRequest($chatId, $result);
        } else {
            $this->sendMessage($chatId, $result['message'] ?? 'Processed.', $this->getNewConversationKeyboard());
        }
    }

    /** For a text of the user inside a Markdown message. */
    public static function escapeMarkdown(string $text): string
    {
        return preg_replace('/[_*`\[]/', '\\\\$0', $text);
    }

    protected function sendNotLinked(string $chatId): void
    {
        $this->sendMessage($chatId, "⚠️ Your Telegram account is not linked to NetSendo.\n\nUse `/connect YOUR_CODE` to link your account.\nYou can find the code in the NetSendo panel → Settings → AI Brain → Telegram.");
    }

    // === Files ===

    /** A photo, a document or something Brain cannot read. */
    protected function handleFileMessage(array $message): void
    {
        $chatId = (string) $message['chat']['id'];
        $user = $this->authService->findUserByChatId($chatId);

        if (!$user) {
            $this->sendNotLinked($chatId);
            return;
        }

        $this->setUserLocale($user);

        // Telegram delivers an update again when the answer to it took too long
        if (!Cache::add("brain:tg-file:{$chatId}:{$message['message_id']}", 1, 3600)) {
            return;
        }

        // Before the document: Telegram describes an animation as a document too
        if (array_intersect_key($message, array_flip(self::UNREADABLE_KINDS))) {
            $this->sendMessage($chatId, __('brain.attachments.telegram_unsupported'));
            $id = null;
        } else {
            // A photo comes in several sizes, the largest last, and without a name
            $file = isset($message['photo'])
                ? ['file_name' => 'photo.jpg'] + end($message['photo'])
                : $message['document'];

            $id = $this->receiveFile($chatId, $user, $file);
        }

        $caption = $message['caption'] ?? '';

        if (isset($message['media_group_id'])) {
            // The caption usually comes with the first part and is about all of them,
            // so it is kept when that part was refused
            if ($id !== null || $caption !== '') {
                $this->addToAlbum($chatId, (string) $message['media_group_id'], $id, $caption);
            }
        } elseif ($id !== null) {
            $this->answerFiles($chatId, $user, $caption, [$id]);
        }
    }

    /** Downloads and stores one file; null when it was refused, which the chat has been told. */
    protected function receiveFile(string $chatId, User $user, array $file): ?int
    {
        if (isset($file['mime_type']) && !in_array($file['mime_type'], self::DOCUMENT_TYPES, true)) {
            $this->sendMessage($chatId, (new AttachmentRejected('unsupported'))->getMessage());
            return null;
        }

        if (($file['file_size'] ?? 0) > self::DOWNLOAD_LIMIT) {
            $this->sendMessage($chatId, __('brain.attachments.telegram_too_large'));
            return null;
        }

        $this->sendTyping($chatId);
        $path = tempnam(sys_get_temp_dir(), 'tg-file-');

        try {
            if (!$this->downloadTo((string) $file['file_id'], $chatId, $path)) {
                $this->sendMessage($chatId, __('brain.attachments.telegram_download_failed'));
                return null;
            }

            // The size Telegram announced may be missing or wrong
            if (filesize($path) > self::DOWNLOAD_LIMIT) {
                $this->sendMessage($chatId, __('brain.attachments.telegram_too_large'));
                return null;
            }

            return app(AttachmentStore::class)->store($user, $path, $file['file_name'] ?? 'file', 'telegram')->id;
        } catch (AttachmentRejected $e) {
            $this->sendMessage($chatId, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Telegram file could not be stored', ['chat_id' => $chatId, 'exception' => $e::class]);
            $this->sendMessage($chatId, self::FAILURE_REPLY);
        } finally {
            @unlink($path);
        }

        return null;
    }

    /** The address holds the bot token, so nothing of an exception but its class is kept. */
    protected function downloadTo(string $fileId, string $chatId, string $path): bool
    {
        try {
            $url = $this->getFileUrl($fileId, $chatId);

            if ($url && Http::timeout(30)->sink($path)->get($url)->successful()) {
                return true;
            }

            Log::warning('Telegram file download failed', ['chat_id' => $chatId]);
        } catch (\Throwable $e) {
            Log::warning('Telegram file download failed', ['chat_id' => $chatId, 'exception' => $e::class]);
        }

        return false;
    }

    /**
     * Asks Brain about stored files and sends the answer, with what is to be said about them.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $notes  sentences to add under the answer
     */
    protected function answerFiles(string $chatId, User $user, string $caption, array $ids, array $notes = []): void
    {
        $this->sendTyping($chatId);
        $forceNew = $this->consumeForceNewFlag($chatId);

        try {
            $result = app(AgentOrchestrator::class)
                ->processMessage($caption, $user, 'telegram', forceNew: $forceNew, attachmentIds: $ids);

            if ($forceNew) {
                $this->sendMessage($chatId, '🆕 ' . __('brain.telegram_new_conversation_started'));
            }

            $this->sendAnswer($chatId, $result, $notes);
        } catch (AttachmentRejected $e) {
            $this->sendMessage($chatId, $e->getMessage());
        } catch (\Throwable $e) {
            // The message of an exception may quote what was in the files
            Log::error('Telegram file message processing failed', ['chat_id' => $chatId, 'exception' => $e::class]);
            $this->sendMessage($chatId, self::FAILURE_REPLY);
        }
    }

    /**
     * Telegram sends each part of an album as a message of its own, several at a time. The first
     * part that was stored queues the job that answers all of them.
     *
     * @param  ?int  $id  null for a refused part, which only leaves its caption
     */
    protected function addToAlbum(string $chatId, string $mediaGroupId, ?int $id, string $caption): void
    {
        try {
            $first = $this->withAlbumLock($chatId, $mediaGroupId, function (string $key) use ($id, $caption) {
                $album = Cache::get($key) ?? ['ids' => [], 'caption' => ''];
                $first = $id !== null && $album['ids'] === [];
                $album['ids'] = $id === null ? $album['ids'] : [...$album['ids'], $id];
                $album['caption'] = $album['caption'] ?: $caption;
                // A job that never runs must not leave the entry behind for ever
                Cache::put($key, $album, now()->addMinutes(10));

                return $first;
            });

            // Outside the lock: a queue without delay runs the job here, and it takes the same lock
            if ($first) {
                try {
                    ProcessTelegramAlbum::dispatch($chatId, $mediaGroupId)->delay(now()->addSeconds(self::ALBUM_DELAY));
                } catch (\Throwable $e) {
                    // Later parts must be able to queue a job of their own
                    Cache::forget($this->albumKey($chatId, $mediaGroupId));

                    throw $e;
                }
            }
        } catch (\Throwable $e) {
            // Telegram's redelivery is ignored by now, so the chat has to hear it here
            Log::error('Telegram album could not be collected', ['chat_id' => $chatId, 'exception' => $e::class]);
            $this->sendMessage($chatId, self::FAILURE_REPLY);
        }
    }

    /** Answers the parts of an album that have arrived; called by ProcessTelegramAlbum. */
    public function answerAlbum(string $chatId, string $mediaGroupId): void
    {
        // Taking the entry is what keeps a second run of the job from answering again
        $album = $this->withAlbumLock($chatId, $mediaGroupId, fn (string $key) => Cache::pull($key));
        $user = $album ? $this->authService->findUserByChatId($chatId) : null;

        // Without ids every part was refused, and each refusal has been answered
        if (!$user || !$album['ids']) {
            return;
        }

        $locale = App::getLocale();
        $this->setUserLocale($user);

        try {
            $most = (int) config('netsendo.brain_attachments.max_files');
            $notes = count($album['ids']) > $most
                ? [(new AttachmentRejected('too_many_files', ['max' => $most]))->getMessage()]
                : [];

            $this->answerFiles($chatId, $user, $album['caption'], array_slice($album['ids'], 0, $most), $notes);
        } finally {
            App::setLocale($locale);
        }
    }

    /** For an album whose job was stopped before it could answer. */
    public function reportAlbumFailure(string $chatId): void
    {
        $this->sendMessage($chatId, self::FAILURE_REPLY);
    }

    private function albumKey(string $chatId, string $mediaGroupId): string
    {
        return "brain:tg-album:{$chatId}:{$mediaGroupId}";
    }

    private function withAlbumLock(string $chatId, string $mediaGroupId, Closure $work): mixed
    {
        $key = $this->albumKey($chatId, $mediaGroupId);

        return Cache::lock("{$key}:lock", 10)->block(5, fn () => $work($key));
    }

    /** Shows "typing" in the chat while a file is worked on. */
    protected function sendTyping(string $chatId): void
    {
        try {
            $botToken = $this->botTokenFor($chatId);
            Http::timeout(5)->post("{$this->apiBase}{$botToken}/sendChatAction", ['chat_id' => $chatId, 'action' => 'typing']);
        } catch (\Throwable $e) {
            Log::debug('Telegram typing signal not sent', ['exception' => $e::class]);
        }
    }

    /**
     * Handle an incoming voice message (voice note or audio file).
     */
    protected function handleVoiceMessage(array $message): void
    {
        $chatId = (string) $message['chat']['id'];

        // Find linked user
        $user = $this->authService->findUserByChatId($chatId);

        if (!$user) {
            $this->sendMessage($chatId, "⚠️ Your Telegram account is not linked to NetSendo.\n\nUse `/connect YOUR_CODE` to link your account.");
            return;
        }

        // Set locale so __() translations resolve the user's language
        $this->setUserLocale($user);

        // Get voice or audio file info
        $voice = $message['voice'] ?? $message['audio'] ?? null;
        if (!$voice || empty($voice['file_id'])) {
            $this->sendMessage($chatId, '❌ Could not process the voice message.');
            return;
        }

        $this->sendMessage($chatId, '🎤 Transcribing your voice message...');

        try {
            // Get file URL from Telegram
            $fileUrl = $this->getFileUrl($voice['file_id'], $chatId);

            if (!$fileUrl) {
                $this->sendMessage($chatId, '❌ Failed to download the voice file from Telegram.');
                return;
            }

            // Transcribe using VoiceTranscriptionService
            $transcription = app(VoiceTranscriptionService::class);
            $settings = AiBrainSettings::getForUser($user->id);
            $language = $settings->preferred_language ?? null;

            $text = $transcription->transcribeFromUrl($fileUrl, 'ogg', $language);

            // Show what was transcribed
            $this->sendMessage($chatId, "🎤 _" . $text . "_");

            // Check if user requested a new conversation
            $forceNew = $this->consumeForceNewFlag($chatId);

            // Process through the Brain
            $orchestrator = app(AgentOrchestrator::class);
            $result = $orchestrator->processMessage($text, $user, 'telegram', forceNew: $forceNew);

            if ($forceNew) {
                $this->sendMessage($chatId, '🆕 ' . __('brain.telegram_new_conversation_started'));
            }

            $this->sendAnswer($chatId, $result);
        } catch (\Exception $e) {
            // A failed download names its address, which holds the bot token
            Log::error('Telegram voice message processing failed', [
                'chat_id' => $chatId,
                'error' => str_replace($this->botTokenFor($chatId), '***', $e->getMessage()),
            ]);
            $this->sendMessage($chatId, '❌ Could not transcribe the voice message. Make sure OpenAI integration is configured.');
        }
    }

    /**
     * Get the download URL for a Telegram file.
     */
    protected function getFileUrl(string $fileId, string $chatId): ?string
    {
        $botToken = $this->resolveBotTokenByChatId($chatId);
        if (empty($botToken)) {
            $botToken = $this->resolveAnyBotToken();
        }

        if (empty($botToken)) {
            return null;
        }

        try {
            $response = Http::get("{$this->apiBase}{$botToken}/getFile", [
                'file_id' => $fileId,
            ]);

            if ($response->successful() && $response->json('ok')) {
                $filePath = $response->json('result.file_path');
                return "https://api.telegram.org/file/bot{$botToken}/{$filePath}";
            }

            return null;
        } catch (\Exception $e) {
            // The request URL in the message holds the bot token
            Log::error('Telegram getFile failed', ['exception' => $e::class]);
            return null;
        }
    }

    /**
     * Handle bot commands (/start, /connect, /mode, /help, etc.)
     */
    protected function handleCommand(string $chatId, string $text, ?string $username): void
    {
        $parts = explode(' ', trim($text));
        $command = strtolower($parts[0]);

        match ($command) {
            '/start' => $this->sendMessage($chatId, $this->getWelcomeMessage()),
            '/connect' => $this->handleConnect($chatId, $parts[1] ?? null, $username),
            '/disconnect' => $this->handleDisconnect($chatId),
            '/mode' => $this->handleMode($chatId, $parts[1] ?? null),
            '/status' => $this->handleStatus($chatId),
            '/new' => $this->handleNewConversation($chatId),
            '/help' => $this->handleHelp($chatId),
            '/projects' => $this->handleProjects($chatId, fn (TelegramProjects $projects, User $user) => $projects->list($user)),
            '/project' => $this->handleProjects($chatId, fn (TelegramProjects $projects, User $user) => $projects->command($user, trim(implode(' ', array_slice($parts, 1))))),
            '/knowledge' => $this->inChatProject($chatId, fn () => $this->handleKnowledge($chatId, array_slice($parts, 1))),
            '/goals' => $this->inChatProject($chatId, fn () => $this->handleGoals($chatId)),
            '/report' => $this->inChatProject($chatId, fn () => $this->handleReport($chatId)),
            '/kpi' => $this->inChatProject($chatId, fn () => $this->handleKpi($chatId)),
            '/calendar' => $this->inChatProject($chatId, fn () => $this->handleCalendar($chatId)),
            default => $this->sendMessage($chatId, "Unknown command. Use /help to see available commands."),
        };
    }

    protected function handleHelp(string $chatId): void
    {
        $user = $this->authService->findUserByChatId($chatId);

        if ($user) {
            $this->setUserLocale($user);
        }

        $this->sendMessage($chatId, $this->getHelpMessage($user));
    }

    /**
     * /projects, /project and the buttons of /project.
     *
     * @param  Closure(TelegramProjects, User): array{string, ?array}  $answer
     */
    protected function handleProjects(string $chatId, Closure $answer): void
    {
        $user = $this->authService->findUserByChatId($chatId);
        if (!$user) {
            $this->sendMessage($chatId, "⚠️ Not connected.");
            return;
        }

        $this->setUserLocale($user);
        [$text, $keyboard] = $answer(app(TelegramProjects::class), $user);
        $this->sendMessage($chatId, $text, $keyboard);
    }

    /** A command outside the chat works in the project of the chat's conversation. */
    protected function inChatProject(string $chatId, Closure $command): void
    {
        $user = $this->authService->findUserByChatId($chatId);

        CurrentProject::run($user ? app(TelegramProjects::class)->current($user) : null, $command);
    }

    /**
     * Handle /connect command.
     */
    protected function handleConnect(string $chatId, ?string $code, ?string $username): void
    {
        if (!$code) {
            $this->sendMessage($chatId, "Use: `/connect YOUR_CODE`\n\nYou can find the code in the NetSendo panel → Settings → AI Brain.");
            return;
        }

        $user = $this->authService->linkAccount($code, $chatId, $username);

        if ($user) {
            $this->sendMessage($chatId, "✅ **Connected to NetSendo!**\n\nWelcome, {$user->name}! 🎉\n\nYou can now manage your email marketing directly from Telegram.\n\nType /help to see the available commands.");
        } else {
            $this->sendMessage($chatId, "❌ Invalid code. Check the code in the NetSendo panel and try again.");
        }
    }

    /**
     * Handle /disconnect command.
     */
    protected function handleDisconnect(string $chatId): void
    {
        $user = $this->authService->findUserByChatId($chatId);

        if ($user) {
            $this->authService->unlinkAccount($user);
            $this->sendMessage($chatId, "✅ Disconnected from NetSendo. Use /connect to reconnect.");
        } else {
            $this->sendMessage($chatId, "You are not connected to any NetSendo account.");
        }
    }

    /**
     * Handle /mode command.
     */
    protected function handleMode(string $chatId, ?string $newMode): void
    {
        $user = $this->authService->findUserByChatId($chatId);
        if (!$user) {
            $this->sendMessage($chatId, "⚠️ First connect your account: /connect YOUR_CODE");
            return;
        }

        $modeController = app(\App\Services\Brain\ModeController::class);

        if (!$newMode) {
            $currentMode = $modeController->getMode($user);
            $label = __($modeController->getModeLabel($currentMode));
            $desc = __($modeController->getModeDescription($currentMode));

            $this->sendMessage($chatId, "**Current mode:** {$label}\n{$desc}\n\nChange mode:\n`/mode autonomous` - full autonomy\n`/mode semi_auto` - semi-automatic\n`/mode manual` - manual");
            return;
        }

        try {
            $modeController->setMode($user, $newMode);
            $label = __($modeController->getModeLabel($newMode));
            $this->sendMessage($chatId, "✅ Mode changed to: {$label}");
        } catch (\InvalidArgumentException $e) {
            $this->sendMessage($chatId, "❌ Unknown mode. Available: `autonomous`, `semi_auto`, `manual`");
        }
    }

    /**
     * Handle /status command.
     */
    protected function handleStatus(string $chatId): void
    {
        $user = $this->authService->findUserByChatId($chatId);
        if (!$user) {
            $this->sendMessage($chatId, "⚠️ Not connected.");
            return;
        }

        $settings = \App\Models\AiBrainSettings::getForUser($user->id);
        $modeController = app(\App\Services\Brain\ModeController::class);

        $status = "📊 **NetSendo Brain Status**\n\n";
        $status .= "👤 Account: {$user->name}\n";
        $status .= "🔧 Mode: " . __($modeController->getModeLabel($settings->work_mode)) . "\n";
        $taskLimit = $settings->taskTokenLimit();
        $status .= "🔢 Tokens today: {$settings->tokensUsedToday()} · per task limit: " . ($taskLimit > 0 ? $taskLimit : '∞') . "\n";

        // Pending approvals
        $pendingCount = AiPendingApproval::forUser($user->id)->pending()->count();
        if ($pendingCount > 0) {
            $status .= "\n⏳ Plans awaiting approval: {$pendingCount}";
        }

        $this->sendMessage($chatId, $status);
    }

    /**
     * Handle /knowledge command.
     */
    protected function handleKnowledge(string $chatId, array $args): void
    {
        $user = $this->authService->findUserByChatId($chatId);
        if (!$user) {
            $this->sendMessage($chatId, "⚠️ Not connected.");
            return;
        }

        $text = implode(' ', $args);
        if (empty($text)) {
            $this->sendMessage($chatId, "Use: `/knowledge Information to remember`\n\nExample: `/knowledge Our main product is an online course for 297 EUR`");
            return;
        }

        $kb = app(\App\Services\Brain\KnowledgeBaseService::class);
        $entry = $kb->addEntry($user, 'company', mb_substr($text, 0, 100), $text, 'telegram');

        $this->sendMessage($chatId, "✅ Saved to knowledge base (category: {$entry->category}).");
    }

    /**
     * Handle /goals command — list active goals with progress.
     */
    protected function handleGoals(string $chatId): void
    {
        $user = $this->authService->findUserByChatId($chatId);
        if (!$user) {
            $this->sendMessage($chatId, "⚠️ Not connected.");
            return;
        }

        $this->setUserLocale($user);

        try {
            $goals = \App\Models\AiGoal::forUser($user->id)
                ->active()
                ->when(CurrentProject::id(), fn ($query, $projectId) => $query->inProject($projectId))
                ->orderByDesc('created_at')
                ->limit(5)
                ->get();

            if ($goals->isEmpty()) {
                $this->sendMessage($chatId, CurrentProject::get()
                    ? '🎯 ' . $this->aboutProject('goals_empty')
                    : "🎯 No active goals.\n\nCreate one in the Brain Monitor or via chat.");
                return;
            }

            $lines = ["🎯 *" . __('brain.goals.active_goals') . "*\n"];
            if (CurrentProject::get()) {
                array_unshift($lines, $this->aboutProject('listed'));
            }
            foreach ($goals as $goal) {
                $progress = $goal->progress ?? 0;
                $bar = str_repeat('▓', (int) ($progress / 10)) . str_repeat('░', 10 - (int) ($progress / 10));
                $emoji = match ($goal->priority) {
                    'high' => '🔴',
                    'medium' => '🟡',
                    'low' => '🟢',
                    default => '⚪',
                };
                $lines[] = "{$emoji} *{$goal->title}*";
                $lines[] = "   {$bar} {$progress}%";
                if ($goal->description) {
                    $lines[] = "   ↳ " . mb_substr($goal->description, 0, 80);
                }
                $lines[] = "";
            }

            $this->sendMessage($chatId, implode("\n", $lines));
        } catch (\Exception $e) {
            $this->sendMessage($chatId, "❌ Could not load goals.");
        }
    }

    /** A text that names the project the command works in. */
    protected function aboutProject(string $key): string
    {
        $name = self::escapeMarkdown(Str::squish(CurrentProject::get()->name));

        return __("brain.projects.telegram.{$key}", ['name' => $name]);
    }

    /**
     * Handle /report command — send latest weekly digest summary.
     */
    protected function handleReport(string $chatId): void
    {
        $user = $this->authService->findUserByChatId($chatId);
        if (!$user) {
            $this->sendMessage($chatId, "⚠️ Not connected.");
            return;
        }

        $this->setUserLocale($user);
        $this->sendMessage($chatId, "📊 Generating report...");

        try {
            $digestService = app(\App\Services\Brain\WeeklyDigestService::class);
            $digest = $digestService->generateDigest($user, 'week');

            if (!$digest || empty($digest['summary'])) {
                $this->sendMessage($chatId, "No report data available yet.");
                return;
            }

            $lines = ["📊 *" . __('brain.digest.title') . "*\n"];
            $lines[] = $digest['summary'];

            if (!empty($digest['recommendations'])) {
                $lines[] = "\n💡 *" . __('brain.digest.recommendations') . ":*";
                foreach (array_slice($digest['recommendations'], 0, 3) as $rec) {
                    $lines[] = "• {$rec}";
                }
            }

            $this->sendMessage($chatId, implode("\n", $lines));
        } catch (\Exception $e) {
            $this->sendMessage($chatId, "❌ Report generation failed.");
        }
    }

    /**
     * Handle /kpi command — quick KPI snapshot.
     */
    protected function handleKpi(string $chatId): void
    {
        $user = $this->authService->findUserByChatId($chatId);
        if (!$user) {
            $this->sendMessage($chatId, "⚠️ Not connected.");
            return;
        }

        $this->setUserLocale($user);

        try {
            $now = now();
            $weekAgo = $now->copy()->subWeek();
            $monthAgo = $now->copy()->subMonth();

            // Subscribers
            $lists = app(ProjectLists::class);
            $total = $lists->onProjectLists(\App\Models\Subscriber::where('user_id', $user->id))->count();
            $newThisWeek = $lists->onProjectLists(\App\Models\Subscriber::where('user_id', $user->id))
                ->where('created_at', '>=', $weekAgo)->count();

            // Campaign metrics
            $snapshots = \App\Models\AiPerformanceSnapshot::forUser($user->id)
                ->ofCurrentProject()
                ->where('captured_at', '>=', $monthAgo)->get();
            $avgOR = $snapshots->count() > 0 ? round($snapshots->avg('open_rate'), 1) : null;
            $avgCTR = $snapshots->count() > 0 ? round($snapshots->avg('click_rate'), 1) : null;

            // Brain efficiency
            $completed = \App\Models\AiActionPlan::forUser($user->id)
                ->ofCurrentProject()
                ->where('status', 'completed')
                ->where('completed_at', '>=', $monthAgo)->count();
            $totalPlans = \App\Models\AiActionPlan::forUser($user->id)
                ->ofCurrentProject()
                ->whereIn('status', ['completed', 'failed'])
                ->where('created_at', '>=', $monthAgo)->count();
            $efficiency = $totalPlans > 0 ? round(($completed / $totalPlans) * 100) : null;

            $lines = ["📈 *KPI Snapshot*\n"];
            if ($lists->pickingFor($user)) {
                array_unshift($lines, $this->aboutProject('listed'));
            }
            $lines[] = "👥 Subscribers: *{$total}* (+{$newThisWeek} this week)";
            $lines[] = "📧 Open Rate: *" . ($avgOR !== null ? "{$avgOR}%" : '—') . "* (30d avg)";
            $lines[] = "🖱️ Click Rate: *" . ($avgCTR !== null ? "{$avgCTR}%" : '—') . "* (30d avg)";
            $lines[] = "🧠 Brain Efficiency: *" . ($efficiency !== null ? "{$efficiency}%" : '—') . "* ({$completed}/{$totalPlans} plans)";

            $this->sendMessage($chatId, implode("\n", $lines));
        } catch (\Exception $e) {
            $this->sendMessage($chatId, "❌ Could not load KPIs.");
        }
    }

    /**
     * Handle /calendar command — upcoming planned campaigns.
     */
    protected function handleCalendar(string $chatId): void
    {
        $user = $this->authService->findUserByChatId($chatId);
        if (!$user) {
            $this->sendMessage($chatId, "⚠️ Not connected.");
            return;
        }

        $this->setUserLocale($user);

        try {
            $calendarService = app(\App\Services\Brain\CampaignCalendarService::class);
            $upcoming = $calendarService->getUpcomingCampaigns($user, 7, CurrentProject::id());

            if ($upcoming->isEmpty()) {
                // The next cycle plans for the account only, so nothing is promised for a project
                $this->sendMessage($chatId, CurrentProject::get()
                    ? '📅 ' . $this->aboutProject('calendar_empty')
                    : "📅 No planned campaigns. The Brain will generate a calendar during the next CRON cycle.");
                return;
            }

            $typeEmoji = [
                'newsletter' => '📰',
                'promotion' => '🏷️',
                'nurturing' => '🌱',
                'win_back' => '🔄',
                'announcement' => '📢',
            ];

            $lines = ["📅 *" . __('brain.calendar.upcoming') . "*\n"];
            if (CurrentProject::get()) {
                array_unshift($lines, $this->aboutProject('listed'));
            }
            foreach ($upcoming as $entry) {
                $day = $entry->planned_date->format('D m/d');
                $emoji = $typeEmoji[$entry->campaign_type] ?? '📧';
                $status = strtoupper($entry->status);
                $lines[] = "{$emoji} *{$day}* — {$entry->topic}";
                $lines[] = "   ↳ {$entry->campaign_type} | {$entry->target_audience} | [{$status}]";
            }

            $this->sendMessage($chatId, implode("\n", $lines));
        } catch (\Exception $e) {
            $this->sendMessage($chatId, "❌ Could not load calendar.");
        }
    }

    /**
     * Handle callback query (inline keyboard buttons).
     */
    protected function handleCallbackQuery(array $callbackQuery): void
    {
        $chatId = (string) $callbackQuery['message']['chat']['id'];
        $data = $callbackQuery['data'] ?? '';
        $callbackId = $callbackQuery['id'];

        // Answer the callback query first
        $this->answerCallbackQuery($callbackId, $chatId);

        // Handle "new conversation" button
        if ($data === 'new_conversation') {
            $this->handleNewConversation($chatId);
            return;
        }

        // A project button under /project
        if (str_starts_with($data, 'project:')) {
            $value = substr($data, strlen('project:'));
            $this->handleProjects($chatId, fn (TelegramProjects $projects, User $user) => $projects->button($user, $value));
            return;
        }

        // Parse callback data: e.g., "approve:123", "reject:123", "approve_goal:123", "reject_goal:123"
        $parts = explode(':', $data);
        $action = $parts[0] ?? '';
        $approvalId = (int) ($parts[1] ?? 0);

        if (!$approvalId) {
            return;
        }

        $user = $this->authService->findUserByChatId($chatId);
        if (!$user) {
            return;
        }

        $this->setUserLocale($user);

        // Handle goal proposals
        if ($action === 'approve_goal' || $action === 'reject_goal') {
            $this->handleGoalApproval($chatId, $user, $approvalId, $action === 'approve_goal');
            return;
        }

        try {
            $modeController = app(\App\Services\Brain\ModeController::class);

            // Only a plan of the account linked to this chat, still waiting for a decision
            if ($action === 'approve') {
                $approval = $modeController->processApproval($approvalId, true, userId: $user->id);
                $this->sendMessage($chatId, "✅ " . __('brain.plan_queued'));

                // Queue the execution (Brain 2.0 Phase 1) — the job sends
                // the result back to this chat when it finishes
                if ($approval->plan) {
                    \App\Jobs\ExecuteBrainPlanJob::dispatch($approval->plan->id, $user->id, 'telegram');
                }

            } elseif ($action === 'reject') {
                $modeController->processApproval($approvalId, false, 'Rejected via Telegram', $user->id);
                $this->sendMessage($chatId, "❌ Plan rejected.");
            }
        } catch (ModelNotFoundException) {
            $this->sendMessage($chatId, "⚠️ " . __('brain.plan_not_pending'));
        } catch (\Exception $e) {
            $this->sendMessage($chatId, "❌ Error: {$e->getMessage()}");
        }
    }

    /**
     * Handle goal proposal approval/rejection from Telegram.
     */
    protected function handleGoalApproval(string $chatId, User $user, int $approvalId, bool $approved): void
    {
        try {
            $approval = AiPendingApproval::where('user_id', $user->id)
                ->where('id', $approvalId)
                ->where('status', 'pending')
                ->first();

            if (!$approval) {
                $this->sendMessage($chatId, "⚠️ " . __('brain.goal_expired'));
                return;
            }

            $goalData = json_decode($approval->summary, true);

            if (!$goalData || ($goalData['type'] ?? '') !== 'goal_proposal') {
                $this->sendMessage($chatId, "⚠️ " . __('brain.goal_invalid'));
                return;
            }

            if ($approved) {
                // Create the goal
                $goalPlanner = app(\App\Services\Brain\GoalPlanner::class);
                $goal = CurrentProject::runId($approval->brain_project_id, fn () => $goalPlanner->createGoal(
                    $user,
                    $goalData['title'],
                    $goalData['description'] ?? null,
                    $goalData['priority'] ?? 'medium',
                ));

                $approval->update(['status' => 'approved']);

                $this->sendMessage($chatId, "✅ " . __('brain.goal_approved', [
                    'title' => $goal->title,
                    'id' => $goal->id,
                ]));
            } else {
                $approval->update(['status' => 'rejected']);
                $this->sendMessage($chatId, "❌ " . __('brain.goal_rejected', [
                    'title' => $goalData['title'],
                ]));
            }
        } catch (\Exception $e) {
            Log::error('Goal approval failed', ['error' => $e->getMessage()]);
            $this->sendMessage($chatId, "❌ Error: {$e->getMessage()}");
        }
    }

    /**
     * Send an approval request with inline keyboard.
     */
    protected function sendApprovalRequest(string $chatId, array $result): void
    {
        $approvalId = $result['approval_id'] ?? 0;

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '✅ Approve', 'callback_data' => "approve:{$approvalId}"],
                    ['text' => '❌ Reject', 'callback_data' => "reject:{$approvalId}"],
                ],
            ],
        ];

        $this->sendMessage($chatId, $result['message'] ?? 'Plan awaiting approval:', $keyboard);
    }

    /**
     * Send a text message to a Telegram chat, a long one in parts with the buttons under the last.
     *
     * @return ?array what Telegram said about the last part, null when one of them was not sent
     */
    public function sendMessage(string $chatId, string $text, ?array $replyMarkup = null, ?string $parseMode = 'Markdown'): ?array
    {
        $botToken = $this->resolveBotTokenByChatId($chatId);

        // Fallback: if no token found by chat_id (user not linked yet),
        // try to find any configured token (self-hosted single-instance)
        if (empty($botToken)) {
            $botToken = $this->resolveAnyBotToken();
        }

        if (empty($botToken)) {
            Log::warning('Telegram bot token not configured');
            return null;
        }

        $parts = $this->messageParts($text);
        $answers = [];

        foreach ($parts as $index => $part) {
            $keyboard = $index === array_key_last($parts) ? $replyMarkup : null;
            $answers[] = $this->sendPart($botToken, $chatId, $part, $keyboard, $parseMode);
        }

        return in_array(null, $answers, true) ? null : last($answers);
    }

    /**
     * Cuts at a line break, else at a space, else anywhere.
     *
     * @return non-empty-list<string>
     */
    private function messageParts(string $text): array
    {
        $parts = [];

        while (mb_strlen($text) > self::MESSAGE_LIMIT) {
            // The character after the limit counts too: it is left out when the text is cut there
            $start = mb_substr($text, 0, self::MESSAGE_LIMIT + 1);
            $at = mb_strrpos($start, "\n") ?: mb_strrpos($start, ' ') ?: self::MESSAGE_LIMIT;
            $parts[] = mb_substr($text, 0, $at);
            $text = preg_replace('/^(?:\n+| +)/', '', mb_substr($text, $at));
        }

        // Telegram refuses an empty message
        $parts = array_values(array_filter([...$parts, $text], fn (string $part) => trim($part) !== ''));

        return $parts ?: [$text];
    }

    private function sendPart(string $botToken, string $chatId, string $text, ?array $replyMarkup, ?string $parseMode): ?array
    {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ];

        // Without a parse mode Telegram shows the text as it is.
        if ($parseMode !== null) {
            $payload['parse_mode'] = $parseMode;
        }

        if ($replyMarkup) {
            $payload['reply_markup'] = json_encode($replyMarkup);
        }

        try {
            $response = Http::post("{$this->apiBase}{$botToken}/sendMessage", $payload);

            // Most often Markdown that does not close, like one underscore in a file name
            if ($response->status() === 400 && $parseMode !== null) {
                unset($payload['parse_mode']);
                $payload['text'] = preg_replace('/\\\\([_*`\[])/', '$1', $text);
                $response = Http::post("{$this->apiBase}{$botToken}/sendMessage", $payload);
            }

            if ($response->successful()) {
                return $response->json();
            }

            Log::error('Telegram sendMessage failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            return null;
        } catch (\Exception $e) {
            // The request URL in the message holds the bot token
            Log::error('Telegram API error', ['error' => str_replace($botToken, '***', $e->getMessage())]);
            return null;
        }
    }

    /**
     * Answer a callback query.
     */
    protected function answerCallbackQuery(string $callbackId, string $chatId): void
    {
        $botToken = $this->resolveBotTokenByChatId($chatId);
        if (empty($botToken)) return;

        try {
            Http::post("{$this->apiBase}{$botToken}/answerCallbackQuery", [
                'callback_query_id' => $callbackId,
            ]);
        } catch (\Exception $e) {
            // It only stops the button's spinner; the button itself is still acted on
            Log::warning('Telegram callback query not answered', ['exception' => $e::class]);
        }
    }

    /**
     * Set the webhook URL for the Telegram bot, with the secret token every update must carry.
     *
     * An account's own bot goes where its owner says (they hold its token anyway). The shared bot
     * from TELEGRAM_BOT_TOKEN serves every account here, so its webhook always points at this
     * instance (APP_URL): no account can move it to a server of its own to read the updates of
     * the others, or learn its secret.
     */
    public function setWebhook(string $url, ?User $user = null): array
    {
        $ownToken = $user ? (string) AiBrainSettings::getForUser($user->id)->telegram_bot_token : '';
        $botToken = $ownToken !== '' ? $ownToken : (string) config('services.telegram.bot_token');

        if ($botToken === '') {
            return ['ok' => false, 'description' => 'Bot token not configured'];
        }

        if ($ownToken === '') {
            $url = self::webhookUrl();
        }

        try {
            return $this->registerWebhook($botToken, $url);
        } catch (\Exception $e) {
            // Left to the caller, the request URL in the message would be logged with the token
            Log::warning('Telegram webhook not set', ['error' => str_replace($botToken, '***', $e->getMessage())]);

            return ['ok' => false, 'description' => 'No answer from Telegram'];
        }
    }

    protected function registerWebhook(string $botToken, string $url): array
    {
        $response = Http::post("{$this->apiBase}{$botToken}/setWebhook", [
            'url' => $url,
            'secret_token' => self::webhookSecret($botToken),
            'allowed_updates' => self::ALLOWED_UPDATES,
        ]);

        $result = is_array($response->json()) ? $response->json() : ['ok' => false, 'description' => 'No answer from Telegram'];

        if ($response->successful() && ($result['ok'] ?? false)) {
            Cache::forever($this->securedCacheKey($botToken), true);
        }

        return $result;
    }

    /**
     * Register again, with the secret token, each configured bot whose webhook points at this
     * instance (the APP_URL host) but was set before updates had to carry it, so bots keep
     * working after an update without anyone saving the settings. A bot handled once is
     * remembered until its token or the APP_KEY changes. Webhooks pointing elsewhere stay as
     * they are. Runs from the scheduler: brain:secure-telegram-webhooks.
     *
     * @return array{secured: int, skipped: int, failed: int}
     */
    public function secureWebhooks(): array
    {
        $counts = ['secured' => 0, 'skipped' => 0, 'failed' => 0];
        $host = parse_url(self::webhookUrl(), PHP_URL_HOST);

        foreach ($this->configuredBotTokens() as $token) {
            $cacheKey = $this->securedCacheKey($token);
            if (Cache::get($cacheKey)) {
                continue;
            }

            try {
                $info = Http::timeout(15)->get("{$this->apiBase}{$token}/getWebhookInfo");
                if (!$info->successful() || !$info->json('ok')) {
                    $counts['failed']++;
                    continue;
                }

                $url = (string) $info->json('result.url');
                $pointsHere = $url !== '' && is_string($host)
                    && strcasecmp((string) parse_url($url, PHP_URL_HOST), $host) === 0
                    && str_ends_with((string) parse_url($url, PHP_URL_PATH), self::WEBHOOK_PATH);

                if (!$pointsHere) {
                    Cache::forever($cacheKey, true);
                    $counts['skipped']++;
                    continue;
                }

                ($this->registerWebhook($token, $url)['ok'] ?? false) ? $counts['secured']++ : $counts['failed']++;
            } catch (\Throwable $e) {
                // The request URL in the message holds the bot token
                Log::warning('Telegram webhook not secured', ['error' => str_replace($token, '***', $e->getMessage())]);
                $counts['failed']++;
            }
        }

        return $counts;
    }

    // === Conversation Management ===

    /**
     * Handle /new command or "New conversation" button.
     */
    protected function handleNewConversation(string $chatId): void
    {
        $user = $this->authService->findUserByChatId($chatId);
        if (!$user) {
            $this->sendMessage($chatId, "⚠️ First connect your account: /connect YOUR_CODE");
            return;
        }

        $this->setUserLocale($user);
        Cache::put("telegram_force_new:{$chatId}", true, now()->addHour());
        $this->sendMessage($chatId, '✅ ' . __('brain.telegram_new_conversation_confirm'));
    }

    /**
     * Check and consume the force-new-conversation flag.
     */
    protected function consumeForceNewFlag(string $chatId): bool
    {
        $key = "telegram_force_new:{$chatId}";
        if (Cache::pull($key)) {
            return true;
        }
        return false;
    }

    /**
     * Build the inline keyboard with "New conversation" button.
     */
    protected function getNewConversationKeyboard(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => '🆕 ' . __('brain.telegram_new_conversation_btn'), 'callback_data' => 'new_conversation'],
                ],
            ],
        ];
    }

    // === Locale Helper ===

    /**
     * Set the application locale based on the user's Brain language preference.
     * Telegram webhooks don't go through SetLocale middleware, so we need to set it manually.
     */
    protected function setUserLocale(User $user): void
    {
        $settings = AiBrainSettings::getForUser($user->id);
        $langCode = $settings->resolveLanguage($user);
        if ($langCode) {
            App::setLocale($langCode);
        }
    }

    // === Message Templates ===

    protected function getWelcomeMessage(): string
    {
        return <<<MSG
🧠 **Welcome to NetSendo Brain!**

I am your AI assistant for email marketing.

I can help you:
📧 Create and manage email/SMS campaigns
📋 Manage contact lists
✉️ Generate message content
📊 Analyze results

**To get started**, link your NetSendo account:
`/connect YOUR_CODE`

You can find the code in the NetSendo panel → Settings → AI Brain → Telegram.
MSG;
    }

    protected function getHelpMessage(?User $user = null): string
    {
        // Named only where there is something to choose
        $projects = $user && app(ProjectDirectory::class)->hasAny($user->id)
            ? '📁 `/projects` — ' . __('brain.projects.telegram.help_list') . "\n"
                . '📂 `/project [name]` — ' . __('brain.projects.telegram.help_choose') . "\n"
            : '';

        return <<<MSG
📖 **NetSendo Brain Commands:**

🔗 `/connect CODE` — Link NetSendo account
🔌 `/disconnect` — Unlink account
🔧 `/mode [mode]` — Change work mode
📊 `/status` — Account status and tokens
🆕 `/new` — Start a new conversation
📝 `/knowledge [text]` — Add to knowledge base
🎯 `/goals` — View active goals with progress
📈 `/kpi` — Quick KPI snapshot
📊 `/report` — Weekly performance report
📅 `/calendar` — Upcoming planned campaigns
{$projects}❓ `/help` — This help

**Work modes:**
🤖 `autonomous` — AI does everything automatically
🤝 `semi_auto` — AI proposes, you approve
👤 `manual` — AI advises, you execute

**Example commands:**
• "Create a welcome campaign"
• "Show my lists"
• "Write a newsletter about a new product"
• "Clean bounced from the main list"
MSG;
    }
}
