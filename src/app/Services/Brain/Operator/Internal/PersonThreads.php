<?php

namespace App\Services\Brain\Operator\Internal;

use App\Models\User;
use App\Services\Mail\DirectMail\DirectMailService;

final class PersonThreads extends ReadTool
{
    private const THREADS = 5;

    private const MAILS = 10;

    private const MAX_TEXT = 2000;

    public function __construct(private DirectMailService $directMail) {}

    public function key(): string
    {
        return 'person_threads';
    }

    protected function description(): string
    {
        return 'Shows the one-to-one e-mail conversations with a person: the last '.self::THREADS.' threads with up to '
            .self::MAILS.' last messages each, newest first.';
    }

    protected function arguments(): array
    {
        return ['person_id' => self::ID + ['description' => 'The person_id from find_person']];
    }

    protected function required(): array
    {
        return ['person_id'];
    }

    public function run(User $owner, array $arguments): string
    {
        $id = $this->id($arguments, 'person_id');

        if ($id === null) {
            return 'person_id is required';
        }

        $person = $this->person($owner, $id);
        $threads = $person ? $this->directMail->threadsFor($person, self::THREADS) : [];
        $lines = [];

        foreach ($threads as $thread) {
            $lines[] = $this->row(['thread_id' => $thread['id'], 'subject' => $thread['subject']]);

            // Newest first, so a result that is too long loses the oldest mails
            foreach (array_reverse(array_slice($thread['messages'], -self::MAILS)) as $mail) {
                $lines[] = $this->row([
                    'at' => $mail['at'],
                    'direction' => $mail['direction'],
                    'status' => $mail['status'],
                    'mailbox' => $mail['mailbox']['from_email'] ?? null,
                    'text' => $this->cut($mail['body'], self::MAX_TEXT),
                ]);
            }
        }

        return $lines === [] ? self::NOTHING : implode("\n", $lines);
    }
}
