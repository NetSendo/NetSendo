<?php

namespace App\Http\Controllers;

use App\Helpers\DateHelper;
use Illuminate\Http\Request;
use App\Models\ContactList;
use App\Services\Lists\ListCronSettingsForm;
use Inertia\Inertia;

class SmsListController extends Controller
{
    public function index(Request $request)
    {
        $query = auth()->user()->accessibleLists()
            ->sms() // Scope to SMS lists
            ->with(['group', 'tags'])
            ->withCount(['subscribers' => function ($query) {
                $query->where('contact_list_subscriber.status', 'active');
            }]);

        // Sorting
        $sortCol = $request->input('sort_col', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');

        if (in_array($sortCol, ['name', 'created_at', 'id', 'subscribers_count'])) {
            $query->orderBy($sortCol, $sortDir === 'asc' ? 'asc' : 'desc');
        } else {
            $query->latest();
        }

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

        // Use admin scope for groups/tags to support team members
        $scopeUser = auth()->user()->getAdminUser();

        return Inertia::render('SmsList/Index', [
            'lists' => $query->latest()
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
        ]);
    }

    public function create()
    {
        $scopeUser = auth()->user()->getAdminUser();

        return Inertia::render('SmsList/Create', [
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
        ]);
    }

    public function store(Request $request)
    {
        $accountIds = [auth()->id(), auth()->user()->getAdminUser()->id];

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            // The group and the tags offered by the form: the account's own
            'contact_list_group_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('contact_list_groups', 'id')->whereIn('user_id', $accountIds)],
            'tags' => 'nullable|array',
            'tags.*' => ['integer', \Illuminate\Validation\Rule::exists('tags', 'id')->where('user_id', auth()->user()->getAdminUser()->id)],
            'is_public' => 'boolean',
        ]);

        // Force type to 'sms'
        $validated['type'] = 'sms';

        $list = auth()->user()->contactLists()->create($validated);

        if (isset($validated['tags'])) {
            $list->tags()->sync($validated['tags']);
        }

        return redirect()->route('sms-lists.index')
            ->with('success', 'Lista SMS została utworzona.');
    }

    public function edit(ContactList $smsList)
    {
        if (!auth()->user()->canEditList($smsList)) {
            abort(403, 'Brak uprawnień do edycji tej listy.');
        }

        if ($smsList->type !== 'sms') {
            abort(404, 'Lista nie jest listą SMS.');
        }

        // Get other SMS lists for co-registration (exclude current list)
        $otherLists = auth()->user()->contactLists()
            ->sms()
            ->where('id', '!=', $smsList->id)
            ->get(['id', 'name']);

        $scopeUser = auth()->user()->getAdminUser();

        return Inertia::render('SmsList/Edit', [
            'list' => [
                'id' => $smsList->id,
                'name' => $smsList->name,
                'description' => $smsList->description,
                'contact_list_group_id' => $smsList->contact_list_group_id,
                'is_public' => $smsList->is_public,
                'tags' => $smsList->tags->pluck('id'),
                'settings' => $smsList->settings ?? [],
                // Per-list sending schedule from contact_list_cron_settings (what the dispatcher reads)
                'cron_settings' => app(ListCronSettingsForm::class)->forPage($smsList->id),
                // Integration settings
                'api_key' => $smsList->api_key,
                'webhook_url' => $smsList->webhook_url,
                'webhook_events' => $smsList->webhook_events ?? [],
                // Advanced settings
                'parent_list_id' => $smsList->parent_list_id,
                'sync_settings' => $smsList->sync_settings ?? [],
                'max_subscribers' => $smsList->max_subscribers ?? 0,
                'signups_blocked' => $smsList->signups_blocked ?? false,
            ],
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
            'otherLists' => $otherLists,
            'globalCronSettings' => \App\Models\CronSetting::getGlobalSchedule(),
        ]);
    }

    public function update(Request $request, ContactList $smsList)
    {
        if (!auth()->user()->canEditList($smsList)) {
            abort(403, 'Brak uprawnień do edycji tej listy.');
        }

        if ($smsList->type !== 'sms') {
            abort(404, 'Lista nie jest listą SMS.');
        }

        $accountIds = [auth()->id(), auth()->user()->getAdminUser()->id];

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            // The group and the tags offered by the form: the account's own
            'contact_list_group_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('contact_list_groups', 'id')->whereIn('user_id', $accountIds)],
            'tags' => 'nullable|array',
            'tags.*' => ['integer', \Illuminate\Validation\Rule::exists('tags', 'id')->where('user_id', auth()->user()->getAdminUser()->id)],
            'is_public' => 'boolean',

            // Settings
            'settings' => 'nullable|array',
            // CRON tab (stored in contact_list_cron_settings, not in the settings JSON)
            ...ListCronSettingsForm::rules(),

            // Integration
            'webhook_url' => 'nullable|url|max:500',
            'webhook_events' => 'nullable|array',
            'webhook_events.*' => 'string|in:subscribe,unsubscribe,update',

            // Advanced
            'parent_list_id' => ['nullable', 'integer', auth()->user()->accessibleListRule($smsList->parent_list_id)],
            'sync_settings' => 'nullable|array',
            'sync_settings.sync_on_subscribe' => 'boolean',
            'sync_settings.sync_on_unsubscribe' => 'boolean',
            'max_subscribers' => 'nullable|integer|min:0',
            'signups_blocked' => 'boolean',
        ]);

        // The CRON tab is persisted to contact_list_cron_settings (read by the
        // dispatcher); it is not kept as a copy in the list's settings JSON.
        if (is_array($validated['settings'] ?? null) && array_key_exists('cron', $validated['settings'])) {
            $cron = $validated['settings']['cron'];
            unset($validated['settings']['cron']);

            if (is_array($cron)) {
                app(ListCronSettingsForm::class)->save($smsList->id, $cron);
            }
        }

        $smsList->update($validated);

        if (isset($validated['tags'])) {
            $smsList->tags()->sync($validated['tags']);
        }

        return redirect()->route('sms-lists.index')
            ->with('success', 'Lista SMS została zaktualizowana.');
    }

    public function destroy(Request $request, ContactList $smsList)
    {
        // Only owner can delete list
        if ($smsList->user_id !== auth()->id()) {
            abort(403, 'Tylko właściciel listy może ją usunąć.');
        }

        if ($smsList->type !== 'sms') {
            abort(404, 'Lista nie jest listą SMS.');
        }

        $subscribersCount = $smsList->subscribers()->wherePivot('status', 'active')->count();

        if ($subscribersCount > 0) {
            if ($request->filled('transfer_to_id')) {
                $targetList = auth()->user()->contactLists()->sms()->findOrFail($request->transfer_to_id);

                if ($targetList->id === $smsList->id) {
                    return back()->withErrors(['transfer_to_id' => 'Nie można przenieść subskrybentów do tej samej listy.']);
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
                $subscribers = $smsList->subscribers()->wherePivot('status', 'active')->get();
                $smsList->subscribers()->wherePivot('status', 'active')->detach($subscribers->pluck('id')->toArray());
                foreach ($subscribers as $transferredSubscriber) {
                    $transferredSubscriber->addToList($targetList->id, 'list_transfer', notifyAdmin: false);
                }

            } elseif ($request->boolean('force_delete')) {
                $smsList->subscribers()->delete();
            } else {
                return back()->withErrors(['general' => 'Ta lista zawiera subskrybentów.']);
            }
        }

        $smsList->delete();

        return redirect()->route('sms-lists.index')
            ->with('success', 'Lista SMS została usunięta.');
    }

    /**
     * Generate a new API key for the SMS list
     */
    public function generateApiKey(ContactList $smsList)
    {
        if (!auth()->user()->canEditList($smsList)) {
            abort(403, 'Brak uprawnień do edycji tej listy.');
        }

        if ($smsList->type !== 'sms') {
            abort(404, 'Lista nie jest listą SMS.');
        }

        $smsList->generateApiKey();

        return back()->with('success', 'Nowy klucz API został wygenerowany.');
    }

    /**
     * Test webhook configuration
     */
    public function testWebhook(ContactList $smsList)
    {
        if (!auth()->user()->canEditList($smsList)) {
            abort(403, 'Brak uprawnień do edycji tej listy.');
        }

        if ($smsList->type !== 'sms') {
            abort(404, 'Lista nie jest listą SMS.');
        }

        if (empty($smsList->webhook_url)) {
            return back()->with('error', 'Nie skonfigurowano URL webhooka.');
        }

        $testData = [
            'phone' => '+48123456789',
            'first_name' => 'Test',
            'last_name' => 'User',
        ];

        // Temporarily enable 'test' event
        $originalEvents = $smsList->webhook_events;
        $smsList->webhook_events = ['test'];

        $success = $smsList->triggerWebhook('test', $testData);

        // Restore original events
        $smsList->webhook_events = $originalEvents;

        if ($success) {
            return back()->with('success', 'Testowy webhook został wysłany pomyślnie!');
        } else {
            return back()->with('error', 'Nie udało się wysłać testowego webhooka. Sprawdź URL i logi.');
        }
    }

    /**
     * Copy an SMS list with its settings.
     */
    public function copy(Request $request, ContactList $sms_list)
    {
        // Authorization check
        if (!auth()->user()->canEditList($sms_list)) {
            abort(403, 'Brak uprawnień do kopiowania tej listy.');
        }

        if ($sms_list->type !== 'sms') {
            abort(404, 'Lista nie jest listą SMS.');
        }

        // Validate request
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'is_public' => 'required|boolean',
            'copy_subscribers' => 'required|boolean',
        ]);

        // Create new list with copied settings
        $newList = auth()->user()->contactLists()->create([
            'name' => $validated['name'],
            'type' => 'sms',
            'description' => $sms_list->description,
            'contact_list_group_id' => $sms_list->contact_list_group_id,
            'default_sms_provider_id' => $sms_list->default_sms_provider_id,
            'is_public' => $validated['is_public'],
            'timezone' => $sms_list->timezone,
            'settings' => $sms_list->settings,
            'parent_list_id' => $sms_list->parent_list_id,
            'sync_settings' => $sms_list->sync_settings,
            'max_subscribers' => $sms_list->max_subscribers,
            'signups_blocked' => false, // New list should be open for signups
            'required_fields' => $sms_list->required_fields,
        ]);

        // Copy tags
        if ($sms_list->tags->isNotEmpty()) {
            $newList->tags()->sync($sms_list->tags->pluck('id'));
        }

        // Copy subscribers if requested
        if ($validated['copy_subscribers']) {
            $subscribers = $sms_list->subscribers()->get();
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

        // Copy CRON settings if they exist
        ListCronSettingsForm::copy($sms_list->id, $newList->id);

        return redirect()->route('sms-lists.index')
            ->with('success', __('sms_lists.copy_success'));
    }
}
