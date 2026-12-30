<?php

namespace App\Services\Erasure;

use App\Models\AutomationRuleLog;
use App\Models\AutoWebinarChatScript;
use App\Models\CalendlyEvent;
use App\Models\CardIntelScan;
use App\Models\ContactIntelligenceRecord;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmTask;
use App\Models\DirectThread;
use App\Models\DirectThreadMessage;
use App\Models\FormSubmission;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\PageVisit;
use App\Models\PixelEvent;
use App\Models\SalesReactionItem;
use App\Models\Subscriber;
use App\Models\SubscriberDevice;
use App\Models\Webinar;
use App\Models\WebinarChatMessage;
use App\Models\WebinarRegistration;
use App\Services\Crm\CrmTaskExternalCleanup;
use App\Services\SubscriberErasureService;
use Carbon\CarbonInterface;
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
     * @param  ?CarbonInterface  $cutoff  rows created after it are left out
     * @param  bool  $spareUsed  and so are webinar registrations used after it
     */
    private function __construct(
        private array $userIds,
        private Collection $subscribers,
        private string $email,
        private ?CarbonInterface $cutoff = null,
        private bool $spareUsed = false,
    ) {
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

    /**
     * Only what is found by the address itself and was there at the cutoff, whether or not the
     * account has the person now: what an erasure in the past or a row saved in the moment of
     * one left behind.
     *
     * @param  bool  $spareUsed  for an erasure from before the register: it left registrations
     *                           in place, so one used since the cutoff is the person's again.
     *                           An erasure by us left none, so an old enough row slipped past it.
     */
    public static function before(int $ownerId, string $email, CarbonInterface $cutoff, bool $spareUsed = false): self
    {
        return new self(
            app(SubscriberErasureService::class)->accountUserIds($ownerId),
            new Collection,
            SubscriberErasureService::normaliseAddress($email),
            $cutoff,
            $spareUsed,
        );
    }

    /**
     * Whether the account has a registration of the address that was used since the cutoff. A
     * webinar keeps one per address, so somebody who comes back gets their old one, and no
     * subscriber need be made for them.
     */
    public static function usedRegistrationSince(int $ownerId, string $email, CarbonInterface $cutoff): bool
    {
        return self::before($ownerId, $email, $cutoff)->findRegistrationIdsUsedSinceCutoff() !== [];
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
     * What has to be removed outside the database once the erasure is done. Call before
     * delete(), in the same transaction: afterwards the rows that say it are gone.
     *
     * The phone numbers are all of the person's, also one that somebody else has too.
     *
     * @return array{
     *     subscriber_ids: array<int, int>, contact_ids: array<int, int>, task_ids: array<int, int>,
     *     message_ids: array<int, int>, registration_ids: array<int, int>, reaction_item_ids: array<int, int>,
     *     phones: array<int, string>,
     *     outside: array<int, array<string, int|string|null>>, files: array<int, array{disk: string, path: string}>
     * }
     */
    public function leftovers(): array
    {
        $contactIds = $this->findContactIds();
        $taskIds = $this->findTaskIds($contactIds, $this->findBookingIds($contactIds));
        $messageIds = $this->findIndividualMessageIds();

        return [
            'subscriber_ids' => $this->subscriberIds,
            'contact_ids' => $contactIds,
            'task_ids' => $taskIds,
            'message_ids' => $messageIds,
            'registration_ids' => $this->findRegistrationIds(),
            // Swept later, but the link to the subscriber is gone by then
            'reaction_item_ids' => SalesReactionItem::whereIn('user_id', $this->userIds)
                ->whereIn('subscriber_id', $this->subscriberIds)
                ->pluck('id')
                ->all(),
            'phones' => $this->findPhones(),
            'outside' => CrmTaskExternalCleanup::linksAmong($taskIds),
            'files' => $this->findFiles($this->findCards($contactIds)['scans'], $messageIds),
        ];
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
        $bookingIds = $this->findBookingIds($contactIds);
        $cards = $this->findCards($contactIds);

        return [
            // The bookings that name some of the tasks are only deleted further down
            'crm' => [$this->crmHistory($contactIds), CrmTask::whereKey($this->findTaskIds($contactIds, $bookingIds))],
            // The threads and what we sent in them go with the subscribers; the replies are counted here
            'messages' => [Message::withTrashed()->whereKey($this->findIndividualMessageIds()), $this->replies()],
            // Scripts go first: deleting a registration deletes its chat messages
            'webinars' => [
                AutoWebinarChatScript::whereKey($this->findChatScriptIds($registrationIds)),
                WebinarRegistration::whereKey($registrationIds),
            ],
            'calendly' => [CalendlyEvent::whereKey($bookingIds)],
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
            // The database removes what was read from a scan together with it
            'cards' => [CardIntelScan::whereKey($cards['scans']), ContactIntelligenceRecord::whereKey($cards['records'])],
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
     * Messages written to this person alone, trashed ones too: the mails of their one-to-one
     * threads, and what the queue shows as theirs. A duplicate keeps the is_individual mark
     * and can go to whole lists, and the queue may not show them yet or any more, so there
     * a message with lists or CRM contacts of its own stays.
     *
     * @return array<int, int>
     */
    private function findIndividualMessageIds(): array
    {
        $queued = Message::withTrashed()
            ->whereIn('user_id', $this->userIds)
            ->where('is_individual', true)
            ->whereHas('queueEntries', fn (Builder $entries) => $entries->whereIn('subscriber_id', $this->subscriberIds))
            ->whereDoesntHave('queueEntries', fn (Builder $entries) => $entries->whereNotIn('subscriber_id', $this->subscriberIds))
            ->whereDoesntHave('contactLists', fn (Builder $lists) => $lists->withTrashed())
            ->whereDoesntHave('crmContacts', fn (Builder $contacts) => $contacts->withTrashed())
            ->pluck('id')
            ->all();

        return array_values(array_unique([...$queued, ...$this->findThreadMailIds()]));
    }

    /**
     * The queue entry of a thread's mail can be gone, so the thread itself names it.
     *
     * @return array<int, int>
     */
    private function findThreadMailIds(): array
    {
        return Message::withTrashed()
            ->whereIn('user_id', $this->userIds)
            ->whereIn('id', DirectThreadMessage::whereIn('direct_thread_id', $this->findThreadIds())
                ->where('direction', DirectThreadMessage::DIRECTION_OUTBOUND)
                ->select('message_id'))
            ->pluck('id')
            ->all();
    }

    /**
     * Also a thread of one user of the account on the subscriber row of another.
     *
     * @return array<int, int>
     */
    private function findThreadIds(): array
    {
        return DirectThread::whereIn('user_id', $this->userIds)
            ->whereIn('subscriber_id', $this->subscriberIds)
            ->pluck('id')
            ->all();
    }

    private function replies(): Builder
    {
        return DirectThreadMessage::whereIn('direct_thread_id', $this->findThreadIds())
            ->where('direction', DirectThreadMessage::DIRECTION_INBOUND);
    }

    private function accountWebinars(): Builder
    {
        return Webinar::whereIn('user_id', $this->userIds)->select('id');
    }

    /** @return array<int, int> */
    private function findRegistrationIds(): array
    {
        $registrations = fn () => $this->upToCutoff(WebinarRegistration::whereIn('webinar_id', $this->accountWebinars()));

        $ids = [
            ...$registrations()->whereIn('subscriber_id', $this->subscriberIds)->pluck('id'),
            ...$this->findIdsByAddress($registrations(), 'email'),
        ];

        return $this->spareUsed ? array_values(array_diff($ids, $this->findRegistrationIdsUsedSinceCutoff())) : $ids;
    }

    /**
     * Those of the address that the person has come to or written in, or that are for a start
     * still after the cutoff: the session's, or without one the webinar's. Not updated_at: any
     * write to the row moves it.
     *
     * @return array<int, int>
     */
    private function findRegistrationIdsUsedSinceCutoff(): array
    {
        $used = WebinarRegistration::whereIn('webinar_id', $this->accountWebinars())
            ->where(fn (Builder $any) => $any
                ->where('joined_at', '>', $this->cutoff)
                ->orWhere('visit_started_at', '>', $this->cutoff)
                ->orWhere('left_at', '>', $this->cutoff)
                ->orWhereHas('chatMessages', fn (Builder $said) => $said->where('created_at', '>', $this->cutoff))
                ->orWhereHas('session', fn (Builder $session) => $session->where('scheduled_at', '>', $this->cutoff))
                ->orWhere(fn (Builder $sessionless) => $sessionless->whereNull('webinar_session_id')
                    ->whereHas('webinar', fn (Builder $webinar) => $webinar->where('scheduled_at', '>', $this->cutoff))));

        return $this->findIdsByAddress($used, 'email');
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
        $scripts = fn () => $this->upToCutoff(AutoWebinarChatScript::whereIn('webinar_id', $this->accountWebinars()));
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

    /**
     * @param  array<int, int>  $contactIds
     * @return array<int, int>
     */
    private function findBookingIds(array $contactIds): array
    {
        $bookings = fn () => $this->upToCutoff(CalendlyEvent::whereIn('user_id', $this->userIds));

        return array_values(array_unique([
            ...$bookings()->whereIn('subscriber_id', $this->subscriberIds)->pluck('id'),
            ...$bookings()->whereIn('crm_contact_id', $contactIds)->pluck('id'),
            ...$this->findIdsByAddress($bookings(), 'invitee_email'),
        ]));
    }

    /**
     * Tasks of the person's contacts, and the tasks without a contact that were made for them
     * from a booking or by an automation. A task moved to another contact is that person's now.
     *
     * @param  array<int, int>  $contactIds
     * @param  array<int, int>  $bookingIds
     * @return array<int, int>
     */
    private function findTaskIds(array $contactIds, array $bookingIds): array
    {
        $madeForThem = [
            ...CalendlyEvent::whereKey($bookingIds)->whereNotNull('crm_task_id')->pluck('crm_task_id'),
            ...$this->findAutomatedTaskIds(),
        ];

        // The task form accepts any contact id, so another account's task can name this contact
        return $this->upToCutoff(CrmTask::whereIn('user_id', $this->userIds))
            ->where(fn (Builder $tasks) => $tasks->whereIn('crm_contact_id', $contactIds)
                ->orWhere(fn (Builder $loose) => $loose->whereNull('crm_contact_id')->whereIn('id', $madeForThem)))
            ->pluck('id')
            ->all();
    }

    /**
     * An automation may give its task no contact, so only the person's log names it.
     *
     * @return array<int, int>
     */
    private function findAutomatedTaskIds(): array
    {
        return AutomationRuleLog::whereIn('subscriber_id', $this->subscriberIds)
            ->pluck('actions_executed')
            ->flatMap(fn (?array $actions) => $actions ?? [])
            ->where('type', 'crm_create_task')
            ->pluck('result.task_id')
            ->filter()
            ->all();
    }

    /**
     * The person's contact intelligence records, and the card scans that are theirs: read with
     * their address, or on one of those records and read with no address at all. A record saved
     * under another address, a misread one, is theirs when every scan it names is.
     *
     * @param  array<int, int>  $contactIds
     * @return array{scans: array<int, int>, records: array<int, int>}
     */
    private function findCards(array $contactIds): array
    {
        $key = ContactIntelligenceRecord::createContactKey($this->email, null);

        $records = $this->upToCutoff(ContactIntelligenceRecord::whereIn('user_id', $this->userIds))->where(fn (Builder $match) => $match
            ->where('contact_key', $key)
            ->orWhereIn('crm_contact_id', $contactIds)
            ->orWhereRaw($this->jsonAddressMatches($match, 'merged_profile_json'), [$this->email]))
            ->get()
            ->filter(fn (ContactIntelligenceRecord $record) => $record->contact_key === $key
                || in_array($record->crm_contact_id, $contactIds)
                || $this->isTheAddress($record->merged_profile_json['email'] ?? null));

        $scans = fn () => $this->upToCutoff(CardIntelScan::whereIn('user_id', $this->userIds))->with('extraction');

        $read = $scans()
            ->whereHas('extraction', fn (Builder $extraction) => $extraction
                ->whereRaw($this->jsonAddressMatches($extraction, 'fields_json'), [$this->email]))
            ->get()
            ->filter(fn (CardIntelScan $scan) => $this->isTheAddress($scan->extraction->fields_json['email'] ?? null));

        $onRecords = $records->flatMap(fn (ContactIntelligenceRecord $record) => $this->scanIdsOf($record))->unique();

        $unaddressed = $scans()->whereKey($onRecords->all())
            ->get()
            ->filter(fn (CardIntelScan $scan) => blank($scan->extraction?->fields_json['email'] ?? null));

        $scanIds = array_values(array_unique([...$read->modelKeys(), ...$unaddressed->modelKeys()]));

        $misread = $this->upToCutoff(ContactIntelligenceRecord::whereIn('user_id', $this->userIds))
            ->whereNull('crm_contact_id')
            ->whereIn('latest_scan_id', $scanIds)
            ->get()
            ->filter(fn (ContactIntelligenceRecord $record) => array_diff($this->scanIdsOf($record), $scanIds) === []);

        return [
            'scans' => $scanIds,
            'records' => $this->withoutNewerScans(
                array_values(array_unique([...$records->modelKeys(), ...$misread->modelKeys()])),
            ),
        ];
    }

    /**
     * A record that has taken a scan since the cutoff holds what is newer than that.
     *
     * @param  array<int, int>  $recordIds
     * @return array<int, int>
     */
    private function withoutNewerScans(array $recordIds): array
    {
        if (! $this->cutoff) {
            return $recordIds;
        }

        return ContactIntelligenceRecord::whereKey($recordIds)
            ->get()
            ->reject(fn (ContactIntelligenceRecord $record) => CardIntelScan::whereKey($this->scanIdsOf($record))
                ->where('created_at', '>', $this->cutoff)
                ->exists())
            ->modelKeys();
    }

    private function upToCutoff(Builder $rows): Builder
    {
        return $rows->when($this->cutoff, fn (Builder $old) => $old->where('created_at', '<=', $this->cutoff));
    }

    /** @return array<int, int> */
    private function scanIdsOf(ContactIntelligenceRecord $record): array
    {
        return array_values(array_filter([
            $record->latest_scan_id,
            ...array_column(array_column($record->timeline_json ?? [], 'data'), 'scan_id'),
        ]));
    }

    /** SQL that finds candidates by the "email" of a JSON column; isTheAddress() decides. */
    private function jsonAddressMatches(Builder $rows, string $column): string
    {
        return 'LOWER(TRIM('.$rows->getQuery()->getGrammar()->wrap("{$column}->email").')) = ?';
    }

    private function isTheAddress(mixed $value): bool
    {
        return is_string($value) && SubscriberErasureService::normaliseAddress($value) === $this->email;
    }

    /** @return array<int, string> digits only; anything shorter than 9 is no full number */
    private function findPhones(): array
    {
        return $this->subscribers->pluck('phone')
            ->concat(WebinarRegistration::whereKey($this->findRegistrationIds())->pluck('phone'))
            ->map(fn (?string $phone) => preg_replace('/\D/', '', (string) $phone))
            ->filter(fn (string $digits) => strlen($digits) >= 9)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $scanIds
     * @param  array<int, int>  $messageIds
     * @return array<int, array{disk: string, path: string}>
     */
    private function findFiles(array $scanIds, array $messageIds): array
    {
        $onDisk = fn (string $disk) => fn (string $path) => ['disk' => $disk, 'path' => $path];

        return [
            ...CardIntelScan::whereKey($scanIds)->pluck('file_path')->map($onDisk('public')),
            ...MessageAttachment::whereIn('message_id', $messageIds)->pluck('stored_path')->map($onDisk('local')),
        ];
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
