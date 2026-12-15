<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Models;

use App\Models\User;
use App\Modules\Attachments\Models\Attachment;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\Sprint;
use App\Modules\Tasks\Database\Factories\TaskFactory;
use App\Modules\Workspace\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id opaque id for other modules' URLs and payloads (time tracking); its own routes still use id
 * @property string $title
 * @property string|null $description
 * @property int $board_column_id
 * @property Carbon|null $due_date
 * @property Carbon|null $completed_at
 * @property int|null $estimate_minutes
 * @property int $project_id
 * @property int|null $sprint_id
 * @property int $workspace_id
 * @property int|null $assigned_to
 */
final class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory, HasUlids;

    /**
     * public_id is generated on create; the integer key and the existing
     * numeric routes are unchanged.
     *
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected $fillable = [
        'title',
        'description',
        'board_column_id',
        'due_date',
        'estimate_minutes',
        'completed_at',
        'project_id',
        'sprint_id',
        'workspace_id',
        'assigned_to',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'completed_at' => 'datetime',
            'estimate_minutes' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function sprint(): BelongsTo
    {
        return $this->belongsTo(Sprint::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function boardColumn(): BelongsTo
    {
        return $this->belongsTo(BoardColumn::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(TaskComment::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function isAssignedTo(User $user): bool
    {
        return $this->assigned_to === $user->id;
    }

    public static function todayIn(Workspace $workspace): string
    {
        return CarbonImmutable::now($workspace->timezone)->toDateString();
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereHas('boardColumn', fn (Builder $column) => $column->where('is_done', false));
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->whereHas('boardColumn', fn (Builder $column) => $column->where('is_done', true));
    }

    public function scopeOverdue(Builder $query, Workspace $workspace): Builder
    {
        return $query->open()->whereNotNull('due_date')->whereDate('due_date', '<', self::todayIn($workspace));
    }

    public function scopeDueToday(Builder $query, Workspace $workspace): Builder
    {
        return $query->whereDate('due_date', self::todayIn($workspace));
    }

    public function scopeDueWithin(Builder $query, Workspace $workspace, int $days): Builder
    {
        $today = CarbonImmutable::parse(self::todayIn($workspace));

        return $query->whereDate('due_date', '>=', $today->toDateString())->whereDate('due_date', '<=', $today->addDays($days - 1)->toDateString());
    }

    public function isCompleted(): bool
    {
        return (bool) $this->boardColumn?->is_done;
    }

    public function isOverdue(Workspace $workspace): bool
    {
        return ! $this->isCompleted() && $this->due_date !== null && $this->due_date->toDateString() < self::todayIn($workspace);
    }

    /**
     * Days between the task appearing and landing in a done column.
     */
    public function cycleTimeInDays(): ?int
    {
        if ($this->completed_at === null || $this->created_at === null) {
            return null;
        }

        return (int) $this->created_at->startOfDay()->diffInDays($this->completed_at->startOfDay());
    }

    protected static function newFactory(): TaskFactory
    {
        return TaskFactory::new();
    }
}
