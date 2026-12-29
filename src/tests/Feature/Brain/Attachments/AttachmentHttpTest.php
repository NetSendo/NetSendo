<?php

namespace Tests\Feature\Brain\Attachments;

use App\Models\AiConversation;
use App\Models\AiConversationMessage;
use App\Models\BrainAttachment;
use App\Models\User;
use App\Services\Brain\Attachments\AttachmentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AttachmentHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['netsendo.brain_attachments.enabled' => true]);
        $this->user = User::factory()->create();
    }

    public function test_an_upload_returns_the_attachment(): void
    {
        $response = $this->actingAs($this->user)->upload($this->file('photo.jpg'))->assertCreated();

        $attachment = BrainAttachment::sole();
        $this->assertSame($this->user->id, $attachment->user_id);
        $this->assertSame('web', $attachment->channel);

        $response->assertJson([
            'id' => $attachment->id,
            'kind' => 'image',
            'name' => 'photo.jpg',
            'size' => $attachment->size,
            'width' => 1200,
            'height' => 800,
            'pages' => null,
            'available' => true,
        ]);
        $this->assertStringEndsWith("/brain/attachments/{$attachment->id}/file", $response->json('url'));
        $this->assertStringEndsWith("/brain/attachments/{$attachment->id}/thumb", $response->json('thumb_url'));
        $this->assertArrayNotHasKey('directory', $response->json());
    }

    public function test_a_rejected_upload_says_why(): void
    {
        $this->user->update(['locale' => 'pl']);

        $this->actingAs($this->user)->upload($this->file('text.jpg'))
            ->assertStatus(422)
            ->assertExactJson([
                'message' => trans('brain.attachments.rejected.unsupported', [], 'pl'),
                'reason' => 'unsupported',
            ]);

        $this->assertSame(0, BrainAttachment::count());
    }

    public function test_an_upload_php_refused_for_its_size_says_too_large(): void
    {
        config(['netsendo.brain_attachments.max_image_bytes' => 2 * 1048576]);
        $refused = new UploadedFile('', 'big.jpg', null, UPLOAD_ERR_INI_SIZE, true);

        $response = $this->actingAs($this->user)->upload($refused)
            ->assertStatus(422)
            ->assertJsonPath('reason', 'too_large');

        $this->assertStringNotContainsString(':limit', $response->json('message'));
    }

    public function test_an_upload_broken_on_the_way_or_without_a_file_says_corrupt(): void
    {
        $this->actingAs($this->user);

        $this->upload(new UploadedFile('', 'half.jpg', null, UPLOAD_ERR_PARTIAL, true))
            ->assertStatus(422)->assertJsonPath('reason', 'corrupt');

        $this->postJson(route('brain.api.attachments.store'))
            ->assertStatus(422)->assertJsonPath('reason', 'corrupt');
    }

    public function test_guests_cannot_upload(): void
    {
        $this->post(route('brain.api.attachments.store'), ['file' => $this->file('photo.jpg')])
            ->assertRedirect(route('login'));

        $this->assertSame(0, BrainAttachment::count());
    }

    public function test_only_the_owner_gets_the_file(): void
    {
        $attachment = $this->attachment('photo.jpg');
        $urls = [
            route('brain.attachments.file', $attachment->id),
            route('brain.attachments.thumb', $attachment->id),
        ];

        foreach ($urls as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }

        foreach ($urls as $url) {
            $this->actingAs($this->user)->get($url)->assertOk();
            $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
        }
    }

    public function test_a_photo_is_served_as_a_jpeg_that_cannot_run_anything(): void
    {
        $attachment = $this->attachment('photo.jpg');

        foreach (['file' => 'image.jpg', 'thumb' => 'thumb.jpg'] as $route => $stored) {
            $response = $this->actingAs($this->user)
                ->get(route("brain.attachments.{$route}", $attachment->id))
                ->assertOk()
                ->assertHeader('Content-Type', 'image/jpeg')
                ->assertHeader('X-Content-Type-Options', 'nosniff');

            $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));
            $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
            $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));
            $this->assertSame(realpath($attachment->absolutePath($stored)), $response->baseResponse->getFile()->getRealPath());
        }
    }

    public function test_a_copy_in_the_browser_is_checked_with_the_server(): void
    {
        $photo = $this->attachment('photo.jpg');
        $urls = [
            route('brain.attachments.file', $photo->id),
            route('brain.attachments.thumb', $photo->id),
            route('brain.attachments.file', $this->pdf()->id),
        ];
        $stranger = User::factory()->create();
        $tags = [];

        foreach ($urls as $url) {
            $first = $this->actingAs($this->user)->get($url)->assertOk()->assertHeader('Cache-Control', 'no-cache, private');
            $tags[] = $tag = $first->headers->get('ETag');

            foreach (['If-None-Match' => $tag, 'If-Modified-Since' => $first->headers->get('Last-Modified')] as $header => $value) {
                $this->actingAs($this->user)->get($url, [$header => $value])
                    ->assertStatus(304)
                    ->assertHeader('Cache-Control', 'no-cache, private');
                $this->actingAs($stranger)->get($url, [$header => $value])->assertNotFound();
            }
            $this->actingAs($this->user)->get($url, ['If-None-Match' => '"another"'])->assertOk();
        }

        $this->assertCount(3, array_unique($tags));
    }

    public function test_the_photo_policy_is_the_one_nginx_gives_uploads(): void
    {
        $nginx = base_path('../docker/nginx/default.conf');

        if (! is_file($nginx)) {
            $this->markTestSkipped('The nginx configuration is not part of this checkout.');
        }

        preg_match('/map \$uri \$upload_csp \{\s+default "([^"]+)";/', file_get_contents($nginx), $policy);
        $attachment = $this->attachment('photo.jpg');

        $this->actingAs($this->user)
            ->get(route('brain.attachments.file', $attachment->id))
            ->assertHeader('Content-Security-Policy', $policy[1]);
    }

    public function test_a_pdf_is_served_inline_without_the_sandbox(): void
    {
        $attachment = $this->pdf();

        $response = $this->actingAs($this->user)
            ->get(route('brain.attachments.file', $attachment->id))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeaderMissing('Content-Security-Policy');

        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('report.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_the_download_name_is_safe(): void
    {
        $attachment = $this->attachment('photo.jpg', "a \"b\" \n żółć ½ 100%.png");

        $header = $this->actingAs($this->user)
            ->get(route('brain.attachments.file', $attachment->id))
            ->assertOk()
            ->headers->get('Content-Disposition');

        $this->assertDoesNotMatchRegularExpression('/[^\x20-\x7E]/', $header);
        $this->assertStringStartsWith('inline; filename="a \\"b\\"  zolc  100.jpg"', $header);
        $this->assertStringEndsWith("filename*=utf-8''".rawurlencode('a "b"  żółć ½ 100%.jpg'), $header);
    }

    public function test_a_name_without_latin_letters_still_has_a_readable_fallback(): void
    {
        $attachment = $this->attachment('photo.jpg', '写真.jpg');

        $this->actingAs($this->user)
            ->get(route('brain.attachments.file', $attachment->id))
            ->assertOk()
            ->assertHeader('Content-Disposition', "inline; filename=file.jpg; filename*=utf-8''".rawurlencode('写真.jpg'));
    }

    public function test_a_pdf_has_no_thumbnail(): void
    {
        $attachment = $this->pdf();

        $this->assertNull($attachment->forPanel()['thumb_url']);
        $this->actingAs($this->user)
            ->get(route('brain.attachments.thumb', $attachment->id))
            ->assertNotFound();
    }

    public function test_a_missing_file_answers_404_and_is_marked_unavailable(): void
    {
        $attachment = $this->attachment('photo.jpg');
        Storage::disk('local')->deleteDirectory($attachment->directory);

        $this->actingAs($this->user);
        $this->get(route('brain.attachments.file', $attachment->id))->assertNotFound();
        $this->get(route('brain.attachments.thumb', $attachment->id))->assertNotFound();
        $this->assertFalse($attachment->forPanel()['available']);
    }

    public function test_an_unsent_upload_can_be_removed_by_its_owner(): void
    {
        $unsent = $this->attachment('photo.jpg');
        $sent = $this->attachment('photo.jpg');
        $this->send($this->message(), $sent);

        $this->actingAs(User::factory()->create())
            ->deleteJson(route('brain.api.attachments.destroy', $unsent->id))
            ->assertNotFound();

        $this->actingAs($this->user);
        $this->deleteJson(route('brain.api.attachments.destroy', $sent->id))->assertNotFound();
        Storage::disk('local')->assertExists($unsent->directory.'/image.jpg');

        $this->deleteJson(route('brain.api.attachments.destroy', $unsent->id))->assertOk();

        Storage::disk('local')->assertMissing($unsent->directory);
        Storage::disk('local')->assertExists($sent->directory.'/image.jpg');
        $this->assertSame([$sent->id], BrainAttachment::pluck('id')->all());
    }

    public function test_a_conversation_comes_with_its_files(): void
    {
        $first = $this->attachment('photo.jpg');
        $second = $this->pdf();
        $question = $this->message();
        $this->send($question, $first, $second);
        $answer = $this->message($question->conversation, 'assistant');

        DB::enableQueryLog();
        $response = $this->actingAs($this->user)
            ->getJson(route('brain.api.conversations.show', $question->ai_conversation_id))
            ->assertOk();
        $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'brain_attachments'));

        $messages = collect($response->json('messages'))->keyBy('id');
        $this->assertSame([$first->forPanel(), $second->forPanel()], $messages[$question->id]['attachments']);
        $this->assertSame([], $messages[$answer->id]['attachments']);
        $this->assertStringNotContainsString('directory', $response->getContent());
        $this->assertCount(1, $queries);
    }

    public function test_the_conversation_list_counts_files_of_the_last_message(): void
    {
        $this->withoutVite();
        $question = $this->message();
        $this->send($question, $this->attachment('photo.jpg'), $this->attachment('photo.jpg'));
        $older = $this->message();
        $older->conversation->update(['last_activity_at' => now()->subHour()]);
        $this->send($older, $this->attachment('photo.jpg'));
        $this->travel(1)->minutes();
        $this->message($older->conversation, 'assistant');

        $this->actingAs($this->user)
            ->getJson(route('brain.api.conversations'))
            ->assertOk()
            ->assertJsonPath('data.0.messages.0.attachments_count', 2)
            ->assertJsonPath('data.1.messages.0.attachments_count', 0);

        $this->get(route('brain.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('conversations.0.messages.0.attachments_count', 2)
                ->where('conversations.1.messages.0.attachments_count', 0));
    }

    public function test_the_page_gets_the_limits(): void
    {
        $this->withoutVite();

        $this->actingAs($this->user)
            ->get(route('brain.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Brain/Index')
                ->where('attachments', app(AttachmentStore::class)->limits())
                ->where('attachments.max_files', 5));
    }

    public function test_uploads_are_throttled(): void
    {
        $this->actingAs($this->user);

        for ($i = 0; $i < 30; $i++) {
            $this->postJson(route('brain.api.attachments.store'))->assertStatus(422);
        }

        $this->postJson(route('brain.api.attachments.store'))->assertStatus(429);
    }

    public function test_uploads_have_a_counter_of_their_own(): void
    {
        $this->actingAs($this->user);

        // Allows six a minute, and counts without a name of its own
        for ($i = 0; $i < 6; $i++) {
            $this->post(route('verification.send'))->assertRedirect();
        }
        $this->post(route('verification.send'))->assertStatus(429);

        for ($i = 0; $i < 30; $i++) {
            $this->postJson(route('brain.api.attachments.store'))->assertStatus(422);
        }

        $this->travel(2)->minutes();
        for ($i = 0; $i < 6; $i++) {
            $this->postJson(route('brain.api.attachments.store'))->assertStatus(422);
        }
        $this->post(route('verification.send'))->assertRedirect();
    }

    private function upload(UploadedFile $file): TestResponse
    {
        return $this->postJson(route('brain.api.attachments.store'), ['file' => $file]);
    }

    private function file(string $fixture, ?string $name = null): UploadedFile
    {
        return new UploadedFile($this->fixture($fixture), $name ?? $fixture, null, null, true);
    }

    private function fixture(string $name): string
    {
        return base_path('tests/Fixtures/brain-attachments/'.$name);
    }

    private function attachment(string $fixture, ?string $name = null): BrainAttachment
    {
        return app(AttachmentStore::class)->store($this->user, $this->fixture($fixture), $name ?? $fixture, 'web');
    }

    /** A PDF row with its file, so these tests do not need poppler */
    private function pdf(): BrainAttachment
    {
        $directory = BrainAttachment::ROOT.'/'.$this->user->id.'/pdf';
        Storage::disk('local')->put($directory.'/file.pdf', file_get_contents($this->fixture('three-pages.pdf')));

        return BrainAttachment::create([
            'user_id' => $this->user->id,
            'channel' => 'web',
            'kind' => BrainAttachment::KIND_PDF,
            'original_name' => 'report',
            'size' => filesize($this->fixture('three-pages.pdf')),
            'pages' => 3,
            'directory' => $directory,
        ]);
    }

    private function message(?AiConversation $conversation = null, string $role = 'user'): AiConversationMessage
    {
        $conversation ??= AiConversation::create([
            'user_id' => $this->user->id,
            'channel' => 'web',
            'status' => 'active',
            'last_activity_at' => now(),
        ]);

        return $conversation->messages()->create(['role' => $role, 'content' => 'Look at this']);
    }

    private function send(AiConversationMessage $message, BrainAttachment ...$attachments): void
    {
        foreach ($attachments as $attachment) {
            $attachment->update([
                'ai_conversation_id' => $message->ai_conversation_id,
                'ai_conversation_message_id' => $message->id,
            ]);
        }
    }
}
