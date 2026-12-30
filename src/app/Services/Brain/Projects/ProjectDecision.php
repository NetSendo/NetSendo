<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;

/** Which project a conversation works in after a message, and what the owner is told. */
final readonly class ProjectDecision
{
    public function __construct(
        public ?BrainProject $project,
        public string $choice,
        public ?string $notice,
        public ?int $otherId,
        public ?string $otherName,
    ) {}

    /**
     * @return array{id: ?int, name: ?string, choice: string, notice: ?string, notice_text: ?string, other: ?array{id: ?int, name: string}}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->project?->id,
            'name' => $this->project?->name,
            'choice' => $this->choice,
            'notice' => $this->notice,
            'notice_text' => $this->notice === null ? null : __("brain.projects.notice.{$this->notice}", [
                'name' => (string) $this->project?->name,
                'other' => (string) $this->otherName,
            ]),
            // A project that is gone has a name and no id any more
            'other' => $this->otherName === null ? null : ['id' => $this->otherId, 'name' => $this->otherName],
        ];
    }
}
