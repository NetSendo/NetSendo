<?php

namespace App\Services\Erasure;

use App\Models\AutomationRuleLog;
use App\Models\AutoWebinarChatScript;
use App\Models\CalendlyEvent;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\FormSubmission;
use App\Models\Message;
use App\Models\PageVisit;
use App\Models\PixelEvent;
use App\Models\Subscriber;
use App\Models\SubscriberDevice;
use App\Models\Webinar;
use App\Models\WebinarChatMessage;
use App\Models\WebinarRegistration;
use App\Services\SubscriberErasureService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Everything one account holds about one person. The same queries count the rows for the
 * confirmation window and delete them, so the two cannot disagree.
 */
class ErasureScope
{
    public const AREAS = [
        'subscribers', 'crm', 'messages', 'forms', 'webinars', 'calendly', 'tracking', 'automations', 'cards',
    ];

    /** @var array<int, int> */
    private array $subscriberIds;

    /** @var array<int, string> */
    private array $visitorTokens;

    /** @var array<int, int> the person's devices, shared ones included */
    private array $deviceIds;

    /**
     * @param  array<int, int>  $userIds  the account owner and their team members
     * @param  Collection<int, Subscriber>  $subscribers
     * @param  string  $email  normalised
     */
    private function __construct(private array $userIds, private Collection $subscribers, private string $email)
    {
        $this->subscriberIds = $subscribers->modelKeys();
        $this->visitorTokens = $this->findVisitorTokens();
        $this->deviceIds = $this->findDeviceIds();
    }

    public static function forPerson(int $ownerId, string $email): self
    {
        $erasure = app(SubscriberErasureService::class);
        $subscribers = $erasure->findSubscribers($ownerId, $email);

        return new self(
            $erasure->accountUserIds($ownerId),
            $subscribers,
            SubscriberErasureService::normaliseAddress($email),
        );
    }

    /** @return array<string, int> what delete() would remove, by area */
    public function counts(): array
    {
        $counts = array_fill_keys(self::AREAS, 0);

        foreach ($this->queries() as $area => $queries) {
            foreach ($queries as $query) {
                $counts[$area] += $query->count();
            }
        }

        $counts['subscribers'] = $this->subscribers->count();

        return $counts;
    }

    /**
     * Call inside a transaction only.
     *
     * @return array<string, int> what was deleted, by area
     */
    public function delete(): array
    {
        // Holds back new visits and events of these rows until the transaction ends
        Subscriber::withTrashed()->whereKey($this->subscriberIds)->lockForUpdate()->pluck('id');

        $removed = array_fill_keys(self::AREAS, 0);
        $queries = $this->queries();

        $this->handOverSharedDevices();

        foreach ($queries as $area => $areaQueries) {
            foreach ($areaQueries as $query) {
                // Not delete(), which would only hide the rows of a soft-deleting model
                $removed[$area] += $query->forceDelete();
            }
        }

        // Last: deleting a subscriber makes the database unlink or remove rows found by its id
        $removed['subscribers'] = $this->deleteSubscribers();

        return $removed;
    }

    /**
     * The rows to delete besides the subscribers themselves, in the order of deletion.
     *
     * All queries are built before the first delete, so ids that another area removes must be
     * plucked here, never left as subqueries. A soft-deleting model needs withTrashed().
     *
     * @return array<string, array<int, Builder>>
     */
    private function queries(): array
    {
        $contactIds = $this->findContactIds();
        $registrationIds = $this->findRegistrationIds();

        return [
            'crm' => [$this->crmHistory($contactIds)],
            'messages' => [Message::withTrashed()->whereKey($this->findIndividualMessageIds())],
            // Scripts go first: deleting a registration deletes its chat messages
            'webinars' => [
                AutoWebinarChatScript::whereKey($this->findChatScriptIds($registrationIds)),
                WebinarRegistration::whereKey($registrationIds),
            ],
            'calendly' => [$this->calendlyBookings($contactIds)],
            'forms' => [FormSubmission::whereIn('subscriber_id', $this->subscriberIds)],
            // Events go before devices: deleting a device takes its events along, uncounted
            'tracking' => [
                $this->tracked(PixelEvent::class)->whereIn('subscriber_id', $this->subscriberIds),
                $this->tracked(PixelEvent::class)->whereNull('subscriber_id')
                    ->whereIn('subscriber_device_id', $this->deviceIds),
                SubscriberDevice::whereKey($this->deviceIds)
                    ->whereDoesntHave('pixelEvents', fn (Builder $events) => $this->ofSomebodyElse($events)),
                $this->tracked(PageVisit::class)->whereIn('subscriber_id', $this->subscriberIds),
                $this->tracked(PageVisit::class)->whereNull('subscriber_id')
                    ->whereIn('visitor_token', $this->findUnsharedVisitorTokens()),
            ],
            'automations' => [AutomationRuleLog::whereIn('subscriber_id', $this->subscriberIds)],
        ];
    }

    /**
     * A contact removed from the CRM is only hidden, so it is included.
     *
     * @return array<int, int>
     */
    private function findContactIds(): array
    {
        return CrmContact::withTrashed()->whereIn('subscriber_id', $this->subscriberIds)->pluck('id')->all();
    }

    /**
     * The database removes the CRM contact together with the subscriber, but the contact's
     * history hangs on a morph relation with no foreign key.
     *
     * @param  array<int, int>  $contactIds
     */
    private function crmHistory(array $contactIds): Builder
    {
        return CrmActivity::where('subject_type', (new CrmContact)->getMorphClass())
            ->whereIn('subject_id', $contactIds);
    }

    /**
     * Messages written to this person alone, trashed ones too. A duplicate keeps the
     * is_individual mark and can go to whole lists, and the queue may not show them yet or
     * any more, so a message with lists or CRM contacts of its own stays.
     *
     * @return array<int, int>
     */
    private function findIndividualMessageIds(): array
    {
        return Message::withTrashed()
            ->whereIn('user_id', $this->userIds)
            ->where('is_individual', true)
            ->whereHas('queueEntries', fn (Builder $entries) => $entries->whereIn('subscriber_id', $this->subscriberIds))
            ->whereDoesntHave('queueEntries', fn (Builder $entries) => $entries->whereNotIn('subscriber_id', $this->subscriberIds))
            ->whereDoesntHave('contactLists', fn (Builder $lists) => $lists->withTrashed())
            ->whereDoesntHave('crmContacts', fn (Builder $contacts) => $contacts->withTrashed())
            ->pluck('id')
            ->all();
    }

    private function accountWebinars(): Builder
    {
        return Webinar::whereIn('user_id', $this->userIds)->select('id');
    }

    /** @return array<int, int> */
    private function findRegistrationIds(): array
    {
        $registrations = fn () => WebinarRegistration::whereIn('webinar_id', $this->accountWebinars());

        return [
            ...$registrations()->whereIn('subscriber_id', $this->subscriberIds)->pluck('id'),
            ...$this->findIdsByAddress($registrations(), 'email'),
        ];
    }

    /**
     * Scripts made from the person's chat messages, and unlinked copies of those messages or scripts.
     *
     * @param  array<int, int>  $registrationIds
     * @return array<int, int>
     */
    private function findChatScriptIds(array $registrationIds): array
    {
        $messages = WebinarChatMessage::whereIn('registration_id', $registrationIds)->get(['id', 'sender_name', 'message']);
        $scripts = fn () => AutoWebinarChatScript::whereIn('webinar_id', $this->accountWebinars());
        $linked = $scripts()->whereIn('source_message_id', $messages->modelKeys())->get(['id', 'sender_name', 'message_text']);

        // A duplicated script loses the link. A linked one may have been edited since, so both wordings count
        $said = $messages->map(fn (WebinarChatMessage $message) => [$message->sender_name, $message->message])
            ->concat($linked->map(fn (AutoWebinarChatScript $script) => [$script->sender_name, $script->message_text]));

        $copies = $scripts()->whereNull('source_message_id')
            ->whereIn('sender_name', $said->pluck(0))
            ->whereIn('message_text', $said->pluck(1))
            ->get(['id', 'sender_name', 'message_text'])
            ->filter(fn (AutoWebinarChatScript $script) => in_array([$script->sender_name, $script->message_text], $said->all(), true));

        return [...$linked->modelKeys(), ...$copies->modelKeys()];
    }

    /** @param  array<int, int>  $contactIds */
    private function calendlyBookings(array $contactIds): Builder
    {
        $bookings = fn () => CalendlyEvent::whereIn('user_id', $this->userIds);

        return CalendlyEvent::whereKey([
            ...$bookings()->whereIn('subscriber_id', $this->subscriberIds)->pluck('id'),
            ...$bookings()->whereIn('crm_contact_id', $contactIds)->pluck('id'),
            ...$this->findIdsByAddress($bookings(), 'invitee_email'),
        ]);
    }

    /**
     * Rows that hold the address themselves. The database finds candidates, PHP decides.
     *
     * @return array<int, int>
     */
    private function findIdsByAddress(Builder $rows, string $column): array
    {
        return $rows->whereRaw("LOWER(TRIM({$column})) = ?", [$this->email])
            ->pluck($column, 'id')
            ->filter(fn (string $address) => SubscriberErasureService::normaliseAddress($address) === $this->email)
            ->keys()
            ->all();
    }

    /**
     * Tracking rows of this account only.
     *
     * @param  class-string<SubscriberDevice|PageVisit|PixelEvent>  $model
     */
    private function tracked(string $model): Builder
    {
        return $model::whereIn('user_id', $this->userIds);
    }

    /** @return array<int, string> */
    private function findVisitorTokens(): array
    {
        return collect([SubscriberDevice::class, PageVisit::class])
            ->flatMap(fn (string $model) => $this->tracked($model)
                ->whereIn('subscriber_id', $this->subscriberIds)
                ->distinct()
                ->pluck('visitor_token'))
            // An empty token would match every other visitor without one
            ->filter(fn (?string $token) => filled($token))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The person's tokens without those of another person's device, whose unowned visits
     * stay as the unowned events on it do.
     *
     * @return array<int, string>
     */
    private function findUnsharedVisitorTokens(): array
    {
        $taken = $this->ofSomebodyElse($this->tracked(SubscriberDevice::class))
            ->whereIn('visitor_token', $this->visitorTokens)
            ->pluck('visitor_token')
            ->all();

        return array_values(array_diff($this->visitorTokens, $taken));
    }

    /**
     * Devices linked to the person, and unlinked ones that carry one of their visitor tokens.
     *
     * @return array<int, int>
     */
    private function findDeviceIds(): array
    {
        return [
            ...$this->tracked(SubscriberDevice::class)
                ->whereIn('subscriber_id', $this->subscriberIds)
                ->pluck('id'),
            ...$this->tracked(SubscriberDevice::class)
                ->whereNull('subscriber_id')
                ->whereIn('visitor_token', $this->visitorTokens)
                ->pluck('id'),
        ];
    }

    private function ofSomebodyElse(Builder $events): Builder
    {
        return $events->whereNotNull('subscriber_id')->whereNotIn('subscriber_id', $this->subscriberIds);
    }

    /** A device somebody else used too stays, and becomes that of whoever used it last. */
    private function handOverSharedDevices(): void
    {
        $lastOtherPerson = $this->ofSomebodyElse(PixelEvent::query())
            ->select('subscriber_id')
            ->whereColumn('subscriber_device_id', 'subscriber_devices.id')
            ->latest('occurred_at')
            ->latest('id')
            ->limit(1);

        SubscriberDevice::whereKey($this->deviceIds)
            ->whereHas('pixelEvents', fn (Builder $events) => $this->ofSomebodyElse($events))
            ->update(['subscriber_id' => $lastOtherPerson]);
    }

    /** One by one through the model: a person has only a few rows. */
    private function deleteSubscribers(): int
    {
        foreach ($this->subscribers as $subscriber) {
            $subscriber->fieldValues()->delete();
            $subscriber->tags()->detach();
            $subscriber->contactLists()->detach();

            // A hard delete: the database removes the rows that point at the subscriber
            $subscriber->forceDelete();
        }

        return $this->subscribers->count();
    }
}
