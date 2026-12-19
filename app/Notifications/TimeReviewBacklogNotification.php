<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Notification;

final class TimeReviewBacklogNotification extends Notification
{
    public function __construct(
        private readonly int $open,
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
            'type' => 'time_review_backlog',
            'title' => "{$this->open} time reviews are waiting",
            'message' => 'Time reviews are piling up. Decide them on the Time page, or set lunch and idle tolerances in Time settings so small overruns are decided for you.',
            'url' => $this->url,
        ];
    }
}
