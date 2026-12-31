<?php

namespace App\Http\Controllers;

use App\Services\Erasure\AddressMatcher;
use App\Helpers\DateHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\MessageQueueEntry;
use App\Models\Tag;
use App\Events\SubscriberUnsubscribed;
use App\Events\SubscriberSignedUp;
use Inertia\Inertia;
use Illuminate\Validation\Rule;
use App\Services\ErasureRequestService;
use App\Services\GenderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubscriberController extends Controller
{
    public function index(Request $request)
    {
        // Get accessible list IDs for the current user (includes shared lists for team members)
        $accessibleListIds = auth()->user()->accessibleLists()->pluck('id');

        $query = Subscriber::query()
            ->with(['contactLists' => function ($q) use ($accessibleListIds) {
                // Only load lists where subscriber is actively subscribed AND user has access
                $q->select('contact_lists.id', 'contact_lists.name')
                  ->wherePivot('status', 'active')
                  ->whereIn('contact_lists.id', $accessibleListIds);
            }, 'fieldValues.customField'])
            // Show subscribers that belong to at least one accessible list
            ->whereHas('contactLists', function ($q) use ($accessibleListIds) {
                $q->whereIn('contact_lists.id', $accessibleListIds)
                  ->where('contact_list_subscriber.status', 'active');
            });

        if ($request->search) {
            $searchTerm = $request->search;
            $query->where(function ($q) use ($searchTerm) {
                $q->where('email', 'like', '%' . $searchTerm . '%')
                  ->orWhere('first_name', 'like', '%' . $searchTerm . '%')
                  ->orWhere('last_name', 'like', '%' . $searchTerm . '%')
                  ->orWhere('phone', 'like', '%' . $searchTerm . '%');
                if (is_numeric($searchTerm)) {
                    $q->orWhere('id', (int) $searchTerm);
                }
            });
        }

        if ($request->list_id) {
            $query->whereHas('contactLists', function ($q) use ($request) {
                $q->where('contact_lists.id', $request->list_id)
                  ->where('contact_list_subscriber.status', 'active');
            });
        }

        if ($request->list_type) {
            $query->whereHas('contactLists', function ($q) use ($request) {
                $q->where('contact_lists.type', $request->list_type);
            });
        }

        if (in_array($request->status, Subscriber::DISPLAY_STATUSES, true)) {
            Subscriber::applyStatusFilter($query, $request->status);
        }

        // Sorting
        $sortBy = $request->sort_by ?? 'created_at';
        $sortOrder = $request->sort_order ?? 'desc';

        // Validate sort column
        $allowedSorts = ['created_at', 'email', 'first_name', 'last_name', 'phone', 'language'];
        if (!in_array($sortBy, $allowedSorts)) {
            $sortBy = 'created_at';
        }

        $query->orderBy($sortBy, $sortOrder === 'asc' ? 'asc' : 'desc');

        // Pagination
        $perPage = $request->per_page ?? 15;
        $allowedPerPage = [10, 15, 25, 50, 100, 200];
        if (!in_array((int)$perPage, $allowedPerPage)) {
            $perPage = 15;
        }

        // Get custom fields for column visibility options
        $customFields = \App\Models\CustomField::where('user_id', auth()->id())
            ->orderBy('sort_order')
            ->get(['id', 'name', 'label', 'type']);

        $listId = $request->list_id; // Define listId for statistics calculation

        // Calculate statistics (after listId is defined above)
        $statistics = [];
        if ($listId) {
            // Statistics for specific list (only if user has access)
            if ($accessibleListIds->contains($listId)) {
                $totalInList = DB::table('contact_list_subscriber')
                    ->where('contact_list_id', $listId)
                    ->where('contact_list_subscriber.status', 'active')
                    ->count();

                $list = ContactList::find($listId);
                $statistics = [
                    'total_in_list' => $totalInList,
                    'list_name' => $list ? $list->name : null,
                ];
            } else {
                $statistics = [
                    'total_in_list' => 0,
                    'list_name' => null,
                ];
            }
        } else {
            // Global statistics - count unique subscribers across accessible lists
            $totalSubscribers = Subscriber::whereHas('contactLists', function ($q) use ($accessibleListIds) {
                $q->whereIn('contact_lists.id', $accessibleListIds)
                  ->where('contact_list_subscriber.status', 'active');
            })->count();
            $totalLists = $accessibleListIds->count();

            $statistics = [
                'total_subscribers' => $totalSubscribers,
                'total_lists' => $totalLists,
            ];
        }

        return Inertia::render('Subscriber/Index', [
            'subscribers' => $query
                ->paginate($perPage)
                ->withQueryString()
                ->through(fn ($sub) => [
                    'id' => $sub->id,
                    'email' => $sub->email,
                    'first_name' => $sub->first_name,
                    'last_name' => $sub->last_name,
                    'phone' => $sub->phone,
                    'language' => $sub->language,
                    'status' => $sub->display_status,
                    'lists' => $sub->contactLists->pluck('name'),
                    'list_ids' => $sub->contactLists->pluck('id'),
                    'subscriber_lists' => $sub->contactLists->map(fn($list) => [
                        'id' => $list->id,
                        'name' => $list->name,
                        'type' => $list->type,
                    ]),
                    'created_at' => DateHelper::formatForUser($sub->created_at),
                    'custom_fields' => $sub->fieldValues->mapWithKeys(fn($fv) => [
                        'cf_' . $fv->custom_field_id => $fv->value
                    ]),
                    'has_crm_contact' => \App\Models\CrmContact::where('subscriber_id', $sub->id)->exists(),
                ]),
            'lists' => auth()->user()->accessibleLists()->select('id', 'name', 'type')->get(),
            'customFields' => $customFields,
            'statistics' => $statistics,
            'filters' => $request->only(['search', 'list_id', 'list_type', 'status', 'sort_by', 'sort_order', 'per_page']),
            // Columns the export dialog can offer, including this account's
            // custom fields.
            'exportColumns' => app(\App\Services\Lists\SubscriberExportService::class)
                ->columnCatalogue(auth()->user()),
        ]);
    }

    public function create()
    {
        return Inertia::render('Subscriber/Create', [
            'lists' => auth()->user()->accessibleLists()->select('id', 'name', 'type')->orderBy('name')->get(),
            'customFields' => \App\Models\CustomField::where('user_id', auth()->id())->get(),
            'availableLanguages' => config('netsendo.languages'),
            'timezones' => \DateTimeZone::listIdentifiers(),
        ]);
    }

    public function store(Request $request)
    {
        // First validate contact_list_ids to determine required fields
        $request->validate([
            'contact_list_ids' => 'required|array|min:1',
            'contact_list_ids.*' => 'exists:contact_lists,id',
        ]);

        // Check list types to determine validation rules (including shared lists)
        $accessibleListIds = auth()->user()->accessibleLists()->pluck('id');
        $lists = ContactList::whereIn('id', $request->contact_list_ids)
            ->whereIn('id', $accessibleListIds)
            ->get();

        if ($lists->count() !== count($request->contact_list_ids)) {
            abort(403, 'Unauthorized access to one or more lists.');
        }

        // Determine if we have SMS-only lists or email lists
        $hasEmailList = $lists->where('type', 'email')->isNotEmpty();
        $hasSmsOnlyList = $lists->where('type', 'sms')->isNotEmpty() && !$hasEmailList;

        // Build validation rules based on list types
        $emailRule = $hasEmailList ? 'required|email|max:255' : 'nullable|email|max:255';
        $phoneRule = $hasSmsOnlyList ? 'required|string|max:50' : 'nullable|string|max:50';

        // For SMS lists, phone is required; for email lists, email is required
        // If mixed, both should be validated appropriately
        if ($lists->where('type', 'sms')->isNotEmpty()) {
            $phoneRule = 'required|string|max:50';
        }
        if ($lists->where('type', 'email')->isNotEmpty()) {
            $emailRule = 'required|email|max:255';
        }

        $validated = $request->validate([
            'email' => $emailRule,
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'phone' => $phoneRule,
            'gender' => 'nullable|in:male,female,other',
            'language' => 'nullable|string|max:5',
            'timezone' => 'nullable|string|max:64',
            'contact_list_ids' => 'required|array|min:1',
            'contact_list_ids.*' => 'exists:contact_lists,id',
            'status' => 'required|in:active,inactive',
        ]);

        $subscriber = DB::transaction(function () use ($validated, $request, $lists) {
            // Check if email was previously suppressed (GDPR forgotten)
            // If so, allow re-subscription and log the consent renewal
            if (!empty($validated['email'])) {
                $wasSuppressed = SuppressionList::handleResubscription(auth()->id(), $validated['email'], 'manual');
                if ($wasSuppressed) {
                    Log::info('Manually added subscriber was previously GDPR-forgotten', [
                        'added_by_user_id' => auth()->id(),
                    ]);
                }
            }

            // Find existing subscriber by email or phone depending on what was provided
            // Include soft-deleted subscribers to avoid unique constraint violations
            $subscriber = null;

            if (!empty($validated['email'])) {
                $subscriber = Subscriber::withTrashed()
                    ->where('user_id', auth()->id())
                    ->where('email', $validated['email'])
                    ->first();
            }

            // For SMS-only lists, also try to find by phone if no email match
            if (!$subscriber && !empty($validated['phone']) && $lists->where('type', 'sms')->isNotEmpty()) {
                $subscriber = Subscriber::withTrashed()
                    ->where('user_id', auth()->id())
                    ->where('phone', $validated['phone'])
                    ->first();
            }

            $data = [
                'user_id' => auth()->id(),
                'email' => $validated['email'] ?? null,
                'first_name' => $validated['first_name'] ?? null,
                'last_name' => $validated['last_name'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'gender' => $validated['gender'] ?? null,
                'language' => $validated['language'] ?? null,
                'timezone' => $validated['timezone'] ?? null,
                'is_active_global' => $validated['status'] === 'active',
            ];

            if ($subscriber) {
                // If subscriber was soft-deleted, restore it and completely reset
                if ($subscriber->trashed()) {
                    $subscriber->restore();

                    // Completely reset the subscriber - detach ALL existing contact lists
                    // This ensures subscriber doesn't "remember" old lists after being re-added
                    $subscriber->contactLists()->detach();

                    // Delete all message queue entries to allow fresh autoresponder sequences
                    // This ensures re-added subscribers receive autoresponders again
                    MessageQueueEntry::where('subscriber_id', $subscriber->id)->delete();

                    // Reset subscription date on subscriber record
                    $subscriber->update([
                        'subscribed_at' => now(),
                    ]);

                    Log::info('Restored and reset soft-deleted subscriber', [
                        'subscriber_id' => $subscriber->id,
                    ]);
                }

                // Update existing subscriber, but don't overwrite existing data with null
                $updateData = array_filter($data, fn($v) => $v !== null);
                unset($updateData['user_id']); // Don't update user_id
                $subscriber->update($updateData);
            } else {
                $subscriber = Subscriber::create($data);
            }

            // Sync Lists (Attach) with reactivation
            // For each list, ensure the subscriber is active (reactivate if previously unsubscribed)
            // Respect resubscription_behavior setting for active subscribers
            foreach ($validated['contact_list_ids'] as $listId) {
                $list = ContactList::find($listId);
                if (!$list) continue;

                // Check if subscriber was previously on this list
                $existingPivot = $subscriber->contactLists()->where('contact_list_id', $listId)->first();

                if ($existingPivot) {
                    $wasActive = $existingPivot->pivot->status === 'active';

                    // Determine if we should reset the subscribed_at date
                    // Former subscribers (not active) always get date reset
                    // Active subscribers follow list's resubscription_behavior setting
                    $shouldResetDate = !$wasActive || ($list->resubscription_behavior ?? 'reset_date') === 'reset_date';

                    $pivotData = [
                        'status' => 'active',
                        'unsubscribed_at' => null,
                    ];

                    if ($shouldResetDate) {
                        $pivotData['subscribed_at'] = now();
                    }

                    $subscriber->contactLists()->updateExistingPivot($listId, $pivotData);
                } else {
                    // New subscription - always set subscribed_at
                    $subscriber->contactLists()->attach($listId, [
                        'status' => 'active',
                        'subscribed_at' => now(),
                    ]);
                }
            }

            // Handle Custom Fields
            if ($request->has('custom_fields')) {
                foreach ($this->ownCustomFieldValues($request) as $fieldId => $value) {
                    if (blank($value)) continue; // Skip empty values if desired, or save null

                    $subscriber->fieldValues()->updateOrCreate(
                        ['custom_field_id' => $fieldId],
                        ['value' => $value]
                    );
                }
            }

            return $subscriber;
        });

        // Always dispatch SubscriberSignedUp for automations, for the contact
        // saved above. Looking it up again by e-mail or phone picks the wrong
        // row once a contact may have no e-mail: every phone-only contact of
        // the account matches "e-mail is empty", and a bare phone match is not
        // limited to this account.
        foreach ($lists as $list) {
            // Debug: log before dispatching event
            Log::info('SubscriberController: About to dispatch SubscriberSignedUp', [
                'subscriber_id' => $subscriber->id,
                'list_id' => $list->id,
                'source' => 'manual',
            ]);

            // Dispatch event for automations
            event(new SubscriberSignedUp($subscriber, $list, null, 'manual'));

            Log::info('SubscriberController: Event dispatched');
        }

        return redirect()->route('subscribers.index')
            ->with('success', 'Subskrybent został zapisany.');
    }

    /**
     * Display the specified resource - Advanced Subscriber Card.
     */
    public function show(Subscriber $subscriber)
    {
        if ($subscriber->user_id !== auth()->id()) {
            abort(403);
        }

        // Load relationships
        $subscriber->load([
            'contactLists',
            'tags',
            'devices',
            'fieldValues.customField'
        ]);

        return Inertia::render('Subscriber/Show', [
            'subscriber' => [
                'id' => $subscriber->id,
                'email' => $subscriber->email,
                'phone' => $subscriber->phone,
                'first_name' => $subscriber->first_name,
                'last_name' => $subscriber->last_name,
                'gender' => $subscriber->gender,
                'language' => $subscriber->language,
                'status' => $subscriber->display_status,
                'do_not_contact_at' => $subscriber->do_not_contact_at?->toIso8601String(),
                'source' => $subscriber->source,
                'device' => $subscriber->device,
                'ip_address' => $subscriber->ip_address,
                'subscribed_at' => $subscriber->subscribed_at?->format('Y-m-d H:i:s'),
                'confirmed_at' => $subscriber->confirmed_at?->format('Y-m-d H:i:s'),
                'created_at' => $subscriber->created_at?->format('Y-m-d H:i:s'),
                'updated_at' => $subscriber->updated_at?->format('Y-m-d H:i:s'),
                'last_opened_at' => $subscriber->last_opened_at?->format('Y-m-d H:i:s'),
                'last_clicked_at' => $subscriber->last_clicked_at?->format('Y-m-d H:i:s'),
                'opens_count' => $subscriber->opens_count,
                'clicks_count' => $subscriber->clicks_count,
                'tags' => ($subscriber->tags ?? collect())->map(fn($tag) => [
                    'id' => $tag->id,
                    'name' => $tag->name,
                ]),
                'custom_fields' => ($subscriber->fieldValues ?? collect())->map(fn($fv) => [
                    'id' => $fv->custom_field_id,
                    'name' => $fv->customField?->name,
                    'label' => $fv->customField?->label,
                    'value' => $fv->value,
                ]),
            ],
            'statistics' => $this->getSubscriberStatistics($subscriber),
            'listHistory' => $this->getListHistory($subscriber),
            'messageHistory' => $this->getMessageHistory($subscriber),
            'pixelData' => $this->getPixelData($subscriber),
            'formSubmissions' => $this->getFormSubmissions($subscriber),
            'activityLog' => $this->getActivityLog($subscriber),
            'allTags' => Tag::where('user_id', auth()->id())->get(['id', 'name']),
        ]);
    }

    /**
     * Get subscriber statistics for Overview tab
     */
    private function getSubscriberStatistics(Subscriber $subscriber): array
    {
        $totalSent = \App\Models\MessageQueueEntry::where('subscriber_id', $subscriber->id)
            ->where('status', 'sent')
            ->withoutOneOffSms()
            ->count();

        $totalOpens = \App\Models\EmailOpen::where('subscriber_id', $subscriber->id)->count();
        $totalClicks = \App\Models\EmailClick::where('subscriber_id', $subscriber->id)->count();

        // Calculate engagement score (0-100)
        $engagementScore = 0;
        if ($totalSent > 0) {
            $openRate = min(100, ($totalOpens / $totalSent) * 100);
            $clickRate = min(100, ($totalClicks / max(1, $totalOpens)) * 100);
            $engagementScore = round(($openRate * 0.6) + ($clickRate * 0.4));
        }

        return [
            'total_messages_sent' => $totalSent,
            'total_opens' => $totalOpens,
            'total_clicks' => $totalClicks,
            'unique_opens' => $subscriber->opens_count ?? 0,
            'unique_clicks' => $subscriber->clicks_count ?? 0,
            'open_rate' => $totalSent > 0 ? round(($totalOpens / $totalSent) * 100, 1) : 0,
            'click_rate' => $totalOpens > 0 ? round(($totalClicks / $totalOpens) * 100, 1) : 0,
            'engagement_score' => $engagementScore,
            'lists_count' => $subscriber->contactLists->count(),
            'active_lists_count' => $subscriber->contactLists->where('pivot.status', 'active')->count(),
            'devices_count' => $subscriber->devices->count(),
        ];
    }

    /**
     * Get list subscription/unsubscription history
     */
    private function getListHistory(Subscriber $subscriber): array
    {
        return $subscriber->contactLists->map(fn($list) => [
            'list_id' => $list->id,
            'list_name' => $list->name,
            'list_type' => $list->type,
            'status' => $list->pivot->status,
            'subscribed_at' => $list->pivot->subscribed_at,
            'unsubscribed_at' => $list->pivot->unsubscribed_at,
            'source' => $list->pivot->source ?? null,
        ])->toArray();
    }

    /**
     * Get message history (sent emails/SMS)
     */
    private function getMessageHistory(Subscriber $subscriber): array
    {
        $entries = \App\Models\MessageQueueEntry::with(['message' => function($q) {
                $q->select('id', 'subject', 'type', 'status', 'channel');
            }])
            ->where('subscriber_id', $subscriber->id)
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get();

        // Get opens and clicks for these messages
        $messageIds = $entries->pluck('message_id')->unique();

        $opens = \App\Models\EmailOpen::where('subscriber_id', $subscriber->id)
            ->whereIn('message_id', $messageIds)
            ->get()
            ->groupBy('message_id');

        $clicks = \App\Models\EmailClick::where('subscriber_id', $subscriber->id)
            ->whereIn('message_id', $messageIds)
            ->get()
            ->groupBy('message_id');

        return $entries->map(fn($entry) => [
            'id' => $entry->id,
            'message_id' => $entry->message_id,
            'subject' => $entry->message?->subject ?? '-',
            // A one-off SMS of the API has the default channel "email"
            'type' => $entry->message?->type === 'sms' ? 'sms' : ($entry->message?->channel ?? 'email'),
            'status' => $entry->status,
            'sent_at' => $entry->sent_at?->format('Y-m-d H:i:s'),
            'planned_at' => $entry->planned_at?->format('Y-m-d H:i:s'),
            'error_message' => $entry->error_message,
            'opens_count' => isset($opens[$entry->message_id]) ? $opens[$entry->message_id]->count() : 0,
            'clicks_count' => isset($clicks[$entry->message_id]) ? $clicks[$entry->message_id]->count() : 0,
            'first_opened_at' => isset($opens[$entry->message_id])
                ? $opens[$entry->message_id]->sortBy('opened_at')->first()?->opened_at?->format('Y-m-d H:i:s')
                : null,
        ])->toArray();
    }

    /**
     * Get pixel tracking data
     */
    private function getPixelData(Subscriber $subscriber): array
    {
        // Recent page visits
        $pageVisits = \App\Models\PixelEvent::where('subscriber_id', $subscriber->id)
            ->where('event_type', 'page_view')
            ->orderBy('created_at', 'desc')
            ->limit(30)
            ->get(['id', 'page_url', 'page_title', 'referrer', 'created_at']);

        // Custom events
        $customEvents = \App\Models\PixelEvent::where('subscriber_id', $subscriber->id)
            ->where('event_type', '!=', 'page_view')
            ->orderBy('created_at', 'desc')
            ->limit(30)
            ->get(['id', 'event_type', 'event_category', 'custom_data', 'created_at']);

        // Devices information
        $devices = ($subscriber->devices ?? collect())->map(fn($device) => [
            'id' => $device->id,
            'device_type' => $device->device_type,
            'browser' => $device->browser,
            'browser_version' => $device->browser_version ?? null,
            'os' => $device->os,
            'os_version' => $device->os_version ?? null,
            'first_seen_at' => $device->created_at?->format('Y-m-d H:i:s'),
            'last_seen_at' => $device->updated_at?->format('Y-m-d H:i:s'),
            'device_label' => $device->device_type ?? 'Unknown',
        ]);

        // Stats summary
        $totalEvents = \App\Models\PixelEvent::where('subscriber_id', $subscriber->id)->count();
        $totalPageViews = \App\Models\PixelEvent::where('subscriber_id', $subscriber->id)
            ->where('event_type', 'page_view')
            ->count();

        return [
            'total_events' => $totalEvents,
            'total_page_views' => $totalPageViews,
            'page_visits' => $pageVisits->map(fn($e) => [
                'id' => $e->id,
                'url' => $e->page_url,
                'title' => $e->page_title,
                'referrer' => $e->referrer,
                'visited_at' => $e->created_at?->format('Y-m-d H:i:s'),
            ])->toArray(),
            'custom_events' => $customEvents->map(fn($e) => [
                'id' => $e->id,
                'type' => $e->event_type,
                'category' => $e->event_category,
                'data' => $e->custom_data,
                'created_at' => $e->created_at?->format('Y-m-d H:i:s'),
            ])->toArray(),
            'devices' => $devices->toArray(),
        ];
    }

    /**
     * Get form submissions
     */
    private function getFormSubmissions(Subscriber $subscriber): array
    {
        return \App\Models\FormSubmission::with(['form:id,name'])
            ->where('subscriber_id', $subscriber->id)
            ->orderBy('created_at', 'desc')
            ->limit(30)
            ->get()
            ->map(fn($sub) => [
                'id' => $sub->id,
                'form_id' => $sub->subscription_form_id,
                'form_name' => $sub->form?->name,
                'status' => $sub->status,
                'source' => $sub->source,
                'referrer' => $sub->referrer,
                'ip_address' => $sub->ip_address,
                'created_at' => $sub->created_at?->format('Y-m-d H:i:s'),
            ])->toArray();
    }

    /**
     * Get activity log for subscriber
     */
    private function getActivityLog(Subscriber $subscriber): array
    {
        return \App\Models\ActivityLog::where('model_type', Subscriber::class)
            ->where('model_id', $subscriber->id)
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->map(fn($log) => [
                'id' => $log->id,
                'action' => $log->action,
                'action_name' => $log->action_name,
                'properties' => $log->properties,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
            ])->toArray();
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Subscriber $subscriber)
    {
        if ($subscriber->user_id !== auth()->id()) {
            abort(403);
        }

        $subscriber->load(['contactLists' => function ($q) {
            $q->wherePivot('status', 'active');
        }, 'fieldValues']);

        return Inertia::render('Subscriber/Edit', [
            'subscriber' => [
                'id' => $subscriber->id,
                'email' => $subscriber->email,
                'first_name' => $subscriber->first_name,
                'last_name' => $subscriber->last_name,
                'phone' => $subscriber->phone,
                'gender' => $subscriber->gender,
                'language' => $subscriber->language,
                'timezone' => $subscriber->timezone,
                'status' => $subscriber->display_status,
                // The form lists active memberships only; update() counts them all
                'email_required' => $this->remembersAnEmailList($subscriber),
                'contact_list_ids' => $subscriber->contactLists->pluck('id'),
                'custom_fields' => $subscriber->fieldValues->mapWithKeys(fn($val) => [$val->custom_field_id => $val->value]),
            ],
            'lists' => auth()->user()->accessibleLists()->select('id', 'name', 'type')->orderBy('name')->get(),
            'customFields' => \App\Models\CustomField::where('user_id', auth()->id())->get(),
            'availableLanguages' => config('netsendo.languages'),
            'timezones' => \DateTimeZone::listIdentifiers(),
        ]);
    }

    /**
     * Whether the contact is, or ever was, on a list that is not an SMS list.
     * An unsubscribed or bounced membership counts: its history is kept under
     * the address, so the address has to stay.
     */
    private function remembersAnEmailList(Subscriber $subscriber): bool
    {
        return $subscriber->contactLists()->where('contact_lists.type', '!=', 'sms')->exists();
    }

    /**
     * Get all subscriber IDs from a specific list (for Select All functionality)
     */
    public function getListSubscriberIds(Request $request)
    {
        $validated = $request->validate([
            'list_id' => 'required|integer|exists:contact_lists,id',
        ]);

        // Verify list ownership
        $list = ContactList::where('id', $validated['list_id'])
            ->where('user_id', auth()->id())
            ->firstOrFail();

        // Get all subscriber IDs from this list
        $ids = DB::table('contact_list_subscriber')
            ->where('contact_list_id', $validated['list_id'])
            ->where('contact_list_subscriber.status', 'active')
            ->join('subscribers', 'subscribers.id', '=', 'contact_list_subscriber.subscriber_id')
            ->where('subscribers.user_id', auth()->id())
            ->pluck('subscribers.id')
            ->toArray();

        return response()->json([
            'ids' => $ids,
            'count' => count($ids),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Subscriber $subscriber)
    {
        if ($subscriber->user_id !== auth()->id()) {
            abort(403);
        }

        // A contact of SMS lists only is reached by phone and may have no
        // e-mail. Every membership counts, not just the ticked lists: the form
        // shows active ones only, and an unsubscribed or bounced membership of
        // an e-mail list keeps its history under the address.
        $needsEmail = ContactList::whereIn('id', array_filter((array) $request->input('contact_list_ids'), 'is_numeric'))
                ->where('type', '!=', 'sms')
                ->exists()
            || $this->remembersAnEmailList($subscriber);

        $validated = $request->validate([
            'email' => [
                $needsEmail ? 'required' : 'nullable', 'email', 'max:255',
                Rule::unique('subscribers')->where(function ($query) {
                    return $query->where('user_id', auth()->id());
                })->ignore($subscriber->id),
            ],
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            // Without an e-mail the phone number is all that identifies the contact
            'phone' => 'required_without:email|nullable|string|max:50',
            'gender' => 'nullable|in:male,female,other',
            'language' => 'nullable|string|max:5',
            'timezone' => 'nullable|string|max:64',
            'contact_list_ids' => 'required|array|min:1',
            'contact_list_ids.*' => 'exists:contact_lists,id',
            // A bounced or unsubscribed subscriber may keep that status; it
            // cannot be set by hand
            'status' => ['required', Rule::in(array_unique([
                Subscriber::STATUS_ACTIVE,
                Subscriber::STATUS_INACTIVE,
                $subscriber->display_status,
            ]))],
        ]);

        // Verify access to lists (including shared lists for team members)
        $accessibleListIds = auth()->user()->accessibleLists()->pluck('id');
        $count = ContactList::whereIn('id', $validated['contact_list_ids'])
            ->whereIn('id', $accessibleListIds)
            ->count();

        if ($count !== count($validated['contact_list_ids'])) {
            abort(403, 'Unauthorized access to one or more lists.');
        }

        // Lists the subscriber was newly attached to or reactivated on —
        // these get a SubscriberSignedUp event after the transaction commits
        $signedUpListIds = [];

        DB::transaction(function () use ($validated, $subscriber, $request, &$signedUpListIds) {
            $reactivated = $validated['status'] === Subscriber::STATUS_ACTIVE
                && $subscriber->status !== Subscriber::STATUS_ACTIVE;

            $subscriber->update([
                'email' => $validated['email'] ?? null,
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'phone' => $validated['phone'],
                'gender' => $validated['gender'],
                'language' => $validated['language'] ?? null,
                'timezone' => $validated['timezone'] ?? null,
            ] + Subscriber::adminStatusAttributes($validated['status']));

            if ($reactivated) {
                Subscriber::resetSoftBounceCounts([$subscriber->id]);
            }

            // Only active memberships are shown on the form (see edit()), so
            // only those can be removed by leaving them unticked — unsubscribed,
            // bounced and unconfirmed memberships keep their history
            $currentListIds = $subscriber->contactLists()
                ->wherePivot('status', 'active')
                ->pluck('contact_list_id')
                ->toArray();
            $newListIds = $validated['contact_list_ids'];

            // Lists to remove (detach)
            $listsToRemove = array_diff($currentListIds, $newListIds);
            if (!empty($listsToRemove)) {
                $subscriber->contactLists()->detach($listsToRemove);
            }

            // Lists to add or update
            foreach ($newListIds as $listId) {
                $list = ContactList::find($listId);
                if (!$list) continue;

                // Check if subscriber was previously on this list
                $existingPivot = $subscriber->contactLists()->where('contact_list_id', $listId)->first();

                if ($existingPivot) {
                    $wasActive = $existingPivot->pivot->status === 'active';

                    // Former subscribers (not active) always get date reset
                    // Active subscribers follow list's resubscription_behavior setting
                    $shouldResetDate = !$wasActive || ($list->resubscription_behavior ?? 'reset_date') === 'reset_date';

                    $pivotData = [
                        'status' => 'active',
                        'unsubscribed_at' => null,
                    ];

                    if ($shouldResetDate) {
                        $pivotData['subscribed_at'] = now();
                    }

                    // A membership bounced on this list starts counting afresh
                    if ($existingPivot->pivot->status === Subscriber::STATUS_BOUNCED) {
                        $pivotData['soft_bounce_count'] = 0;
                    }

                    $subscriber->contactLists()->updateExistingPivot($listId, $pivotData);

                    // Reactivation counts as a (re-)signup; unchanged active
                    // memberships must NOT restart sequences on every edit save
                    if (!$wasActive) {
                        $signedUpListIds[] = $listId;
                    }
                } else {
                    // New subscription - always set subscribed_at
                    $subscriber->contactLists()->attach($listId, [
                        'status' => 'active',
                        'subscribed_at' => now(),
                    ]);

                    $signedUpListIds[] = $listId;
                }
            }

            // Handle Custom Fields
            if ($request->has('custom_fields')) {
                foreach ($this->ownCustomFieldValues($request) as $fieldId => $value) {
                    if (blank($value)) continue;

                    $subscriber->fieldValues()->updateOrCreate(
                        ['custom_field_id' => $fieldId],
                        ['value' => $value]
                    );
                }
            }
        });

        // Start autoresponder sequences / automations for newly added or
        // reactivated lists (after the transaction has committed)
        if (!empty($signedUpListIds)) {
            $lists = ContactList::whereIn('id', $signedUpListIds)->get();
            foreach ($lists as $list) {
                event(new SubscriberSignedUp($subscriber, $list, null, 'manual_update'));
            }
        }

        return redirect()->route('subscribers.index')
            ->with('success', 'Subskrybent został zaktualizowany.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Subscriber $subscriber)
    {
        if ($subscriber->user_id !== auth()->id()) {
            abort(403);
        }

        $subscriber->delete();

        return redirect()->route('subscribers.index')
            ->with('success', 'Subskrybent został usunięty.');
    }

    /**
     * Advanced delete - remove from specific lists or complete GDPR deletion.
     */
    public function advancedDelete(Request $request, Subscriber $subscriber)
    {
        if ($subscriber->user_id !== auth()->id()) {
            abort(403);
        }

        $validated = $request->validate([
            'list_ids' => 'nullable|array',
            'list_ids.*' => 'integer|exists:contact_lists,id',
            'gdpr_forget' => 'nullable|boolean',
        ]);

        $gdprForget = $validated['gdpr_forget'] ?? false;

        if ($gdprForget) {
            // Complete GDPR deletion (right to be forgotten)
            return $this->performGdprDeletion($subscriber);
        }

        // Remove from specific lists only
        $listIds = $validated['list_ids'] ?? [];

        if (empty($listIds)) {
            return back()->with('error', 'Nie wybrano żadnych list.');
        }

        // Verify ownership of lists
        $validLists = ContactList::whereIn('id', $listIds)
            ->where('user_id', auth()->id())
            ->pluck('id')
            ->toArray();

        if (count($validLists) !== count($listIds)) {
            abort(403, 'Brak dostępu do jednej z wybranych list.');
        }

        // Detach from selected lists
        $subscriber->contactLists()->detach($validLists);

        // Check if subscriber still belongs to any list
        $remainingLists = $subscriber->contactLists()->count();

        if ($remainingLists === 0) {
            // Subscriber has no lists - soft delete (keep record but mark as orphan)
            Log::info('Subscriber removed from all lists', [
                'subscriber_id' => $subscriber->id,
            ]);
        }

        $listCount = count($validLists);
        return back()->with('success', "Usunięto subskrybenta z {$listCount} list.");
    }

    /**
     * Perform complete GDPR deletion (right to be forgotten).
     */
    private function performGdprDeletion(Subscriber $subscriber)
    {
        // The erasure goes by e-mail address throughout: the register of
        // requests, the blocklist and the cleanup outside the database. A
        // contact known by phone number only cannot be erased that way yet, so
        // it is refused whole instead of being erased in part.
        if (blank($subscriber->email)) {
            return back()->with('error', 'Ten kontakt nie ma adresu e-mail. Trwałe usunięcie zgodne z RODO działa na razie tylko dla kontaktów z adresem e-mail.');
        }

        // Read now: the erasure deletes the subscriber
        $email = $subscriber->email;

        try {
            // Not inside a transaction: the service has to open the outermost one
            $erasureRequest = app(ErasureRequestService::class)->completeFromPanel($subscriber, auth()->user());

            Log::info('GDPR deletion completed via admin panel', [
                'erasure_request_id' => $erasureRequest->id,
                'deleted_by' => auth()->id(),
            ]);

            return back()->with('success', 'Subskrybent został całkowicie usunięty zgodnie z RODO. Email dodany do listy blokad.');

        } catch (\Throwable $e) {
            Log::error('GDPR deletion failed', [
                'subscriber_id' => $subscriber->id,
                'deleted_by' => auth()->id(),
                'error' => AddressMatcher::withoutAddress($e, (string) $email),
            ]);
            return back()->with('error', 'Wystąpił błąd podczas usuwania danych.');
        }
    }

    /**
     * Quick add subscriber to CRM as a lead.
     */
    public function addToCrm(Subscriber $subscriber)
    {
        // Authorization check
        if ($subscriber->user_id !== auth()->id()) {
            abort(403);
        }

        // Check if CRM contact already exists for this subscriber
        $existingContact = \App\Models\CrmContact::where('subscriber_id', $subscriber->id)->first();
        if ($existingContact) {
            return back()->with('warning', __('subscribers.crm_already_exists'));
        }

        try {
            // Create CRM contact from subscriber using the model method
            $contact = \App\Models\CrmContact::createFromSubscriber($subscriber);

            // Log activity
            $contact->logActivity('contact_created_from_subscriber', __('subscribers.crm_log_activity'));

            Log::info('Subscriber added to CRM as lead', [
                'subscriber_id' => $subscriber->id,
                'contact_id' => $contact->id,
                'user_id' => auth()->id(),
            ]);

            return back()->with('success', __('subscribers.crm_added_success'));
        } catch (\Exception $e) {
            Log::error('Failed to add subscriber to CRM', [
                'subscriber_id' => $subscriber->id,
                'error' => AddressMatcher::withoutAddress($e, (string) $subscriber->email),
            ]);
            return back()->with('error', __('subscribers.crm_add_failed'));
        }
    }

    public function importForm()
    {
        return Inertia::render('Subscriber/Import', [
            'lists' => auth()->user()->accessibleLists()->select('id', 'name', 'type')->orderBy('name')->get(),
            'customFields' => \App\Models\CustomField::where('user_id', auth()->id())
                ->orderBy('sort_order')
                ->get(['id', 'name', 'label', 'type']),
            'mappableFields' => \App\Services\Lists\SubscriberFileImportService::MAPPABLE_FIELDS,
            'limits' => [
                'max_rows' => \App\Services\Lists\SubscriberFileImportService::MAX_ROWS,
                'max_file_mb' => 20,
            ],
        ]);
    }

    /**
     * Turn the "do not write" one-to-one flag on or off. Shared with the CRM
     * contact card, so the whole team of the account may use it.
     */
    public function setDoNotContact(Request $request, Subscriber $subscriber): JsonResponse
    {
        $accountId = auth()->user()->admin_user_id ?? auth()->id();

        if ((int) $subscriber->user_id !== (int) $accountId) {
            abort(403);
        }

        $validated = $request->validate(['enabled' => 'required|boolean']);

        $subscriber->setDoNotContact((bool) $validated['enabled']);

        return response()->json([
            'do_not_contact' => $subscriber->isDoNotContact(),
            'do_not_contact_at' => $subscriber->do_not_contact_at?->toIso8601String(),
        ]);
    }

    /**
     * Dry run: report what the file would do without writing anything.
     *
     * The importer used to be all-or-nothing — a wrong separator or a shifted
     * column was only discovered once the contacts were already in the list.
     */
    public function importPreview(\App\Http\Requests\SubscriberImportRequest $request, \App\Services\Lists\SubscriberFileImportService $importer)
    {
        $list = $request->filled('contact_list_id')
            ? ContactList::find($request->input('contact_list_id'))
            : null;

        try {
            $parsed = $importer->parse($request->file('file'), $request->user(), $request->parseOptions());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(
            $importer->preview($request->user(), $list, $parsed, $request->importOptions())
        );
    }

    public function import(\App\Http\Requests\SubscriberImportRequest $request, \App\Services\Lists\SubscriberFileImportService $importer)
    {
        $list = $request->filled('contact_list_id')
            ? ContactList::find($request->input('contact_list_id'))
            : null;

        try {
            $parsed = $importer->parse($request->file('file'), $request->user(), $request->parseOptions());
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        if ($list === null && !$request->boolean('restore_memberships')) {
            return back()->withErrors(['contact_list_id' => __('subscribers.import.errors.list_required')]);
        }

        $results = $importer->import($request->user(), $list, $parsed, $request->importOptions());

        Log::info('Subscriber file import finished', [
            'user_id' => $request->user()->id,
            'list_id' => $list?->id,
            'results' => \Illuminate\Support\Arr::except($results, ['errors']),
        ]);

        return redirect()->route('subscribers.index', $list ? ['list_id' => $list->id] : [])
            ->with('success', __('subscribers.import.result', [
                'created' => $results['created'],
                'updated' => $results['updated'] + $results['reactivated'],
                'skipped' => $results['invalid'] + $results['failed'] + $results['unchanged'],
            ]))
            ->with('import_result', $results);
    }

    public function unsubscribe(Request $request, Subscriber $subscriber)
    {
        // Global unsubscribe vs List unsubscribe
        // Usually clicking unsubscribe link unsubscribes from THAT list or ALL?
        // Context matters. If accessed via controller manually, we might want to unsub from specific list if context provided?
        // But the route binding implies global action or we need to pass list_id.
        // For simplicity in this refactor, let's toggle global status or unsub from all?
        // Or if we have a context of "list_id".

        $subscriber->update(['is_active_global' => false]);

        // Also update pivot status?
        // $subscriber->contactLists()->updateExistingPivot($listId, ['status' => 'unsubscribed']);

        // Dispatch event for automations (needs context of which list triggered it?)
        // event(new SubscriberUnsubscribed($subscriber, $list, 'link'));

        return Inertia::render('Subscriber/Unsubscribed', [
            'email' => $subscriber->email
        ]);
    }

    public function syncTags(Request $request, Subscriber $subscriber)
    {
        if ($subscriber->user_id !== auth()->id()) abort(403);

        $validated = $request->validate([
            'tags' => 'present|array',
            'tags.*' => ['integer', Rule::exists('tags', 'id')->where('user_id', auth()->id())],
        ]);

        $subscriber->syncTagsWithEvents($validated['tags']);

        return back()->with('success', 'Tagi subskrybenta zostały zaktualizowane.');
    }

    public function attachTag(Request $request, Subscriber $subscriber, Tag $tag)
    {
        if ($subscriber->user_id !== auth()->id()) abort(403);
        if ($tag->user_id !== auth()->id()) abort(403);

        $subscriber->addTag($tag);

        return back()->with('success', 'Tag został dodany.');
    }

    public function detachTag(Request $request, Subscriber $subscriber, Tag $tag)
    {
        if ($subscriber->user_id !== auth()->id()) abort(403);
        if ($tag->user_id !== auth()->id()) abort(403);

        $subscriber->removeTag($tag);

        return back()->with('success', 'Tag został usunięty.');
    }

    /**
     * Bulk delete multiple subscribers
     */
    public function bulkDelete(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:subscribers,id',
        ]);

        $count = Subscriber::where('user_id', auth()->id())
            ->whereIn('id', $validated['ids'])
            ->delete();

        return back()->with('success', "Usunięto {$count} subskrybentów.");
    }

    /**
     * Bulk move subscribers to another list
     */
    public function bulkMove(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:subscribers,id',
            'source_list_id' => 'required|integer|exists:contact_lists,id',
            'target_list_id' => 'required|integer|exists:contact_lists,id|different:source_list_id',
        ]);

        // Verify ownership of both lists
        $lists = ContactList::whereIn('id', [$validated['source_list_id'], $validated['target_list_id']])
            ->where('user_id', auth()->id())
            ->get()
            ->keyBy('id');

        if ($lists->count() !== 2) {
            abort(403, 'Brak dostępu do jednej z list.');
        }

        $sourceList = $lists[$validated['source_list_id']];
        $targetList = $lists[$validated['target_list_id']];

        $subscribers = Subscriber::where('user_id', auth()->id())
            ->whereIn('id', $validated['ids'])
            ->get();

        // Subscribers moved onto the target list as a new or reactivated
        // membership — these get a SubscriberSignedUp event after the commit
        $moved = 0;
        $signedUp = [];

        DB::transaction(function () use ($subscribers, $sourceList, $targetList, &$moved, &$signedUp) {
            foreach ($subscribers as $subscriber) {
                // Only an active membership is moved. Unsubscribed, bounced and
                // unconfirmed ones keep their row (opt-out history, per-list
                // bounce record, pending double opt-in), and the subscriber is
                // not signed up to the target list in their place
                $detached = $subscriber->contactLists()
                    ->wherePivot('status', 'active')
                    ->detach($sourceList->id);

                if (!$detached) {
                    continue;
                }

                $moved++;

                // Add to target list with resubscription behavior. Already
                // active on the target: sequences must not restart
                if ($subscriber->activateListMembership($targetList)) {
                    $signedUp[] = $subscriber;
                }
            }
        });

        // Dispatch event for automations (after the transaction has committed)
        foreach ($signedUp as $subscriber) {
            event(new SubscriberSignedUp($subscriber, $targetList, null, 'bulk_move', notifyAdmin: false));
        }

        $skipped = count($subscribers) - $moved;

        if ($moved === 0) {
            return back()->with('error', "Nie przeniesiono żadnego subskrybenta — zaznaczeni nie są aktywni na liście \"{$sourceList->name}\".");
        }

        $message = "Przeniesiono {$moved} subskrybentów.";
        if ($skipped > 0) {
            $message .= " Pominięto {$skipped} — nie są aktywni na liście \"{$sourceList->name}\".";
        }

        return back()->with('success', $message);
    }

    /**
     * Bulk change status of multiple subscribers
     */
    public function bulkChangeStatus(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:subscribers,id',
            'status' => 'required|in:active,inactive',
        ]);

        $query = Subscriber::where('user_id', auth()->id())
            ->whereIn('id', $validated['ids']);

        // Same meaning as the edit form: "active" also brings back bounced and
        // unsubscribed addresses, so their bounce counters start afresh
        $reactivatedIds = $validated['status'] === Subscriber::STATUS_ACTIVE
            ? (clone $query)->where('status', '!=', Subscriber::STATUS_ACTIVE)->pluck('id')->all()
            : [];

        $count = $query->update(Subscriber::adminStatusAttributes($validated['status']));

        Subscriber::resetSoftBounceCounts($reactivatedIds);

        $statusLabel = $validated['status'] === 'active' ? 'aktywnych' : 'nieaktywnych';
        return back()->with('success', "Zmieniono status {$count} subskrybentów na {$statusLabel}.");
    }

    /**
     * Bulk copy subscribers to another list (keeping them in original list)
     */
    public function bulkCopy(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:subscribers,id',
            'target_list_id' => 'required|integer|exists:contact_lists,id',
        ]);

        // Verify ownership of target list
        $targetList = ContactList::where('id', $validated['target_list_id'])
            ->where('user_id', auth()->id())
            ->first();

        if (!$targetList) {
            abort(403, 'Brak dostępu do docelowej listy.');
        }

        $subscribers = Subscriber::where('user_id', auth()->id())
            ->whereIn('id', $validated['ids'])
            ->get();

        foreach ($subscribers as $subscriber) {
            // Add to target list with resubscription behavior, and dispatch
            // the event for automations only for a new or reactivated
            // membership — sequences already running must not restart
            if ($subscriber->activateListMembership($targetList)) {
                event(new SubscriberSignedUp($subscriber, $targetList, null, 'bulk_copy', notifyAdmin: false));
            }
        }

        $count = count($subscribers);
        return back()->with('success', "Skopiowano {$count} subskrybentów do listy \"{$targetList->name}\".");
    }

    /**
     * Bulk add subscribers to another list (similar to copy, but more explicit naming)
     */
    public function bulkAddToList(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:subscribers,id',
            'target_list_id' => 'required|integer|exists:contact_lists,id',
        ]);

        // Verify ownership of target list
        $targetList = ContactList::where('id', $validated['target_list_id'])
            ->where('user_id', auth()->id())
            ->first();

        if (!$targetList) {
            abort(403, 'Brak dostępu do docelowej listy.');
        }

        $subscribers = Subscriber::where('user_id', auth()->id())
            ->whereIn('id', $validated['ids'])
            ->get();

        foreach ($subscribers as $subscriber) {
            // Add to target list with resubscription behavior, and dispatch
            // the event for automations only for a new or reactivated
            // membership — sequences already running must not restart
            if ($subscriber->activateListMembership($targetList)) {
                event(new SubscriberSignedUp($subscriber, $targetList, null, 'bulk_add', notifyAdmin: false));
            }
        }

        $count = count($subscribers);
        return back()->with('success', "Dodano {$count} subskrybentów do listy \"{$targetList->name}\".");
    }

    /**
     * Bulk delete subscribers from a specific list (without deleting the subscriber record)
     */
    public function bulkDeleteFromList(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:subscribers,id',
            'list_id' => 'required|integer|exists:contact_lists,id',
        ]);

        // Verify ownership of list
        $list = ContactList::where('id', $validated['list_id'])
            ->where('user_id', auth()->id())
            ->first();

        if (!$list) {
            abort(403, 'Brak dostępu do listy.');
        }

        $subscriberIds = Subscriber::where('user_id', auth()->id())
            ->whereIn('id', $validated['ids'])
            ->pluck('id')
            ->all();

        // Detach from this list only, and only active memberships — the ones
        // the filtered index lets you select. Unsubscribed, bounced and
        // unconfirmed rows carry the opt-out history, per-list bounce records
        // and pending double opt-ins
        $count = $list->subscribers()
            ->wherePivot('status', 'active')
            ->detach($subscriberIds);

        return back()->with('success', "Usunięto {$count} subskrybentów z listy \"{$list->name}\".");
    }

    /**
     * The custom field values of the form, for the user's own fields only (the ones
     * the form offers): the values come keyed by the field's id.
     */
    private function ownCustomFieldValues(Request $request): array
    {
        $values = (array) $request->input('custom_fields');

        $ownFieldIds = \App\Models\CustomField::where('user_id', auth()->id())
            ->whereIn('id', array_filter(array_keys($values), 'is_numeric'))
            ->pluck('id')
            ->all();

        return array_intersect_key($values, array_flip($ownFieldIds));
    }
}
