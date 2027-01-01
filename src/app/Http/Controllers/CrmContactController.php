<?php

namespace App\Http\Controllers;

use App\Models\CrmContact;
use App\Models\CrmCompany;
use App\Models\CrmActivity;
use App\Models\DirectThread;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\Tag;
use App\Models\Mailbox;
use App\Models\UserCalendarConnection;
use App\Models\UserZoomConnection;
use App\Services\GoogleCalendarService;
use App\Services\Mail\DirectMail\DirectMailRefused;
use App\Services\Mail\DirectMail\DirectMailService;
use App\Services\Mail\DirectMail\RecipientPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CrmContactController extends Controller
{
    /**
     * Search subscribers for autocomplete in contact creation form.
     */
    public function searchSubscribers(Request $request): JsonResponse
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();
        $query = $request->get('q', '');

        if (strlen($query) < 2) {
            return response()->json(['subscribers' => []]);
        }

        $subscribers = Subscriber::where('user_id', $userId)
            ->where(function ($q) use ($query) {
                $q->where('email', 'like', "%{$query}%")
                    ->orWhere('first_name', 'like', "%{$query}%")
                    ->orWhere('last_name', 'like', "%{$query}%")
                    ->orWhere('phone', 'like', "%{$query}%");
            })
            ->select(['id', 'email', 'first_name', 'last_name', 'phone'])
            ->orderByRaw("CASE WHEN email LIKE ? THEN 0 ELSE 1 END", ["{$query}%"])
            ->orderBy('email')
            ->limit(10)
            ->get();

        return response()->json(['subscribers' => $subscribers]);
    }

    /**
     * Search contacts for deal form autocomplete.
     * Returns contacts with optional company filter.
     */
    public function search(Request $request): JsonResponse
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();
        $query = $request->get('q', '');
        $companyId = $request->get('company_id');

        $contactsQuery = CrmContact::forUser($userId)
            ->with(['subscriber:id,email,first_name,last_name', 'company:id,name']);

        // Filter by company if specified
        if ($companyId) {
            $contactsQuery->where('crm_company_id', $companyId);
        }

        // Search by name or email
        if (strlen($query) >= 1) {
            $contactsQuery->whereHas('subscriber', function ($q) use ($query) {
                $q->where('email', 'like', "%{$query}%")
                    ->orWhere('first_name', 'like', "%{$query}%")
                    ->orWhere('last_name', 'like', "%{$query}%");
            });
        }

        $contacts = $contactsQuery
            ->limit(20)
            ->get()
            ->map(fn($c) => [
                'id' => $c->id,
                'name' => $c->full_name,
                'email' => $c->email,
                'crm_company_id' => $c->crm_company_id,
                'company_name' => $c->company?->name,
            ]);

        return response()->json($contacts);
    }
    /**
     * Display a listing of contacts.
     */
    public function index(Request $request): Response
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();

        $query = CrmContact::forUser($userId)
            ->with(['subscriber', 'company', 'owner']);

        // Apply filters
        if ($request->filled('status')) {
            $query->withStatus($request->status);
        }

        if ($request->filled('owner_id')) {
            $query->ownedBy($request->owner_id);
        }

        if ($request->filled('company_id')) {
            $query->where('crm_company_id', $request->company_id);
        }

        if ($request->filled('source')) {
            $query->where('source', $request->source);
        }

        // Global search
        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('subscriber', function ($q) use ($search) {
                $q->where('email', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            })->orWhereHas('company', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        // Sorting
        $sortField = $request->get('sort', 'created_at');
        $sortDirection = $request->get('direction', 'desc');
        $query->orderBy($sortField, $sortDirection);

        $contacts = $query->paginate(25)->withQueryString();

        // Get filter options
        $companies = CrmCompany::forUser($userId)->orderBy('name')->get(['id', 'name']);
        $owners = User::where(function ($q) use ($userId) {
            $q->where('id', $userId)->orWhere('admin_user_id', $userId);
        })->get(['id', 'name']);
        $tags = Tag::where('user_id', $userId)->orderBy('name')->get(['id', 'name']);

        return Inertia::render('Crm/Contacts/Index', [
            'contacts' => $contacts,
            'companies' => $companies,
            'owners' => $owners,
            'tags' => $tags,
            'filters' => $request->only(['status', 'owner_id', 'company_id', 'source', 'search', 'sort', 'direction']),
        ]);
    }

    /**
     * Show the form for creating a new contact.
     */
    public function create(Request $request): Response
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();

        $companies = CrmCompany::forUser($userId)->orderBy('name')->get(['id', 'name']);
        $owners = User::where(function ($q) use ($userId) {
            $q->where('id', $userId)->orWhere('admin_user_id', $userId);
        })->get(['id', 'name']);

        // If creating from existing subscriber
        $subscriber = null;
        if ($request->filled('subscriber_id')) {
            $subscriber = Subscriber::where('user_id', $userId)
                ->where('id', $request->subscriber_id)
                ->first();
        }

        return Inertia::render('Crm/Contacts/Create', [
            'companies' => $companies,
            'owners' => $owners,
            'subscriber' => $subscriber,
        ]);
    }

    /**
     * Store a newly created contact.
     */
    public function store(Request $request): RedirectResponse
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();

        $validated = $request->validate([
            'subscriber_id' => ['nullable', \Illuminate\Validation\Rule::exists('subscribers', 'id')->where('user_id', $userId)],
            // Empty when an existing contact is chosen that has no e-mail (SMS lists)
            'email' => 'nullable|required_without:subscriber_id|email',
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'crm_company_id' => ['nullable', Rule::exists('crm_companies', 'id')->where('user_id', $userId)],
            'owner_id' => ['nullable', User::accountMemberRule($userId)],
            'status' => 'required|in:lead,prospect,client,dormant,archived',
            'source' => 'nullable|string|max:100',
            'position' => 'nullable|string|max:255',
        ]);

        // The unique key covers deleted people too. Whoever is added here comes back, also when they
        // were deleted while the form was open, but the mail they got before does not
        Subscriber::onlyTrashed()
            ->where('user_id', $userId)
            ->where(empty($validated['subscriber_id'])
                ? ['email' => $validated['email']]
                : ['id' => $validated['subscriber_id']])
            ->first()
            ?->restoreWithoutOldMail();

        // Create or find subscriber
        if (empty($validated['subscriber_id'])) {
            // Use firstOrCreate to avoid duplicate entry error
            $subscriber = Subscriber::firstOrCreate(
                [
                    'user_id' => $userId,
                    'email' => $validated['email'],
                ],
                [
                    'first_name' => $validated['first_name'] ?? null,
                    'last_name' => $validated['last_name'] ?? null,
                    'phone' => $validated['phone'] ?? null,
                    'source' => 'crm_manual',
                ]
            );

            // Update subscriber data if it already existed but has new info
            if (!$subscriber->wasRecentlyCreated) {
                $subscriber->update(array_filter([
                    'first_name' => $validated['first_name'] ?? null,
                    'last_name' => $validated['last_name'] ?? null,
                    'phone' => $validated['phone'] ?? null,
                ]));
            }

            $validated['subscriber_id'] = $subscriber->id;
        }

        // Check if CRM contact already exists for this subscriber (including soft-deleted)
        $existingContact = CrmContact::withTrashed()->where('subscriber_id', $validated['subscriber_id'])->first();
        if ($existingContact) {
            if ($existingContact->trashed()) {
                // Restore the soft-deleted contact and update it
                $existingContact->restore();
                $existingContact->update([
                    'crm_company_id' => $validated['crm_company_id'] ?? null,
                    'owner_id' => $validated['owner_id'] ?? auth()->id(),
                    'status' => $validated['status'],
                    'source' => $validated['source'] ?? 'manual',
                    'position' => $validated['position'] ?? null,
                ]);
                $existingContact->logActivity('contact_created', 'Kontakt został przywrócony i zaktualizowany');

                return redirect()->route('crm.contacts.show', $existingContact)
                    ->with('success', 'Kontakt został przywrócony.');
            }

            return redirect()->route('crm.contacts.show', $existingContact)
                ->with('warning', 'Kontakt CRM już istnieje dla tego subskrybenta.');
        }

        $contact = CrmContact::create([
            'subscriber_id' => $validated['subscriber_id'],
            'user_id' => $userId,
            'crm_company_id' => $validated['crm_company_id'] ?? null,
            'owner_id' => $validated['owner_id'] ?? auth()->id(),
            'status' => $validated['status'],
            'source' => $validated['source'] ?? 'manual',
            'position' => $validated['position'] ?? null,
        ]);

        // Log activity
        $contact->logActivity('contact_created', 'Kontakt został utworzony');

        return redirect()->route('crm.contacts.show', $contact)
            ->with('success', 'Kontakt został utworzony.');
    }

    /**
     * Display the specified contact.
     */
    public function show(CrmContact $contact, DirectMailService $directMail, RecipientPolicy $recipientPolicy): Response
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();

        // Authorization check
        if ($contact->user_id !== $userId) {
            abort(403);
        }

        $contact->load([
            'subscriber.contactLists',
            'subscriber.tags',
            'company',
            'owner',
            'deals.stage',
            'tasks' => fn($q) => $q->pending()->orderBy('due_date'),
        ]);

        // Get activities timeline
        $activities = $contact->activities()
            ->with('createdBy')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        // Get email/SMS campaign events from subscriber (mock for now)
        $campaignEvents = $this->getCampaignEvents($contact->subscriber);

        // Get owners for assignment
        $owners = User::where(function ($q) use ($userId) {
            $q->where('id', $userId)->orWhere('admin_user_id', $userId);
        })->get(['id', 'name']);

        $companies = CrmCompany::forUser($userId)->orderBy('name')->get(['id', 'name']);

        // Get mailboxes for email sending
        $withReplyInbox = Mailbox::forUser($userId)->replyEnabled()->pluck('id');
        $mailboxes = Mailbox::forUser($userId)->active()->canSendIndividual()
            ->get(['id', 'name', 'from_email', 'is_default'])
            ->map(fn (Mailbox $mailbox) => [
                ...$mailbox->only(['id', 'name', 'from_email', 'is_default']),
                // Whether replies to it are read, and so can appear in a thread
                'reply_enabled' => $withReplyInbox->contains($mailbox->id),
            ]);

        // One-to-one correspondence with this person
        $subscriber = $this->accountSubscriber($contact, $userId);
        $threads = $subscriber ? $directMail->threadsFor($subscriber) : [];
        $emailCheck = $subscriber
            ? $recipientPolicy->check($subscriber, RecipientPolicy::MODE_MANUAL)->toArray()
            : null;

        // Get calendar connection for sync UI (needed for TaskModal integrations)
        $calendarConnection = UserCalendarConnection::where('user_id', $userId)
            ->where('is_active', true)
            ->first();

        $calendars = [];
        if ($calendarConnection) {
            try {
                $calendarService = app(GoogleCalendarService::class);
                $calendars = $calendarService->listCalendars($calendarConnection) ?? [];
            } catch (\Exception $e) {
                // Silently fail - user can still use tasks without calendar sync
            }
        }

        // Get Zoom connection for Zoom meeting integration
        $zoomConnection = UserZoomConnection::where('user_id', $userId)
            ->where('is_active', true)
            ->first();

        return Inertia::render('Crm/Contacts/Show', [
            'contact' => $contact,
            'activities' => $activities,
            'threads' => $threads,
            'emailCheck' => $emailCheck,
            'campaignEvents' => $campaignEvents,
            'owners' => $owners,
            'companies' => $companies,
            'mailboxes' => $mailboxes,
            'calendarConnection' => $calendarConnection ? [
                'id' => $calendarConnection->id,
                'is_active' => $calendarConnection->is_active,
                'calendar_id' => $calendarConnection->calendar_id,
                'connected_email' => $calendarConnection->connected_email,
                'auto_sync_tasks' => $calendarConnection->auto_sync_tasks,
            ] : null,
            'calendars' => $calendars,
            'zoomConnection' => $zoomConnection ? [
                'id' => $zoomConnection->id,
                'is_active' => $zoomConnection->is_active,
                'connected_email' => $zoomConnection->zoom_email,
            ] : null,
        ]);
    }

    /**
     * Update the specified contact.
     */
    public function update(Request $request, CrmContact $contact): RedirectResponse
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();

        if ($contact->user_id !== $userId) {
            abort(403);
        }

        $validated = $request->validate([
            'crm_company_id' => ['nullable', Rule::exists('crm_companies', 'id')->where('user_id', $userId)],
            'owner_id' => ['nullable', User::accountMemberRule($userId)],
            'status' => 'required|in:lead,prospect,client,dormant,archived',
            'source' => 'nullable|string|max:100',
            'position' => 'nullable|string|max:255',
            'score' => 'nullable|integer|min:0|max:100',
        ]);

        $contact->update($validated);

        // Update subscriber data if provided
        if ($request->has('first_name') || $request->has('last_name') || $request->has('phone')) {
            $contact->subscriber->update($request->only(['first_name', 'last_name', 'phone']));
        }

        return redirect()->back()->with('success', __('crm.contacts.edit_success'));
    }

    /**
     * Remove the specified contact from CRM (keeps subscriber).
     */
    public function destroy(CrmContact $contact): RedirectResponse
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();

        if ($contact->user_id !== $userId) {
            abort(403);
        }

        $contact->delete();

        return redirect()->route('crm.contacts.index')
            ->with('success', 'Kontakt został usunięty z CRM.');
    }

    /**
     * Add an activity to a contact.
     */
    public function addActivity(Request $request, CrmContact $contact): RedirectResponse
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();

        if ($contact->user_id !== $userId) {
            abort(403);
        }

        $validated = $request->validate([
            'type' => 'required|in:note,call,email,meeting',
            'content' => 'required|string|max:5000',
        ]);

        $contact->logActivity($validated['type'], $validated['content']);

        return redirect()->back()->with('success', 'Aktywność została dodana.');
    }

    /**
     * Get quick view data for drawer.
     */
    public function quickView(CrmContact $contact): JsonResponse
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();

        if ($contact->user_id !== $userId) {
            abort(403);
        }

        $contact->load(['subscriber', 'company', 'owner']);

        $recentActivities = $contact->activities()
            ->with('createdBy')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        return response()->json([
            'contact' => $contact,
            'recentActivities' => $recentActivities,
        ]);
    }

    /**
     * Send a one-to-one email to the contact, in a new thread or in one of theirs.
     */
    public function sendEmail(Request $request, CrmContact $contact, DirectMailService $directMail): JsonResponse
    {
        $userId = auth()->user()->admin_user_id ?? auth()->id();

        if ($contact->user_id !== $userId) {
            abort(403);
        }

        $validated = $request->validate([
            'subject' => 'required_without:thread_id|nullable|string|max:255',
            'body' => 'required|string|max:50000',
            'mailbox_id' => 'nullable|exists:mailboxes,id',
            'thread_id' => 'nullable|integer|min:1',
            'confirm_warnings' => 'boolean',
        ]);

        $subscriber = $this->accountSubscriber($contact, $userId);

        if (!$subscriber?->email) {
            return $this->refusedEmail('no_email', __('crm.direct_mail.errors.no_email'));
        }

        $thread = empty($validated['thread_id'])
            ? null
            : DirectThread::where('user_id', $userId)
                ->where('subscriber_id', $subscriber->id)
                ->findOrFail($validated['thread_id']);

        $mailbox = null;
        if (!empty($validated['mailbox_id'])) {
            // A deleted mailbox passes the rule above; it must not fall back to another one
            $mailbox = Mailbox::find($validated['mailbox_id']);

            if (!$mailbox) {
                return $this->refusedEmail('mailbox_not_allowed', __('crm.direct_mail.errors.mailbox_not_allowed'));
            }
        }

        try {
            $threadMessage = $directMail->send(
                $subscriber,
                $validated['subject'] ?? '',
                $validated['body'],
                thread: $thread,
                mailbox: $mailbox,
                sentById: auth()->id(),
                contact: $contact,
                warningsConfirmed: (bool) ($validated['confirm_warnings'] ?? false),
            );
        } catch (DirectMailRefused $e) {
            return match ($e->reasonCode) {
                DirectMailRefused::RECIPIENT_BLOCKED => $this->refusedEmail(
                    $e->reasonCode,
                    $this->blockedMessage($e->check->reason),
                    ['reason' => $e->check->reason],
                ),
                DirectMailRefused::WARNINGS_NOT_CONFIRMED => $this->refusedEmail(
                    $e->reasonCode,
                    __('crm.direct_mail.errors.warnings_not_confirmed'),
                    ['warnings' => $e->check->warnings],
                ),
                DirectMailRefused::THREAD_MISMATCH => abort(404),
                default => $this->refusedEmail($e->reasonCode, __("crm.direct_mail.errors.{$e->reasonCode}")),
            };
        }

        return response()->json([
            'success' => true,
            'message' => __('crm.direct_mail.queued'),
            'thread_id' => $threadMessage->direct_thread_id,
            'thread_message_id' => $threadMessage->id,
            'status' => $threadMessage->status,
        ]);
    }

    /**
     * The contact's person, unless they belong to another account.
     */
    private function accountSubscriber(CrmContact $contact, int $userId): ?Subscriber
    {
        $subscriber = $contact->subscriber;

        return $subscriber && (int) $subscriber->user_id === $userId ? $subscriber : null;
    }

    private function refusedEmail(string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $code] + $extra + ['message' => $message], 422);
    }

    private function blockedMessage(string $reason): string
    {
        $key = "crm.direct_mail.blocked.{$reason}";

        return Lang::has($key) ? __($key) : __('crm.direct_mail.blocked.generic');
    }

    /**
     * Get campaign events for a subscriber.
     */
    private function getCampaignEvents(?Subscriber $subscriber): array
    {
        if (!$subscriber) {
            return [];
        }

        // Get real stats from tracking tables
        $opensCount = \App\Models\EmailOpen::where('subscriber_id', $subscriber->id)->count();
        $clicksCount = \App\Models\EmailClick::where('subscriber_id', $subscriber->id)->count();
        $lastOpened = \App\Models\EmailOpen::where('subscriber_id', $subscriber->id)
            ->latest('opened_at')
            ->value('opened_at');
        $lastClicked = \App\Models\EmailClick::where('subscriber_id', $subscriber->id)
            ->latest('clicked_at')
            ->value('clicked_at');
        $emailsReceived = \App\Models\MessageQueueEntry::where('subscriber_id', $subscriber->id)
            ->where('status', 'sent')
            ->withoutOneOffSms()
            ->count();

        return [
            'emailLists' => $subscriber->contactLists->where('type', 'email')->values(),
            'smsLists' => $subscriber->contactLists->where('type', 'sms')->values(),
            'stats' => [
                'emails_received' => $emailsReceived,
                'emails_opened' => $opensCount,
                'emails_clicked' => $clicksCount,
                'last_opened' => $lastOpened,
                'last_clicked' => $lastClicked,
            ],
        ];
    }
}
