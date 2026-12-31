<?php

namespace App\Jobs;

use App\Services\Brain\Telegram\TelegramBotService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * Answers the files of one Telegram album as one message, after its parts have arrived.
 */
class ProcessTelegramAlbum implements ShouldQueue
{
    use Queueable;

    public $tries = 1;

    public $timeout = 300;

    public function __construct(public string $chatId, public string $mediaGroupId) {}

    public function handle(TelegramBotService $bot): void
    {
        $bot->answerAlbum($this->chatId, $this->mediaGroupId);
    }

    public function failed(?Throwable $e): void
    {
        // Only for a job cut off by its time limit. A second worker may also give up on a long
        // job the first one is still working on, and that one will answer
        if ($e instanceof TimeoutExceededException) {
            app(TelegramBotService::class)->reportAlbumFailure($this->chatId);
        }
    }
}
