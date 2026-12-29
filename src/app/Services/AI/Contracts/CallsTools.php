<?php

namespace App\Services\AI\Contracts;

use App\Services\AI\Tools\ToolCallingUnsupported;
use App\Services\AI\Tools\ToolRequestTimedOut;
use App\Services\AI\Tools\ToolSpec;
use App\Services\AI\Tools\ToolTurn;

/**
 * A provider that can offer tools to the model. One call is one turn: the caller runs the tools
 * and calls again with the results added to the messages.
 */
interface CallsTools
{
    /**
     * Messages have one shape for every provider and survive being stored as JSON:
     *  - ['role' => 'user', 'text' => string]
     *  - ['role' => 'assistant', 'text' => ?string, 'calls' => [['id' => string, 'name' => string, 'arguments' => array]],
     *     'provider' => string, 'raw' => array], from a ToolTurn
     *  - ['role' => 'tool', 'call_id' => string, 'name' => string, 'text' => string, 'is_error' => bool],
     *     one for each call, right after the turn that made them
     *
     * Tool names must match ^[a-zA-Z0-9_-]{1,64}$, which every provider accepts.
     *
     * Options: max_tokens defaults to 4000, timeout to 120 seconds; num_ctx is read by Ollama only.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  ToolSpec[]  $tools
     * @param  array{model?: ?string, max_tokens?: int, temperature?: float, timeout?: int, num_ctx?: int}  $options
     *
     * @throws ToolCallingUnsupported when the chosen model takes no tools
     * @throws ToolRequestTimedOut when the provider did not answer in time or could not be reached
     * @throws \RuntimeException on any other error, a refusal, a blocked prompt or an unreadable answer
     */
    public function generateWithTools(string $system, array $messages, array $tools, array $options = []): ToolTurn;
}
