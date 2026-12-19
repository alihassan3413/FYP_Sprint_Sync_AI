<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Actions;

use App\Modules\TimeTracking\Data\TimerState;
use App\Modules\TimeTracking\Events\TeamTimerChanged;
use App\Modules\TimeTracking\Models\TimeSession;
use App\Modules\TimeTracking\Support\TimePolicies;
use App\Notifications\TimerStillRunningNotification;
use Carbon\CarbonImmutable;

final class GuardSilentTimerAction
{
    public const int PAUSE_AFTER_WARNING_SECONDS = 900;

    public function __construct(
        private readonly TimePolicies $policies,
        private readonly IdlePauseTimerAction $idlePause,
    ) {}

    public function handle(TimeSession $session, ?CarbonImmutable $now = null): ?string
    {
        $now ??= CarbonImmutable::now();

        if ($session->state !== TimerState::Running) {
            return null;
        }

        $silentSeconds = $this->policies->at($session->workspace_id, $now)->silentTimerSeconds;
        $lastSignal = CarbonImmutable::instance($session->lastSignalAt());

        if ($lastSignal->addSeconds($silentSeconds)->greaterThan($now)) {
            return null;
        }

        if ($session->silence_warned_at === null) {
            $warned = TimeSession::query()->whereKey($session->getKey())->whereNull('silence_warned_at')->toBase()->update(['silence_warned_at' => $now]);

            if ($warned === 1) {
                $session->person->user?->notify(new TimerStillRunningNotification(
                    $session->task_title ?? $session->project_name,
                    intdiv(self::PAUSE_AFTER_WARNING_SECONDS, 60),
                    route('workspace.time.index', $session->workspace->slug),
                ));
            }

            return 'warned';
        }

        if (CarbonImmutable::instance($session->silence_warned_at)->addSeconds(self::PAUSE_AFTER_WARNING_SECONDS)->greaterThan($now)) {
            return null;
        }

        if (! $this->idlePause->fromServer($session, $lastSignal, $now, $silentSeconds)) {
            return null;
        }

        TeamTimerChanged::dispatch($session->workspace_id, $session->person->public_id);

        return 'paused';
    }
}
