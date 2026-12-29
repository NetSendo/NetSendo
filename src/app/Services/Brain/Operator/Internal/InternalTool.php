<?php

namespace App\Services\Brain\Operator\Internal;

use App\Models\User;
use App\Services\AI\Tools\ToolSpec;
use App\Services\Brain\Tools\Enums\ToolLevel;

/** A tool built into NetSendo that the operator can use next to the connected ones. */
interface InternalTool
{
    public function key(): string;

    public function level(): ToolLevel;

    public function spec(): ToolSpec;

    /**
     * Works on the data of $owner only.
     *
     * @param  array<string, mixed>  $arguments  as the model wrote them
     * @return string plain text for the model, also when an argument is wrong or nothing is found
     */
    public function run(User $owner, array $arguments): string;
}
