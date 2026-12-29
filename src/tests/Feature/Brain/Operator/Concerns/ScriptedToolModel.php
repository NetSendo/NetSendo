<?php

namespace Tests\Feature\Brain\Operator\Concerns;

use App\Models\BrainOperatorTask;
use App\Services\AI\Tools\ToolTurn;
use App\Services\Brain\Operator\Contracts\ToolModel;
use Closure;
use PHPUnit\Framework\Assert;
use Throwable;

/** A model that says what it was told to, and remembers what it was asked. */
class ScriptedToolModel implements ToolModel
{
    /** @var list<array{messages: array, tools: array, timeout: ?int}> */
    public array $requests = [];

    /** @var list<ToolTurn|Throwable|Closure> */
    private array $script = [];

    /** @param  ToolTurn|Throwable|(Closure(BrainOperatorTask): ToolTurn)  ...$turns */
    public function then(ToolTurn|Throwable|Closure ...$turns): static
    {
        array_push($this->script, ...$turns);

        return $this;
    }

    public function turn(BrainOperatorTask $task, array $messages, array $tools, ?int $timeout = null): ToolTurn
    {
        $this->requests[] = compact('messages', 'tools', 'timeout');

        // Providers turn down a conversation in which a call has no result
        foreach ($messages as $i => $message) {
            foreach ($message['calls'] ?? [] as $n => $call) {
                Assert::assertSame(['tool', $call['id']], [$messages[$i + 1 + $n]['role'] ?? null, $messages[$i + 1 + $n]['call_id'] ?? null]);
            }
        }

        $next = array_shift($this->script) ?? Assert::fail('The model was asked more often than expected.');
        $next = $next instanceof Closure ? $next($task) : $next;

        return $next instanceof Throwable ? throw $next : $next;
    }
}
