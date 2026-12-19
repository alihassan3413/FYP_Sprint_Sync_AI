import { onBeforeUnmount, onMounted } from 'vue';

import { getCsrfToken } from '@/lib/csrf';

const INTERVAL_MS = 120_000;

export function useTimerHeartbeat(url: () => string, active: () => boolean) {
    let timer: ReturnType<typeof setInterval> | undefined;

    function beat() {
        if (!active()) return;
        void fetch(url(), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-XSRF-TOKEN': getCsrfToken(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        }).catch(() => undefined);
    }

    function onVisible() {
        if (document.visibilityState === 'visible') beat();
    }

    onMounted(() => {
        beat();
        timer = setInterval(beat, INTERVAL_MS);
        document.addEventListener('visibilitychange', onVisible);
    });

    onBeforeUnmount(() => {
        clearInterval(timer);
        document.removeEventListener('visibilitychange', onVisible);
    });
}
