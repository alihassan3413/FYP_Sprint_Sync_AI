/**
 * Activity integrity sampling, only while the workspace has it on and a
 * timer is running. The only input is the OS idle clock (seconds since the
 * computer was last used), read once a second. When it goes back to zero, the
 * computer was used: that moment is kept in memory. Nothing about which keys,
 * where the mouse was, or which app or site is ever read.
 *
 * Every WINDOW_MS the gaps between those moments become a few numbers (how
 * many, how far apart, how regular) and are sent to SprintSync,
 * which decides with its own thresholds, across consecutive windows, whether
 * it looks machine-made. The individual moments never leave this computer.
 */
export const WINDOW_MS = 10 * 60_000;

export interface ActivityWindow {
    windowStart: number;
    windowEnd: number;
    resets: number;
    gaps: number;
    meanGapMs: number;
    /** Coefficient of variation of the gaps, in basis points (100 = 1%). */
    variationBp: number;
    p10GapMs: number;
    medianGapMs: number;
    p90GapMs: number;
}

export class ActivityMonitor {
    private resets: number[] = [];
    private previousReset: number | null = null;
    private lastIdle: number | null = null;
    private windowStart: number | null = null;

    /** Feed one reading of the OS idle clock (seconds). Returns a finished window, if one is due. */
    sample(idleSeconds: number, nowMs: number): ActivityWindow | null {
        this.windowStart ??= nowMs;

        if (this.lastIdle !== null && idleSeconds < this.lastIdle) {
            this.resets.push(nowMs - idleSeconds * 1000);
        }

        this.lastIdle = idleSeconds;

        if (nowMs - this.windowStart < WINDOW_MS) {
            return null;
        }

        const window = summarise(this.resets, this.windowStart, nowMs, this.previousReset);
        this.previousReset = this.resets.at(-1) ?? this.previousReset;
        this.resets = [];
        this.windowStart = nowMs;

        return window;
    }

    /** Timer stopped or integrity turned off: forget everything. */
    reset(): void {
        this.resets = [];
        this.previousReset = null;
        this.lastIdle = null;
        this.windowStart = null;
    }
}

export function summarise(resets: number[], windowStart: number, windowEnd: number, previousReset: number | null = null): ActivityWindow {
    const times = previousReset === null ? resets : [previousReset, ...resets];
    const gaps = times.slice(1).map((time, index) => time - times[index]!);
    const base = { windowStart, windowEnd, resets: resets.length, gaps: gaps.length };

    if (gaps.length === 0) {
        return { ...base, meanGapMs: 0, variationBp: 0, p10GapMs: 0, medianGapMs: 0, p90GapMs: 0 };
    }

    const mean = gaps.reduce((sum, gap) => sum + gap, 0) / gaps.length;
    const deviation = Math.sqrt(gaps.reduce((sum, gap) => sum + (gap - mean) ** 2, 0) / gaps.length);
    const sorted = [...gaps].sort((a, b) => a - b);
    const quantile = (q: number) => Math.round(sorted[Math.round(q * (sorted.length - 1))]!);

    return {
        ...base,
        meanGapMs: Math.round(mean),
        variationBp: mean === 0 ? 0 : Math.round((deviation / mean) * 10_000),
        p10GapMs: quantile(0.1),
        medianGapMs: quantile(0.5),
        p90GapMs: quantile(0.9),
    };
}
