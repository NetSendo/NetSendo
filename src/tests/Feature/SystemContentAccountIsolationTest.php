<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\SystemEmail;
use App\Models\SystemPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The system e-mails and system pages of a list are picked with `list_id` in the
 * address. The listing took any list id and showed that list's own texts. Both accounts
 * hold a list with its own texts; the other account's are the older ones.
 */
class SystemContentAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    private ContactList $theirList;

    private ContactList $myList;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();

        $this->theirList = ContactList::factory()->create(['user_id' => $this->other->id, 'name' => 'Newsletter']);
        $this->myList = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Newsletter']);

        SystemEmail::updateOrCreate(
            ['slug' => 'signup_confirmation', 'contact_list_id' => null],
            ['name' => 'Signup confirmation', 'subject' => 'Default subject', 'content' => 'Default text', 'is_active' => true]
        );
        SystemPage::updateOrCreate(
            ['slug' => 'signup_success', 'contact_list_id' => null],
            ['name' => 'Signup success', 'title' => 'Default title', 'content' => 'Default text']
        );

        foreach ([[$this->theirList, 'Their'], [$this->myList, 'My']] as [$list, $whose]) {
            SystemEmail::create([
                'slug' => 'signup_confirmation',
                'contact_list_id' => $list->id,
                'name' => 'Signup confirmation',
                'subject' => "{$whose} subject",
                'content' => "{$whose} text",
                'is_active' => true,
            ]);
            SystemPage::create([
                'slug' => 'signup_success',
                'contact_list_id' => $list->id,
                'name' => 'Signup success',
                'title' => "{$whose} title",
                'content' => "{$whose} text",
            ]);
        }
    }

    private function entry(array $rows, string $slug): array
    {
        return collect($rows)->firstWhere('slug', $slug);
    }

    public function test_the_listings_do_not_show_the_texts_of_another_accounts_list(): void
    {
        $this->actingAs($this->owner)
            ->get(route('settings.system-emails.index', ['list_id' => $this->theirList->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('currentListId', null)
                ->where('emails', fn ($emails) => $this->entry($emails->toArray(), 'signup_confirmation')['subject'] === 'Default subject'));

        $this->actingAs($this->owner)
            ->get(route('settings.system-pages.index', ['list_id' => $this->theirList->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('currentListId', null)
                ->where('pages', fn ($pages) => $this->entry($pages->toArray(), 'signup_success')['title'] === 'Default title'));
    }

    public function test_the_listings_show_the_texts_of_the_users_own_list(): void
    {
        $this->actingAs($this->owner)
            ->get(route('settings.system-emails.index', ['list_id' => $this->myList->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('currentListId', $this->myList->id)
                ->where('emails', fn ($emails) => $this->entry($emails->toArray(), 'signup_confirmation')['subject'] === 'My subject'));

        $this->actingAs($this->owner)
            ->get(route('settings.system-pages.index', ['list_id' => $this->myList->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('currentListId', $this->myList->id)
                ->where('pages', fn ($pages) => $this->entry($pages->toArray(), 'signup_success')['title'] === 'My title'));
    }
}
