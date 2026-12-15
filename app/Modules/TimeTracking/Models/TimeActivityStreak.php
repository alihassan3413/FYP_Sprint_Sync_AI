<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int $person_id
 * @property Carbon $started_at
 * @property Carbon $ended_at
 * @property int $windows
 * @property int $gaps
 * @property int $resets
 * @property int $median_gap_ms
 * @property int|null $time_review_id
 */
final class TimeActivityStreak extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime', 'windows' => 'integer', 'gaps' => 'integer', 'resets' => 'integer', 'median_gap_ms' => 'integer'];
    }
}
