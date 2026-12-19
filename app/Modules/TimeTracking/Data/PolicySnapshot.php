<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Data;

use App\Modules\TimeTracking\Models\TimePolicy;
use Carbon\CarbonInterface;

/**
 * The time rules in force at one moment. Every feature defaults to off: with
 * no policy saved, time tracking behaves exactly as before.
 */
final readonly class PolicySnapshot
{
    public const int DEFAULT_MAX_TIMER_SECONDS = 57600;

    public const int DEFAULT_SILENT_TIMER_SECONDS = 3600;

    public function __construct(
        public ?string $version = null,
        public ?CarbonInterface $effectiveFrom = null,
        public bool $idleEnabled = false,
        public ?int $idleSeconds = null,
        public ?int $weeklyTargetSeconds = null,
        public bool $lunchEnabled = false,
        public ?int $lunchAllowanceSeconds = null,
        public OvertimeMode $overtimeMode = OvertimeMode::TrackOnly,
        public bool $integrityEnabled = false,
        public ?int $autoStopAfterShiftSeconds = null,
        public int $maxTimerSeconds = self::DEFAULT_MAX_TIMER_SECONDS,
        public int $silentTimerSeconds = self::DEFAULT_SILENT_TIMER_SECONDS,
        public int $lunchToleranceSeconds = 0,
        public int $idleAutoAcceptSeconds = 0,
    ) {}

    public static function fromModel(?TimePolicy $policy): self
    {
        if ($policy === null) {
            return new self;
        }

        return new self(
            version: $policy->public_id,
            effectiveFrom: $policy->effective_from,
            idleEnabled: $policy->idle_enabled && $policy->idle_seconds !== null,
            idleSeconds: $policy->idle_seconds,
            weeklyTargetSeconds: $policy->weekly_target_seconds,
            lunchEnabled: $policy->lunch_enabled && $policy->lunch_allowance_seconds !== null,
            lunchAllowanceSeconds: $policy->lunch_allowance_seconds,
            overtimeMode: $policy->overtime_mode,
            integrityEnabled: $policy->integrity_enabled,
            autoStopAfterShiftSeconds: $policy->auto_stop_after_shift_seconds,
            maxTimerSeconds: $policy->max_timer_seconds ?? self::DEFAULT_MAX_TIMER_SECONDS,
            silentTimerSeconds: $policy->silent_timer_seconds ?? self::DEFAULT_SILENT_TIMER_SECONDS,
            lunchToleranceSeconds: (int) $policy->lunch_tolerance_seconds,
            idleAutoAcceptSeconds: (int) $policy->idle_auto_accept_seconds,
        );
    }

    /**
     * For clients (the time page, SprintSync Desktop): what applies, nothing more.
     *
     * @return array{version: string|null, idle_enabled: bool, idle_seconds: int|null, weekly_target_seconds: int|null, lunch_enabled: bool, lunch_allowance_seconds: int|null, overtime_mode: string, integrity_enabled: bool, auto_stop_after_shift_seconds: int|null, max_timer_seconds: int, silent_timer_seconds: int, lunch_tolerance_seconds: int, idle_auto_accept_seconds: int}
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'idle_enabled' => $this->idleEnabled,
            'idle_seconds' => $this->idleEnabled ? $this->idleSeconds : null,
            'weekly_target_seconds' => $this->weeklyTargetSeconds,
            'lunch_enabled' => $this->lunchEnabled,
            'lunch_allowance_seconds' => $this->lunchEnabled ? $this->lunchAllowanceSeconds : null,
            'overtime_mode' => $this->overtimeMode->value,
            'integrity_enabled' => $this->integrityEnabled,
            'auto_stop_after_shift_seconds' => $this->autoStopAfterShiftSeconds,
            'max_timer_seconds' => $this->maxTimerSeconds,
            'silent_timer_seconds' => $this->silentTimerSeconds,
            'lunch_tolerance_seconds' => $this->lunchToleranceSeconds,
            'idle_auto_accept_seconds' => $this->idleAutoAcceptSeconds,
        ];
    }
}
