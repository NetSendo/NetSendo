<?php

namespace App\Services\Brain\Operator\Internal;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\Projects\ProjectContext;
use App\Services\Brain\Projects\ProjectResources;
use App\Services\Lists\ListActivityService;
use App\Services\Mail\DirectMail\RecipientPolicy;

final class PersonCard extends ReadTool
{
    private const TIMELINE = 20;

    /** The longest window ListActivityService reads */
    private const DAYS = 1095;

    private const MAX_VALUE = 500;

    public function __construct(
        private ListActivityService $activity,
        private RecipientPolicy $policy,
        private ProjectResources $resources,
    ) {}

    public function key(): string
    {
        return 'person_card';
    }

    protected function description(): string
    {
        return 'Shows one person: their data and custom fields, lists, tags, whether they may be written to '
            .'(the "do not write" mark and blocks of the address) and the newest '.self::TIMELINE.' events. '
            .'Give person_id or email.';
    }

    protected function arguments(): array
    {
        return [
            'person_id' => self::ID + ['description' => 'The person_id from find_person'],
            'email' => ['type' => 'string', 'description' => 'The full e-mail address, when the person_id is not known'],
        ];
    }

    public function run(User $owner, array $arguments): string
    {
        $id = $this->id($arguments, 'person_id');
        $email = $this->text($arguments, 'email');

        if ($id === null && $email === null) {
            return 'person_id or email is required';
        }

        $person = $id !== null
            ? $this->person($owner, $id)
            : Subscriber::where('user_id', $owner->id)->where('email', $email)->first();

        if (! $person) {
            return self::NOTHING;
        }

        // The owner's lists and those of their team. Before the activity is read, which goes by the lists already loaded
        $person->load(['contactLists' => fn ($lists) => $lists
            ->whereIn('contact_lists.id', $owner->accessibleLists()->select('contact_lists.id'))]);
        $contact = CrmContact::forUser($owner->id)->where('subscriber_id', $person->id)->first();
        $check = $this->policy->check($person, RecipientPolicy::MODE_AGENT);

        return implode("\n", [
            $this->row([
                'person_id' => $person->id,
                'email' => $person->email,
                'name' => $this->fullName($person),
                'phone' => $person->phone,
                'state' => $person->display_status,
                'language' => $person->language,
                'source' => $person->source,
                'subscribed_at' => $person->subscribed_at?->format('Y-m-d H:i'),
                'crm_status' => $contact?->status,
                'crm_score' => $contact?->score,
                'crm_position' => $contact?->position,
            ]),
            'Fields: '.$this->list($this->fields($owner, $person)),
            'Lists: '.$this->list($this->lists($owner, $person)),
            // Through the relation: the old `tags` column hides it on attribute access
            'Tags: '.$this->list($person->tags()->where('tags.user_id', $owner->id)->orderBy('tags.name')->pluck('tags.name')->all()),
            'Do not write: '.($person->isDoNotContact() ? 'yes, since '.$person->do_not_contact_at->format('Y-m-d') : 'no'),
            'Writing to this person: '.($check->blocked ? "blocked ({$check->reason})" : 'allowed'),
            'Timeline, newest first:',
            ...($this->timeline($owner, $person, $contact) ?: ['none']),
        ]);
    }

    private function list(array $values): string
    {
        return $values === [] ? 'none' : $this->json($values);
    }

    /** @return list<array<string, string>> each list with its project, when it has one */
    private function lists(User $owner, Subscriber $person): array
    {
        $projects = $this->resources->projectsOf($owner->id, 'list', $person->contactLists->modelKeys());

        return $person->contactLists->map(fn ($list) => [
            'list' => $list->name,
            'status' => $list->pivot->status,
            ...(isset($projects[$list->id]) ? ['project' => ProjectContext::printedName($projects[$list->id])] : []),
        ])->values()->all();
    }

    /** @return array<string, string> */
    private function fields(User $owner, Subscriber $person): array
    {
        $values = $person->fieldValues()
            ->whereRelation('customField', 'user_id', $owner->id)
            ->with('customField')
            ->get()
            // Of two fields with one name the global one counts, as in Subscriber::customFieldsNamed()
            ->sortBy(fn ($value) => [$value->customField->scope, $value->custom_field_id]);

        $fields = [];
        foreach ($values as $value) {
            if (filled($value->value)) {
                $fields[$value->customField->name] ??= $this->cut($value->value, self::MAX_VALUE);
            }
        }

        return $fields;
    }

    /**
     * Mail and list events together with the history on the CRM card.
     *
     * @return string[]
     */
    private function timeline(User $owner, Subscriber $person, ?CrmContact $contact): array
    {
        $events = array_map(fn (array $event) => [
            'at' => $event['occurred_at'],
            'what' => $event['type'],
            'list' => $event['detail']['list_name'] ?? null,
            'subject' => $event['detail']['subject'] ?? null,
            // The query of a link may hold a key
            'url' => isset($event['detail']['url']) ? strtok($event['detail']['url'], '?#') : null,
        ], $this->activity->subscriberActivity($person, ['limit' => self::TIMELINE, 'days' => self::DAYS])['events']);

        $history = $contact?->activities()->forUser($owner->id)->recent(self::TIMELINE)->get()
            ->map(fn (CrmActivity $activity) => [
                'at' => $activity->created_at->format('Y-m-d H:i:s'),
                'what' => $activity->type,
                'text' => $this->cut($activity->content, self::MAX_VALUE),
            ])->all() ?? [];

        return collect([...$events, ...$history])
            ->sortByDesc('at')
            ->take(self::TIMELINE)
            ->map(fn (array $event) => $this->row($event))
            ->values()
            ->all();
    }
}
