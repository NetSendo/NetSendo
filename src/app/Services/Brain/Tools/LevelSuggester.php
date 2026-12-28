<?php

namespace App\Services\Brain\Tools;

use App\Services\Brain\Tools\Data\ToolDefinition;
use App\Services\Brain\Tools\Enums\ToolLevel;

/** Proposes a level for a tool from its hints and its name; the owner decides. */
final class LevelSuggester
{
    private const SEND_WORDS = ['send', 'reply', 'publish', 'post', 'notify'];

    public function suggest(ToolDefinition $tool): ToolLevel
    {
        if (($tool->annotations['readOnlyHint'] ?? null) === true) {
            return ToolLevel::Read;
        }

        if (array_intersect($this->words($tool->name), self::SEND_WORDS) !== []) {
            return ToolLevel::Send;
        }

        return ($tool->annotations['destructiveHint'] ?? null) === false ? ToolLevel::Write : ToolLevel::Destructive;
    }

    /** @return list<string> the words of a name such as `mail_send`, `blog.publish` or `sendSMSNow` */
    private function words(string $name): array
    {
        $words = preg_split('/[_\-.]+|(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', $name, -1, PREG_SPLIT_NO_EMPTY);

        return array_map('strtolower', $words ?: []);
    }
}
