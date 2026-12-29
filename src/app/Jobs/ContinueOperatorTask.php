<?php

namespace App\Jobs;

use App\Models\BrainOperatorTask;
use App\Services\Brain\Operator\OperatorRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Works on an operator task outside a request. Never repeated by the queue, and without a failed()
 * method on purpose: a second worker can declare a long job failed while the first still works on
 * it. A task whose job died is ended by brain:operator-tend.
 */
class ContinueOperatorTask implements ShouldQueue
{
    use Queueable;

    public $tries = 1;

    /** Above OperatorRunner::RUN_SECONDS with the last request of a run */
    public $timeout = 660;

    public function __construct(public int $taskId) {}

    public function handle(OperatorRunner $runner): void
    {
        $task = BrainOperatorTask::find($this->taskId);

        if ($task !== null) {
            $runner->advance($task);
        }
    }
}
