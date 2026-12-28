<?php

namespace App\Services\Brain\Operator;

use App\Licensing\Feature;
use App\Models\BrainConnection;
use App\Models\BrainOperatorSettings;
use App\Models\User;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use App\Services\LicenseService;

/** Whether Brain may use the connected tools itself, for this user and in this channel. */
final class OperatorAvailability
{
    /** The chat in the panel, as BrainController::chatChannel() names it */
    public const PANEL_CHANNEL = 'web';

    public function __construct(private LicenseService $license) {}

    /** Null when it may, otherwise the first thing in the way. */
    public function reason(User $user, string $channel): ?string
    {
        return match (true) {
            ! config('netsendo.brain_tools.enabled') => 'switched_off',
            ! $this->license->allows(Feature::BrainExternalTools) => 'no_licence',
            ! $user->isAdmin() => 'not_owner',
            $channel !== self::PANEL_CHANNEL => 'channel',
            BrainOperatorSettings::forOwner($user->id)->isStopped() => 'stopped',
            ! $this->hasTool($user) => 'no_tools',
            default => null,
        };
    }

    public function available(User $user, string $channel): bool
    {
        return $this->reason($user, $channel) === null;
    }

    /** BrainConnection::isUsable() and isPaused(), BrainConnectionTool::isEnabled(), as a query */
    private function hasTool(User $user): bool
    {
        return BrainConnection::forOwner($user->id)
            ->where('status', ConnectionStatus::Connected)
            ->whereNull('paused_at')
            ->whereHas('tools', fn ($tools) => $tools->where('level', '!=', ToolLevel::Off)->whereNull('missing_at'))
            ->exists();
    }
}
