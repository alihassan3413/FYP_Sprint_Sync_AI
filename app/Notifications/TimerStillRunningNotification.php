<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Notification;

final class TimerStillRunningNotification extends Notification
{
    public function __construct(
        private readonly string $work,
        private readonly int $pauseInMinutes,
        private readonly string $url,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, string>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'timer_still_running',
            'title' => "Still working on {$this->work}?",
            'message' => "SprintSync hasn't heard from you for a while. Your timer will pause in {$this->pauseInMinutes} minutes unless you open SprintSync or SprintSync Desktop.",
            'url' => $this->url,
        ];
    }
}
