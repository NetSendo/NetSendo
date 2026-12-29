<?php

namespace App\Services\AI\Tools;

/** The chosen model (or its endpoint) takes no tools; another model has to be picked. */
class ToolCallingUnsupported extends \RuntimeException
{
    /**
     * How the providers say it. None of them has an error code for this, only the message.
     */
    private const MESSAGES = [
        '/does not support (tools|tool use|tool calling|function calling)/i', // Ollama
        '/no endpoints found that support tool/i', // OpenRouter
        '/function calling is not (enabled|supported)/i', // Gemini
        '/\btools\W* (is|are) not supported/i', // OpenAI
        '/unsupported parameter: \W*tools\b/i', // OpenAI
        '/function tools .*not supported/i', // OpenAI, reasoning models in chat completions
        '#\bv1/responses\b|\bresponses api\b#i', // OpenAI, models with tools in the Responses API only
    ];

    public static function matches(string $error): bool
    {
        foreach (self::MESSAGES as $pattern) {
            if (preg_match($pattern, $error)) {
                return true;
            }
        }

        return false;
    }
}
