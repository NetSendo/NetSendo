<?php

namespace Tests\Feature;

use App\Models\ErasureRequest;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\SubscriberErasureService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The "forget this person" checkbox of the advanced delete dialog on the subscriber list
 * erases the person in the whole account and leaves a completed entry in the erasure
 * register. Another account holds the same person too, its rows are the older ones, and
 * it is never touched.
 */
class ErasurePanelCheckboxTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private Subscriber $theirs;

    private User $owner;

    private User $member;

    private Subscriber $owners;

    private Subscriber $members;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->theirs = $this->person($this->other, self::EMAIL);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->owners = $this->person($this->owner, self::EMAIL);
        $this->members = $this->person($this->member, self::EMAIL);
    }

    private function person(User $user, string $email): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email]);
    }

    private function tickTheCheckbox(User $user, Subscriber $subscriber): TestResponse
    {
        return $this->actingAs($user)
            ->post(route('subscribers.advanced-delete', $subscriber), ['gdpr_forget' => true]);
    }

    private function assertErased(Subscriber $subscriber): void
    {
        $this->assertNull(Subscriber::withTrashed()->find($subscriber->id));
    }

    private function assertKept(Subscriber $subscriber): void
    {
        $this->assertNotNull(Subscriber::find($subscriber->id));
    }

    /** @return \ArrayObject<int, MessageLogged> filled with every log line from now on */
    private function recordLog(): \ArrayObject
    {
        $lines = new \ArrayObject();
        Event::listen(MessageLogged::class, fn (MessageLogged $line) => $lines->append($line));

        return $lines;
    }

    private function lineNamed(\ArrayObject $lines, string $message): MessageLogged
    {
        $found = array_values(array_filter(
            $lines->getArrayCopy(),
            fn (MessageLogged $line) => $line->message === $message,
        ));
        $this->assertCount(1, $found, "one log line \"{$message}\"");

        return $found[0];
    }

    private function assertNoAddressIn(\ArrayObject $lines): void
    {
        foreach ($lines as $line) {
            $this->assertStringNotContainsStringIgnoringCase(
                self::EMAIL,
                $line->message . json_encode($line->context),
            );
        }
    }

    public function test_the_checkbox_registers_a_completed_request_with_who_did_it(): void
    {
        $this->tickTheCheckbox($this->owner, $this->owners)
            ->assertRedirect()
            ->assertSessionHas('success');

        $request = ErasureRequest::sole();
        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame(self::EMAIL, $request->email);
        $this->assertSame(ErasureRequest::SOURCE_PANEL, $request->source);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertSame($this->owner->id, $request->completed_by);
        $this->assertErased($this->owners);
        $this->assertErased($this->members);
        $this->assertKept($this->theirs);
    }

    public function test_a_team_member_erasing_their_own_subscriber_shows_in_the_owners_register(): void
    {
        $this->tickTheCheckbox($this->member, $this->members)->assertSessionHas('success');

        $request = ErasureRequest::sole();
        $this->assertSame($this->owner->id, $request->user_id);
        $this->assertSame($this->member->id, $request->completed_by);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertErased($this->members);
        $this->assertErased($this->owners);
        $this->assertKept($this->theirs);
    }

    public function test_another_accounts_subscriber_is_refused_and_nothing_is_registered(): void
    {
        $this->tickTheCheckbox($this->owner, $this->theirs)->assertForbidden();

        $this->assertSame(0, ErasureRequest::count());
        $this->assertKept($this->theirs);
        $this->assertKept($this->owners);
    }

    public function test_the_log_names_the_request_not_the_address(): void
    {
        $lines = $this->recordLog();

        $this->tickTheCheckbox($this->member, $this->members);

        $this->assertSame(
            ['erasure_request_id' => ErasureRequest::sole()->id, 'deleted_by' => $this->member->id],
            $this->lineNamed($lines, 'GDPR deletion completed via admin panel')->context,
        );
        $this->assertNoAddressIn($lines);
    }

    public function test_a_failed_erasure_reports_an_error_and_logs_no_address(): void
    {
        $this->members->update(['email' => 'Anna@Example.com']);
        // A database error carries the address twice: from the driver and in the SQL
        $this->mock(SubscriberErasureService::class)
            ->shouldReceive('eraseAddress')
            ->andThrow(new QueryException(
                'mysql',
                'insert into suppression_list (email) values (?)',
                [self::EMAIL],
                new \PDOException("Duplicate entry '1-" . self::EMAIL . "' for key 'email'"),
            ));
        $lines = $this->recordLog();

        $this->tickTheCheckbox($this->member, $this->members)->assertSessionHas('error');

        $this->assertKept($this->members);
        $this->assertSame(0, ErasureRequest::count());
        $this->assertSame(
            [
                'subscriber_id' => $this->members->id,
                'deleted_by' => $this->member->id,
                'error' => "Duplicate entry '1-[address]' for key 'email'",
            ],
            $this->lineNamed($lines, 'GDPR deletion failed')->context,
        );
        $this->assertNoAddressIn($lines);
    }

    public function test_any_error_is_reported_and_an_address_stored_with_spaces_stays_out_of_the_log(): void
    {
        $this->members->update(['email' => ' Anna@Example.com ']);
        $this->mock(SubscriberErasureService::class)
            ->shouldReceive('eraseAddress')
            // Not an \Exception, and it names the address without the spaces
            ->andThrow(new \TypeError('Cannot erase ' . self::EMAIL));
        $lines = $this->recordLog();

        $this->tickTheCheckbox($this->member, $this->members)->assertRedirect()->assertSessionHas('error');

        $this->assertKept($this->members);
        $this->assertSame('Cannot erase [address]', $this->lineNamed($lines, 'GDPR deletion failed')->context['error']);
        $this->assertNoAddressIn($lines);
    }
}
