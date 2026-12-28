<?php

namespace App\Services\Erasure;

use App\Models\AutomationRuleLog;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\FormSubmission;
use App\Models\PageVisit;
use App\Models\PixelEvent;
use App\Models\Subscriber;
use App\Models\SubscriberDevice;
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
     */
    private function __construct(private array $userIds, private Collection $subscribers)
    {
        $this->subscriberIds = $subscribers->modelKeys();
        $this->visitorTokens = $this->findVisitorTokens();
        $this->deviceIds = $this->findDeviceIds();
    }

    public static function forPerson(int $ownerId, string $email): self
    {
        $erasure = app(SubscriberErasureService::class);
        $subscribers = $erasure->findSubscribers($ownerId, $email);

        return new self($erasure->accountUserIds($ownerId), $subscribers);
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
        return [
            'crm' => [$this->crmHistory()],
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
     * The database removes the CRM contact together with the subscriber, but the contact's
     * history hangs on a morph relation with no foreign key. A contact removed from the CRM
     * is only hidden, so its history is included.
     */
    private function crmHistory(): Builder
    {
        return CrmActivity::where('subject_type', (new CrmContact)->getMorphClass())
            ->whereIn('subject_id', CrmContact::withTrashed()
                ->whereIn('subscriber_id', $this->subscriberIds)
                ->pluck('id'));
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
