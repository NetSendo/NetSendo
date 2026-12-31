<?php

namespace App\Services\Brain\Attachments;

/** What a model gets of the files of a conversation. */
final class ConversationFiles
{
    /** For the model, after the last user message, when it gets the labels without the pictures */
    public const PICTURES_NOT_SENT = '[The pictures of the attached files could not be sent to you. Answer from the text alone and say that you could not look at the pictures.]';

    /**
     * @param  array<int, string>  $texts  message id => section to put after that message's text
     * @param  list<array{mime: string, data: string}>  $images  base64, in the order of their labels
     * @param  list<string>  $notices  sentences in the user's language
     * @param  bool  $hasFileText  whether $texts hold any text read in a file
     */
    public function __construct(
        public readonly array $texts,
        public readonly array $images,
        public readonly array $notices,
        public readonly bool $answerableWithoutImages,
        public readonly bool $hasFileText = false,
    ) {}

    public function hasImages(): bool
    {
        return $this->images !== [];
    }
}
