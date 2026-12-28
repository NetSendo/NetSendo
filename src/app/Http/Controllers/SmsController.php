<?php

namespace App\Http\Controllers;

use App\Services\Erasure\AddressMatcher;
use App\Helpers\DateHelper;
use App\Models\Message;
use App\Models\ContactList;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Redirect;

class SmsController extends Controller
{
    /**
     * SMS campaigns of the signed-in user. Like e-mail messages, a campaign belongs to the
     * account that wrote it: nobody else lists, opens, changes or deletes it.
     */
    private function ownSms()
    {
        return auth()->user()->messages()->sms();
    }

    /**
     * The list picked for a campaign has to be one the user may use (their own, or shared with them).
     */
    private function listIsAccessible(?int $listId): bool
    {
        return $listId === null || auth()->user()->accessibleLists()->whereKey($listId)->exists();
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $messages = $this->ownSms()
            ->with(['contactLists'])
            ->when($request->search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('subject', 'like', "%{$search}%")
                      ->orWhere('id', 'like', "%{$search}%");
                });
            })
            ->when($request->list_id, function ($query, $list_id) {
                $query->whereHas('contactLists', function ($q) use ($list_id) {
                    $q->where('contact_lists.id', $list_id);
                });
            })
            ->when($request->type, function ($query, $type) {
                $query->where('type', $type);
            })
            // The tabs of the list: drafts, scheduled, sent
            ->when(in_array($request->input('status'), ['draft', 'scheduled', 'sent'], true), function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            })
            ->when($request->campaign_plan_id, function ($query, $campaignPlanId) {
                $query->where('campaign_plan_id', $campaignPlanId);
            });

        // Sorting with whitelist validation
        // Default: use scheduled_at/send_at for sent/scheduled messages, created_at for drafts
        // For autoresponders (queues), always use created_at
        $sortField = $request->sort ?? 'effective_date';
        // The direction goes into raw SQL below, so it is one of two literals, never the request's text
        $sortDirection = strtolower((string) $request->input('direction', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSortFields = ['id', 'subject', 'status', 'created_at', 'type', 'day'];

        if (in_array($sortField, $allowedSortFields)) {
            $messages = $messages->orderBy($sortField, $sortDirection);
        } elseif ($sortField === 'effective_date') {
            // Smart date sorting:
            // - For broadcasts (sent/scheduled): use scheduled_at or send_at
            // - For drafts (no scheduled_at): use created_at
            // - For autoresponders/queues: use created_at
            $messages = $messages->orderByRaw("
                CASE
                    WHEN type = 'autoresponder' THEN created_at
                    WHEN scheduled_at IS NOT NULL THEN scheduled_at
                    WHEN send_at IS NOT NULL THEN send_at
                    ELSE created_at
                END {$sortDirection}
            ");
        } else {
            $messages = $messages->latest();
        }

        $perPage = max(1, min((int) $request->input('per_page', 30), 100));

        $messages = $messages
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn ($message) => [
                'id' => $message->id,
                'subject' => $message->subject,
                'content' => $message->content, // SMS content usually short enough to show? Or maybe truncate
                'type' => $message->type, // broadcast, autoresponder
                'day' => $message->day,
                'is_active' => $message->is_active ?? true,
                'status' => $message->status, // draft, scheduled, sent
                'scheduled_at' => $message->scheduled_at
                    ? DateHelper::formatForUser($message->scheduled_at)
                    : null,
                'created_at' => DateHelper::formatForUser($message->created_at),
                'list_name' => $message->contactLists->first()->name ?? '-',
                'list_names' => $message->contactLists->pluck('name')->values()->all(),
                'recipients_count' => $message->contactLists->first()?->subscribers()->count() ?? 0,
            ]);

        // Lists the user may send to (both email and SMS lists can carry phone numbers)
        $lists = auth()->user()->accessibleLists()->orderBy('name')->get(['id', 'name', 'type']);

        // Assuming groups are not used for SMS yet or shared?
        // For now, only passing lists as per Create view. Index view had group_id filter but we can hide it or implement it similarly if needed.
        // Let's pass empty groups or fetch if needed. Existing Message/Index uses groups.
        // We'll stick to Lists for SMS for now as per plan.

        return Inertia::render('Sms/Index', [
            'messages' => $messages,
            // An object even when empty: as an empty JSON list its "sort" would be Array.prototype.sort
            'filters' => (object) $request->only(['search', 'type', 'status', 'list_id', 'campaign_plan_id', 'sort', 'direction', 'per_page']),
            'counts' => $this->indexCounts(),
            'lists' => $lists,
            'groups' => [], // Placeholder if we want to add group support later
            'campaignPlans' => \App\Models\CampaignPlan::forUser(auth()->id())
                ->whereNotNull('exported_at')
                ->select('id', 'name')
                ->orderBy('name')
                ->get(),
        ]);
    }

    /**
     * How many SMS messages each tab of the list holds: all, and broadcasts by status / queues.
     */
    private function indexCounts(): array
    {
        $rows = $this->ownSms()
            ->selectRaw('type, status, COUNT(*) as total')
            ->groupBy('type', 'status')
            ->get();

        $broadcasts = $rows->where('type', 'broadcast');

        return [
            'all' => (int) $rows->sum('total'),
            'draft' => (int) $broadcasts->where('status', 'draft')->sum('total'),
            'scheduled' => (int) $broadcasts->where('status', 'scheduled')->sum('total'),
            'sent' => (int) $broadcasts->where('status', 'sent')->sum('total'),
            'autoresponder' => (int) $rows->where('type', 'autoresponder')->sum('total'),
        ];
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        // Get all lists (both email and SMS) for SMS campaigns
        $lists = auth()->user()->accessibleLists()->with('defaultSmsProvider')->get(['id', 'name', 'type', 'default_sms_provider_id']);

        // Get optional pre-selected list ID from query parameter
        $preselectedListId = $request->query('list_id') ? (int) $request->query('list_id') : null;

        // Get SMS providers for selection
        $smsProviders = \App\Models\SmsProvider::forUser(auth()->id())->active()->get(['id', 'name', 'from_name', 'from_number', 'is_default']);
        $defaultSmsProvider = \App\Models\SmsProvider::getDefaultFor(auth()->id());

        return Inertia::render('Sms/Create', [
            'lists' => $lists,
            'preselectedListId' => $preselectedListId,
            'smsProviders' => $smsProviders,
            'defaultSmsProvider' => $defaultSmsProvider,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'content' => 'required|string', // SMS content
            'list_id' => 'nullable|exists:contact_lists,id',
            'sms_provider_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('sms_providers', 'id')->where('user_id', auth()->id())],
            'type' => 'required|in:broadcast,autoresponder',
            'day' => 'nullable|integer|min:0',
            'time' => 'nullable|date_format:H:i',
            'schedule_date' => 'nullable|date', // or datetime format check
            'status' => 'required|in:draft,scheduled,sent',
        ]);

        if (! $this->listIsAccessible($request->integer('list_id') ?: null)) {
            return back()->withErrors(['list_id' => __('messages.campaign.invalid_lists')]);
        }

        $message = new Message($validated);
        $message->user_id = auth()->id();
        $message->channel = 'sms';

        if ($request->time) {
            $message->time_of_day = $request->time;
        }

        $this->applySchedule($message, $validated['status'], $validated['type'], $request->schedule_date);

        $message->save();

        if ($request->list_id) {
            $message->contactLists()->sync([$request->list_id]);
        }

        return Redirect::route('sms.index')->with('success', 'SMS Campaign created.');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $message = $this->ownSms()->with('contactLists')->findOrFail($id);

        // Transform for view
        $smsData = [
            'id' => $message->id,
            'subject' => $message->subject,
            'content' => $message->content,
            'list_id' => $message->contactLists->first()->id ?? null,
            'sms_provider_id' => $message->sms_provider_id,
            'type' => $message->type,
            'day' => $message->day,
            'time' => $message->time_of_day,
            'scheduled_at' => $message->send_at
                ? $message->send_at->copy()->setTimezone(DateHelper::getUserTimezone())->format('Y-m-d\TH:i')
                : null,
            'status' => $message->status,
        ];

        // Get all lists (both email and SMS) for SMS campaigns
        $lists = auth()->user()->accessibleLists()->with('defaultSmsProvider')->get(['id', 'name', 'type', 'default_sms_provider_id']);

        // Get SMS providers for selection
        $smsProviders = \App\Models\SmsProvider::forUser(auth()->id())->active()->get(['id', 'name', 'from_name', 'from_number', 'is_default']);
        $defaultSmsProvider = \App\Models\SmsProvider::getDefaultFor(auth()->id());

        return Inertia::render('Sms/Create', [
            'sms' => $smsData,
            'lists' => $lists,
            'smsProviders' => $smsProviders,
            'defaultSmsProvider' => $defaultSmsProvider,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $message = $this->ownSms()->findOrFail($id);

        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'content' => 'required|string',
            'list_id' => 'nullable|exists:contact_lists,id',
            'sms_provider_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('sms_providers', 'id')->where('user_id', auth()->id())],
            'type' => 'required|in:broadcast,autoresponder',
            'day' => 'nullable|integer|min:0',
            'time' => 'nullable|date_format:H:i',
            'schedule_date' => 'nullable|date',
            'status' => 'required|in:draft,scheduled,sent',
        ]);

        if (! $this->listIsAccessible($request->integer('list_id') ?: null)) {
            return back()->withErrors(['list_id' => __('messages.campaign.invalid_lists')]);
        }

        $message->fill($validated);

        if ($request->has('time')) {
            $message->time_of_day = $request->time;
        }

        $this->applySchedule($message, $validated['status'], $validated['type'], $request->schedule_date);

        $message->save();

        if ($request->list_id) {
            $message->contactLists()->sync([$request->list_id]);
        }

        return Redirect::route('sms.index')->with('success', 'SMS Campaign updated.');
    }

    /**
     * Status and send time of an SMS campaign saved from the panel.
     *
     * The form posts 'draft' or 'sent' ("Send now", "Schedule", "Activate"). The SMS cron
     * (CronScheduleService) only processes status 'scheduled' whose scheduled_at is empty or
     * due, so a campaign to send must be stored as 'scheduled' with scheduled_at set: now for
     * "Send now", the chosen moment (entered in the user's timezone, stored in UTC) for
     * "Schedule". Queue (autoresponder) messages have no campaign-wide start time; they are
     * active until switched off. Mirrors MessageController for email.
     */
    private function applySchedule(Message $message, string $status, string $type, ?string $scheduleDate): void
    {
        if ($status === 'draft') {
            $message->status = 'draft';
            $message->is_active = false;

            return;
        }

        $message->status = 'scheduled';
        $message->is_active = true;

        if ($type === 'autoresponder') {
            $message->send_at = null;
            $message->scheduled_at = null;

            return;
        }

        $sendAt = $scheduleDate
            ? \Carbon\Carbon::parse($scheduleDate, DateHelper::getUserTimezone())->setTimezone('UTC')
            : now();

        $message->send_at = $sendAt;
        $message->scheduled_at = $sendAt;
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $message = $this->ownSms()->findOrFail($id);
        $message->delete();

        return Redirect::route('sms.index')->with('success', 'SMS Campaign deleted.');
    }

    /**
     * Toggle the active status of a queue SMS message
     */
    public function toggleActive(string $id)
    {
        $message = $this->ownSms()->findOrFail($id);

        // Only allow toggling for autoresponder/queue type messages
        if (!$message->isQueueType()) {
            return response()->json([
                'success' => false,
                'message' => 'Tylko wiadomości typu Kolejka mogą mieć status aktywności.'
            ], 422);
        }

        $message->is_active = !($message->is_active ?? true);
        $message->save();

        return response()->json([
            'success' => true,
            'is_active' => $message->is_active,
            'message' => $message->is_active ? 'SMS została aktywowana.' : 'SMS została dezaktywowana.'
        ]);
    }

    /**
     * Get subscribers from selected lists for preview selection
     */
    public function previewSubscribers(Request $request)
    {
        $validated = $request->validate([
            'contact_list_ids' => 'nullable|array',
            'contact_list_ids.*' => 'exists:contact_lists,id',
            'search' => 'nullable|string|max:100',
        ]);

        $listIds = $validated['contact_list_ids'] ?? [];
        $search = $validated['search'] ?? null;

        // Get subscribers from selected lists
        $query = \App\Models\Subscriber::query()
            ->where('user_id', auth()->id())
            ->whereNotNull('phone') // SMS requires phone number
            ->where('phone', '!=', '');

        if (!empty($listIds)) {
            $query->whereHas('contactLists', function ($q) use ($listIds) {
                $q->whereIn('contact_lists.id', $listIds);
            });
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $subscribers = $query
            ->select(['id', 'first_name', 'last_name', 'email', 'phone'])
            ->orderBy('first_name')
            ->limit(20)
            ->get();

        return response()->json([
            'subscribers' => $subscribers,
        ]);
    }

    /**
     * Generate preview content with placeholders substituted
     */
    public function preview(Request $request, \App\Services\PlaceholderService $placeholderService)
    {
        $validated = $request->validate([
            'content' => 'required|string',
            'subscriber_id' => 'nullable|exists:subscribers,id',
        ]);

        try {
            $content = $validated['content'];
            $subscriberId = $validated['subscriber_id'] ?? null;

            if ($subscriberId) {
                $subscriber = \App\Models\Subscriber::find($subscriberId);

                // Security: verify subscriber belongs to user
                if ($subscriber && $subscriber->user_id === auth()->id()) {
                    $content = $placeholderService->replacePlaceholders($content, $subscriber, [
                        'unsubscribe_link' => $placeholderService->generateUnsubscribeLink($subscriber),
                        'unsubscribe_url' => $placeholderService->generateUnsubscribeLink($subscriber),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'content' => $content,
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Send a test SMS
     */
    public function test(Request $request, \App\Services\PlaceholderService $placeholderService, \App\Services\Sms\SmsProviderService $smsProviderService)
    {
        $validated = $request->validate([
            'phone' => 'required|string|max:20',
            'content' => 'required|string',
            'subscriber_id' => 'nullable|exists:subscribers,id',
            'list_id' => 'nullable|exists:contact_lists,id',
        ]);

        // Get SMS provider
        $smsProvider = \App\Models\SmsProvider::getDefaultFor(auth()->id());

        if (!$smsProvider) {
            return response()->json(['error' => 'No SMS provider configured'], 422);
        }

        try {
            $content = $validated['content'];

            // Get subscriber for placeholder substitution
            $subscriber = null;
            if (!empty($validated['subscriber_id'])) {
                // Use selected subscriber
                $subscriber = \App\Models\Subscriber::where('user_id', auth()->id())->find($validated['subscriber_id']);
            } elseif (!empty($validated['list_id'])) {
                // Use first subscriber from selected list with phone number
                $subscriber = \App\Models\Subscriber::where('user_id', auth()->id())
                    ->whereNotNull('phone')
                    ->where('phone', '!=', '')
                    ->whereHas('contactLists', function ($q) use ($validated) {
                        $q->where('contact_lists.id', $validated['list_id']);
                    })
                    ->first();
            }

            // If we have a real subscriber, use PlaceholderService
            if ($subscriber) {
                $content = $placeholderService->replacePlaceholders($content, $subscriber, [
                    'unsubscribe_link' => $placeholderService->generateUnsubscribeLink($subscriber),
                    'unsubscribe_url' => $placeholderService->generateUnsubscribeLink($subscriber),
                ]);
            } else {
                // Use sample data for placeholders
                $sampleData = [
                    'email' => 'jan.kowalski@example.com',
                    'first_name' => 'Jan',
                    'last_name' => 'Kowalski',
                    'phone' => $validated['phone'],
                    'device' => 'Mobile',
                    'ip_address' => '127.0.0.1',
                    'subscribed_at' => now()->format('Y-m-d H:i:s'),
                    'confirmed_at' => now()->format('Y-m-d H:i:s'),
                    'source' => 'test',
                    'unsubscribe_link' => '#',
                    'unsubscribe_url' => '#',
                ];

                // Replace placeholders with sample data
                $content = preg_replace_callback(
                    '/\[\[([a-zA-Z_][a-zA-Z0-9_]*)\]\]/',
                    function ($matches) use ($sampleData) {
                        $key = $matches[1];
                        return $sampleData[$key] ?? $matches[0];
                    },
                    $content
                );
            }

            // Send the test SMS
            $provider = $smsProviderService->getProvider($smsProvider);

            \Log::info('Sending test SMS', [
                'content_length' => strlen($content),
                'provider' => $smsProvider->provider,
            ]);

            $result = $provider->send(
                to: $validated['phone'],
                content: '[TEST] ' . $content
            );

            \Log::info('Test SMS result', ['success' => $result->success, 'code' => $result->errorCode]);

            if (!$result->success) {
                return response()->json(['error' => $result->errorMessage ?: 'The SMS provider rejected the test SMS'], 422);
            }

            return response()->json(['success' => true, 'message' => 'Test SMS sent']);
        } catch (\Throwable $e) {
            \Log::error('Test SMS failed: ' . AddressMatcher::withoutAddress($e, (string) $request->input('phone')));
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}
