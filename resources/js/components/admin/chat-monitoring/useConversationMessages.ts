import type { ChatMessage, ChatMessagesResponse } from '@/types/chat-monitoring';
import { useCallback, useEffect, useRef, useState } from 'react';
import { ADMIN_BASE, getJson, isAbort } from './shared';

export type Loading = 'idle' | 'initial' | 'older' | 'newer';
/** `nonce` changes each time the timeline must reposition: bottom for `latest`, the message for `around`. */
export type View = { kind: 'latest' | 'around'; id: number | null; nonce: number };

const PAGE = 30;

export function useConversationMessages(conversationId: number, enabled: boolean, anchorId: number | null) {
    const [items, setItems] = useState<ChatMessage[]>([]);
    const [hasOlder, setHasOlder] = useState(false);
    const [hasNewer, setHasNewer] = useState(false);
    const [loading, setLoading] = useState<Loading>(enabled ? 'initial' : 'idle');
    const [locked, setLocked] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [view, setView] = useState<View>({ kind: 'latest', id: null, nonce: 0 });
    const itemsRef = useRef<ChatMessage[]>([]);
    const busy = useRef(false);
    const controller = useRef<AbortController | null>(null);
    const nonce = useRef(0);
    const freshGeneration = useRef(0);

    const commit = (next: ChatMessage[]) => { itemsRef.current = next; setItems(next); };

    const request = useCallback(async (kind: Exclude<Loading, 'idle'>, query: string, apply: (page: ChatMessagesResponse) => void): Promise<number | null> => {
        if (busy.current && kind !== 'initial') return null;
        controller.current?.abort();
        const abort = new AbortController();
        controller.current = abort;
        busy.current = true;
        setLoading(kind);
        setError(null);
        try {
            const result = await getJson<ChatMessagesResponse>(`${ADMIN_BASE}/${conversationId}/messages?${query}`, abort.signal);
            if (result.status === 423 && result.body?.redirect) { setLocked(result.body.redirect); return null; }
            if (!result.ok || !result.body || !Array.isArray(result.body.data)) {
                setError(result.status === 404 ? 'That message is not part of this conversation.' : result.status === 429 ? 'Too many requests. Wait a moment and try again.' : 'Messages could not be loaded.');
                return result.status;
            }
            setLocked(null);
            apply(result.body);
        } catch (caught) {
            if (isAbort(caught)) return null;
            setError('Messages could not be loaded. Check your connection and try again.');
        } finally {
            if (controller.current === abort) { busy.current = false; setLoading('idle'); }
        }

        return null;
    }, [conversationId]);

    const fetchWindow = useCallback((around: number | null) => {
        const query = new URLSearchParams({ limit: String(PAGE) });
        if (around) query.set('around', String(around));
        busy.current = false;
        return request('initial', query.toString(), (page) => {
            commit(page.data);
            setHasOlder(page.hasOlder);
            setHasNewer(page.hasNewer);
            setView({ kind: around ? 'around' : 'latest', id: around, nonce: ++nonce.current });
        });
    }, [request]);

    /** A missing jump target (stale `?message=` link, deleted message) falls back to the newest page instead of a dead end. */
    const loadFresh = useCallback(async (around: number | null) => {
        // A later jump or reload supersedes this one; only the latest call may show the fallback notice.
        const generation = ++freshGeneration.current;
        setNotice(null);
        const failed = await fetchWindow(around);
        if (around !== null && failed === 404 && freshGeneration.current === generation) {
            await fetchWindow(null);
            if (freshGeneration.current === generation) setNotice('That message is no longer available.');
        }
    }, [fetchWindow]);

    const loadOlder = useCallback(() => {
        const first = itemsRef.current[0];
        if (!first) return;
        void request('older', new URLSearchParams({ before_id: String(first.id), limit: String(PAGE) }).toString(), (page) => {
            const known = new Set(itemsRef.current.map((message) => message.id));
            commit([...page.data.filter((message) => !known.has(message.id)), ...itemsRef.current]);
            setHasOlder(page.hasOlder);
        });
    }, [request]);

    const loadNewer = useCallback(() => {
        const last = itemsRef.current[itemsRef.current.length - 1];
        if (!last) return;
        void request('newer', new URLSearchParams({ after_id: String(last.id), limit: String(PAGE) }).toString(), (page) => {
            const known = new Set(itemsRef.current.map((message) => message.id));
            commit([...itemsRef.current, ...page.data.filter((message) => !known.has(message.id))]);
            setHasNewer(page.hasNewer);
        });
    }, [request]);

    /** Scroll to a loaded message, or load the window around it. */
    const openMessage = useCallback((id: number) => {
        if (itemsRef.current.some((message) => message.id === id)) setView({ kind: 'around', id, nonce: ++nonce.current });
        else void loadFresh(id);
    }, [loadFresh]);

    const jumpToLatest = useCallback(() => {
        if (hasNewer) void loadFresh(null);
        else setView({ kind: 'latest', id: null, nonce: ++nonce.current });
    }, [hasNewer, loadFresh]);

    useEffect(() => {
        if (!enabled) return undefined;
        void loadFresh(anchorId);

        return () => { controller.current?.abort(); busy.current = false; };
        // The conversation and anchor are fixed for the lifetime of the page.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [conversationId, enabled]);

    return { items, hasOlder, hasNewer, loading, locked, error, notice, dismissNotice: () => setNotice(null), view, loadOlder, loadNewer, openMessage, jumpToLatest, retry: () => loadFresh(anchorId) };
}
