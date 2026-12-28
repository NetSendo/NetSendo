<?php

namespace App\Http\Controllers;

use App\Services\Erasure\AddressMatcher;
use App\Events\SubscriberSignedUp;
use App\Http\Controllers\Concerns\SpeaksSubscriberLanguage;
use App\Models\ContactList;
use App\Models\ErasureRequest;
use App\Models\Subscriber;
use App\Models\SystemEmail;
use App\Models\SystemPage;
use App\Models\User;
use App\Services\ErasureRequestService;
use App\Services\PlaceholderService;
use App\Services\SystemEmailService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * The public preferences page (/preferences/{subscriber}, signed), where
 * [[unsubscribe]] of a message to several lists and [[manage]] lead.
 *
 * - It lists the public lists the subscriber is on or has left; lists they
 *   never joined are not offered. Mail scanners open the links of incoming
 *   mail, tick every box of a form and follow the confirmation link they get:
 *   on 2026-11-10 that subscribed three people to all 40 lists of an account.
 * - Unticking a list unsubscribes from it at once.
 * - Ticking a list the subscriber left asks for a confirmation from the
 *   inbox, applied with a button on the page the link opens, never by
 *   opening the link alone.
 * - "Unsubscribe me from everything" sends the RFC 8058 one-click request to
 *   the account-wide unsubscribe URL (UnsubscribeController::globalOneClick).
 * - "Delete all my data" registers an erasure request and emails a link. The
 *   link opens a page; the button on it erases, opening the link does not.
 */
class SubscriberPreferencesController extends Controller
{
    use SpeaksSubscriberLanguage;

    public function __construct(
        protected PlaceholderService $placeholderService,
        protected SystemEmailService $systemEmailService,
        protected ErasureRequestService $erasureRequests
    ) {}

    /**
     * Show the preferences page. Requires a signed URL.
     */
    public function show(Request $request, Subscriber $subscriber)
    {
        if (!$request->hasValidSignature()) {
            return $this->renderSystemPage('unsubscribe_error', $subscriber, null);
        }

        $userId = $this->getSubscriberUserId($subscriber);

        if (!$userId) {
            return $this->renderSystemPage('unsubscribe_error', $subscriber, null);
        }

        $this->useSubscriberLocale($subscriber);

        $lists = $this->manageableLists($subscriber, $userId);

        return view('public.preferences', [
            'subscriber' => $subscriber,
            'lists' => $lists,
            'subscribedListIds' => $lists->filter(fn ($list) => $this->isActive($list))->pluck('id')->all(),
            'signedUrl' => $request->fullUrl(),
            'unsubscribeAllUrl' => $this->placeholderService->generateGlobalUnsubscribeLink($subscriber),
            'activeListCount' => $subscriber->contactLists()->wherePivot('status', Subscriber::STATUS_ACTIVE)->count(),
            'availableLanguages' => config('netsendo.languages'),
            'currentLanguage' => $subscriber->language,
        ]);
    }

    /**
     * Save the page: unticked lists are left at once, ticked lists the
     * subscriber had left are rejoined after a confirmation email.
     */
    public function update(Request $request, Subscriber $subscriber)
    {
        $this->useSubscriberLocale($subscriber);

        if (!$this->cameFromOwnPage($request, $subscriber)) {
            return back()->withErrors(['error' => __('preferences.invalid_link')]);
        }

        $validated = $request->validate([
            'lists' => 'nullable|array',
            'lists.*' => 'integer',
            'language' => 'nullable|string|max:5',
        ]);

        // Update subscriber language preference immediately (no confirmation needed)
        if (array_key_exists('language', $validated)) {
            $subscriber->update(['language' => $validated['language']]);
            $this->useSubscriberLocale($subscriber);
        }

        $userId = $this->getSubscriberUserId($subscriber);

        if (!$userId) {
            return $this->renderSystemPage('unsubscribe_error', $subscriber, null);
        }

        $selected = array_map('intval', $validated['lists'] ?? []);
        $lists = $this->manageableLists($subscriber, $userId);

        $leave = $lists->filter(fn ($list) => $this->isActive($list) && !in_array($list->id, $selected, true));
        $rejoin = $lists->filter(fn ($list) => !$this->isActive($list) && in_array($list->id, $selected, true));

        // Leaving takes nothing more than this page: the link was sent to this address
        foreach ($leave as $list) {
            $subscriber->unsubscribeFromList($list->id, 'preferences');
        }

        Log::info('Subscriber preferences saved', [
            'subscriber_id' => $subscriber->id,
            'left_list_ids' => $leave->pluck('id')->values()->all(),
            'rejoin_requested_list_ids' => $rejoin->pluck('id')->values()->all(),
            'ignored_list_ids' => array_values(array_diff($selected, $lists->pluck('id')->all())),
        ]);

        if ($rejoin->isEmpty()) {
            return $this->renderSystemPage('preference_update_success', $subscriber, null);
        }

        $confirmUrl = URL::signedRoute('subscriber.preferences.confirm', [
            'subscriber' => $subscriber->id,
            'changes' => base64_encode(json_encode([
                'rejoin' => $rejoin->pluck('id')->values()->all(),
                'requested_at' => now()->toISOString(),
            ])),
        ], now()->addHours(24));

        $this->sendConfirmationEmail($subscriber, $confirmUrl);

        return $this->renderSystemPage('preference_confirm_sent', $subscriber, null, [
            'message' => __('preferences.confirm_sent'),
        ]);
    }

    /**
     * The link of the confirmation email: shows what will change and a button.
     * Opening the link changes nothing — scanners that fetch every link of an
     * email must not rejoin anybody.
     */
    public function confirm(Request $request, Subscriber $subscriber)
    {
        $plan = $this->confirmationPlan($request, $subscriber);

        if (!$plan) {
            return $this->renderSystemPage('unsubscribe_error', $subscriber, null);
        }

        if ($plan['rejoin']->isEmpty() && $plan['leave']->isEmpty()) {
            return $this->renderSystemPage('preference_update_success', $subscriber, null);
        }

        $this->useSubscriberLocale($subscriber);

        return view('public.preferences-confirm', [
            'subscriber' => $subscriber,
            'rejoin' => $plan['rejoin'],
            'leave' => $plan['leave'],
            // The raw query string: the signature covers the parameters in their original order
            'action' => $request->url() . '?' . $request->server->get('QUERY_STRING'),
        ]);
    }

    /**
     * The button of the confirmation page: applies the changes.
     */
    public function applyConfirmed(Request $request, Subscriber $subscriber)
    {
        $plan = $this->confirmationPlan($request, $subscriber);

        if (!$plan) {
            return $this->renderSystemPage('unsubscribe_error', $subscriber, null);
        }

        foreach ($plan['leave'] as $list) {
            $subscriber->unsubscribeFromList($list->id, 'preferences');
        }

        foreach ($plan['rejoin'] as $list) {
            $subscriber->contactLists()->updateExistingPivot($list->id, [
                'status' => Subscriber::STATUS_ACTIVE,
                'subscribed_at' => now(),
                'resubscribed_at' => now(),
                'unsubscribed_at' => null,
            ]);

            event(new SubscriberSignedUp($subscriber, $list, null, 'preferences_reactivation'));
        }

        Log::info('Subscriber preferences confirmed', [
            'subscriber_id' => $subscriber->id,
            'rejoined_list_ids' => $plan['rejoin']->pluck('id')->all(),
            'left_list_ids' => $plan['leave']->pluck('id')->all(),
        ]);

        return $this->renderSystemPage('preference_update_success', $subscriber, null);
    }

    /**
     * Whether signed_url is the signed link of this subscriber's preferences page. A valid
     * signature alone proves nothing: everybody who gets mail has a signed link of their own.
     * The path of the whole address is compared, so an installation in a subdirectory works too.
     */
    private function cameFromOwnPage(Request $request, Subscriber $subscriber): bool
    {
        $link = $request->input('signed_url');

        return is_string($link)
            && URL::hasValidSignature(request()->create($link))
            && parse_url($link, PHP_URL_PATH) === parse_url(route('subscriber.preferences', $subscriber), PHP_URL_PATH);
    }

    /**
     * What a signed confirmation link asks for, limited to the lists the
     * subscriber can change on the page: ['rejoin' => lists, 'leave' => lists],
     * or null for an invalid link.
     */
    protected function confirmationPlan(Request $request, Subscriber $subscriber): ?array
    {
        if (!$request->hasValidSignature()) {
            return null;
        }

        $changes = json_decode((string) base64_decode((string) $request->query('changes'), true), true);
        $userId = $this->getSubscriberUserId($subscriber);

        if (!is_array($changes) || !$userId) {
            return null;
        }

        $lists = $this->manageableLists($subscriber, $userId);

        if (isset($changes['rejoin']) && is_array($changes['rejoin'])) {
            $ids = array_map('intval', $changes['rejoin']);

            return [
                'rejoin' => $lists->filter(fn ($list) => !$this->isActive($list) && in_array($list->id, $ids, true))->values(),
                'leave' => collect(),
            ];
        }

        // Links emailed before 2.9.0 carry the whole selection of the page: lists
        // left out are left, ticked lists the subscriber had left are rejoined, and
        // lists they never joined are not joined.
        if (isset($changes['selected_lists']) && is_array($changes['selected_lists'])) {
            $ids = array_map('intval', $changes['selected_lists']);

            return [
                'rejoin' => $lists->filter(fn ($list) => !$this->isActive($list) && in_array($list->id, $ids, true))->values(),
                'leave' => $lists->filter(fn ($list) => $this->isActive($list) && !in_array($list->id, $ids, true))->values(),
            ];
        }

        return null;
    }

    /**
     * The lists a subscriber can change on the page: public email lists of
     * their account they are on or have left (bounced and unconfirmed
     * memberships are not theirs to change here).
     */
    protected function manageableLists(Subscriber $subscriber, int $userId): Collection
    {
        return $subscriber->contactLists()
            ->where('contact_lists.user_id', $userId)
            ->where('contact_lists.is_public', true)
            ->where('contact_lists.type', 'email')
            ->wherePivotIn('status', [Subscriber::STATUS_ACTIVE, Subscriber::STATUS_UNSUBSCRIBED])
            ->orderBy('contact_lists.name')
            ->get();
    }

    protected function isActive(ContactList $list): bool
    {
        return $list->pivot?->status === Subscriber::STATUS_ACTIVE;
    }

    /**
     * Get the user ID that owns this subscriber (from any of their lists).
     */
    protected function getSubscriberUserId(Subscriber $subscriber): ?int
    {
        return $subscriber->user_id ?? $subscriber->contactLists()->first()?->user_id;
    }

    /**
     * Send the email that confirms rejoining lists.
     */
    protected function sendConfirmationEmail(Subscriber $subscriber, string $confirmUrl): void
    {
        // Get first list to find user context
        $list = $subscriber->contactLists()->first();

        if (!$list) {
            Log::warning('Cannot send preference confirmation - no list found', [
                'subscriber_id' => $subscriber->id,
            ]);
            return;
        }

        // Use system email template
        $systemEmail = SystemEmail::getBySlug('preference_confirm', $list->id);

        if (!$systemEmail || !$systemEmail->is_active) {
            $subject = __('preferences.email.subject');
            $content = '<h2>' . e(__('preferences.email.heading')) . '</h2>'
                . '<p>' . e(__('preferences.email.body')) . '</p>'
                . '<p><a href="[[confirm-link]]">' . e(__('preferences.email.link')) . '</a></p>'
                . '<p>' . e(__('preferences.email.ignore')) . '</p>';
        } else {
            $subject = $systemEmail->subject;
            $content = $systemEmail->content;
        }

        // Replace placeholders
        $subject = $this->placeholderService->replacePlaceholders($subject, $subscriber);
        $content = $this->placeholderService->replacePlaceholders($content, $subscriber);
        $content = str_replace('[[confirm-link]]', $confirmUrl, $content);

        // Send the email
        $this->systemEmailService->sendToSubscriber($subscriber, $list, $subject, $content);
    }

    /**
     * Render a system page with placeholder replacement.
     */
    protected function renderSystemPage(string $slug, ?Subscriber $subscriber, ?ContactList $list, array $extraPlaceholders = [])
    {
        $listId = $list?->id;
        $systemPage = SystemPage::getBySlug($slug, $listId);

        if (!$systemPage) {
            $systemPage = SystemPage::getBySlug($slug, null);
        }

        // Fallback pages for new slugs
        if (!$systemPage) {
            $fallbackContent = match($slug) {
                'preference_confirm_sent' => '<h1>Check Your Email</h1><p>We have sent you a confirmation email. Please click the link in the email to apply your changes.</p>',
                'preference_update_success' => '<h1>Preferences Updated</h1><p>Your subscription preferences have been successfully updated.</p>',
                'deletion_confirm_sent' => $this->deletionPageHtml('sent_title', 'sent_text'),
                'deletion_success' => $this->deletionPageHtml('done_title', 'done_text', 'kept'),
                default => '<h1>Page not found</h1>',
            };
            $title = match($slug) {
                'preference_confirm_sent' => 'Confirmation Email Sent',
                'preference_update_success' => 'Preferences Updated',
                'deletion_confirm_sent' => __('preferences.delete_page.sent_title'),
                'deletion_success' => __('preferences.delete_page.done_title'),
                default => 'NetSendo',
            };
        } else {
            $title = $systemPage->title ?? 'NetSendo';
            $fallbackContent = $systemPage->content ?? '<h1>Page not found</h1>';
        }

        $content = $systemPage?->content ?? $fallbackContent;

        // Replace placeholders (only if subscriber exists)
        if ($subscriber) {
            $title = $this->placeholderService->replacePlaceholders($title, $subscriber);
            $content = $this->placeholderService->replacePlaceholders($content, $subscriber);
        }

        if ($list) {
            $content = str_replace('[[list-name]]', $list->name, $content);
            $title = str_replace('[[list-name]]', $list->name, $title);
        }

        // Extra placeholders. The content is HTML; the view escapes the title itself
        foreach ($extraPlaceholders as $key => $value) {
            $content = str_replace("[[{$key}]]", e($value), $content);
            $title = str_replace("[[{$key}]]", $value, $title);
        }

        // Determine icon based on slug
        $icon = match (true) {
            str_contains($slug, 'success') => 'success',
            str_contains($slug, 'error') => 'error',
            str_contains($slug, 'confirm') || str_contains($slug, 'sent') => 'info',
            default => 'info',
        };

        return view('forms.system-page', [
            'title' => $title,
            'content' => $content,
            'icon' => $icon,
            'systemPage' => $systemPage,
        ]);
    }

    /** A built-in page about the deletion: a heading and paragraphs, by the names of their texts */
    private function deletionPageHtml(string $heading, string ...$paragraphs): string
    {
        $html = '<h1>' . e(__("preferences.delete_page.{$heading}")) . '</h1>';

        foreach ($paragraphs as $paragraph) {
            $html .= '<p>' . e(__("preferences.delete_page.{$paragraph}")) . '</p>';
        }

        return $html;
    }

    /**
     * Request data deletion (GDPR Right to be Forgotten).
     * Registers the request and sends the confirmation email; nothing is deleted yet.
     */
    public function requestDeletion(Request $request, Subscriber $subscriber)
    {
        $this->useSubscriberLocale($subscriber);

        if (!$this->cameFromOwnPage($request, $subscriber)) {
            return back()->withErrors(['error' => __('preferences.invalid_link')]);
        }

        try {
            // Before the email: the account owner has to see the request even when sending fails
            $erasureRequest = $this->erasureRequests->recordRequest($subscriber);

            // Generate deletion confirmation link (valid for 24 hours)
            $confirmUrl = URL::signedRoute('subscriber.data.delete.confirm', [
                'subscriber' => $subscriber->id,
                'request' => $erasureRequest->id,
            ], now()->addHours(24));

            $sent = $this->sendDeletionConfirmationEmail($subscriber, $confirmUrl);

            if (!$sent) {
                $this->erasureRequests->confirmationNotSent($erasureRequest);
            }
        } catch (\Throwable $e) {
            // Caught here because a database error names the address, and the exception log would keep it
            Log::error('GDPR deletion request failed', [
                'subscriber_id' => $subscriber->id,
                'error' => AddressMatcher::withoutAddress($e, (string) $subscriber->email),
            ]);

            return $this->renderSystemPage('unsubscribe_error', $subscriber, null);
        }

        Log::info('GDPR deletion request initiated', [
            'erasure_request_id' => $erasureRequest->id,
            'confirmation_sent' => $sent,
        ]);

        return $sent
            ? $this->renderSystemPage('deletion_confirm_sent', $subscriber, null)
            : $this->renderDeletionRegistered();
    }

    /**
     * The request is recorded, but there is no email to confirm it with. A page of
     * its own: a customised "check your inbox" page would send the person looking
     * for an email that never comes.
     */
    private function renderDeletionRegistered()
    {
        return view('forms.system-page', [
            'title' => __('preferences.delete_page.registered_title'),
            'content' => $this->deletionPageHtml('registered_title', 'registered_text'),
            'icon' => 'info',
        ]);
    }

    /**
     * The link of the deletion email: a page with a button. Opening the link
     * erases nothing — scanners that fetch every link of an email must not
     * delete anybody.
     */
    public function confirmDeletion(Request $request, int $subscriber)
    {
        // Not bound to the model: the person can be in the trash or already erased
        $person = Subscriber::withTrashed()->find($subscriber);

        if (!$this->isDeletionLink($request, $person)) {
            return $this->renderBadDeletionLink($request, $person);
        }

        if ($person) {
            $this->useSubscriberLocale($person);
        }

        $erasureRequest = $this->requestOfLink($request);

        if ($erasureRequest?->status === ErasureRequest::STATUS_COMPLETED) {
            return $this->renderDeletionSuccess();
        }

        return view('public.data-delete-confirm', [
            'email' => $erasureRequest?->email ?? $person->email,
            // The raw query string: the signature covers the parameters in their original order
            'action' => $request->url() . '?' . $request->server->get('QUERY_STRING'),
        ]);
    }

    /**
     * The button of the deletion page: erases the address the link was sent for
     * in the whole account at once, puts it on the suppression list and closes
     * the request.
     */
    public function applyDeletion(Request $request, int $subscriber)
    {
        $person = Subscriber::withTrashed()->find($subscriber);

        if (!$this->isDeletionLink($request, $person)) {
            return $this->renderBadDeletionLink($request, $person);
        }

        if ($person) {
            $this->useSubscriberLocale($person);
        }

        $erasureRequest = $this->requestOfLink($request);

        if ($erasureRequest?->status === ErasureRequest::STATUS_COMPLETED) {
            return $this->renderDeletionSuccess();
        }

        $email = $erasureRequest?->email ?? $person->email;

        try {
            $erasureRequest = $this->erasureRequests->completeByPerson(
                $erasureRequest ?? $this->erasureRequests->recordRequest($person)
            );
        } catch (\Throwable $e) {
            Log::error('GDPR deletion failed', [
                'error' => AddressMatcher::withoutAddress($e, (string) $email),
            ]);

            return $this->renderSystemPage('unsubscribe_error', $person, null);
        }

        Log::info('GDPR deletion completed', [
            'erasure_request_id' => $erasureRequest->id,
        ]);

        return $this->renderDeletionSuccess($email);
    }

    /**
     * Whether the signed link leads anywhere: to the request it was sent for.
     * Links mailed by a version without the register name no request. They work
     * for 24 hours, as long as the subscriber they name is still there.
     */
    private function isDeletionLink(Request $request, ?Subscriber $person): bool
    {
        return $request->hasValidSignature()
            && ($request->query->has('request') ? $this->requestOfLink($request) : $person) !== null;
    }

    /**
     * A page of its own: the unsubscribe error page talks about lists. Only a genuine link,
     * expired or not, picks its language, or a forged one would tell which people exist:
     * the person's while their row is there, after that the browser's, and without one
     * the account's, which the request named in the link says.
     */
    private function renderBadDeletionLink(Request $request, ?Subscriber $person)
    {
        $genuine = URL::hasCorrectSignature($request);

        if ($genuine && $person) {
            $this->useSubscriberLocale($person);
        } elseif ($genuine && !$request->header('Accept-Language')) {
            $ownerId = $this->requestOfLink($request)?->user_id;
            $locale = $ownerId ? User::whereKey($ownerId)->value('locale') : null;

            if (array_key_exists((string) $locale, config('localization.supported_locales', []))) {
                App::setLocale($locale);
            }
        }

        return view('forms.system-page', [
            'title' => __('preferences.delete_page.bad_link_title'),
            'content' => $this->deletionPageHtml('bad_link_title', 'bad_link_text'),
            'icon' => 'error',
        ]);
    }

    /** The request named in the link. Read it only from a link with a correct signature. */
    private function requestOfLink(Request $request): ?ErasureRequest
    {
        return ErasureRequest::find((int) $request->query('request'));
    }

    /**
     * The address is given only right after the erasure. When the link is opened
     * again it is empty, so that [[email]] on a customised page does not show as it is.
     */
    protected function renderDeletionSuccess(string $email = '')
    {
        return $this->renderSystemPage('deletion_success', null, null, ['email' => $email]);
    }

    /**
     * Send deletion confirmation email.
     *
     * @return bool false when it did not go out: the sending failed, or the account has no list to send from
     */
    protected function sendDeletionConfirmationEmail(Subscriber $subscriber, string $confirmUrl): bool
    {
        try {
            return $this->deliverDeletionConfirmationEmail($subscriber, $confirmUrl);
        } catch (\Throwable $e) {
            Log::error('GDPR deletion confirmation email failed', [
                'subscriber_id' => $subscriber->id,
                'error' => AddressMatcher::withoutAddress($e, (string) $subscriber->email),
            ]);

            return false;
        }
    }

    private function deliverDeletionConfirmationEmail(Subscriber $subscriber, string $confirmUrl): bool
    {
        $list = $subscriber->contactLists()->first();
        // Without a list of their own, any list of the user: it leads to a mailbox
        $sendingList = $list ?? ContactList::where('user_id', $subscriber->user_id)->first();

        if (!$sendingList) {
            return false;
        }

        // Use system email template or fallback
        $systemEmail = SystemEmail::getBySlug('deletion_confirm', $list?->id);

        if (!$systemEmail || !$systemEmail->is_active) {
            $subject = __('preferences.delete_mail.subject');
            $content = '<h2>' . e($subject) . '</h2>'
                . '<p>' . e(__('preferences.delete_mail.intro')) . '</p>'
                . '<p>' . e(__('preferences.delete_mail.how')) . '</p>'
                . '<p><a href="[[confirm-link]]">' . e(__('preferences.delete_mail.button')) . '</a></p>'
                . '<p>' . e(__('preferences.delete_mail.ignore')) . '</p>';
        } else {
            $subject = $systemEmail->subject;
            $content = $systemEmail->content;
        }

        // Replace placeholders
        $subject = $this->placeholderService->replacePlaceholders($subject, $subscriber);
        $content = $this->placeholderService->replacePlaceholders($content, $subscriber);
        $content = str_replace('[[confirm-link]]', $confirmUrl, $content);

        return $this->systemEmailService->sendToSubscriber($subscriber, $sendingList, $subject, $content);
    }
}
