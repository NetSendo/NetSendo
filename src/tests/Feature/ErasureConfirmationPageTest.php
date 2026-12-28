<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\ErasureRequest;
use App\Models\Mailbox;
use App\Models\Notification;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\SystemEmail;
use App\Models\SystemPage;
use App\Models\User;
use App\Services\ErasureRequestService;
use App\Services\Mail\MailProviderInterface;
use App\Services\Mail\MailProviderService;
use App\Services\PlaceholderService;
use App\Services\SubscriberErasureService;
use App\Services\SystemEmailService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Js;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\RecordsSentMail;
use Tests\TestCase;

/**
 * The link of the deletion confirmation email opens a page with one button, and only the
 * button erases: mail scanners fetch every link of an email. Another account holds the same
 * person too, its rows are the older ones, and it is never touched.
 */
class ErasureConfirmationPageTest extends TestCase
{
    use RecordsSentMail;
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private Subscriber $theirs;

    private User $owner;

    private User $member;

    /** The person's row belongs to the team member, the register to the owner */
    private Subscriber $members;

    protected function setUp(): void
    {
        parent::setUp();

        $this->recordSentMail();

        $this->other = User::factory()->create();
        $this->theirs = $this->person($this->other);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->members = $this->person($this->member);
    }

    /** A subscriber on a list of an account that can send mail */
    private function person(User $user): Subscriber
    {
        Mailbox::create([
            'user_id' => $user->id,
            'name' => 'Main',
            'provider' => 'smtp',
            'from_email' => 'news@example.com',
            'from_name' => 'News',
            'is_default' => true,
            'is_active' => true,
            'allowed_types' => ['system'],
            'credentials' => ['host' => 'localhost', 'port' => 1025],
        ]);
        $list = ContactList::create(['user_id' => $user->id, 'name' => 'Newsletter', 'type' => 'email', 'is_public' => true]);

        $subscriber = Subscriber::factory()->create(['user_id' => $user->id, 'email' => self::EMAIL]);
        $subscriber->contactLists()->attach($list->id, ['status' => 'active', 'subscribed_at' => now()]);

        return $subscriber;
    }

    private function askForDeletion(?Subscriber $subscriber = null): TestResponse
    {
        $subscriber ??= $this->members;

        return $this->post(route('subscriber.data.delete', $subscriber), [
            'signed_url' => URL::signedRoute('subscriber.preferences', ['subscriber' => $subscriber->id]),
        ]);
    }

    private function emailedLink(): string
    {
        $mail = end($this->sentMail);
        $this->assertNotFalse($mail, 'A confirmation email was sent');
        $this->assertSame(1, preg_match('#href="([^"]+/data/delete/\d+/confirm[^"]+)"#', $mail['html'], $m));

        return html_entity_decode($m[1]);
    }

    /** Asks for deletion and returns the link from the email */
    private function link(?Subscriber $subscriber = null): string
    {
        $this->askForDeletion($subscriber);

        return $this->emailedLink();
    }

    /** A link mailed by a version that did not keep a register: it names no request */
    private function oldLink(): string
    {
        return URL::signedRoute(
            'subscriber.data.delete.confirm',
            ['subscriber' => $this->members->id],
            now()->addHours(24),
        );
    }

    private function requestOf(User $owner): ErasureRequest
    {
        return ErasureRequest::where('user_id', $owner->id)->sole();
    }

    /** @return array{TestResponse, TestResponse} the answers to opening the link and to the button */
    private function openAndPress(string $link): array
    {
        return [$this->get($link), $this->post($link)];
    }

    private function assertErased(Subscriber $subscriber): void
    {
        $this->assertNull(Subscriber::withTrashed()->find($subscriber->id), 'the person is erased');
    }

    private function assertKept(Subscriber $subscriber): void
    {
        $this->assertNotNull(Subscriber::find($subscriber->id), 'the person is still there');
    }

    /** @param array<int, MessageLogged> $lines */
    private function assertNoAddressIn(array $lines): void
    {
        foreach ($lines as $line) {
            $this->assertStringNotContainsStringIgnoringCase(
                self::EMAIL,
                $line->message.json_encode($line->context, JSON_UNESCAPED_SLASHES),
            );
        }
    }

    /** @return \ArrayObject<int, MessageLogged> every line logged from now on */
    private function recordLog(): \ArrayObject
    {
        $lines = new \ArrayObject;
        Event::listen(MessageLogged::class, fn (MessageLogged $line) => $lines->append($line));

        return $lines;
    }

    private function lineNamed(\ArrayObject $lines, string $message): MessageLogged
    {
        $found = array_filter($lines->getArrayCopy(), fn (MessageLogged $line) => $line->message === $message);
        $this->assertCount(1, $found, "Logged once: {$message}");

        return reset($found);
    }

    // ---- Asking ------------------------------------------------------------------

    public function test_asking_for_deletion_registers_the_request_and_deletes_nothing(): void
    {
        $this->askForDeletion()->assertOk();

        $request = ErasureRequest::sole();
        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame(self::EMAIL, $request->email);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, $request->status);
        $this->assertKept($this->members);
        $this->assertCount(1, $this->sentMail);
        $this->assertSame(self::EMAIL, $this->sentMail[0]['to']);
    }

    /** The person is told the truth, and the owner gets a request to handle */
    private function assertHandedToTheOwner(TestResponse $answer): void
    {
        $answer->assertOk()
            ->assertSee(__('preferences.delete_page.registered_title'))
            ->assertSee(__('preferences.delete_page.registered_text'))
            ->assertDontSee(__('preferences.delete_page.sent_title'))
            ->assertDontSee('Look in your inbox');

        $request = ErasureRequest::sole();
        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame(ErasureRequest::STATUS_OPEN, $request->status);
        $this->assertNull($request->confirmation_sent_at);
        $this->assertSame($this->owner->id, Notification::sole()->user_id);
        $this->assertKept($this->members);
    }

    public function test_when_the_mail_fails_the_request_goes_to_the_owner_and_the_person_is_told(): void
    {
        SystemPage::create([
            'slug' => 'deletion_confirm_sent',
            'name' => 'Sent',
            'title' => 'Sent',
            'content' => '<p>Look in your inbox.</p>',
        ]);
        $this->mock(SystemEmailService::class)
            ->shouldReceive('sendToSubscriber')
            ->once()
            // How it reports a sending error: it logs the exception and does not pass it on
            ->andReturn(false);

        $this->assertHandedToTheOwner($this->askForDeletion());
    }

    public function test_a_provider_that_reports_a_failure_counts_as_a_mail_not_sent(): void
    {
        $provider = \Mockery::mock(MailProviderInterface::class);
        $provider->shouldReceive('send')->once()->andReturn(false);
        $this->mock(MailProviderService::class)->shouldReceive('getProvider')->andReturn($provider);

        $this->assertHandedToTheOwner($this->askForDeletion());
    }

    public function test_an_error_while_sending_hands_the_request_over_and_logs_no_address(): void
    {
        $this->members->update(['email' => 'Anna@Example.com']);
        $this->mock(SystemEmailService::class)
            ->shouldReceive('sendToSubscriber')
            ->once()
            ->andThrow(new \TypeError('No route to Anna@Example.com'));
        $lines = $this->recordLog();

        $this->assertHandedToTheOwner($this->askForDeletion());

        $this->assertSame(
            ['subscriber_id' => $this->members->id, 'error' => 'No route to [address]'],
            $this->lineNamed($lines, 'GDPR deletion confirmation email failed')->context,
        );
        $this->assertNoAddressIn($lines->getArrayCopy());
    }

    public function test_without_a_list_to_send_from_the_request_goes_to_the_owner(): void
    {
        ContactList::where('user_id', $this->member->id)->delete();
        $this->assertNotNull(ContactList::where('user_id', $this->other->id)->first());

        $this->assertHandedToTheOwner($this->askForDeletion());

        $this->assertSame([], $this->sentMail);
    }

    public function test_the_page_after_a_failed_mail_speaks_the_persons_language(): void
    {
        $this->members->update(['language' => 'pl']);
        $this->mock(SystemEmailService::class)->shouldReceive('sendToSubscriber')->andReturn(false);

        $this->askForDeletion()
            ->assertSee('<html lang="pl">', false)
            ->assertSee('Prośba została przyjęta')
            ->assertSee('Zapisaliśmy Twoją prośbę o usunięcie danych. Nie udało się wysłać e-maila z potwierdzeniem, więc zajmie się nią osoba, która prowadzi tę bazę. Nie musisz robić nic więcej.');
    }

    public function test_asking_without_a_valid_page_link_registers_nothing(): void
    {
        $this->post(route('subscriber.data.delete', $this->members), [
            'signed_url' => route('subscriber.preferences', $this->members),
        ])->assertRedirect();

        $this->assertSame(0, ErasureRequest::count());
        $this->assertSame([], $this->sentMail);
    }

    public function test_only_the_persons_own_page_link_asks_for_deletion(): void
    {
        $links = [
            'of a person on another account' => URL::signedRoute('subscriber.preferences', ['subscriber' => $this->theirs->id]),
            'of another kind' => app(PlaceholderService::class)->generateGlobalUnsubscribeLink($this->members),
        ];

        foreach ($links as $name => $link) {
            $this->assertTrue(URL::hasValidSignature(request()->create($link)), $name);

            $this->post(route('subscriber.data.delete', $this->members), ['signed_url' => $link])
                ->assertRedirect()
                ->assertSessionHasErrors('error');

            $this->assertSame(0, ErasureRequest::count(), $name);
            $this->assertSame(0, Notification::count(), $name);
            $this->assertSame([], $this->sentMail, $name);
        }

        $this->askForDeletion()->assertOk();
        $this->assertSame($this->owner->id, ErasureRequest::sole()->user_id);
    }

    // ---- The link and the button -------------------------------------------------

    public function test_opening_the_link_shows_a_button_and_deletes_nothing(): void
    {
        $this->askForDeletion();

        $this->get($this->emailedLink())
            ->assertOk()
            ->assertViewIs('public.data-delete-confirm')
            ->assertSee(self::EMAIL)
            ->assertSee(__('preferences.delete_page.button'));

        $this->assertKept($this->members);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, ErasureRequest::sole()->status);
        $this->assertSame(0, SuppressionList::count());
    }

    public function test_the_button_erases_the_person_at_once(): void
    {
        $this->askForDeletion();
        $page = $this->get($this->emailedLink())->getContent();
        $this->assertSame(1, preg_match('#<form method="POST" action="([^"]+)"#', $page, $m), 'the page has a form');

        $this->post(html_entity_decode($m[1]))->assertOk()->assertSee(__('preferences.delete_page.done_title'));

        $this->assertErased($this->members);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, ErasureRequest::sole()->status);
        $this->assertTrue(SuppressionList::isSuppressed($this->owner->id, self::EMAIL));
        $this->assertTrue(SuppressionList::isSuppressed($this->member->id, self::EMAIL));
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function languages(): array
    {
        return [
            'Polish' => ['pl', [
                'title' => 'Usunięcie Twoich danych',
                'text' => 'Po kliknięciu przycisku trwale usuniemy Twoje dane z naszej bazy. Tego nie da się cofnąć.',
                'kept' => 'Zostaną tylko dane sprzedaży i rozliczeń, jeśli takie są, oraz Twój adres: w rejestrze próśb i na liście blokad, żebyśmy więcej do Ciebie nie pisali.',
                'button' => 'Tak, usuń moje dane',
                'note' => 'Nic nie zostanie usunięte, dopóki nie klikniesz przycisku.',
                'done_title' => 'Twoje dane zostały usunięte',
                'done_text' => 'Trwale usunęliśmy Twoje dane z naszej bazy. Nie będziemy już do Ciebie pisać.',
                'sent_title' => 'Sprawdź skrzynkę',
                'sent_text' => 'Wysłaliśmy Ci e-mail z linkiem. Link otwiera stronę, na której potwierdzisz usunięcie danych. Do tego czasu niczego nie usuwamy.',
            ]],
            'German' => ['de', [
                'title' => 'Löschung Ihrer Daten',
                'text' => 'Wenn Sie auf die Schaltfläche klicken, löschen wir Ihre Daten endgültig aus unserer Datenbank. Das kann nicht rückgängig gemacht werden.',
                'kept' => 'Erhalten bleiben nur Verkaufs- und Abrechnungsdaten, falls vorhanden, sowie Ihre Adresse: im Register der Anfragen und auf der Sperrliste, damit wir Ihnen nicht mehr schreiben.',
                'button' => 'Ja, meine Daten löschen',
                'note' => 'Nichts wird gelöscht, bevor Sie auf die Schaltfläche klicken.',
                'done_title' => 'Ihre Daten wurden gelöscht',
                'done_text' => 'Wir haben Ihre Daten endgültig aus unserer Datenbank gelöscht. Wir werden Ihnen nicht mehr schreiben.',
                'sent_title' => 'Prüfen Sie Ihr Postfach',
                'sent_text' => 'Wir haben Ihnen eine E-Mail mit einem Link gesendet. Der Link öffnet eine Seite, auf der Sie die Löschung Ihrer Daten bestätigen. Bis dahin löschen wir nichts.',
            ]],
        ];
    }

    #[DataProvider('languages')]
    public function test_the_pages_speak_the_persons_language_and_say_what_is_kept(string $locale, array $texts): void
    {
        $this->members->update(['language' => $locale]);

        $asked = $this->askForDeletion();
        $link = $this->emailedLink();

        $pages = [
            [$asked, ['sent_title', 'sent_text']],
            [$this->get($link), ['title', 'text', 'kept', 'button', 'note']],
            [$this->post($link), ['done_title', 'done_text', 'kept']],
        ];
        foreach ($pages as [$page, $names]) {
            $page->assertOk()->assertSee("<html lang=\"{$locale}\">", false);
            foreach ($names as $name) {
                $page->assertSee($texts[$name]);
            }
        }
        $this->assertErased($this->members);
    }

    public function test_the_email_speaks_the_persons_language(): void
    {
        $this->members->update(['language' => 'pl']);

        $this->askForDeletion();

        $this->assertSame('Potwierdź usunięcie swoich danych', $this->sentMail[0]['subject']);
        foreach ([
            'Dostaliśmy prośbę o usunięcie Twoich danych z naszej bazy.',
            'Link poniżej otwiera stronę, na której potwierdzisz usunięcie. Dopóki tego nie zrobisz, niczego nie usuwamy. Usunięcia nie da się cofnąć.',
            '>Otwórz stronę potwierdzenia</a>',
            'Jeśli to nie Ty, zignoruj tę wiadomość.',
        ] as $text) {
            $this->assertStringContainsString($text, $this->sentMail[0]['html']);
        }
    }

    public function test_a_customised_page_and_email_come_first(): void
    {
        $this->members->update(['language' => 'pl']);
        SystemPage::create(['slug' => 'deletion_confirm_sent', 'name' => 'Sent', 'title' => 'Sent', 'content' => '<p>Our own page.</p>']);
        SystemPage::create(['slug' => 'deletion_success', 'name' => 'Deleted', 'title' => 'Deleted', 'content' => '<p>Our own goodbye.</p>']);
        SystemEmail::create([
            'slug' => 'deletion_confirm',
            'name' => 'Confirm',
            'subject' => 'Our own subject',
            'content' => '<p>Our own email.</p><a href="[[confirm-link]]">Go</a>',
            'is_active' => true,
        ]);

        $this->askForDeletion()->assertSee('Our own page.')->assertDontSee('Sprawdź skrzynkę');
        $this->assertSame('Our own subject', $this->sentMail[0]['subject']);
        $this->assertStringContainsString('Our own email.', $this->sentMail[0]['html']);
        $this->assertStringNotContainsString('Dostaliśmy prośbę', $this->sentMail[0]['html']);

        $this->post($this->emailedLink())
            ->assertSee('Our own goodbye.')
            ->assertDontSee('Twoje dane zostały usunięte');
    }

    public function test_a_bad_deletion_link_answers_in_the_persons_language(): void
    {
        $link = $this->link();
        $this->members->update(['language' => 'de']);
        $this->travel(25)->hours();

        foreach ($this->openAndPress($link) as $answer) {
            $answer->assertOk()
                ->assertSee('<html lang="de">', false)
                ->assertSee('Dieser Link funktioniert nicht')
                ->assertSee('Der Link zur Löschung Ihrer Daten ist ungültig oder abgelaufen.')
                ->assertDontSee('abmeld')
                ->assertDontSee('Abmeld')
                ->assertDontSee('unsubscri');
        }
        $this->assertKept($this->members);
    }

    public function test_a_bad_deletion_link_of_an_erased_person_speaks_the_browsers_language(): void
    {
        $this->owner->update(['locale' => 'pl']);
        $link = $this->link();
        $this->post($link)->assertOk();
        $this->travel(25)->hours();

        // The link has expired and the row is gone: only the request still says whose it was
        $this->get($link, ['Accept-Language' => 'es'])->assertSee('Este enlace no funciona');
        $this->get($link, ['Accept-Language' => ''])->assertSee('Ten link nie działa');
    }

    public function test_a_forged_deletion_link_does_not_tell_the_persons_language(): void
    {
        $link = $this->link().'0';
        $this->members->update(['language' => 'de']);

        $this->get($link, ['Accept-Language' => 'es'])
            ->assertSee('<html lang="es">', false)
            ->assertSee('Este enlace no funciona');
    }

    public function test_a_forged_deletion_link_does_not_tell_the_language_of_the_account(): void
    {
        $this->owner->update(['locale' => 'pl']);
        $link = $this->link();
        $this->post($link)->assertOk();

        $this->get($link.'0', ['Accept-Language' => ''])
            ->assertSee('<html lang="en">', false)
            ->assertDontSee('Ten link nie działa');
    }

    public function test_the_public_page_names_what_stays(): void
    {
        $sentences = [
            'pl' => 'Zostaną tylko dane sprzedaży i rozliczeń, jeśli takie są, oraz Twój adres w rejestrze próśb i na liście blokad.',
            'en' => 'Only sales and payment records, if there are any, and your address in the register of requests and on the suppression list will remain.',
            'de' => 'Erhalten bleiben nur Verkaufs- und Abrechnungsdaten, falls vorhanden, sowie Ihre Adresse im Register der Anfragen und auf der Sperrliste.',
            'es' => 'Solo se conservarán los datos de ventas y de facturación, si los hay, y tu dirección en el registro de solicitudes y en la lista de supresión.',
        ];

        foreach ($sentences as $locale => $sentence) {
            $this->members->update(['language' => $locale]);
            $confirm = trans('preferences.delete_confirm', [], $locale);

            $this->assertStringContainsString($sentence, $confirm);
            $this->get(URL::signedRoute('subscriber.preferences', ['subscriber' => $this->members->id]))
                ->assertOk()
                ->assertSee('confirm('.Js::from($confirm)->toHtml().')', false);
        }
    }

    public function test_the_refusal_of_a_foreign_link_speaks_the_persons_language(): void
    {
        $this->members->update(['language' => 'pl']);

        $this->post(route('subscriber.data.delete', $this->members), ['signed_url' => 'x'])
            ->assertSessionHasErrors(['error' => 'Ten link jest nieprawidłowy albo wygasł.']);
    }

    public function test_the_page_texts_exist_in_every_language(): void
    {
        $keys = [
            ...array_map(fn (string $name) => "delete_page.{$name}", [
                'title', 'text', 'kept', 'button', 'note', 'done_title', 'done_text',
                'sent_title', 'sent_text', 'registered_title', 'registered_text', 'bad_link_title', 'bad_link_text',
            ]),
            ...array_map(fn (string $name) => "delete_mail.{$name}", ['subject', 'intro', 'how', 'button', 'ignore']),
        ];

        foreach ($keys as $name) {
            $key = "preferences.{$name}";
            $texts = array_map(fn (string $locale) => trans()->get($key, [], $locale, false), ['pl', 'en', 'de', 'es']);

            $this->assertNotContains($key, $texts);
            $this->assertCount(4, array_unique($texts));
        }
    }

    public function test_a_person_moved_to_the_trash_can_still_confirm(): void
    {
        $this->askForDeletion();
        $link = $this->emailedLink();
        $this->members->delete();

        $this->get($link)->assertOk()->assertSee(__('preferences.delete_page.button'));
        $this->assertNotNull(Subscriber::withTrashed()->find($this->members->id), 'opening the link erases nothing');

        $this->post($link)->assertOk()->assertSee(__('preferences.delete_page.done_title'));

        $this->assertErased($this->members);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, ErasureRequest::sole()->status);
    }

    public function test_the_same_person_on_another_account_keeps_their_data(): void
    {
        $this->askForDeletion($this->theirs);

        $this->post($this->link())->assertOk();

        $this->assertErased($this->members);
        $this->assertKept($this->theirs);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, $this->requestOf($this->other)->status);
        $this->assertFalse(SuppressionList::isSuppressed($this->other->id, self::EMAIL));
    }

    // ---- The link confirms the request it was sent for ---------------------------

    public function test_the_link_erases_the_owners_row_after_the_team_member_was_removed(): void
    {
        $owners = $this->person($this->owner);
        $link = $this->link();
        $this->member->delete();
        $this->assertErased($this->members);

        $this->get($link)->assertOk()->assertSee(self::EMAIL)->assertSee(__('preferences.delete_page.button'));
        $this->assertKept($owners);

        $this->post($link)->assertOk()->assertSee(__('preferences.delete_page.done_title'));

        $this->assertErased($owners);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $this->requestOf($this->owner)->status);
        $this->assertTrue(SuppressionList::isSuppressed($this->owner->id, self::EMAIL));
        $this->assertKept($this->theirs);
        $this->assertFalse(SuppressionList::isSuppressed($this->other->id, self::EMAIL));
    }

    public function test_the_link_covers_the_address_it_was_sent_to_not_the_corrected_one(): void
    {
        $link = $this->link();
        $this->members->update(['email' => 'ewa@example.com']);

        $this->get($link)->assertOk()->assertSee(self::EMAIL)->assertDontSee('ewa@example.com');
        $this->post($link)->assertOk()->assertSee(__('preferences.delete_page.done_title'));

        $this->assertKept($this->members);
        $this->assertSame('ewa@example.com', $this->members->fresh()->email);
        $request = $this->requestOf($this->owner);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertSame(0, $request->removed_counts['subscribers']);
        $this->assertTrue(SuppressionList::isSuppressed($this->owner->id, self::EMAIL));
        $this->assertFalse(SuppressionList::isSuppressed($this->owner->id, 'ewa@example.com'));
    }

    public function test_the_link_works_after_the_owner_dismissed_the_request(): void
    {
        $link = $this->link();
        $dismissed = app(ErasureRequestService::class)->dismiss($this->requestOf($this->owner), 'A mail scanner')->fresh();

        $this->get($link)->assertOk()->assertSee(__('preferences.delete_page.button'));
        $this->assertKept($this->members);

        // The second time is a double click
        foreach (range(1, 2) as $press) {
            $this->post($link)->assertOk()->assertSee(__('preferences.delete_page.done_title'));
        }

        $this->assertErased($this->members);
        $this->assertSame($dismissed->getAttributes(), $dismissed->fresh()->getAttributes());
        $completed = ErasureRequest::whereKeyNot($dismissed->id)->sole();
        $this->assertSame($this->owner->id, $completed->user_id);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $completed->status);
        $this->assertSame(ErasureRequest::SOURCE_PREFERENCES, $completed->source);
    }

    public function test_the_request_in_the_link_cannot_be_swapped(): void
    {
        $jan = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'jan@example.com']);
        $jans = app(ErasureRequestService::class)->recordRequest($jan);
        $link = $this->link();
        $own = 'request='.ErasureRequest::where('email', self::EMAIL)->sole()->id;
        $this->assertStringContainsString($own, $link);

        foreach (["request={$jans->id}", 'request=0', ''] as $swapped) {
            foreach ($this->openAndPress(str_replace($own, $swapped, $link)) as $answer) {
                $answer->assertOk()->assertSee(__('preferences.delete_page.bad_link_title'))->assertDontSee('jan@example.com');
            }
        }

        $this->assertKept($jan);
        $this->assertKept($this->members);
        $this->assertSame(2, ErasureRequest::unfinished()->count());
        $this->assertSame(0, SuppressionList::count());
    }

    public function test_a_link_whose_request_does_not_exist_shows_the_error_page(): void
    {
        $link = $this->link();
        ErasureRequest::query()->delete();

        foreach ($this->openAndPress($link) as $answer) {
            $answer->assertOk()->assertSee(__('preferences.delete_page.bad_link_title'))->assertDontSee(__('preferences.delete_page.done_title'));
        }

        $this->assertKept($this->members);
        $this->assertSame(0, ErasureRequest::count());
    }

    public function test_a_link_mailed_before_the_register_still_erases(): void
    {
        $link = $this->oldLink();

        $this->get($link)->assertOk()->assertSee(self::EMAIL)->assertSee(__('preferences.delete_page.button'));
        $this->assertKept($this->members);
        $this->assertSame(0, ErasureRequest::count());

        $this->post($link)->assertOk()->assertSee(__('preferences.delete_page.done_title'));

        $this->assertErased($this->members);
        $this->assertKept($this->theirs);
        $request = ErasureRequest::sole();
        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertSame(ErasureRequest::SOURCE_PREFERENCES, $request->source);
    }

    public function test_a_link_mailed_before_the_register_does_not_claim_a_deletion_when_the_row_is_gone(): void
    {
        $owners = $this->person($this->owner);
        $link = $this->oldLink();
        $this->members->forceDelete();

        foreach ($this->openAndPress($link) as $answer) {
            $answer->assertOk()->assertSee(__('preferences.delete_page.bad_link_title'))->assertDontSee(__('preferences.delete_page.done_title'));
        }

        $this->assertKept($owners);
        $this->assertSame(0, ErasureRequest::count());
    }

    // ---- Links that must not work ------------------------------------------------

    public function test_a_link_with_a_broken_signature_deletes_nothing(): void
    {
        $links = [
            'broken' => $this->link().'0',
            'unsigned' => route('subscriber.data.delete.confirm', [
                'subscriber' => $this->members->id,
                'request' => $this->requestOf($this->owner)->id,
            ]),
            // Signed for the same person on the other account
            'of another subscriber' => str_replace("/{$this->theirs->id}/confirm", "/{$this->members->id}/confirm", $this->link($this->theirs)),
        ];

        foreach ($links as $link) {
            foreach ($this->openAndPress($link) as $answer) {
                $answer->assertOk()
                    ->assertSee(__('preferences.delete_page.bad_link_title'))
                    ->assertDontSee(__('preferences.delete_page.button'));
            }
        }

        $this->assertKept($this->members);
        $this->assertKept($this->theirs);
        $this->assertSame(2, ErasureRequest::unfinished()->count());
        $this->assertSame(0, SuppressionList::count());
    }

    public function test_an_oversized_id_is_not_found(): void
    {
        // More than PHP's integer holds
        foreach ($this->openAndPress('/data/delete/99999999999999999999/confirm') as $answer) {
            $answer->assertNotFound();
        }
    }

    public function test_an_expired_link_deletes_nothing_and_the_request_stays_unconfirmed(): void
    {
        $this->askForDeletion();
        $link = $this->emailedLink();

        $this->travel(25)->hours();
        foreach ($this->openAndPress($link) as $answer) {
            $answer->assertOk()->assertSee(__('preferences.delete_page.bad_link_title'));
        }

        $request = ErasureRequest::sole();
        $this->assertKept($this->members);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, $request->status);
        $this->assertTrue($request->linkExpired());
    }

    public function test_a_broken_link_of_a_person_already_erased_shows_the_error_page(): void
    {
        $link = $this->link();
        $this->post($link);

        foreach ($this->openAndPress($link.'0') as $answer) {
            $answer->assertOk()->assertSee(__('preferences.delete_page.bad_link_title'));
        }
    }

    // ---- After the erasure -------------------------------------------------------

    public function test_opening_the_link_again_after_the_erasure_shows_the_done_page(): void
    {
        $this->askForDeletion();
        $link = $this->emailedLink();
        $this->post($link);

        foreach ($this->openAndPress($link) as $answer) {
            $answer->assertOk()->assertSee(__('preferences.delete_page.done_title'))->assertDontSee(__('preferences.delete_page.button'));
        }

        $this->assertSame(1, ErasureRequest::count());
    }

    public function test_a_customised_done_page_shows_the_address_once_and_no_raw_placeholder(): void
    {
        SystemPage::create([
            'slug' => 'deletion_success',
            'name' => 'Deleted',
            'title' => 'Deleted [[email]]',
            'content' => '<p>Removed: [[email]].</p>',
        ]);
        $link = $this->link();

        $this->post($link)->assertSee('Removed: '.self::EMAIL.'.')->assertDontSee('[[email]]');

        foreach ($this->openAndPress($link) as $answer) {
            $answer->assertSee('Removed: .')->assertDontSee('[[email]]')->assertDontSee(self::EMAIL);
        }
    }

    public function test_the_address_is_escaped_on_a_customised_done_page(): void
    {
        $email = "o'neil&sons@example.com";
        $this->members->update(['email' => $email]);
        SystemPage::create([
            'slug' => 'deletion_success',
            'name' => 'Deleted',
            'title' => 'Deleted [[email]]',
            'content' => '<p>Removed: [[email]].</p>',
        ]);

        // Once, in the text and in the title alike
        $this->post($this->link())
            ->assertSee('<p>Removed: '.e($email).'.</p>', false)
            ->assertSee('<title>Deleted '.e($email).'</title>', false);
    }

    // ---- The log -----------------------------------------------------------------

    public function test_the_log_names_the_request_not_the_address(): void
    {
        $lines = $this->recordLog();

        $this->askForDeletion();
        $this->post($this->emailedLink());

        $id = ErasureRequest::sole()->id;
        $this->assertSame($id, $this->lineNamed($lines, 'GDPR deletion request initiated')->context['erasure_request_id']);
        $this->assertSame($id, $this->lineNamed($lines, 'GDPR deletion completed')->context['erasure_request_id']);
        $this->assertNoAddressIn($lines->getArrayCopy());
    }

    public function test_a_request_that_cannot_be_recorded_shows_the_error_page_and_logs_no_address(): void
    {
        $error = new QueryException(
            'mysql',
            'insert into erasure_requests (email) values (?)',
            [self::EMAIL],
            new \PDOException("Lock wait timeout for '".self::EMAIL."'"),
        );
        ErasureRequest::creating(fn () => throw $error);
        $lines = $this->recordLog();

        $this->askForDeletion()->assertOk()->assertSee('An error occurred');

        $this->assertSame(0, ErasureRequest::count());
        $this->assertSame([], $this->sentMail);
        $this->assertSame(
            ['subscriber_id' => $this->members->id, 'error' => "Lock wait timeout for '[address]'"],
            $this->lineNamed($lines, 'GDPR deletion request failed')->context,
        );
        $this->assertNoAddressIn($lines->getArrayCopy());
    }

    public function test_a_request_that_cannot_be_handed_over_shows_the_error_page(): void
    {
        $this->mock(SystemEmailService::class)->shouldReceive('sendToSubscriber')->andReturn(false);
        ErasureRequest::updating(fn () => throw new \RuntimeException('Lock wait timeout'));
        $lines = $this->recordLog();

        $this->askForDeletion()
            ->assertOk()
            ->assertSee('An error occurred')
            ->assertDontSee(__('preferences.delete_page.registered_title'));

        $this->assertSame(1, ErasureRequest::unfinished()->count());
        $this->lineNamed($lines, 'GDPR deletion request failed');
    }

    public function test_a_failed_erasure_shows_the_error_page_and_logs_no_address(): void
    {
        $this->members->update(['email' => 'Anna@Example.com']);
        $link = $this->link();
        // A database error carries the address twice: from the driver and in the SQL
        $this->mock(SubscriberErasureService::class)
            ->shouldReceive('eraseAddress')
            ->andThrow(new QueryException(
                'mysql',
                'insert into suppression_list (email) values (?)',
                [self::EMAIL],
                new \PDOException("Duplicate entry '1-".self::EMAIL."' for key 'email'"),
            ));
        $lines = $this->recordLog();

        $this->post($link)->assertOk()->assertSee('An error occurred');

        $this->assertKept($this->members);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, ErasureRequest::sole()->status);
        $this->assertSame(
            ['error' => "Duplicate entry '1-[address]' for key 'email'"],
            $this->lineNamed($lines, 'GDPR deletion failed')->context,
        );
        $this->assertNoAddressIn($lines->getArrayCopy());
    }
}
