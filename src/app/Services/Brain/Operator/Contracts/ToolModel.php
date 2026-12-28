<?php

namespace App\Services\Brain\Operator\Contracts;

use App\Models\BrainOperatorTask;
use App\Services\AI\Tools\ToolCallingUnsupported;
use App\Services\AI\Tools\ToolRequestTimedOut;
use App\Services\AI\Tools\ToolSpec;
use App\Services\AI\Tools\ToolTurn;

/** The model that works on an operator task. */
interface ToolModel
{
    /**
     * One request: the task gives the owner, the system text, the integration and the model.
     *
     * @param  list<array<string, mixed>>  $messages  as CallsTools::generateWithTools() takes them
     * @param  ToolSpec[]  $tools
     * @param  ?int  $timeout  seconds; null for the default of the provider
     *
     * @throws ToolCallingUnsupported when the chosen model takes no tools
     * @throws ToolRequestTimedOut when it did not answer in time
     * @throws \RuntimeException on any other failure
     */
    public function turn(BrainOperatorTask $task, array $messages, array $tools, ?int $timeout = null): ToolTurn;
}
