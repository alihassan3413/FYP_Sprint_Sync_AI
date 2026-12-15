<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Http\Requests;

use App\Modules\TimeTracking\Data\ActivityWindow;
use App\Modules\TimeTracking\Models\TimeEntry;
use Carbon\CarbonImmutable;

/**
 * One window of activity-pattern numbers from SprintSync Desktop: counts and
 * gap timings only (no keys, positions, apps or sites). Apps from before the
 * percentiles were added send only the average and its variation.
 */
final class ActivitySignalRequest extends TimeRequest
{
    public const LEGACY_MAX_VARIATION_BP = 300;

    public function authorize(): bool
    {
        return $this->user()->can('track', [TimeEntry::class, $this->workspace()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'window_start' => ['required', 'date', 'after:'.now()->subHours(TimerOperationRequest::MAX_DELAY_HOURS)->toIso8601String()],
            'window_end' => ['required', 'date', 'after:window_start', 'before_or_equal:'.now()->addMinutes(2)->toIso8601String()],
            'resets' => ['required', 'integer', 'between:0,100000'],
            'mean_gap_ms' => ['required', 'integer', 'between:0,86400000'],
            'variation_bp' => ['required', 'integer', 'between:0,1000000'],
            'gaps' => ['sometimes', 'integer', 'between:0,100000'],
            'p10_gap_ms' => ['required_with:gaps', 'integer', 'between:0,86400000'],
            'median_gap_ms' => ['required_with:gaps', 'integer', 'between:0,86400000', 'gte:p10_gap_ms'],
            'p90_gap_ms' => ['required_with:gaps', 'integer', 'between:0,86400000', 'gte:median_gap_ms'],
        ];
    }

    public function window(): ActivityWindow
    {
        $start = CarbonImmutable::parse((string) $this->validated('window_start'))->utc();
        $end = CarbonImmutable::parse((string) $this->validated('window_end'))->utc();
        $resets = (int) $this->validated('resets');

        if ($this->has('gaps')) {
            return new ActivityWindow($start, $end, $resets, (int) $this->validated('gaps'), (int) $this->validated('p10_gap_ms'), (int) $this->validated('median_gap_ms'), (int) $this->validated('p90_gap_ms'));
        }

        $mean = (int) $this->validated('mean_gap_ms');
        $even = (int) $this->validated('variation_bp') <= self::LEGACY_MAX_VARIATION_BP;

        return new ActivityWindow($start, $end, $resets, max(0, $resets - 1), $even ? $mean : 0, $mean, $even ? $mean : PHP_INT_MAX);
    }
}
