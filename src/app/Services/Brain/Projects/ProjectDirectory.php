<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Which projects a user has, and which of them a text or a value from outside names.
 *
 * Bound as scoped: a request or a queued job reads a user's projects once.
 */
final class ProjectDirectory
{
    /** A shorter name or alias would be found in ordinary sentences. */
    public const MIN_NAME_LENGTH = 3;

    /** @var array<int, Collection<int, BrainProject>> */
    private array $active = [];

    /** @return Collection<int, BrainProject> */
    public function active(int $userId): Collection
    {
        return $this->active[$userId] ??= BrainProject::forUser($userId)
            ->active()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function hasAny(int $userId): bool
    {
        return $this->active($userId)->isNotEmpty();
    }

    /** Whether an answer may name projects: the public API of an account without them stays as it was. */
    public function shownIn(Request $request, int $userId): bool
    {
        return ! $request->routeIs('api.v1.*') || $this->hasAny($userId);
    }

    /** The id comes from a request or a model answer, so it can be anything. */
    public function find(int $userId, mixed $projectId): ?BrainProject
    {
        // A cast alone would read an array, true or "3 apples" as an id
        if (! is_int($projectId) && ! (is_string($projectId) && preg_match('/^\d+$/D', $projectId))) {
            return null;
        }

        return $this->active($userId)->firstWhere('id', (int) $projectId);
    }

    /**
     * The projects whose name or an alias stands in the text as whole words.
     *
     * @return Collection<int, BrainProject>
     */
    public function named(int $userId, string $text): Collection
    {
        $text = $this->fold($text);
        $matches = [];

        foreach ($this->active($userId) as $project) {
            foreach ($this->namesOf($project) as $name) {
                $name = $this->fold($name);

                if (strlen($name) < self::MIN_NAME_LENGTH) {
                    continue;
                }

                preg_match_all('/(?<![a-z0-9])'.preg_quote($name, '/').'(?![a-z0-9])/', $text, $found, PREG_OFFSET_CAPTURE);

                foreach ($found[0] as [, $start]) {
                    $matches[] = ['id' => $project->id, 'start' => $start, 'end' => $start + strlen($name)];
                }
            }
        }

        // Longest first, so a match is only ever dropped for a longer one that was itself kept
        usort($matches, fn (array $a, array $b) => ($b['end'] - $b['start']) <=> ($a['end'] - $a['start']));

        $kept = [];

        foreach ($matches as $match) {
            $covered = collect($kept)->contains(fn (array $other) => $match['start'] < $other['end']
                && $other['start'] < $match['end']
                && $other['end'] - $other['start'] > $match['end'] - $match['start']);

            if (! $covered) {
                $kept[] = $match;
            }
        }

        return $this->active($userId)->whereIn('id', array_column($kept, 'id'))->values();
    }

    public function forget(?int $userId = null): void
    {
        if ($userId === null) {
            $this->active = [];
        } else {
            unset($this->active[$userId]);
        }
    }

    /**
     * A stored row may hold anything as aliases, and one bad row must not break the chat.
     *
     * @return list<string>
     */
    private function namesOf(BrainProject $project): array
    {
        $aliases = is_array($project->aliases) ? array_values(array_filter($project->aliases, 'is_string')) : [];

        return [(string) $project->name, ...$aliases];
    }

    /** Without case and diacritics. A doubled space or a line break must not split a name of two words. */
    public function fold(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', Str::lower(Str::ascii($value))));
    }
}
