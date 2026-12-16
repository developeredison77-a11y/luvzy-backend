import '../../echo';
import { useConnectionStatus, useEcho } from '@laravel/echo-react';
import { useEffect, useRef } from 'react';

const FALLBACK_POLL_MS = 5_000;

/**
 * Calls `refresh` when a member writes or reads on a contact request: instantly over the admin's private Reverb
 * channel, and every 5 s while the realtime connection is down. Nothing refreshes while the tab is hidden.
 */
export function useContactRequestUpdates(refresh: (requestId: number | null) => void) {
    const refreshRef = useRef(refresh);
    refreshRef.current = refresh;
    // Opening a request marks it read, so a hidden tab waits until it is visible again (no false "Seen").
    const missedWhileHidden = useRef(false);
    useEcho<{ request_id?: number }>('Admin.ContactRequests', '.contact-requests.updated', (payload) => {
        if (document.hidden) { missedWhileHidden.current = true; return; }
        refreshRef.current(payload?.request_id ?? null);
    });
    useEffect(() => {
        const onVisible = () => {
            if (document.hidden || !missedWhileHidden.current) return;
            missedWhileHidden.current = false;
            refreshRef.current(null);
        };
        document.addEventListener('visibilitychange', onVisible);
        return () => document.removeEventListener('visibilitychange', onVisible);
    }, []);
    const status = useConnectionStatus();
    const connected = status === 'connected';
    useEffect(() => {
        if (connected) return;
        const timer = window.setInterval(() => { if (!document.hidden) refreshRef.current(null); }, FALLBACK_POLL_MS);
        return () => window.clearInterval(timer);
    }, [connected]);
}
