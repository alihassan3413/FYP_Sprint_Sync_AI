<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Data;

use Carbon\CarbonImmutable;

final readonly class ActivityWindow
{
    public CarbonImmutable $start;

    public CarbonImmutable $end;

    public function __construct(
        CarbonImmutable $start,
        CarbonImmutable $end,
        public int $resets,
        public int $gaps,
        public int $p10GapMs,
        public int $medianGapMs,
        public int $p90GapMs,
    ) {
        $this->start = $start->utc();
        $this->end = $end->utc();
    }

    public function seconds(): int
    {
        return max(0, $this->end->getTimestamp() - $this->start->getTimestamp());
    }
}
