<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\AiIntegration;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\CustomField;
use App\Models\DirectThread;
use App\Models\KnowledgeEntry;
use App\Models\Message;
use App\Models\PolarProduct;
use App\Models\StripeProduct;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\Tag;
use App\Models\TpayProduct;
use App\Models\User;
use App\Services\Brain\KnowledgeBaseService;
use App\Services\Brain\Operator\Internal\InternalTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

class InternalToolsTest extends TestCase
{
    use ActivatesGold, RefreshDatabase;

    private const NOTHING = 'nothing found';

    private User $owner;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->owner = User::factory()->create();
        $this->stranger = User::factory()->create();
    }

    private function runTool(string $key, array $arguments = [], ?User $owner = null): string
    {
        return app(InternalTools::class)->find($key)->run($owner ?? $this->owner, $arguments);
    }

    private function person(array $attributes = [], ?User $owner = null): Subscriber
    {
        return Subscriber::factory()->create([
            'user_id' => ($owner ?? $this->owner)->id, 'email' => 'anna@example.com', 'first_name' => 'Anna',
            'last_name' => 'Nowak', 'phone' => '+48 600 100 200', 'status' => 'active', 'is_active_global' => true,
            ...$attributes,
        ]);
    }

    /** @return list<array<string, mixed>> the lines that are JSON objects */
    private function rows(string $result): array
    {
        return array_values(array_filter(array_map(
            fn (string $line) => str_starts_with($line, '{') ? json_decode($line, true, flags: JSON_THROW_ON_ERROR) : null,
            explode("\n", $result),
        )));
    }

    public function test_find_person_looks_at_address_name_and_phone(): void
    {
        $person = $this->person();
        $this->person(['email' => 'other@example.com', 'first_name' => 'Piotr', 'last_name' => 'Lis', 'phone' => null]);

        foreach (['anna@', 'nowak', 'Anna Nowak', 'Nowak Anna', '600100200', '+48600100200', '0048 600-100-200', 600100200] as $query) {
            $this->assertSame([[
                'person_id' => $person->id, 'email' => 'anna@example.com', 'name' => 'Anna Nowak',
                'phone' => '+48 600 100 200', 'state' => 'active',
            ]], $this->rows($this->runTool('find_person', ['query' => $query])), (string) $query);
        }
    }

    public function test_find_person_stays_in_the_account(): void
    {
        $this->person(owner: $this->stranger);
        $this->person(['email' => 'member@example.com'], User::factory()->create(['admin_user_id' => $this->owner->id]));
        $this->person(['email' => 'gone@example.com'])->delete();

        foreach (['anna', 'Anna Nowak', '600100200', 'example.com'] as $query) {
            $this->assertSame(self::NOTHING, $this->runTool('find_person', ['query' => $query]));
        }
    }

    public function test_find_person_gives_ten_people_and_the_exact_address_first(): void
    {
        $exact = $this->person(['email' => 'na@example.com']);
        foreach (range(1, 11) as $i) {
            $this->person(['email' => "anna{$i}na@example.com"]);
        }

        $result = $this->runTool('find_person', ['query' => 'na@example.com']);

        $this->assertCount(10, $this->rows($result));
        $this->assertSame($exact->id, $this->rows($result)[0]['person_id']);
        $this->assertStringContainsString('More people match', $result);
    }

    public function test_find_person_confirms_a_phone_number(): void
    {
        $real = $this->person(['email' => 'real@example.com', 'phone' => '123-45-67']);
        // The digits of the query in their order, but another number; newer than the real one
        foreach (range(1, 12) as $i) {
            $this->person(['email' => "other{$i}@example.com", 'phone' => '+48 123 945 067']);
        }

        $result = $this->runTool('find_person', ['query' => '1234567']);
        $this->assertSame([$real->id], array_column($this->rows($result), 'person_id'));
        $this->assertStringNotContainsString('More people match', $result);

        $real->delete();
        $this->assertSame(self::NOTHING, $this->runTool('find_person', ['query' => '1234567']));
        $this->assertSame(self::NOTHING, $this->runTool('find_person', ['query' => '123 067']));
    }

    public function test_person_card(): void
    {
        $person = $this->person(['status' => 'active']);
        $list = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Newsletter']);
        $foreignList = ContactList::factory()->create(['user_id' => $this->stranger->id, 'name' => 'Foreign list']);
        $person->contactLists()->attach($list, ['status' => 'active', 'subscribed_at' => now()->subDays(3)]);
        $person->contactLists()->attach($foreignList, ['status' => 'active', 'subscribed_at' => now()->subDay()]);
        $person->tags()->attach(Tag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']));
        $person->tags()->attach(Tag::factory()->create(['user_id' => $this->stranger->id, 'name' => 'Foreign tag']));
        $city = CustomField::factory()->create(['user_id' => $this->owner->id, 'name' => 'city']);
        $foreignField = CustomField::factory()->create(['user_id' => $this->stranger->id, 'name' => 'foreign_field']);
        $person->fieldValues()->create(['custom_field_id' => $city->id, 'value' => 'Łódź']);
        $person->fieldValues()->create(['custom_field_id' => $foreignField->id, 'value' => 'x']);
        CrmContact::createFromSubscriber($person)->logActivity('note', "Asked about\nthe price");

        foreach ([['person_id' => $person->id], ['person_id' => (string) $person->id], ['person_id' => (float) $person->id], ['email' => 'anna@example.com']] as $arguments) {
            $card = $this->runTool('person_card', $arguments);

            $this->assertStringContainsString('"email":"anna@example.com"', $card);
            $this->assertStringContainsString('"city":"Łódź"', $card);
            $this->assertStringContainsString('"list":"Newsletter","status":"active"', $card);
            $this->assertStringContainsString('"VIP"', $card);
            $this->assertStringContainsString('Do not write: no', $card);
            $this->assertStringContainsString('Writing to this person: allowed', $card);
            $this->assertStringContainsString('"what":"note","text":"Asked about\nthe price"', $card);
            $this->assertStringContainsString('"what":"subscribed","list":"Newsletter"', $card);
            $this->assertStringNotContainsStringIgnoringCase('foreign', $card);
        }
    }

    public function test_person_card_shows_the_lists_of_the_team(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $person = $this->person();
        $person->contactLists()->attach(ContactList::factory()->create(['user_id' => $member->id, 'name' => 'Team list']), [
            'status' => 'unsubscribed', 'subscribed_at' => now()->subDays(3), 'unsubscribed_at' => now()->subDay(),
        ]);

        $card = $this->runTool('person_card', ['person_id' => $person->id]);

        $this->assertStringContainsString('Lists: [{"list":"Team list","status":"unsubscribed"}]', $card);
        $this->assertStringContainsString('"what":"unsubscribed","list":"Team list"', $card);
        $this->assertStringContainsString('"what":"subscribed","list":"Team list"', $card);
    }

    public function test_person_card_shows_do_not_write(): void
    {
        $person = $this->person();
        $person->setDoNotContact(true);

        $card = $this->runTool('person_card', ['person_id' => $person->id]);

        $this->assertStringContainsString('Do not write: yes', $card);
        $this->assertStringContainsString('Writing to this person: blocked (do_not_contact)', $card);
    }

    public function test_person_card_shows_a_block_of_the_address(): void
    {
        $person = $this->person();
        SuppressionList::suppress($this->stranger->id, $person->email);
        $this->assertStringContainsString('Writing to this person: allowed', $this->runTool('person_card', ['person_id' => $person->id]));

        SuppressionList::suppress($this->owner->id, $person->email);
        $this->assertStringContainsString('blocked (suppressed)', $this->runTool('person_card', ['person_id' => $person->id]));
    }

    public function test_person_card_timeline_is_the_newest_twenty_without_internals(): void
    {
        $person = $this->person();
        $contact = CrmContact::createFromSubscriber($person);
        foreach (range(1, 25) as $i) {
            $contact->activities()->forceCreate([
                'user_id' => $this->owner->id, 'type' => 'note', 'content' => "Note {$i}.", 'metadata' => ['secret' => 'internal'],
                'created_at' => now()->subHours(30 - $i),
            ]);
        }
        $message = Message::factory()->create(['user_id' => $this->owner->id, 'subject' => 'Offer']);
        DB::table('email_clicks')->insert([
            'message_id' => $message->id, 'subscriber_id' => $person->id, 'url' => 'https://shop.test/a?token=abc',
            'clicked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $card = $this->runTool('person_card', ['person_id' => $person->id]);
        $timeline = $this->rows(explode("Timeline, newest first:\n", $card)[1]);

        $this->assertCount(20, $timeline);
        $this->assertSame('clicked', $timeline[0]['what']);
        $this->assertSame('Offer', $timeline[0]['subject']);
        $this->assertSame('https://shop.test/a', $timeline[0]['url']);
        $this->assertSame('Note 25.', $timeline[1]['text']);
        $this->assertStringNotContainsString('Note 6.', $card);
        $this->assertStringNotContainsString('internal', $card);
    }

    public function test_person_threads(): void
    {
        $person = $this->person();
        $thread = null;
        foreach (range(1, 6) as $i) {
            $thread = DirectThread::create([
                'user_id' => $this->owner->id, 'subscriber_id' => $person->id, 'subject' => "Thread {$i}.",
                'last_inbound_at' => now()->addMinutes($i),
            ]);
        }
        foreach (range(1, 12) as $i) {
            $thread->messages()->create([
                'direction' => 'inbound', 'status' => 'received', 'subject' => 'Re', 'sent_at' => now()->addMinutes($i),
                'body' => "Mail {$i}. ".str_repeat('ż', 2500), 'body_full' => 'quoted conversation',
            ]);
        }
        $sent = Message::factory()->create(['user_id' => $this->owner->id, 'plain_text' => 'Our answer']);
        $thread->messages()->create([
            'direction' => 'outbound', 'status' => 'sent', 'subject' => 'Re', 'sent_at' => now()->addHour(), 'message_id' => $sent->id,
        ]);

        $result = $this->runTool('person_threads', ['person_id' => (string) $person->id]);
        $rows = $this->rows($result);
        $threads = array_values(array_filter($rows, fn (array $row) => isset($row['thread_id'])));
        $mails = array_values(array_filter($rows, fn (array $row) => isset($row['direction'])));

        $this->assertSame(['Thread 6.', 'Thread 5.', 'Thread 4.', 'Thread 3.', 'Thread 2.'], array_column($threads, 'subject'));
        $this->assertCount(10, $mails);
        $this->assertSame('Our answer', $mails[0]['text']);
        $this->assertStringStartsWith('Mail 12. ', $mails[1]['text']);
        $this->assertSame(2000, mb_strlen($mails[1]['text']));
        $this->assertStringNotContainsString('quoted conversation', $result);
        $this->assertSame(self::NOTHING, $this->runTool('person_threads', ['person_id' => $person->id], $this->stranger));
    }

    public function test_a_person_of_another_account_is_not_found(): void
    {
        $foreign = $this->person(owner: $this->stranger);
        DirectThread::create(['user_id' => $this->stranger->id, 'subscriber_id' => $foreign->id, 'subject' => 'Hello']);
        $lonely = $this->person(['email' => 'lonely@example.com']);

        $this->assertSame(self::NOTHING, $this->runTool('person_card', ['person_id' => $foreign->id]));
        $this->assertSame(self::NOTHING, $this->runTool('person_card', ['email' => $foreign->email]));
        $this->assertSame(self::NOTHING, $this->runTool('person_threads', ['person_id' => $foreign->id]));
        $this->assertSame(self::NOTHING, $this->runTool('person_threads', ['person_id' => $lonely->id]));
    }

    public function test_search_knowledge_without_semantic_search(): void
    {
        KnowledgeEntry::create([
            'user_id' => $this->owner->id, 'category' => 'products', 'title' => 'Shipping', 'is_active' => true,
            'content' => str_repeat('Something else. ', 300).'The courier comes within two days.',
        ]);
        KnowledgeEntry::create([
            'user_id' => $this->stranger->id, 'category' => 'products', 'title' => 'Foreign', 'content' => 'A courier', 'is_active' => true,
        ]);

        $rows = $this->rows($this->runTool('search_knowledge', ['query' => 'courier']));

        $this->assertSame(['Shipping'], array_column($rows, 'source'));
        // The part that matches, not the start of a long entry
        $this->assertStringContainsString('The courier comes within two days.', $rows[0]['text']);
        $this->assertLessThanOrEqual(1602, mb_strlen($rows[0]['text']));
        $this->assertSame(self::NOTHING, $this->runTool('search_knowledge', ['query' => 'refund']));
    }

    public function test_search_knowledge_by_meaning(): void
    {
        $this->activateGold();
        AiIntegration::create(['provider' => 'openai', 'name' => 'OpenAI', 'api_key' => 'sk-test', 'is_active' => true]);
        Http::fake(['api.openai.com/v1/embeddings' => fn (Request $request) => Http::response(['data' => array_map(
            fn (int $i, string $text) => ['index' => $i, 'embedding' => [preg_match('/courier|delivery/', $text) ? 1.0 : 0.0, 0.05]],
            array_keys($request['input']),
            $request['input'],
        )])]);
        $knowledge = app(KnowledgeBaseService::class);
        $knowledge->addEntry($this->owner, 'products', 'Shipping', 'Books go by courier.');
        $knowledge->addEntry($this->owner, 'products', 'Price', 'The course costs 297 EUR.');
        $knowledge->addEntry($this->stranger, 'products', 'Foreign', 'Our courier is slow.');

        $rows = $this->rows($this->runTool('search_knowledge', ['query' => 'delivery time']));

        $this->assertSame(['Shipping'], array_column($rows, 'source'));
        $this->assertStringContainsString('Books go by courier.', $rows[0]['text']);
    }

    public function test_list_offers(): void
    {
        $product = ['user_id' => $this->owner->id, 'price' => 19900, 'currency' => 'pln', 'type' => 'one_time', 'is_active' => true];
        $stripe = StripeProduct::create([...$product, 'name' => 'Course', 'stripe_price_id' => 'price_1', 'metadata' => ['note' => 'internal']]);
        StripeProduct::create([...$product, 'name' => 'Not in Stripe yet']);
        StripeProduct::create([...$product, 'name' => 'Retired', 'is_active' => false]);
        StripeProduct::create([...$product, 'name' => 'Foreign', 'user_id' => $this->stranger->id]);
        PolarProduct::create([...$product, 'name' => 'Club', 'type' => 'recurring', 'billing_interval' => 'month', 'polar_price_id' => 'pp_1']);
        TpayProduct::create([...$product, 'name' => 'Book']);

        $result = $this->runTool('list_offers');
        $rows = $this->rows($result);

        $this->assertSame(['Course', 'Not in Stripe yet', 'Club', 'Book'], array_column($rows, 'name'));
        $this->assertSame([
            'provider' => 'stripe', 'offer_id' => $stripe->id, 'name' => 'Course', 'price' => '199.00', 'currency' => 'PLN',
            'type' => 'one_time', 'payment_link' => route('sales-funnel.checkout', ['type' => 'stripe', 'product' => $stripe->id]),
        ], $rows[0]);
        $this->assertArrayNotHasKey('payment_link', $rows[1]);
        $this->assertSame('month', $rows[2]['billed_every']);
        $this->assertStringNotContainsString('internal', $result);
        $this->assertStringNotContainsString('price_1', $result);
    }

    public function test_nothing_found(): void
    {
        foreach ([
            'find_person' => ['query' => 'nobody'],
            'person_card' => ['person_id' => 999],
            'person_threads' => ['person_id' => 999],
            'search_knowledge' => ['query' => 'nothing'],
            'list_offers' => [],
        ] as $key => $arguments) {
            $this->assertSame(self::NOTHING, $this->runTool($key, $arguments), $key);
        }
    }

    public function test_a_wrong_argument_is_answered_in_words(): void
    {
        foreach ([[], ['query' => ''], ['query' => '  '], ['query' => ['a']], ['query' => null]] as $arguments) {
            $this->assertSame('query is required', $this->runTool('find_person', $arguments));
            $this->assertSame('query is required', $this->runTool('search_knowledge', $arguments));
        }

        $wrong = ['abc', '', '0', str_repeat('9', 30), 0, -1, 12.5, 1e30, -1e30, (float) PHP_INT_MAX, ['1'], true, null];
        foreach ([[], ...array_map(fn (mixed $id) => ['person_id' => $id], $wrong)] as $arguments) {
            $this->assertSame('person_id is required', $this->runTool('person_threads', $arguments));
            $this->assertSame('person_id or email is required', $this->runTool('person_card', $arguments));
        }
    }
}
