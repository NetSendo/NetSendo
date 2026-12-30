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

    /** @param  ?User  $owner  whose task the tool is shown to; an argument may depend on what they have */
    public function spec(?User $owner = null): ToolSpec;

    /**
     * Works on the data of $owner only.
     *
     * @param  array<string, mixed>  $arguments  as the model wrote them
     * @return string plain text for the model, also when an argument is wrong or nothing is found
     */
    public function run(User $owner, array $arguments): string;
}
