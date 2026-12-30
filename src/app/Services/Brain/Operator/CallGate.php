<?php

namespace App\Services\Brain\Operator;

use App\Models\AiBrainSettings;
use App\Models\BrainConnectionTool;
use App\Models\BrainOperatorSettings;
use App\Models\BrainOperatorTask;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Services\AI\Tools\ToolCall;
use App\Services\Brain\Operator\Enums\OperatorMode;
use App\Services\Brain\Operator\Internal\InternalTools;
use App\Services\Brain\Tools\Enums\ToolLevel;
use App\Services\Brain\Tools\SendProfile;
use App\Services\Mail\DirectMail\RecipientCheck;
use App\Services\Mail\DirectMail\RecipientPolicy;
use App\Services\SubscriberErasureService;

/**
 * Decides about one call the model asked for. The first rule that is not met ends the check.
 *
 * It goes by what is stored now, not by what the model was shown: the owner may have changed a tool
 * since the task started, and a call that waited for the owner is checked again before it is made.
 * The mode and the simulation of a task are kept from its start, and what is set now counts only
 * where it is stricter: tightening applies at once, loosening to tasks started afterwards.
 */
final class CallGate
{
    private const MAX_ARGUMENT_CHARS = 100_000;

    private const MAX_ERRORS = 3;

    /** An error repeats names the model wrote, of any length */
    private const MAX_ERROR_CHARS = 300;

    /** Level => [limit in the settings, daily counter, what is counted] */
    private const DAILY = [
        'send' => ['daily_sends', 'sends', 'messages sent'],
        'write' => ['daily_changes', 'changes', 'changes'],
        'destructive' => ['daily_irreversible', 'irreversible', 'irreversible actions'],
    ];

    public function __construct(
        private InternalTools $internalTools,
        private ArgumentCheck $argumentCheck,
        private DailyCounters $counters,
        private RecipientPolicy $recipientPolicy,
    ) {}

    public function decide(BrainOperatorTask $task, ?ResolvedTool $tool, ToolCall $call): Decision
    {
        if ($tool === null) {
            return $this->refuse('unknown_tool', 'There is no tool with this name.');
        }

        $refusal = $this->toolRefusal($task->user_id, $tool);

        if ($refusal !== null) {
            return $refusal;
        }

        $level = $tool->level;
        $stored = $tool->kind === ResolvedTool::EXTERNAL ? BrainConnectionTool::find($tool->connectionToolId) : null;
        $schema = $tool->kind === ResolvedTool::EXTERNAL
            ? $stored?->input_schema
            // With the owner, as the toolbox was built: an argument may be declared only for some
            : $this->internalTools->find((string) $tool->internalKey)?->spec($task->user)->schema;

        $errors = $this->argumentErrors($schema ?? [], $call);
        $recipientFields = $level === ToolLevel::Send
            ? SendProfile::recipientFields(SendProfile::normalise($stored?->send_profile), $call->arguments)
            : [];
        $addresses = [];

        foreach ($errors === [] ? $recipientFields : [] as $field) {
            $found = SendProfile::addressesIn($call->arguments[$field] ?? null);

            if ($found === null) {
                $errors[] = "{$field}: must hold plain e-mail addresses only";
            } else {
                array_push($addresses, ...$found);
            }
        }

        if ($errors !== []) {
            return $this->refuse('bad_arguments', 'The arguments are not valid. '.implode('; ', array_map(
                fn (string $error) => mb_substr($error, 0, self::MAX_ERROR_CHARS),
                array_slice($errors, 0, self::MAX_ERRORS),
            )));
        }

        $addresses = array_values(array_unique($addresses));

        $settings = BrainOperatorSettings::forOwner($task->user_id);

        return $this->overLimit($task, $settings, $level, count($addresses))
            ?? $this->byRecipientsAndMode($task, $settings, $level, $addresses);
    }

    /**
     * Whether the tool may be used now at all, whatever the arguments. The executor asks again just
     * before the call. A tool whose level has changed is out for the rest of the task: what was
     * decided about its calls was decided for another level.
     */
    public function toolRefusal(int $ownerId, ResolvedTool $tool): ?Decision
    {
        if ($tool->kind === ResolvedTool::INTERNAL) {
            $level = $this->internalTools->find((string) $tool->internalKey)?->level();
        } else {
            if (BrainOperatorSettings::forOwner($ownerId)->isStopped()) {
                return $this->refuse('stopped', 'The account owner has stopped the use of connected tools.');
            }

            $stored = BrainConnectionTool::with('brainConnection')->find($tool->connectionToolId);
            $connection = $stored?->brainConnection;
            $isUsable = $connection !== null
                && $connection->user_id === $ownerId
                && $stored->isEnabled()
                && $connection->isUsable()
                && ! $connection->isPaused();
            $level = $isUsable ? $stored->level : null;
        }

        return match ($level) {
            $tool->level => null,
            null => $this->refuse('tool_off', 'This tool is not available now.'),
            default => $this->refuse('tool_changed', 'The account owner has changed what this tool may do. It cannot be used any more in this task.'),
        };
    }

    /** @return string[] */
    private function argumentErrors(array $schema, ToolCall $call): array
    {
        if ($call->invalid !== null) {
            return [$call->invalid];
        }

        $encoded = json_encode($call->arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($encoded === false) {
            return ['arguments: cannot be written as JSON'];
        }

        if (mb_strlen($encoded) > self::MAX_ARGUMENT_CHARS) {
            return ['arguments: longer than '.self::MAX_ARGUMENT_CHARS.' characters'];
        }

        return $this->argumentCheck->errors($schema, $call->arguments);
    }

    private function overLimit(BrainOperatorTask $task, BrainOperatorSettings $settings, ToolLevel $level, int $recipients): ?Decision
    {
        $limit = $settings->limit('task_calls');

        if ($task->calls_count >= $limit) {
            return $this->refuse('task_limit', "This task has used all of its {$limit} tool calls.");
        }

        if (isset(self::DAILY[$level->value])) {
            [$key, $counter, $what] = self::DAILY[$level->value];
            $limit = $settings->limit($key);

            if ($this->counters->used($task->user_id, $counter) >= $limit) {
                return $this->refuse('daily_limit', "The daily limit of {$limit} {$what} has been reached.");
            }
        }

        $limit = $settings->limit('recipients_per_message');

        return $recipients > $limit
            ? $this->refuse('too_many_recipients', "The message has {$recipients} recipients; at most {$limit} are allowed.")
            : null;
    }

    /** @param  list<string>  $addresses */
    private function byRecipientsAndMode(BrainOperatorTask $task, BrainOperatorSettings $settings, ToolLevel $level, array $addresses): Decision
    {
        $outsideBase = false;

        foreach ($addresses as $address) {
            [$isKnown, $block] = $this->recipient($task->user_id, $address);
            $outsideBase = $outsideBase || ! $isKnown;

            if ($block !== null) {
                $why = str_replace('_', ' ', $block);

                return $this->refuse('recipient_blocked', "{$address} must not be written to: {$why}.");
            }
        }

        return new Decision(match (true) {
            $level === ToolLevel::Read => Decision::EXECUTE,
            $task->dry_run || AiBrainSettings::getForUser($task->user_id)->isDryRun() => Decision::DRY_RUN,
            $task->mode === OperatorMode::Auto && $settings->mode() === OperatorMode::Auto => Decision::EXECUTE,
            default => Decision::ASK,
        }, outsideBase: $outsideBase);
    }

    /** @return array{bool, ?string} whether the address is in the contact base, and why it is blocked */
    private function recipient(int $ownerId, string $address): array
    {
        $spellings = SendProfile::spellings($address);

        // Stored addresses keep their letter case, and MySQL ignores accents: PHP has the last word
        $people = Subscriber::withTrashed()
            ->where('user_id', $ownerId)
            ->whereRaw('LOWER(TRIM(email)) IN (?, ?)', $spellings)
            ->get()
            ->filter(fn (Subscriber $person) => in_array(SubscriberErasureService::normaliseAddress($person->email), $spellings, true));

        // The list first: an erased person has no row any more, and the policy knows the spelling
        // of the row only
        foreach ($spellings as $spelling) {
            if (SuppressionList::isSuppressed($ownerId, $spelling)) {
                return [$people->isNotEmpty(), RecipientCheck::SUPPRESSED];
            }
        }

        // Someone deleted and added again counts as they are now
        $present = $people->reject(fn (Subscriber $person) => $person->trashed());

        foreach ($present->isEmpty() ? $people : $present as $person) {
            $check = $this->recipientPolicy->check($person, RecipientPolicy::MODE_AGENT);

            if ($check->blocked) {
                return [true, $check->reason];
            }
        }

        return [$people->isNotEmpty(), null];
    }

    private function refuse(string $reason, string $message): Decision
    {
        return new Decision(Decision::REFUSE, $reason, $message);
    }
}
