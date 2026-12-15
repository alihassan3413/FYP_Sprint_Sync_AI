<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Models;

use App\Modules\Tasks\Models\Task;
use App\Modules\TimeTracking\Data\PlanItemStatus;
use App\Support\Models\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property int $daily_plan_id
 * @property int $workspace_id
 * @property int $person_id
 * @property int|null $task_id
 * @property int|null $project_id
 * @property string $title
 * @property string|null $project_name
 * @property PlanItemStatus $status
 * @property int $position
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 */
final class DailyPlanItem extends Model
{
    use HasPublicId;

    protected $guarded = ['id', 'public_id'];

    protected function casts(): array
    {
        return ['status' => PlanItemStatus::class, 'started_at' => 'datetime', 'completed_at' => 'datetime', 'position' => 'integer'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(DailyPlan::class, 'daily_plan_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
