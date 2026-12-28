<?php

namespace App\Services\Crm;

use App\Models\CrmTask;
use App\Models\UserCalendarConnection;
use App\Models\UserZoomConnection;
use App\Services\GoogleCalendarService;
use App\Services\ZoomMeetingService;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Removes the Google Calendar event and the Zoom meeting of a task. It works from plain
 * values, so it can also run after the task row is gone.
 */
class CrmTaskExternalCleanup
{
    public function __construct(private GoogleCalendarService $calendar, private ZoomMeetingService $zoom) {}

    /**
     * A null calendar_id means the calendar of the user's connection.
     *
     * @return array{task_id: int, user_id: int, calendar_event_id: ?string, calendar_id: ?string, zoom_meeting_id: ?string}
     */
    public static function linksOf(CrmTask $task): array
    {
        return [
            'task_id' => $task->id,
            'user_id' => $task->user_id,
            'calendar_event_id' => $task->google_calendar_event_id,
            'calendar_id' => $task->google_calendar_id,
            'zoom_meeting_id' => $task->zoom_meeting_id,
        ];
    }

    /**
     * @param  array<int, int>  $taskIds
     * @return array<int, array<string, int|string|null>> the tasks that have an event or a meeting
     */
    public static function linksAmong(array $taskIds): array
    {
        return CrmTask::whereKey($taskIds)
            ->get()
            ->map(fn (CrmTask $task) => self::linksOf($task))
            ->filter(fn (array $links) => filled($links['calendar_event_id']) || filled($links['zoom_meeting_id']))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, int|string|null>  $links  as given by linksOf()
     * @return bool true when nothing is left outside
     */
    public function remove(array $links): bool
    {
        // Both are asked before the answers are combined: one failing must not skip the other
        $eventGone = $this->removeEvent($links);
        $meetingGone = $this->removeMeeting($links);

        return $eventGone && $meetingGone;
    }

    private function removeEvent(array $links): bool
    {
        if (empty($links['calendar_event_id'])) {
            return true;
        }

        return $this->attempt('calendar event', $links['task_id'], function () use ($links) {
            $connection = UserCalendarConnection::where('user_id', $links['user_id'])
                ->active()
                ->orderByDesc('auto_sync_tasks')
                ->first();

            return $connection ? $this->calendar->deleteEvent(
                $links['calendar_event_id'],
                $links['calendar_id'] ?? $connection->calendar_id,
                $connection,
            ) : null;
        });
    }

    private function removeMeeting(array $links): bool
    {
        if (empty($links['zoom_meeting_id'])) {
            return true;
        }

        return $this->attempt('Zoom meeting', $links['task_id'], function () use ($links) {
            $connection = UserZoomConnection::forUser($links['user_id'])->active()->first();

            return $connection ? $this->zoom->deleteMeeting($links['zoom_meeting_id'], $connection) : null;
        });
    }

    /** @param  Closure(): ?bool  $delete  null when the account is no longer connected */
    private function attempt(string $what, int $taskId, Closure $delete): bool
    {
        try {
            $deleted = $delete();
            $error = match ($deleted) {
                true => null,
                false => 'refused by the service',
                null => 'no active connection',
            };
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        if ($error !== null) {
            Log::warning("Failed to delete the {$what} of a task", ['task_id' => $taskId, 'error' => $error]);
        }

        return $error === null;
    }
}
