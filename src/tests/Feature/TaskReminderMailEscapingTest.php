<?php

namespace Tests\Feature;

use App\Mail\TaskReminderMail;
use App\Models\CrmTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A task title is free text, and some titles come from outside the panel (the name of
 * a person who booked a meeting, a placeholder filled by an automation). The reminder
 * e-mail printed it as HTML.
 */
class TaskReminderMailEscapingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_reminder_prints_the_task_title_as_text(): void
    {
        $user = User::factory()->create();

        $task = CrmTask::create([
            'user_id' => $user->id,
            'owner_id' => $user->id,
            'title' => 'Call <a href="https://evil.example">Anna</a>',
            'type' => 'call',
            'priority' => 'high',
            'status' => 'pending',
            'due_date' => now()->addHour(),
        ]);

        $html = (new TaskReminderMail($task))->render();

        $this->assertStringNotContainsString('<a href="https://evil.example">', $html);
        $this->assertStringContainsString('Call &lt;a href=&quot;https://evil.example&quot;&gt;Anna&lt;/a&gt;', $html);
    }
}
