<?php

namespace App\Http\Controllers;

use App\Services\Erasure\AddressMatcher;
use App\Models\ErasureRequest;
use App\Models\User;
use App\Services\ErasureRequestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The panel tab with the account's erasure requests. Only the account owner may use it, and
 * another account's request looks like one that does not exist.
 *
 * The service calls that change a request must not be wrapped in a transaction here. The calls
 * that look an address up have their errors caught: a database error names the address, and the
 * exception log would keep it.
 */
class ErasureRequestController extends Controller
{
    private const TABS = ['open', 'done', 'all'];

    private const PER_PAGE = 30;

    public function __construct(private ErasureRequestService $erasureRequests)
    {
    }

    public function index(Request $request): Response|RedirectResponse
    {
        $this->authorizeOwner($request);

        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'open';
        $search = is_string($request->query('search')) ? $request->query('search') : '';
        $ownerId = $request->user()->id;
        $timezone = $this->timezoneOf($request->user());

        $requests = $this->listQuery($ownerId, $tab, $search)->paginate(self::PER_PAGE)->withQueryString();

        // The page may have just lost its only request; what was said about that is still to be shown
        if ($requests->currentPage() > $requests->lastPage()) {
            $request->session()->reflash();

            return redirect($requests->url($requests->lastPage()));
        }

        return Inertia::render('ErasureRequests/Index', [
            'filters' => ['tab' => $tab, 'search' => $search],
            // The zone the days are counted in; the page shows its dates in it too
            'timezone' => $timezone,
            'counts' => [
                'open' => $this->erasureRequests->unfinishedCount($ownerId),
                'done' => ErasureRequest::where('user_id', $ownerId)->finished()->count(),
                'all' => ErasureRequest::where('user_id', $ownerId)->count(),
            ],
            'requests' => $requests->through(fn (ErasureRequest $entry) => $this->row($entry, $timezone)),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeOwner($request);

        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'note' => 'nullable|string|max:1000',
        ], [], [
            'email' => __('erasure_requests.fields.email'),
            'note' => __('erasure_requests.fields.note'),
        ]);

        try {
            $entry = $this->erasureRequests->addManual($request->user(), $validated['email'], $validated['note'] ?? null);
        } catch (\Throwable $e) {
            Log::error('GDPR erasure request not added', [
                'added_by' => $request->user()->id,
                'error' => AddressMatcher::withoutAddress($e, $validated['email']),
            ]);

            return back()->with('error', __('erasure_requests.flash.not_added'));
        }

        // The service hands back the waiting request when the address already has one
        return $entry->wasRecentlyCreated
            ? back()->with('success', __('erasure_requests.flash.added'))
            : back()->with('info', __('erasure_requests.flash.already_waiting'));
    }

    public function preview(Request $request, ErasureRequest $erasureRequest): JsonResponse
    {
        $this->authorizeRequest($request, $erasureRequest);

        try {
            return response()->json($this->erasureRequests->preview($erasureRequest));
        } catch (\Throwable $e) {
            Log::error('GDPR erasure preview failed', [
                'erasure_request_id' => $erasureRequest->id,
                'error' => AddressMatcher::withoutAddress($e, $erasureRequest->email),
            ]);

            return response()->json(['message' => 'Server Error'], 500);
        }
    }

    public function erase(Request $request, ErasureRequest $erasureRequest): RedirectResponse
    {
        $this->authorizeRequest($request, $erasureRequest);

        $logContext = [
            'erasure_request_id' => $erasureRequest->id,
            'erased_by' => $request->user()->id,
        ];

        try {
            $entry = $this->erasureRequests->erase($erasureRequest, $request->user());
        } catch (\Throwable $e) {
            Log::error('GDPR erasure request failed', $logContext + [
                'error' => AddressMatcher::withoutAddress($e, $erasureRequest->email),
            ]);

            return back()->with('error', __('erasure_requests.flash.failed'));
        }

        if (! $this->closedNow($entry)) {
            return back()->with('info', __('erasure_requests.flash.not_waiting'));
        }

        Log::info('GDPR erasure request completed', $logContext);

        return back()->with('success', __('erasure_requests.flash.erased'));
    }

    public function dismiss(Request $request, ErasureRequest $erasureRequest): RedirectResponse
    {
        $this->authorizeRequest($request, $erasureRequest);

        $validated = $request->validate(
            ['reason' => 'required|string|max:1000'],
            [],
            ['reason' => __('erasure_requests.fields.reason')],
        );

        $entry = $this->erasureRequests->dismiss($erasureRequest, $validated['reason']);

        return $this->closedNow($entry)
            ? back()->with('success', __('erasure_requests.flash.dismissed'))
            : back()->with('info', __('erasure_requests.flash.not_waiting'));
    }

    private function authorizeOwner(Request $request): void
    {
        abort_unless($request->user()->isAdmin(), 403);
    }

    private function authorizeRequest(Request $request, ErasureRequest $erasureRequest): void
    {
        $this->authorizeOwner($request);

        abort_unless((int) $erasureRequest->user_id === (int) $request->user()->id, 404);
    }

    /** False when the request was finished before this call: the service then leaves it as it is. */
    private function closedNow(ErasureRequest $entry): bool
    {
        return $entry->wasChanged('status');
    }

    /**
     * The profile accepts any text as a time zone. One that PHP does not know is passed over;
     * old names such as Europe/Kiev are known.
     */
    private function timezoneOf(User $user): string
    {
        return in_array($user->timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true)
            ? $user->timezone
            : config('app.timezone');
    }

    private function listQuery(int $ownerId, string $tab, string $search): Builder
    {
        // Waiting requests: the closest deadline first. The other tabs: the newest first.
        $direction = $tab === 'open' ? 'asc' : 'desc';

        return ErasureRequest::with('completedBy:id,name')
            ->where('user_id', $ownerId)
            ->when($tab === 'open', fn (Builder $query) => $query->unfinished())
            ->when($tab === 'done', fn (Builder $query) => $query->finished())
            ->when($search !== '', fn (Builder $query) => $query->whereRaw(
                // The escape sign is named because SQLite has none of its own
                "email like ? escape '!'",
                ['%' . preg_replace('/[!%_]/', '!$0', mb_strtolower($search)) . '%'],
            ))
            ->orderBy('requested_at', $direction)
            ->orderBy('id', $direction);
    }

    /** @return array<string, mixed> one row of the list, as the page receives it */
    private function row(ErasureRequest $entry, string $timezone): array
    {
        return [
            'id' => $entry->id,
            'email' => $entry->email,
            'source' => $entry->source,
            'status' => $entry->status,
            'link_expired' => $entry->linkExpired(),
            'requested_at' => $entry->requested_at->toIso8601String(),
            'due_at' => $entry->dueAt()->toIso8601String(),
            'days_left' => $this->daysLeft($entry, $timezone),
            'overdue' => $entry->isOverdue(),
            'completed_at' => $entry->completed_at?->toIso8601String(),
            'dismissed_at' => $entry->dismissed_at?->toIso8601String(),
            // Null for a person who confirmed, and for a user who has been deleted since
            'completed_by' => $entry->completedBy?->name,
            'confirmed_by_person' => $entry->confirmed_at !== null,
            'note' => $entry->note,
            'dismiss_reason' => $entry->dismiss_reason,
            'removed_counts' => $entry->removed_counts,
            'logs_pending' => $entry->status === ErasureRequest::STATUS_COMPLETED && $entry->logs_cleaned_at === null,
            // Only an erasure from before the register has one
            'cutoff_at' => $entry->cutoff_at?->toIso8601String(),
            'brain_mentions' => $entry->brain_mentions,
            'external_failed' => (int) $entry->external_failed,
        ];
    }

    /**
     * Calendar days in the given time zone, the one the page shows the deadline in: 0 on the
     * day of the deadline, negative after it. Null once finished.
     */
    private function daysLeft(ErasureRequest $entry, string $timezone): ?int
    {
        if (! $entry->isUnfinished()) {
            return null;
        }

        // The dates are compared in UTC, where every day has 24 hours
        $day = fn (Carbon $moment) => Carbon::parse($moment->copy()->setTimezone($timezone)->toDateString(), 'UTC');

        return (int) $day(now())->diffInDays($day($entry->dueAt()));
    }
}
