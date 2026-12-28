<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\ErasureRequest;
use App\Models\Mailbox;
use App\Models\Notification;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\SystemPage;
use App\Models\User;
use App\Services\PlaceholderService;
use App\Services\SubscriberErasureService;
use App\Services\SystemEmailService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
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

    private function link(?Subscriber $subscriber = null): string
    {
        return URL::signedRoute(
            'subscriber.data.delete.confirm',
            ['subscriber' => ($subscriber ?? $this->members)->id],
            now()->addHours(24),
        );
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

    public function test_the_request_is_registered_even_when_the_mail_fails(): void
    {
        $this->mock(SystemEmailService::class)
            ->shouldReceive('sendToSubscriber')
            ->once()
            // How it reports a sending error: it logs the exception and does not pass it on
            ->andReturn(false);

        // The person gets the same page as after a sent mail
        $this->askForDeletion()->assertOk()->assertSee('Check Your Email');

        $request = ErasureRequest::sole();
        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, $request->status);
        $this->assertKept($this->members);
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

        $this->post(html_entity_decode($m[1]))->assertOk()->assertSee('Data Deleted');

        $this->assertErased($this->members);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, ErasureRequest::sole()->status);
        $this->assertTrue(SuppressionList::isSuppressed($this->owner->id, self::EMAIL));
        $this->assertTrue(SuppressionList::isSuppressed($this->member->id, self::EMAIL));
    }

    public function test_the_page_speaks_the_persons_language(): void
    {
        $this->members->update(['language' => 'pl']);

        $this->get($this->link())
            ->assertSee('<html lang="pl">', false)
            ->assertSee('Usunięcie Twoich danych')
            ->assertSee('Po kliknięciu przycisku trwale usuniemy wszystkie Twoje dane. Tego nie da się cofnąć.')
            ->assertSee('Tak, usuń moje dane')
            ->assertSee('Nic nie zostanie usunięte, dopóki nie klikniesz przycisku.');
    }

    public function test_the_page_texts_exist_in_every_language(): void
    {
        foreach (['title', 'text', 'button', 'note'] as $name) {
            $key = "preferences.delete_page.{$name}";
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

        $this->post($link)->assertOk()->assertSee('Data Deleted');

        $this->assertErased($this->members);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, ErasureRequest::sole()->status);
    }

    public function test_the_same_person_on_another_account_keeps_their_data(): void
    {
        $this->askForDeletion($this->theirs);
        $this->askForDeletion();

        $this->post($this->link())->assertOk();

        $this->assertErased($this->members);
        $this->assertKept($this->theirs);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, ErasureRequest::where('user_id', $this->other->id)->sole()->status);
        $this->assertFalse(SuppressionList::isSuppressed($this->other->id, self::EMAIL));
    }

    // ---- Links that must not work ------------------------------------------------

    public function test_a_link_with_a_broken_signature_deletes_nothing(): void
    {
        $links = [
            'broken' => $this->link().'0',
            'unsigned' => route('subscriber.data.delete.confirm', ['subscriber' => $this->members->id]),
            // Signed for the same person on the other account
            'of another subscriber' => str_replace("/{$this->theirs->id}/confirm", "/{$this->members->id}/confirm", $this->link($this->theirs)),
        ];

        foreach ($links as $link) {
            foreach ($this->openAndPress($link) as $answer) {
                $answer->assertOk()
                    ->assertSee('An error occurred')
                    ->assertDontSee(__('preferences.delete_page.button'));
            }
        }

        $this->assertKept($this->members);
        $this->assertKept($this->theirs);
        $this->assertSame(0, ErasureRequest::count());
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
            $answer->assertOk()->assertSee('An error occurred');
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
            $answer->assertOk()->assertSee('An error occurred');
        }
    }

    // ---- After the erasure -------------------------------------------------------

    public function test_opening_the_link_again_after_the_erasure_shows_the_done_page(): void
    {
        $this->askForDeletion();
        $link = $this->emailedLink();
        $this->post($link);

        foreach ($this->openAndPress($link) as $answer) {
            $answer->assertOk()->assertSee('Data Deleted')->assertDontSee(__('preferences.delete_page.button'));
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

    public function test_a_failed_erasure_shows_the_error_page_and_logs_no_address(): void
    {
        $this->members->update(['email' => 'Anna@Example.com']);
        $this->askForDeletion();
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

        $this->post($this->link())->assertOk()->assertSee('An error occurred');

        $this->assertKept($this->members);
        $this->assertSame(ErasureRequest::STATUS_AWAITING, ErasureRequest::sole()->status);
        $this->assertSame(
            ['error' => "Duplicate entry '1-[address]' for key 'email'"],
            $this->lineNamed($lines, 'GDPR deletion failed')->context,
        );
        $this->assertNoAddressIn($lines->getArrayCopy());
    }
}
