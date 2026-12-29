<?php

namespace App\Services\Brain\Operator\Internal;

use App\Models\Subscriber;
use App\Models\User;
use App\Services\Erasure\PhoneMatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class FindPerson extends ReadTool
{
    private const LIMIT = 10;

    /** Fewer digits do not make a phone number */
    private const MIN_DIGITS = 5;

    public function key(): string
    {
        return 'find_person';
    }

    protected function description(): string
    {
        return 'Finds people in the NetSendo contact base by e-mail address or name, or a part of one, or by a phone number, with or without its country code; the ending of a number may match too. '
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

        // One more than is shown, to know whether there are others
        $people = $this->byPhone($owner, $query)
            ->concat($this->byText($owner, $query))
            ->unique('id')
            ->take(self::LIMIT + 1);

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

    /**
     * Every word of the query in the address or the name, the exact address first.
     *
     * @return Collection<int, Subscriber>
     */
    private function byText(User $owner, string $query): Collection
    {
        $people = Subscriber::where('user_id', $owner->id);

        foreach (preg_split('/\s+/', $query) as $word) {
            $people->where(function (Builder $q) use ($word) {
                foreach (['email', 'first_name', 'last_name'] as $column) {
                    $q->orWhere($column, 'like', '%'.addcslashes($word, '%_\\').'%');
                }
            });
        }

        return $people->orderByRaw('CASE WHEN email = ? THEN 0 ELSE 1 END', [$query])
            ->orderByDesc('id')
            ->limit(self::LIMIT + 1)
            ->get()
            ->toBase();
    }

    /**
     * People with this phone number, however it is written. The query only finds candidates,
     * PhoneMatcher decides, and the limit counts those it confirms.
     *
     * @return Collection<int, Subscriber>
     */
    private function byPhone(User $owner, string $query): Collection
    {
        $digits = preg_replace('/\D/', '', $query);

        if (strlen($digits) < self::MIN_DIGITS || ! preg_match('/^[\d\s.()+-]+$/', $query)) {
            return collect();
        }

        $matcher = new PhoneMatcher([$digits]);

        return Subscriber::where('user_id', $owner->id)
            ->where('phone', 'like', $matcher->likePatterns()[0])
            ->lazyByIdDesc(500)
            ->filter(fn (Subscriber $person) => $matcher->mentionedIn($person->phone))
            ->take(self::LIMIT + 1)
            ->collect();
    }
}
