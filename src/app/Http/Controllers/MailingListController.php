<?php

namespace App\Http\Controllers;

use App\Helpers\DateHelper;
use Illuminate\Http\Request;

use App\Models\ContactList;
use App\Services\Lists\ListCronSettingsForm;
use Inertia\Inertia;

class MailingListController extends Controller
{
    public function index(Request $request)
    {
        // Handle JSON requests (e.g., from AddToListDropdown component)
        if ($request->wantsJson()) {
            $allLists = auth()->user()->accessibleLists()
                ->email()
                ->get(['id', 'name']);
            return response()->json(['allLists' => $allLists]);
        }

        // Use accessibleLists() to include shared lists for team members
        // Filter to only show email lists in mailing list view
        $query = auth()->user()->accessibleLists()
            ->email()
            ->with(['group', 'tags'])
            ->withCount(['subscribers' => function ($query) {
                $query->where('contact_list_subscriber.status', 'active');
            }]);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%' . $search . '%')
                  ->orWhere('id', $search);
            });
        }

        if ($request->filled('group_id')) {
            $group = \App\Models\ContactListGroup::find($request->group_id);
            if ($group) {
                $groupIds = array_merge([$group->id], $group->getAllDescendantIds());
                $query->whereIn('contact_list_group_id', $groupIds);
            }
        }

        if ($request->filled('tag_id')) {
            $query->whereHas('tags', function ($q) use ($request) {
                $q->where('tags.id', $request->tag_id);
            });
        }

        if ($request->filled('visibility')) {
            if ($request->visibility === 'public') {
                $query->where('is_public', true);
            } elseif ($request->visibility === 'private') {
                $query->where('is_public', false);
            }
        }

        // For filters, we generally want to show options from the admin account if we are a team member
        // or just the user's own stuff. For simplicity, let's keep it scoped to auth user for now,
        // but ideally this should fetch from the admin's scope if we are a team member.
        // Let's use getAdminUser() helper to support team members seeing admin's groups/tags.
        $scopeUser = auth()->user()->getAdminUser();

        // Sorting
        $sortCol = $request->input('sort_col', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');

        if (in_array($sortCol, ['name', 'created_at', 'id', 'subscribers_count'])) {
            $query->orderBy($sortCol, $sortDir === 'asc' ? 'asc' : 'desc');
        } else {
            $query->latest();
        }

        return Inertia::render('MailingList/Index', [
            'lists' => $query
                ->paginate(max(1, min((int) $request->input('per_page', 12), 100)))
                ->through(fn ($list) => [
                    'id' => $list->id,
                    'name' => $list->name,
                    'description' => $list->description,
                    'group' => $list->group,
                    'tags' => $list->tags,
                    'created_at' => DateHelper::formatDateForUser($list->created_at),
                    // Counted once for the whole page by withCount() above
                    'subscribers_count' => $list->subscribers_count,
                    'is_public' => (bool)$list->is_public,
                    'permission' => auth()->user()->canEditList($list) ? 'edit' : 'view',
                ])->withQueryString(),
            'filters' => (object) $request->only(['search', 'group_id', 'tag_id', 'visibility', 'sort_col', 'sort_dir', 'per_page']),
            'groups' => \App\Models\ContactListGroup::where('user_id', $scopeUser->id)
                ->with('parent')
                ->orderBy('name')
                ->get()
                ->map(fn ($g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                    'depth' => $g->depth,
                    'full_path' => $g->full_path,
                ]),
            'tags' => \App\Models\Tag::where('user_id', $scopeUser->id)->get(),
            'allLists' => auth()->user()->accessibleLists()
                ->email()
                ->get(['id', 'name']),
        ]);
    }

    public function create()
    {
        $user = auth()->user();
        $scopeUser = $user->getAdminUser();

        return Inertia::render('MailingList/Create', [
            'defaultSettings' => $scopeUser->settings ?? [],
            'groups' => \App\Models\ContactListGroup::where('user_id', $scopeUser->id)
                ->with('parent')
                ->orderBy('name')
                ->get()
                ->map(fn ($g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                    'depth' => $g->depth,
                    'full_path' => $g->full_path,
                ]),
            'tags' => \App\Models\Tag::where('user_id', $scopeUser->id)->get(),
            'mailboxes' => \App\Models\Mailbox::where('user_id', $scopeUser->id)->active()->get(['id', 'name', 'from_email', 'provider', 'allowed_types']),
            'smsProviders' => \App\Models\SmsProvider::forUser($scopeUser->id)->active()->get(['id', 'name', 'from_name', 'from_number']),
            'externalPages' => \App\Models\ExternalPage::where('user_id', $scopeUser->id)->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        // Team members create lists owned by their Admin (or themselves? usually admin account owns data)
        // But for simpler MVP, let's say they own it, OR we assign it to admin_user_id if present.
        // Let's create it on the authenticated user for now to avoid complexity with accessibleLists logic.
        // Or better: everything belongs to the admin.

        $user = auth()->user();
        if (!$user->isAdmin()) {
            // If team member, we might want to prevent creation OR assign to admin.
            // Let's assume for now they CAN create lists and they own them.
        }

        $scopeUser = $user->getAdminUser();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            // A group and tags of this account only (the form offers the account owner's)
            'contact_list_group_id' => [
                'nullable',
                \Illuminate\Validation\Rule::exists('contact_list_groups', 'id')->whereIn('user_id', [$user->id, $scopeUser->id]),
            ],
            'tags' => 'nullable|array',
            'tags.*' => [
                'integer',
                \Illuminate\Validation\Rule::exists('tags', 'id')->where('user_id', $scopeUser->id),
            ],
            'is_public' => 'boolean',
            'settings' => 'nullable|array',

            // Subscription
            'settings.subscription.double_optin' => 'boolean',
            'settings.subscription.notification_email' => 'nullable|email',
            'settings.subscription.delete_unconfirmed' => 'boolean',
            'settings.subscription.delete_unconfirmed_after_days' => 'nullable|integer|min:1|max:365',
            'settings.subscription.security_options' => 'nullable|array',

            // Sending (only a mailbox of this account: the list's default mailbox is loaded by ID when sending)
            'settings.sending.mailbox_id' => [
                'nullable',
                'integer',
                \Illuminate\Validation\Rule::exists('mailboxes', 'id')->where('user_id', $user->getAdminUser()->id),
            ],
            'settings.sending.broadcast_mailbox_id' => \App\Services\Lists\ListSettingsSchema::broadcastMailboxRule($user->getAdminUser()->id),
            'settings.sending.sms_settings' => 'nullable|string',
            'settings.sending.from_name' => 'nullable|string|max:255',
            'settings.sending.reply_to' => 'nullable|email',
            'settings.sending.company_name' => 'nullable|string|max:255',
            'settings.sending.company_address' => 'nullable|string|max:255',
            'settings.sending.company_city' => 'nullable|string|max:255',
            'settings.sending.company_zip' => 'nullable|string|max:20',
            'settings.sending.company_country' => 'nullable|string|max:255',
            'settings.sending.headers' => 'nullable|array',
            'settings.sending.headers.list_unsubscribe' => 'nullable|string',
            'settings.sending.headers.list_unsubscribe_post' => 'nullable|string',

            // Pages (Redirects)
            'settings.pages' => 'nullable|array',
            'settings.pages.*.type' => 'nullable|string',
            'settings.pages.*.url' => 'nullable|string',
            'settings.pages.*.external_page_id' => 'nullable|integer',

            // Advanced
            'settings.advanced.facebook_integration' => 'nullable|string',
            'settings.advanced.queue_days' => 'nullable|array',
            'settings.advanced.bounce_analysis' => 'boolean',
            'settings.advanced.bounce_scope' => 'nullable|in:list,global',
            'settings.advanced.soft_bounce_threshold' => 'nullable|integer|min:1|max:10',
        ]);

        // The mailbox picked in the form is the list's default mailbox, as on the edit page
        if (!empty($validated['settings']['sending']['mailbox_id'])) {
            $validated['default_mailbox_id'] = $validated['settings']['sending']['mailbox_id'];
        }

        // ...and the one picked for campaigns, when that one cannot send them (Gmail)
        if (!empty($validated['settings']['sending']['broadcast_mailbox_id'])) {
            $validated['broadcast_mailbox_id'] = $validated['settings']['sending']['broadcast_mailbox_id'];
        }

        $list = auth()->user()->contactLists()->create($validated);

        if (isset($validated['tags'])) {
            $list->tags()->sync($validated['tags']);
        }

        return redirect()->route('mailing-lists.index')
            ->with('success', __('mailing_lists.flash.created'));
    }

    public function show(ContactList $mailingList)
    {
        if (!auth()->user()->canAccessList($mailingList)) {
            abort(403);
        }

        $mailingList->load(['group', 'tags', 'subscribers']);

        return Inertia::render('MailingList/Show', [
            'list' => [
                'id' => $mailingList->id,
                'name' => $mailingList->name,
                'description' => $mailingList->description,
                'group' => $mailingList->group,
                'tags' => $mailingList->tags,
                'created_at' => DateHelper::formatDateForUser($mailingList->created_at),
                'is_public' => $mailingList->is_public,
                'subscribers_count' => $mailingList->subscribers->where('pivot.status', 'active')->count(),
                'permission' => auth()->user()->canEditList($mailingList) ? 'edit' : 'view',
            ]
        ]);
    }

    public function edit(ContactList $mailingList)
    {
        if (!auth()->user()->canEditList($mailingList)) {
            abort(403, __('mailing_lists.flash.no_edit_permission'));
        }

        $user = auth()->user();
        $scopeUser = $user->getAdminUser();

        // Get other lists for co-registration (exclude current list)
        $otherLists = $user->accessibleLists()
            ->where('id', '!=', $mailingList->id)
            ->get(['id', 'name']);

        return Inertia::render('MailingList/Edit', [
            'list' => [
                'id' => $mailingList->id,
                'name' => $mailingList->name,
                'description' => $mailingList->description,
                'contact_list_group_id' => $mailingList->contact_list_group_id,
                'is_public' => $mailingList->is_public,
                'tags' => $mailingList->tags->pluck('id'),
                'settings' => $mailingList->settings ?? [],
                'default_mailbox_id' => $mailingList->default_mailbox_id,
                'broadcast_mailbox_id' => $mailingList->broadcast_mailbox_id,
                'default_sms_provider_id' => $mailingList->default_sms_provider_id,
                // Per-list sending schedule from contact_list_cron_settings (what the dispatcher reads)
                'cron_settings' => app(ListCronSettingsForm::class)->forPage($mailingList->id),
                // Integration settings
                'api_key' => $mailingList->api_key,
                'webhook_url' => $mailingList->webhook_url,
                'webhook_events' => $mailingList->webhook_events ?? [],
                // Advanced settings
                'parent_list_id' => $mailingList->parent_list_id,
                'sync_settings' => $mailingList->sync_settings ?? [],
                'max_subscribers' => $mailingList->max_subscribers ?? 0,
                'signups_blocked' => $mailingList->signups_blocked ?? false,
                'required_fields' => $mailingList->required_fields ?? [],
                // Resubscription behavior
                'resubscription_behavior' => $mailingList->resubscription_behavior ?? 'reset_date',
            ],
            'defaultSettings' => $scopeUser->settings ?? [],
            'groups' => \App\Models\ContactListGroup::where('user_id', $scopeUser->id)
                ->with('parent')
                ->orderBy('name')
                ->get()
                ->map(fn ($g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                    'depth' => $g->depth,
                    'full_path' => $g->full_path,
                ]),
            'tags' => \App\Models\Tag::where('user_id', $scopeUser->id)->get(),
            'mailboxes' => \App\Models\Mailbox::where('user_id', $scopeUser->id)->active()->get(['id', 'name', 'from_email', 'provider', 'allowed_types']),
            'smsProviders' => \App\Models\SmsProvider::forUser($scopeUser->id)->active()->get(['id', 'name', 'from_name', 'from_number']),
            'externalPages' => \App\Models\ExternalPage::where('user_id', $scopeUser->id)->get(['id', 'name']),
            'globalCronSettings' => \App\Models\CronSetting::getGlobalSchedule(),
            'otherLists' => $otherLists,
        ]);
    }

    public function update(Request $request, ContactList $mailingList)
    {
        if (!auth()->user()->canEditList($mailingList)) {
             abort(403, __('mailing_lists.flash.no_edit_permission'));
        }

        $scopeUser = auth()->user()->getAdminUser();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'contact_list_group_id' => [
                'nullable',
                \Illuminate\Validation\Rule::exists('contact_list_groups', 'id')->whereIn('user_id', [auth()->id(), $scopeUser->id]),
            ],
            'tags' => 'nullable|array',
            'tags.*' => [
                'integer',
                \Illuminate\Validation\Rule::exists('tags', 'id')->where('user_id', $scopeUser->id),
            ],
            'is_public' => 'boolean',
            'settings' => 'nullable|array',

            // Subscription
            'settings.subscription.double_optin' => 'boolean',
            'settings.subscription.notification_email' => 'nullable|email',
            'settings.subscription.delete_unconfirmed' => 'boolean',
            'settings.subscription.delete_unconfirmed_after_days' => 'nullable|integer|min:1|max:365',
            'settings.subscription.security_options' => 'nullable|array',

            // Sending (only a mailbox of this account: the list's default mailbox is loaded by ID when sending)
            'settings.sending.mailbox_id' => [
                'nullable',
                'integer',
                \Illuminate\Validation\Rule::exists('mailboxes', 'id')->where('user_id', $scopeUser->id),
            ],
            'settings.sending.broadcast_mailbox_id' => \App\Services\Lists\ListSettingsSchema::broadcastMailboxRule($scopeUser->id),
            'settings.sending.sms_settings' => 'nullable|string',
            'settings.sending.from_name' => 'nullable|string|max:255',
            'settings.sending.reply_to' => 'nullable|email',
            'settings.sending.company_name' => 'nullable|string|max:255',
            'settings.sending.company_address' => 'nullable|string|max:255',
            'settings.sending.company_city' => 'nullable|string|max:255',
            'settings.sending.company_zip' => 'nullable|string|max:20',
            'settings.sending.company_country' => 'nullable|string|max:255',
            'settings.sending.headers' => 'nullable|array',
            'settings.sending.headers.list_unsubscribe' => 'nullable|string',
            'settings.sending.headers.list_unsubscribe_post' => 'nullable|string',

            // Pages (Redirects)
            'settings.pages' => 'nullable|array',
            'settings.pages.*.type' => 'nullable|string',
            'settings.pages.*.url' => 'nullable|string',
            'settings.pages.*.external_page_id' => 'nullable|integer',

            // Advanced
            'settings.advanced.facebook_integration' => 'nullable|string',
            'settings.advanced.queue_days' => 'nullable|array', // e.g., ['Mon', 'Fri']
            'settings.advanced.bounce_analysis' => 'boolean',
            'settings.advanced.bounce_scope' => 'nullable|in:list,global',
            'settings.advanced.soft_bounce_threshold' => 'nullable|integer|min:1|max:10',

            // CRON tab (stored in contact_list_cron_settings, not in the settings JSON)
            ...ListCronSettingsForm::rules(),

            // Integration
            'webhook_url' => 'nullable|url|max:500',
            'webhook_events' => 'nullable|array',
            'webhook_events.*' => 'string|in:' . implode(',', ContactList::acceptedWebhookEvents()),

            // Co-registration / Advanced limits
            // Signups are copied to the parent list: only a list this user can reach
            'parent_list_id' => ['nullable', 'integer', auth()->user()->accessibleListRule($mailingList->parent_list_id)],
            'sync_settings' => 'nullable|array',
            'sync_settings.sync_on_subscribe' => 'boolean',
            'sync_settings.sync_on_unsubscribe' => 'boolean',
            'max_subscribers' => 'nullable|integer|min:0',
            'signups_blocked' => 'boolean',
            'required_fields' => 'nullable|array',

            // Resubscription behavior
            'resubscription_behavior' => 'nullable|in:reset_date,keep_original_date',

            // Direct provider assignments
            'default_sms_provider_id' => [
                'nullable',
                \Illuminate\Validation\Rule::exists('sms_providers', 'id')->where('user_id', $scopeUser->id),
            ],
        ]);

        // Assign default_mailbox_id from settings if present ("none" clears it)
        if (is_array($validated['settings']['sending'] ?? null)
            && array_key_exists('mailbox_id', $validated['settings']['sending'])) {
            $validated['default_mailbox_id'] = $validated['settings']['sending']['mailbox_id'] ?: null;
        }

        // The broadcast mailbox sends the list's campaigns when the default one cannot (Gmail)
        if (is_array($validated['settings']['sending'] ?? null)
            && array_key_exists('broadcast_mailbox_id', $validated['settings']['sending'])) {
            $validated['broadcast_mailbox_id'] = $validated['settings']['sending']['broadcast_mailbox_id'] ?: null;
        }

        // Assign default_sms_provider_id from settings if present
        if (isset($validated['settings']['sending']['sms_provider_id'])) {
            $validated['default_sms_provider_id'] = $validated['settings']['sending']['sms_provider_id'];
        }

        // The CRON tab is persisted to contact_list_cron_settings (read by the
        // dispatcher); it is not kept as a copy in the list's settings JSON.
        if (is_array($validated['settings'] ?? null) && array_key_exists('cron', $validated['settings'])) {
            $cron = $validated['settings']['cron'];
            unset($validated['settings']['cron']);

            if (is_array($cron)) {
                app(ListCronSettingsForm::class)->save($mailingList->id, $cron);
            }
        }

        $mailingList->update($validated);

        if (isset($validated['tags'])) {
            $mailingList->tags()->sync($validated['tags']);
        }

        return redirect()->route('mailing-lists.index')
            ->with('success', __('mailing_lists.flash.updated'));
    }

    public function destroy(Request $request, ContactList $mailingList)
    {
        // Only owner can delete list
        if ($mailingList->user_id !== auth()->id()) {
            abort(403, __('mailing_lists.flash.owner_only_delete'));
        }

        $subscribersCount = $mailingList->subscribers()->wherePivot('status', 'active')->count();

        if ($subscribersCount > 0) {
            if ($request->filled('transfer_to_id')) {
                // Validate target list - must also be editable/owned by user
                // Using accessibleLists to allow transfer to any list they have access to might be risky if they don't own it.
                // Safest to restrict to lists they own.
                $targetList = auth()->user()->contactLists()->findOrFail($request->transfer_to_id);

                if ($targetList->id === $mailingList->id) {
                    return back()->withErrors(['transfer_to_id' => __('mailing_lists.flash.transfer_same_list')]);
                }

                // Transfer subscribers to target list (many-to-many: detach from source,
                // then add to target). addToList() handles subscribers already present
                // on the target list and fires SubscriberSignedUp so the target
                // list's autoresponder sequences start.
                //
                // Only active members are transferred. Unsubscribed, bounced and
                // unconfirmed memberships stay with the deleted list (it is soft-deleted,
                // so their opt-out history and bounce records are kept) and are not
                // signed up to the target list in their place.
                $subscribers = $mailingList->subscribers()->wherePivot('status', 'active')->get();
                $mailingList->subscribers()->wherePivot('status', 'active')->detach($subscribers->pluck('id')->toArray());
                foreach ($subscribers as $transferredSubscriber) {
                    $transferredSubscriber->addToList($targetList->id, 'list_transfer', notifyAdmin: false);
                }

            } elseif ($request->boolean('force_delete')) {
                // Delete subscribers
                $mailingList->subscribers()->delete();
            } else {
                return back()->withErrors(['general' => __('mailing_lists.flash.has_subscribers')]);
            }
        }

        $mailingList->delete();

        return redirect()->route('mailing-lists.index')
            ->with('success', __('mailing_lists.flash.deleted'));
    }

    /**
     * Generate a new API key for the list
     */
    public function generateApiKey(ContactList $mailingList)
    {
        if (!auth()->user()->canEditList($mailingList)) {
            abort(403, __('mailing_lists.flash.no_edit_permission'));
        }

        $newKey = $mailingList->generateApiKey();

        return back()->with('success', __('mailing_lists.flash.api_key_generated'));
    }

    /**
     * Test webhook configuration
     */
    public function testWebhook(ContactList $mailingList)
    {
        if (!auth()->user()->canEditList($mailingList)) {
            abort(403, __('mailing_lists.flash.no_edit_permission'));
        }

        if (empty($mailingList->webhook_url)) {
            return back()->with('error', 'Nie skonfigurowano URL webhooka.');
        }

        $testData = [
            'email' => 'test@example.com',
            'first_name' => 'Test',
            'last_name' => 'User',
        ];

        // Temporarily enable 'test' event
        $originalEvents = $mailingList->webhook_events;
        $mailingList->webhook_events = ['test'];

        $success = $mailingList->triggerWebhook('test', $testData);

        // Restore original events
        $mailingList->webhook_events = $originalEvents;

        if ($success) {
            return back()->with('success', __('mailing_lists.flash.webhook_test_sent'));
        } else {
            return back()->with('error', __('mailing_lists.flash.webhook_test_failed'));
        }
    }

    /**
     * Copy a mailing list with its settings, system messages, and system pages.
     */
    public function copy(Request $request, ContactList $mailing_list)
    {
        // Authorization check
        if (!auth()->user()->canEditList($mailing_list)) {
            abort(403, __('mailing_lists.flash.no_copy_permission'));
        }

        // Validate request
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'is_public' => 'required|boolean',
            'copy_subscribers' => 'required|boolean',
            'copy_system_messages' => 'required|boolean',
            'copy_system_pages' => 'required|boolean',
        ]);

        // Create new list with copied settings
        $newList = auth()->user()->contactLists()->create([
            'name' => $validated['name'],
            'type' => 'email',
            'description' => $mailing_list->description,
            'contact_list_group_id' => $mailing_list->contact_list_group_id,
            'default_mailbox_id' => $mailing_list->default_mailbox_id,
            'is_public' => $validated['is_public'],
            'timezone' => $mailing_list->timezone,
            'settings' => $mailing_list->settings,
            'parent_list_id' => $mailing_list->parent_list_id,
            'sync_settings' => $mailing_list->sync_settings,
            'max_subscribers' => $mailing_list->max_subscribers,
            'signups_blocked' => false, // New list should be open for signups
            'required_fields' => $mailing_list->required_fields,
            'resubscription_behavior' => $mailing_list->resubscription_behavior,
            'reset_autoresponders_on_resubscription' => $mailing_list->reset_autoresponders_on_resubscription,
        ]);

        // Copy tags
        if ($mailing_list->tags->isNotEmpty()) {
            $newList->tags()->sync($mailing_list->tags->pluck('id'));
        }

        // Copy subscribers if requested
        if ($validated['copy_subscribers']) {
            $subscribers = $mailing_list->subscribers()->get();
            foreach ($subscribers as $subscriber) {
                $newList->subscribers()->attach($subscriber->id, [
                    'status' => $subscriber->pivot->status,
                    'source' => 'copy',
                    'subscribed_at' => $subscriber->pivot->subscribed_at,
                    'unsubscribed_at' => $subscriber->pivot->unsubscribed_at,
                    'soft_bounce_count' => $subscriber->pivot->soft_bounce_count,
                ]);
            }
        }

        // Copy system messages if requested
        if ($validated['copy_system_messages']) {
            $systemEmails = \App\Models\SystemEmail::where('contact_list_id', $mailing_list->id)->get();
            foreach ($systemEmails as $email) {
                \App\Models\SystemEmail::create([
                    'slug' => $email->slug,
                    'contact_list_id' => $newList->id,
                    'name' => $email->name,
                    'subject' => $email->subject,
                    'content' => $email->content,
                    'is_active' => $email->is_active,
                ]);
            }
        }

        // Copy system pages if requested
        if ($validated['copy_system_pages']) {
            $systemPages = \App\Models\SystemPage::where('contact_list_id', $mailing_list->id)->get();
            foreach ($systemPages as $page) {
                \App\Models\SystemPage::create([
                    'slug' => $page->slug,
                    'contact_list_id' => $newList->id,
                    'name' => $page->name,
                    'title' => $page->title,
                    'content' => $page->content,
                    'access' => $page->access,
                ]);
            }
        }

        // Copy CRON settings if they exist
        ListCronSettingsForm::copy($mailing_list->id, $newList->id);

        return redirect()->route('mailing-lists.index')
            ->with('success', __('mailing_lists.flash.copy_success'));
    }

}
