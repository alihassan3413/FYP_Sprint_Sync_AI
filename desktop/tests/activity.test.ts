import { describe, expect, it } from 'vitest';

import { ActivityMonitor, summarise, WINDOW_MS, type ActivityWindow } from '../src/main/activity';

function seeded(seed: number) {
    let state = seed;

    return () => {
        state = (state * 1_103_515_245 + 12_345) % 2 ** 31;

        return state / 2 ** 31;
    };
}

function inputsEvery(gapMs: () => number, untilMs: number): number[] {
    const times: number[] = [];

    for (let time = gapMs(); time < untilMs; time += gapMs()) {
        times.push(time);
    }

    return times;
}

function windowsFrom(inputs: number[], durationMs: number): ActivityWindow[] {
    const monitor = new ActivityMonitor();
    const windows: ActivityWindow[] = [];
    let next = 0;
    let lastInput = 0;

    for (let now = 0; now <= durationMs; now += 1000) {
        while (next < inputs.length && inputs[next]! <= now) {
            lastInput = inputs[next]!;
            next++;
        }

        const window = monitor.sample(Math.floor((now - lastInput) / 1000), now);

        if (window) {
            windows.push(window);
        }
    }

    return windows;
}

export const datasets = {
    exactJiggler: () => inputsEvery(() => 30_000, 3 * WINDOW_MS),
    jitteredJiggler: () => {
        const random = seeded(7);

        return inputsEvery(() => 29_000 + random() * 3000, 3 * WINDOW_MS);
    },
    humanWork: () => {
        const random = seeded(11);
        const pattern = [8_000, 43_000, 80_000, 14_000, 120_000, 36_000];
        const times: number[] = [];
        let time = 0;

        while (time < 3 * WINDOW_MS) {
            for (let burst = 0; burst < 5 + Math.floor(random() * 20); burst++) {
                time += 300 + random() * 1700;
                times.push(time);
            }
            time += pattern[Math.floor(random() * pattern.length)]! * (0.6 + random() * 0.8);
            times.push(time);
        }

        return times;
    },
    fastTyping: () => {
        const random = seeded(3);

        return inputsEvery(() => 150 + random() * 2500, 3 * WINDOW_MS);
    },
    longIdle: () => [5_000, 2 * WINDOW_MS + 30_000],
    ambiguous: () => {
        const random = seeded(5);

        return inputsEvery(() => 20_000 + random() * 25_000, 3 * WINDOW_MS);
    },
};

const regular = (window: ActivityWindow) => window.medianGapMs >= 5000 && window.p10GapMs >= window.medianGapMs - Math.max(window.medianGapMs * 0.12, 2000) && window.p90GapMs <= window.medianGapMs + Math.max(window.medianGapMs * 0.12, 2000);

describe('activity summary', () => {
    it('a fixed beat is perfectly regular', () => {
        const resets = Array.from({ length: 21 }, (_, i) => i * 30_000);

        expect(summarise(resets, 0, WINDOW_MS)).toMatchObject({ resets: 21, gaps: 20, meanGapMs: 30_000, variationBp: 0, p10GapMs: 30_000, medianGapMs: 30_000, p90GapMs: 30_000 });
    });

    it('human use is irregular', () => {
        const gaps = [800, 1200, 45_000, 900, 15_000, 3000, 120_000, 700];
        const resets = gaps.reduce<number[]>((times, gap) => [...times, (times.at(-1) ?? 0) + gap], [0]);
        const window = summarise(resets, 0, WINDOW_MS);

        expect(window.variationBp).toBeGreaterThan(5000);
        expect(window.p90GapMs / window.p10GapMs).toBeGreaterThan(10);
    });

    it('detects resets from the idle clock alone and forgets them after each window', () => {
        const monitor = new ActivityMonitor();
        let window = null;

        for (let second = 0; second <= 600 && !window; second++) {
            window = monitor.sample(second % 60, second * 1000);
        }

        expect(window).toMatchObject({ resets: 10, meanGapMs: 60_000 });
        monitor.reset();
        expect(monitor.sample(5, 700_000)).toBeNull();
    });

    it('keeps the gap that crosses a window boundary', () => {
        const [, second] = windowsFrom(datasets.exactJiggler(), 2 * WINDOW_MS);

        expect(second).toMatchObject({ resets: 20, gaps: 20, medianGapMs: 30_000 });
    });
});

describe('what each pattern looks like to SprintSync', () => {
    it('an exact 30s keep-awake beat is regular in every window', () => {
        const windows = windowsFrom(datasets.exactJiggler(), 3 * WINDOW_MS);

        expect(windows).toHaveLength(3);
        windows.forEach((window) => expect(regular(window)).toBe(true));
    });

    it('a jittered 29-32s beat is still regular despite one-second sampling', () => {
        const windows = windowsFrom(datasets.jitteredJiggler(), 3 * WINDOW_MS);

        windows.forEach((window) => {
            expect(regular(window)).toBe(true);
            expect(window.medianGapMs).toBeGreaterThan(28_000);
            expect(window.medianGapMs).toBeLessThan(33_000);
        });
    });

    it.each(['humanWork', 'fastTyping', 'ambiguous'] as const)('%s is never regular', (name) => {
        windowsFrom(datasets[name](), 3 * WINDOW_MS).forEach((window) => expect(regular(window)).toBe(false));
    });

    it('a long idle stretch has almost no resets', () => {
        const windows = windowsFrom(datasets.longIdle(), 3 * WINDOW_MS);

        expect(windows.map((window) => window.gaps)).toEqual([0, 0, 1]);
    });

    it('only timing numbers are summarised', () => {
        const [window] = windowsFrom(datasets.humanWork(), WINDOW_MS);

        expect(Object.keys(window!).sort()).toEqual(['gaps', 'meanGapMs', 'medianGapMs', 'p10GapMs', 'p90GapMs', 'resets', 'variationBp', 'windowEnd', 'windowStart']);
    });
});
