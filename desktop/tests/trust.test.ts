import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';

import { describe, expect, it, vi } from 'vitest';

const channels: string[] = [];

vi.mock('electron', () => ({ ipcMain: { handle: (channel: string) => channels.push(channel) } }));

const source = (path: string) => readFileSync(join(__dirname, '..', 'src', path), 'utf8');

function files(folder: string): string[] {
    const root = join(__dirname, '..', 'src', folder);

    return readdirSync(root).flatMap((name) => (statSync(join(root, name)).isDirectory() ? files(join(folder, name)) : [join(folder, name)]));
}

describe('inactivity can only come from the OS idle clock', () => {
    it('the window has no way to report activity or reset inactivity', async () => {
        const { registerIpc } = await import('../src/main/ipc');
        registerIpc({} as never, () => true, { openWeb: () => undefined, setLaunchAtLogin: () => undefined });

        expect(channels.sort()).toEqual(
            [
                'app:open-web',
                'app:refresh',
                'auth:sign-in',
                'auth:sign-out',
                'idle:drop',
                'idle:keep',
                'notice:dismiss',
                'prefs:launch-at-login',
                'selection:set',
                'state:get',
                'timer:lunch-end',
                'timer:lunch-start',
                'timer:pause',
                'timer:resume',
                'timer:start',
                'timer:stop',
                'workspace:select',
            ],
        );
    });

    it('idle checks and activity samples are fed only by powerMonitor.getSystemIdleTime', () => {
        const main = source('main/index.ts');
        const calls = [...main.matchAll(/tracker\.(?:checkIdle|sampleActivity|noteSuspend)\(/g)].map((match) => main.slice(match.index + match[0].length));

        expect(calls.length).toBeGreaterThanOrEqual(4);
        calls.forEach((rest) => expect(rest.startsWith('powerMonitor.getSystemIdleTime())') || rest.startsWith('0)')).toBe(true));
    });

    it('the window and preload never read input, focus or page events', () => {
        const ui = [...files('renderer'), ...files('preload')].map((path) => source(path)).join('\n');

        expect(ui).not.toMatch(/mousemove|keydown|keyup|pointermove|visibilitychange|checkIdle|sampleActivity/);
    });
});
