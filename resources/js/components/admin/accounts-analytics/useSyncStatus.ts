import type { ProviderKey, ProviderStatus, SyncLog, SyncStartResponse, SyncStatusResponse, TabKey } from '@/types/accounts-analytics';
import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { csrfToken } from './format';

const BASE = '/admin/accounts-analytics';
const POLL_MS = 3000;

export type SyncFeedback = { provider: ProviderKey; kind: 'result'; log: SyncLog } | { provider: ProviderKey; kind: 'error'; message: string };

export function useSyncStatus(initial: ProviderStatus[], tab: TabKey) {
    const [providers, setProviders] = useState<ProviderStatus[]>(initial);
    const [starting, setStarting] = useState<ProviderKey | null>(null);
    const [feedback, setFeedback] = useState<Record<string, SyncFeedback>>({});
    const [pollError, setPollError] = useState(false);
    const watched = useRef<Map<ProviderKey, number>>(new Map());
    const tabRef = useRef(tab);
    tabRef.current = tab;

    useEffect(() => { setProviders(initial); }, [initial]);
    useEffect(() => { for (const status of initial) if (status.activeSync) watched.current.set(status.provider, status.activeSync.id); }, [initial]);

    const anyActive = providers.some((status) => status.activeSync !== null);

    const applyStatus = useCallback((body: SyncStatusResponse) => {
        const finished: ProviderKey[] = [];
        for (const [provider, id] of [...watched.current.entries()]) {
            const status = body.providers.find((candidate) => candidate.provider === provider);
            if (status && status.activeSync === null) {
                const log = body.logs.find((candidate) => candidate.id === id) ?? body.logs.find((candidate) => candidate.provider === provider);
                if (log) setFeedback((current) => ({ ...current, [provider]: { provider, kind: 'result', log } }));
                watched.current.delete(provider);
                finished.push(provider);
            }
        }
        setProviders(body.providers);
        if (finished.length) router.reload({ only: [tabRef.current, 'providers', 'alerts', 'generatedAt'] });
    }, []);

    useEffect(() => {
        if (!anyActive) return;
        let cancelled = false;
        const poll = async () => {
            try {
                const response = await fetch(`${BASE}/sync-status`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                if (!response.ok) throw new Error(String(response.status));
                const body = (await response.json()) as SyncStatusResponse;
                if (cancelled) return;
                setPollError(false);
                applyStatus(body);
            } catch {
                if (!cancelled) setPollError(true);
            }
        };
        const timer = window.setInterval(poll, POLL_MS);
        return () => { cancelled = true; window.clearInterval(timer); };
    }, [anyActive, applyStatus]);

    const start = useCallback(async (provider: ProviderKey) => {
        setStarting(provider);
        setFeedback((current) => { const next = { ...current }; delete next[provider]; return next; });
        try {
            const response = await fetch(`${BASE}/providers/${encodeURIComponent(provider)}/sync`, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                body: '{}',
            });
            const body = await response.json().catch(() => ({})) as Partial<SyncStartResponse> & { message?: string; redirect?: string };
            if (response.status === 423 && body.redirect) { window.location.assign(body.redirect); return; }
            if ((response.status === 200 || response.status === 202) && body.sync) {
                const sync = body.sync;
                watched.current.set(provider, sync.id);
                setProviders((current) => current.map((status) => status.provider === provider ? { ...status, activeSync: sync } : status));
                return;
            }
            setFeedback((current) => ({ ...current, [provider]: { provider, kind: 'error', message: body.message ?? 'The sync could not be started.' } }));
        } catch {
            setFeedback((current) => ({ ...current, [provider]: { provider, kind: 'error', message: 'The sync request failed. Check your connection and try again.' } }));
        } finally {
            setStarting(null);
        }
    }, []);

    return { providers, starting, feedback, pollError, start };
}
