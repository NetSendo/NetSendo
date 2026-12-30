<?php

namespace Tests\Feature\Brain\Attachments;

use App\Models\AiConversation;
use App\Models\BrainAttachment;
use App\Models\User;
use App\Services\Brain\Attachments\AttachmentStore;
use App\Services\CronScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class AttachmentCleanupTest extends TestCase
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

    public function test_deleting_a_conversation_removes_its_files(): void
    {
        [$conversation, $sent] = $this->sentAttachment();
        [, $other] = $this->sentAttachment();

        $this->actingAs($this->user)
            ->deleteJson(route('brain.api.conversations.destroy', $conversation->id))
            ->assertOk();

        Storage::disk('local')->assertMissing($sent->directory);
        $this->assertModelMissing($sent);
        Storage::disk('local')->assertExists($other->directory.'/image.jpg');
        $this->assertModelExists($other);
    }

    public function test_a_folder_that_stays_does_not_keep_a_conversation_from_being_deleted(): void
    {
        [$conversation, $first] = $this->sentAttachment();
        $second = $this->attachment();
        $second->update([
            'ai_conversation_id' => $conversation->id,
            'ai_conversation_message_id' => $first->ai_conversation_message_id,
        ]);
        $this->folderCannotBeRemoved($first->directory);
        Log::spy();

        $this->actingAs($this->user)
            ->deleteJson(route('brain.api.conversations.destroy', $conversation->id))
            ->assertOk();

        $this->assertModelMissing($conversation);
        $this->assertSame(0, BrainAttachment::count());
        Storage::disk('local')->assertExists($first->directory.'/image.jpg');
        Storage::disk('local')->assertMissing($second->directory);
        Log::shouldHaveReceived('warning')->once()
            ->with(Mockery::any(), ['folder' => $first->directory]);
    }

    public function test_unsent_uploads_go_after_a_day(): void
    {
        $old = $this->attachment(hoursAgo: 25);
        $recent = $this->attachment(hoursAgo: 23);
        [, $sent] = $this->sentAttachment(hoursAgo: 25);

        $this->assertSame(1, app(AttachmentStore::class)->removeUnsent());

        $this->assertModelMissing($old);
        Storage::disk('local')->assertMissing($old->directory);
        $this->assertModelExists($recent);
        $this->assertModelExists($sent);
        Storage::disk('local')->assertExists([$recent->directory.'/image.jpg', $sent->directory.'/image.jpg']);
    }

    public function test_one_upload_that_cannot_be_removed_does_not_stop_the_others(): void
    {
        $stuck = $this->attachment(hoursAgo: 25);
        $next = $this->attachment(hoursAgo: 25);
        $this->folderCannotBeRemoved($stuck->directory);
        Log::spy();

        $this->assertSame(1, app(AttachmentStore::class)->removeUnsent());

        $this->assertModelExists($stuck);
        $this->assertModelMissing($next);
        Log::shouldHaveReceived('warning')->once()
            ->with(Mockery::any(), Mockery::on(fn (array $context) => $context['attachment_id'] === $stuck->id));
    }

    public function test_folders_without_a_row_go_after_a_day(): void
    {
        $kept = $this->attachment(hoursAgo: 25);
        $this->age($kept->directory, 25);
        $old = $this->orphan($this->user->id.'/old', hoursAgo: 25);
        $recent = $this->orphan($this->user->id.'/recent', hoursAgo: 23);
        // A deleted user's rows go with them, the folders stay
        $gone = User::factory()->create();
        $left = app(AttachmentStore::class)->store($gone, $this->fixture('photo.jpg'), 'photo.jpg', 'web');
        $this->age($left->directory, 25);
        $gone->delete();
        $this->assertModelMissing($left);

        $this->assertSame(2, app(AttachmentStore::class)->removeOrphans());

        Storage::disk('local')->assertMissing([$old, $left->directory]);
        Storage::disk('local')->assertExists([$recent.'/image.jpg', $kept->directory.'/image.jpg']);
    }

    public function test_one_folder_that_cannot_be_removed_does_not_stop_the_others(): void
    {
        $stuck = $this->orphan($this->user->id.'/a', hoursAgo: 25);
        $next = $this->orphan($this->user->id.'/b', hoursAgo: 25);
        $this->folderCannotBeRemoved($stuck);
        Log::spy();

        $this->assertSame(1, app(AttachmentStore::class)->removeOrphans());

        Storage::disk('local')->assertExists($stuck.'/image.jpg');
        Storage::disk('local')->assertMissing($next);
        Log::shouldHaveReceived('warning')->once()->with(Mockery::any(), ['folder' => $stuck]);
    }

    public function test_a_user_folder_that_cannot_be_listed_does_not_stop_the_sweep(): void
    {
        $this->orphan('0/locked', hoursAgo: 25);
        $next = $this->orphan($this->user->id.'/old', hoursAgo: 25);
        $locked = Storage::disk('local')->path(BrainAttachment::ROOT.'/0');
        chmod($locked, 0000);
        Log::spy();

        try {
            if (is_readable($locked)) {
                $this->markTestSkipped('this user can read every folder');
            }

            $this->assertSame(1, app(AttachmentStore::class)->removeOrphans());
        } finally {
            chmod($locked, 0755);
        }

        Storage::disk('local')->assertMissing($next);
        Log::shouldHaveReceived('warning')->once()->with(
            Mockery::any(),
            Mockery::on(fn (array $context) => $context['folder'] === BrainAttachment::ROOT.'/0'),
        );
    }

    public function test_the_daily_maintenance_calls_both(): void
    {
        $unsent = $this->attachment(hoursAgo: 25);
        $orphan = $this->orphan($this->user->id.'/old', hoursAgo: 25);

        app(CronScheduleService::class)->runDailyMaintenance();

        $this->assertModelMissing($unsent);
        Storage::disk('local')->assertMissing([$unsent->directory, $orphan]);
    }

    private function attachment(int $hoursAgo = 0): BrainAttachment
    {
        $attachment = app(AttachmentStore::class)->store($this->user, $this->fixture('photo.jpg'), 'photo.jpg', 'web');
        $attachment->forceFill(['created_at' => now()->subHours($hoursAgo)])->save();

        return $attachment;
    }

    /** @return array{AiConversation, BrainAttachment} */
    private function sentAttachment(int $hoursAgo = 0): array
    {
        $conversation = AiConversation::create(['user_id' => $this->user->id, 'channel' => 'web']);
        $message = $conversation->messages()->create(['role' => 'user', 'content' => 'Look']);
        $attachment = $this->attachment($hoursAgo);
        $attachment->update(['ai_conversation_id' => $conversation->id, 'ai_conversation_message_id' => $message->id]);

        return [$conversation, $attachment];
    }

    private function orphan(string $name, int $hoursAgo): string
    {
        $folder = BrainAttachment::ROOT.'/'.$name;
        Storage::disk('local')->put($folder.'/image.jpg', file_get_contents($this->fixture('photo.jpg')));
        $this->age($folder, $hoursAgo);

        return $folder;
    }

    private function age(string $folder, int $hours): void
    {
        touch(Storage::disk('local')->path($folder), now()->subHours($hours)->getTimestamp());
    }

    private function folderCannotBeRemoved(string $folder): void
    {
        $real = Storage::disk('local');
        $disk = Mockery::mock($real);
        $disk->shouldReceive('deleteDirectory')->andReturnUsing(
            fn (string $path) => $path !== $folder && $real->deleteDirectory($path),
        );
        Storage::set('local', $disk);
    }

    private function fixture(string $name): string
    {
        return base_path('tests/Fixtures/brain-attachments/'.$name);
    }
}
