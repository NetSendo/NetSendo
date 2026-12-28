<?php

namespace App\Services\Brain\Operator\Internal;

use App\Models\Subscriber;
use App\Models\User;
use App\Services\Erasure\PhoneMatcher;
use Illuminate\Database\Eloquent\Builder;

final class FindPerson extends ReadTool
{
    private const LIMIT = 10;

    public function key(): string
    {
        return 'find_person';
    }

    protected function description(): string
    {
        return 'Finds people in the NetSendo contact base by e-mail address, name or phone number, or a part of one. '
            .'Gives up to '.self::LIMIT.' people with their person_id.';
    }

    protected function arguments(): array
    {
        return ['query' => ['type' => 'string', 'description' => 'An e-mail address, a name or a phone number']];
    }

    protected function required(): array
    {
        return ['query'];
    }

    public function run(User $owner, array $arguments): string
    {
        $query = $this->text($arguments, 'query');

        if ($query === null) {
            return 'query is required';
        }

        $people = Subscriber::where('user_id', $owner->id)
            ->where(fn (Builder $q) => $this->match($q, $query))
            ->orderByRaw('CASE WHEN email = ? THEN 0 ELSE 1 END', [$query])
            ->orderByDesc('id')
            ->limit(self::LIMIT + 1)
            ->get();

        if ($people->isEmpty()) {
            return self::NOTHING;
        }

        $lines = $people->take(self::LIMIT)->map(fn (Subscriber $person) => $this->row([
            'person_id' => $person->id,
            'email' => $person->email,
            'name' => $this->fullName($person),
            'phone' => $person->phone,
            'state' => $person->display_status,
        ]));

        if ($people->count() > self::LIMIT) {
            $lines->push('More people match; use a longer query to narrow them down.');
        }

        return $lines->implode("\n");
    }

    /** Every word of the query somewhere in the person's data, or the same phone number. */
    private function match(Builder $q, string $query): void
    {
        $q->where(function (Builder $q) use ($query) {
            foreach (preg_split('/\s+/', $query) as $word) {
                $q->where(function (Builder $q) use ($word) {
                    foreach (['email', 'first_name', 'last_name', 'phone'] as $column) {
                        $q->orWhere($column, 'like', '%'.addcslashes($word, '%_\\').'%');
                    }
                });
            }
        });

        // Written with other spaces or another country code
        $digits = preg_replace('/\D/', '', $query);
        if (strlen($digits) >= 7 && preg_match('/^[\d\s.()+-]+$/', $query)) {
            $q->orWhere('phone', 'like', (new PhoneMatcher([$digits]))->likePatterns()[0]);
        }
    }
}
