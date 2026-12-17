import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminLayout from '@/components/admin/AdminLayout';
import { ConversationStatusBadge, dateTime, EmptyState, fieldClass, number, PersonAvatar } from '@/components/admin/chat-monitoring/shared';
import type { ChatConversationRow, ChatIndexProps, ChatParticipant } from '@/types/chat-monitoring';
import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Eye, Lock, MessagesSquare, SearchX } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

const BASE = '/admin/chat-monitoring';
const statusOptions: [string, string][] = [['active', 'Active'], ['empty', 'No messages'], ['blocked', 'Blocked (any)'], ['blocked_chat', 'Chat blocked'], ['blocked_all', 'Fully blocked']];
const sortOptions: [string, string][] = [['latest', 'Latest activity'], ['oldest', 'Oldest activity'], ['last_message', 'Latest message']];
const truthy = (value: unknown) => value === true || value === 1 || value === '1' || value === 'true';

function Member({ person, canViewUsers }: { person: ChatParticipant; canViewUsers: boolean }) {
    const body = <span className="flex min-w-0 items-center gap-2.5">
        <PersonAvatar person={person} className="size-9" />
        <span className="min-w-0"><span className="block truncate text-sm font-semibold text-slate-800">{person.name}</span><span className="mt-0.5 block text-[11px] text-slate-400">#{person.id}{person.status && person.status !== 'active' ? ` · ${person.status.replace(/_/g, ' ')}` : ''}</span></span>
    </span>;

    return canViewUsers && person.profileUrl ? <Link href={person.profileUrl} className="block hover:opacity-80">{body}</Link> : body;
}

export default function ChatMonitoringIndex({ conversations, filters, stats, can, confirmUrl, previewsLocked, nameMatchesCapped }: ChatIndexProps) {
    const [search, setSearch] = useState(filters.search ?? '');
    const lastApplied = useRef(filters.search ?? '');
    const status = filters.status ?? '';
    const reported = truthy(filters.reported);
    const from = filters.from ?? '';
    const to = filters.to ?? '';
    const sort = filters.sort ?? 'latest';
    const filtered = Boolean(filters.search || status || reported || from || to);

    const apply = (next: Partial<{ search: string; status: string; reported: boolean; from: string; to: string; sort: string }>) => {
        const merged = { search: lastApplied.current, status, reported, from, to, sort, ...next };
        lastApplied.current = merged.search;
        const query: Record<string, string> = {};
        if (merged.search.trim()) query.search = merged.search.trim();
        if (merged.status) query.status = merged.status;
        if (merged.reported) query.reported = '1';
        if (merged.from) query.from = merged.from;
        if (merged.to) query.to = merged.to;
        if (merged.sort && merged.sort !== 'latest') query.sort = merged.sort;
        router.get(BASE, query, { preserveState: true, preserveScroll: true, replace: true });
    };

    useEffect(() => {
        if (search.trim() === lastApplied.current.trim()) return undefined;
        const timer = window.setTimeout(() => apply({ search }), 350);

        return () => window.clearTimeout(timer);
        // apply reads the current filters from props on each render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const go = (url: string | null) => { if (url) router.get(url, {}, { preserveState: true, preserveScroll: false, replace: true }); };
    const clear = () => { setSearch(''); lastApplied.current = ''; router.get(BASE, {}, { replace: true }); };
    const rows = conversations.data;
    const updated = stats?.generatedAt ? new Intl.DateTimeFormat('en-IN', { hour: 'numeric', minute: '2-digit' }).format(new Date(stats.generatedAt)) : null;
    const tiles: [string, number | undefined, string][] = stats ? [
        ['Conversations', stats.totalConversations, 'All time'],
        ['Messages today', stats.messagesToday, 'Since midnight IST'],
        ['Active today', stats.activeConversationsToday, 'Conversations with a message today'],
        ['Reported, pending', stats.pendingReportedMessages, 'Open or under review'],
    ] : [];

    return <AdminLayout><Head title="Chat Monitoring" /><div className="space-y-6">
        <div><p className="text-sm font-medium text-[#705caa]">Communication</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Chat Monitoring</h1><p className="mt-2 text-sm text-slate-500">Read-only view of member conversations. Viewing messages is audited and never marks them delivered or read.</p></div>

        {stats && <section aria-label="Chat summary" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {tiles.map(([label, value, hint]) => <article key={label} className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">{label}</p><p className="mt-2 text-2xl font-semibold tabular-nums text-[#24134b]">{number(value ?? 0)}</p><p className="mt-1 text-xs text-slate-400">{hint}</p></article>)}
            {updated && <p className="text-[11px] text-slate-400 sm:col-span-2 xl:col-span-4">Updated {updated}. Figures refresh every few minutes.</p>}
        </section>}

        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel">
            <form noValidate onSubmit={(event) => { event.preventDefault(); apply({ search }); }} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4">
                <label className="grid min-w-[220px] flex-1 gap-1.5 text-[11px] font-semibold text-slate-500 sm:max-w-sm"><span>Search</span><span className="block text-[13px] font-normal"><input type="search" value={search} maxLength={100} onChange={(event) => setSearch(event.target.value)} placeholder="Member name, user ID or conversation ID" className={`${fieldClass} h-11`} /></span></label>
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Status<select value={status} onChange={(event) => apply({ status: event.target.value })} className={`${fieldClass} h-11 min-w-36 text-[13px]`}><option value="">All statuses</option>{statusOptions.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label>
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Last activity from<AdminDatePicker ariaLabel="Last activity from" value={from} max={to || undefined} onChange={(value) => apply({ from: value })} /></label>
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">To<AdminDatePicker ariaLabel="Last activity to" value={to} min={from || undefined} max={new Date().toISOString().slice(0, 10)} onChange={(value) => apply({ to: value })} /></label>
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Sort<select value={sort} onChange={(event) => apply({ sort: event.target.value })} className={`${fieldClass} h-11 min-w-40 text-[13px]`}>{sortOptions.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label>
                <label className="flex h-11 items-center gap-2 rounded-xl border border-[#e9e5f5] bg-white px-3"><input type="checkbox" checked={reported} onChange={(event) => apply({ reported: event.target.checked })} className="size-4 accent-[#6c4dff]" /><span className="text-[13px] font-medium text-[#3b3156]">Reported only</span></label>
                {filtered && <button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-3"><span className="text-sm font-semibold text-slate-600">Clear</span></button>}
            </form>
            {nameMatchesCapped && <p role="status" className="border-b border-amber-100 bg-amber-50 px-5 py-2 text-xs text-amber-800">This name matches many members, so only the first matches are shown. Add more of the name or search by user ID.</p>}

            {rows.length === 0 ? <div className="p-6">{filtered
                ? <EmptyState icon={SearchX} title="No conversations match" detail="Try a different name or ID, or widen the filters." action={<button type="button" onClick={clear} className="h-9 rounded-xl border border-violet-200 px-4 hover:bg-violet-50"><span className="text-sm font-semibold text-violet-800">Clear filters</span></button>} />
                : <EmptyState icon={MessagesSquare} title="No conversations yet" detail="Conversations appear here once members start chatting." />}</div>
                : <div role="region" aria-label="Conversations table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto">
                    <table className="w-full min-w-[1040px] text-left">
                        <thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">ID</th><th className="px-4 py-3">Member 1 (boy)</th><th className="px-4 py-3">Member 2 (girl)</th><th className="px-4 py-3">Last message</th><th className="px-4 py-3">Last activity</th><th className="px-4 py-3 text-right">Messages</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Reported</th><th className="px-5 py-3 text-right">Actions</th></tr></thead>
                        <tbody className="divide-y divide-slate-100">{rows.map((row: ChatConversationRow) => <tr key={row.id} className="hover:bg-violet-50/35">
                            <td className="px-5 py-4 text-sm font-semibold text-slate-700">#{row.id}</td>
                            <td className="max-w-[230px] px-4 py-3"><Member person={row.participants.boy} canViewUsers={Boolean(can.viewUsers)} /></td>
                            <td className="max-w-[230px] px-4 py-3"><Member person={row.participants.girl} canViewUsers={Boolean(can.viewUsers)} /></td>
                            <td className="max-w-[260px] px-4 py-4 text-sm text-slate-600">{row.preview
                                ? <><p className="line-clamp-2 break-words">{row.preview}</p>{row.lastMessageAt && <p className="mt-1 text-[10px] text-slate-400">{dateTime(row.lastMessageAt)}</p>}</>
                                : previewsLocked && row.messageCount > 0
                                    ? (confirmUrl ? <a href={confirmUrl} className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full bg-slate-100 px-2.5 py-1 text-slate-600 hover:bg-violet-50 hover:text-violet-700"><Lock aria-hidden="true" className="size-3 shrink-0" /><span className="text-[11px] font-medium">Confirm to view</span></a> : <span className="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-slate-500"><Lock aria-hidden="true" className="size-3" /><span className="text-[11px] font-medium">Preview hidden</span></span>)
                                    : <span className="text-slate-400">{row.messageCount === 0 ? 'No messages' : '—'}</span>}</td>
                            <td className="whitespace-nowrap px-4 py-4 text-sm text-slate-600">{dateTime(row.lastActivityAt)}</td>
                            <td className="px-4 py-4 text-right text-sm tabular-nums text-slate-600">{number(row.messageCount)}</td>
                            <td className="px-4 py-4"><ConversationStatusBadge status={row.status} /></td>
                            <td className="px-4 py-4 text-sm">{row.reports.open > 0 ? <span className="inline-flex items-center rounded-full bg-rose-50 px-2.5 py-1 text-rose-700 ring-1 ring-inset ring-rose-200"><span className="text-[11px] font-semibold">{row.reports.open} open</span></span> : row.reports.total > 0 ? <span className="text-xs text-slate-500">{row.reports.total} resolved</span> : <span className="text-slate-300">—</span>}</td>
                            <td className="px-5 py-4 text-right"><Link href={`${BASE}/${row.id}`} className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-violet-200 px-3 text-violet-800 hover:bg-violet-50" aria-label={`View conversation #${row.id}`}><Eye aria-hidden="true" className="size-3.5" /><span className="text-xs font-semibold">View</span></Link></td>
                        </tr>)}</tbody>
                    </table>
                </div>}

            {(conversations.prev_page_url || conversations.next_page_url) && <footer className="flex items-center justify-between gap-4 border-t border-slate-100 px-5 py-4">
                <p className="text-sm text-slate-500">{rows.length} conversations on this page</p>
                <nav aria-label="Conversation pages" className="flex items-center gap-2">
                    <button type="button" disabled={!conversations.prev_page_url} onClick={() => go(conversations.prev_page_url)} className="inline-flex h-10 items-center gap-1.5 rounded-xl border border-[#e5e0f2] bg-white px-3 text-[#776b91] transition hover:border-violet-200 hover:bg-violet-50 hover:text-violet-700 disabled:cursor-not-allowed disabled:opacity-40"><ChevronLeft aria-hidden="true" className="size-4" /><span className="text-sm font-medium">Previous</span></button>
                    <button type="button" disabled={!conversations.next_page_url} onClick={() => go(conversations.next_page_url)} className="inline-flex h-10 items-center gap-1.5 rounded-xl border border-[#e5e0f2] bg-white px-3 text-[#776b91] transition hover:border-violet-200 hover:bg-violet-50 hover:text-violet-700 disabled:cursor-not-allowed disabled:opacity-40"><span className="text-sm font-medium">Next</span><ChevronRight aria-hidden="true" className="size-4" /></button>
                </nav>
            </footer>}
        </section>
    </div></AdminLayout>;
}
