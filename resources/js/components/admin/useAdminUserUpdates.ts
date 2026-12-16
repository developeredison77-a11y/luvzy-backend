import '../../echo';
import { useConnectionStatus, useEcho } from '@laravel/echo-react';
import { useCallback, useEffect, useRef } from 'react';
import type { UserUpdateEvent } from './userUpdates';

const FALLBACK_POLL_MS = 15_000;

/**
 * Calls `onChange` when members change: instantly over the admin's private Reverb channel, and every `pollMs`
 * (default 15 s) while the realtime connection is down. Nothing fires while the tab is hidden; one catch-up
 * "refresh everything" event (empty `userIds`) fires when it becomes visible again.
 */
export function useAdminUserUpdates(onChange: (event: UserUpdateEvent) => void, options?: { pollMs?: number }) {
    const changeRef = useRef(onChange);
    changeRef.current = onChange;
    const missedWhileHidden = useRef(false);
    useEcho<{ user_ids?: number[]; fields?: string[] }>('Admin.Users', '.users.updated', (payload) => {
        if (document.hidden) { missedWhileHidden.current = true; return; }
        changeRef.current({ userIds: payload?.user_ids ?? [], fields: payload?.fields ?? [] });
    });
    useEffect(() => {
        const onVisible = () => {
            if (document.hidden || !missedWhileHidden.current) return;
            missedWhileHidden.current = false;
            changeRef.current({ userIds: [], fields: [] });
        };
        document.addEventListener('visibilitychange', onVisible);
        return () => document.removeEventListener('visibilitychange', onVisible);
    }, []);
    const connected = useConnectionStatus() === 'connected';
    const pollMs = options?.pollMs ?? FALLBACK_POLL_MS;
    useEffect(() => {
        if (connected) return;
        const timer = window.setInterval(() => { if (!document.hidden) changeRef.current({ userIds: [], fields: [] }); }, pollMs);
        return () => window.clearInterval(timer);
    }, [connected, pollMs]);
}

/**
 * Runs `run` at most once per `intervalMs` (leading plus one trailing run), and holds it while `blocked` is true;
 * a held run fires as soon as `blocked` clears.
 */
export function useThrottledRun(run: () => void, blocked: boolean, intervalMs = 2_000): () => void {
    const runRef = useRef(run);
    runRef.current = run;
    const blockedRef = useRef(blocked);
    blockedRef.current = blocked;
    const last = useRef(0);
    const pending = useRef(false);
    const timer = useRef<number | null>(null);
    const flush = useCallback(() => {
        if (!pending.current || blockedRef.current || timer.current !== null) return;
        const wait = last.current + intervalMs - Date.now();
        if (wait > 0) {
            timer.current = window.setTimeout(() => { timer.current = null; flush(); }, wait);
            return;
        }
        pending.current = false;
        last.current = Date.now();
        runRef.current();
    }, [intervalMs]);
    useEffect(() => { if (!blocked) flush(); }, [blocked, flush]);
    useEffect(() => () => { if (timer.current !== null) window.clearTimeout(timer.current); }, []);
    return useCallback(() => { pending.current = true; flush(); }, [flush]);
}
