import type { ChatDetail, ChatSearchHit, ChatSearchResponse } from '@/types/chat-monitoring';
import { Loader2, Search, SearchX } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import { ADMIN_BASE, Button, dateTime, EmptyState, fieldClass, getJson, Highlight, isAbort, LockedNotice, PanelTitle, sideName } from './shared';

type Props = { detail: ChatDetail; onOpen: (id: number) => void };

export default function MessageSearchPanel({ detail, onOpen }: Props) {
    const [term, setTerm] = useState('');
    const [sender, setSender] = useState('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [results, setResults] = useState<ChatSearchHit[]>([]);
    const [nextBeforeId, setNextBeforeId] = useState<number | null>(null);
    const [exhausted, setExhausted] = useState(false);
    const [searchedBackTo, setSearchedBackTo] = useState<string | null>(null);
    const [state, setState] = useState<'idle' | 'loading' | 'more' | 'done'>('idle');
    const [error, setError] = useState<string | null>(null);
    const [locked, setLocked] = useState<string | null>(null);
    const [activeTerm, setActiveTerm] = useState('');
    const controller = useRef<AbortController | null>(null);
    const busy = useRef(false);
    const query = term.trim();
    const { boy, girl } = detail.participants;

    const run = async (beforeId: number | null) => {
        if (beforeId !== null && busy.current) return;
        controller.current?.abort();
        const abort = new AbortController();
        controller.current = abort;
        busy.current = true;
        const params = new URLSearchParams({ q: query });
        if (sender) params.set('sender_id', sender);
        if (from) params.set('from', from);
        if (to) params.set('to', to);
        if (beforeId !== null) params.set('before_id', String(beforeId));
        setState(beforeId === null ? 'loading' : 'more');
        setError(null);
        try {
            const result = await getJson<ChatSearchResponse>(`${ADMIN_BASE}/${detail.id}/messages/search?${params.toString()}`, abort.signal);
            if (result.status === 423 && result.body?.redirect) { setLocked(result.body.redirect); setState('idle'); return; }
            if (!result.ok || !result.body || !Array.isArray(result.body.data)) {
                setError(result.status === 422 ? 'Check the search term and filters.' : result.status === 429 ? 'Too many searches. Wait a moment and try again.' : 'Search failed. Try again.');
                setState('idle');
                return;
            }
            const page = result.body;
            setLocked(null);
            setActiveTerm(query);
            setResults((current) => beforeId === null ? page.data : [...current, ...page.data.filter((row) => !current.some((existing) => existing.id === row.id))]);
            setNextBeforeId(page.nextBeforeId);
            setExhausted(page.exhausted);
            setSearchedBackTo(page.searchedBackTo);
            setState('done');
        } catch (caught) {
            if (isAbort(caught)) return;
            setError('Search failed. Check your connection and try again.');
            setState('idle');
        } finally {
            if (controller.current === abort) busy.current = false;
        }
    };

    useEffect(() => {
        if (query.length < 2) {
            controller.current?.abort();
            busy.current = false;
            setResults([]); setState('idle'); setError(null); setNextBeforeId(null); setExhausted(false);
            return undefined;
        }
        const timer = window.setTimeout(() => { void run(null); }, 350);

        return () => window.clearTimeout(timer);
        // run reads the same inputs listed here.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query, sender, from, to]);

    useEffect(() => () => controller.current?.abort(), []);

    const loadingFresh = state === 'loading';

    return <div className="space-y-4">
        <PanelTitle hint="Searches this conversation only, newest first.">Search messages</PanelTitle>
        <div className="grid gap-3">
            <label className="grid gap-1.5 text-xs font-semibold text-slate-600"><span>Search text</span>
                <span className="relative block text-sm">
                    <Search aria-hidden="true" className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-400" />
                    <input type="search" value={term} maxLength={100} onChange={(event) => setTerm(event.target.value)} placeholder="At least 2 characters" className={`${fieldClass} pl-9`} />
                </span>
            </label>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
                <label className="grid gap-1.5 text-xs font-semibold text-slate-600"><span>Sender</span>
                    <select value={sender} onChange={(event) => setSender(event.target.value)} className={`${fieldClass} text-sm`}>
                        <option value="">Both members</option>
                        <option value={boy.id}>{boy.name} (boy)</option>
                        <option value={girl.id}>{girl.name} (girl)</option>
                    </select>
                </label>
                <div className="grid grid-cols-2 gap-2">
                    <label className="grid gap-1.5 text-xs font-semibold text-slate-600">From<AdminDatePicker ariaLabel="Search from date" value={from} max={to || undefined} onChange={setFrom} /></label>
                    <label className="grid gap-1.5 text-xs font-semibold text-slate-600">To<AdminDatePicker ariaLabel="Search to date" value={to} min={from || undefined} onChange={setTo} /></label>
                </div>
            </div>
        </div>

        <div aria-live="polite">
            {locked ? <LockedNotice redirect={locked} />
                : error ? <p role="alert" className="rounded-xl bg-rose-50 px-3 py-2 text-xs text-rose-700">{error}</p>
                    : query.length < 2 ? <p className="rounded-xl bg-slate-50 px-3 py-3 text-xs text-slate-500">Type at least 2 characters to search.</p>
                        : loadingFresh ? <div className="space-y-2" role="status" aria-label="Searching">{[0, 1, 2].map((key) => <div key={key} className="h-[68px] animate-pulse rounded-xl bg-slate-100" />)}</div>
                            : state === 'done' && results.length === 0 ? <EmptyState icon={SearchX} title="No matches" detail={exhausted ? 'The whole conversation was searched.' : `Searched back to ${searchedBackTo ? dateTime(searchedBackTo) : 'the latest messages'}. Older messages may still match.`} action={!exhausted && nextBeforeId ? <Button tone="secondary" size="sm" onClick={() => void run(nextBeforeId)}>Search older messages</Button> : undefined} />
                                : results.length > 0 && <>
                                    <ul className="divide-y divide-slate-100 overflow-hidden rounded-xl border border-slate-100">
                                        {results.map((row) => <li key={row.id}>
                                            <button type="button" onClick={() => onOpen(row.id)} className="block w-full px-3 py-2.5 text-left transition hover:bg-violet-50/60 focus-visible:bg-violet-50 focus-visible:outline-none">
                                                <span className="flex items-baseline justify-between gap-2 text-[11px] text-slate-400"><span className="truncate font-semibold text-slate-600">{detail.participants[row.side].name} · {sideName(row.side)}</span><time dateTime={row.createdAt} className="shrink-0">{dateTime(row.createdAt)}</time></span>
                                                <span className="mt-1 line-clamp-3 block whitespace-pre-wrap break-words text-[13px] leading-5 text-slate-700"><Highlight text={row.body} term={activeTerm} /></span>
                                            </button>
                                        </li>)}
                                    </ul>
                                    <div className="mt-3 flex flex-col items-center gap-2 text-center">
                                        {!exhausted && nextBeforeId ? <Button tone="secondary" size="sm" disabled={state === 'more'} icon={state === 'more' ? Loader2 : undefined} onClick={() => void run(nextBeforeId)}>{searchedBackTo ? `Search older (back to ${dateTime(searchedBackTo)})` : 'Search older messages'}</Button>
                                            : <p className="text-[11px] text-slate-400">End of results.</p>}
                                    </div>
                                </>}
        </div>
    </div>;
}
