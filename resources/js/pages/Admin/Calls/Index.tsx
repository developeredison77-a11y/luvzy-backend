import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import { Head, Link, router } from '@inertiajs/react';
import AdminReasonDialog from '@/components/admin/AdminReasonDialog';
import { Eye, PhoneCall, PhoneOff } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type Call = {
    id: number; type: string; mode: string; status: string; callerId: number | null; callerName: string | null; calleeId: number | null; calleeName: string | null;
    isBillable: boolean; rateCoinsPerMinute: number; billedMinutes: number; coinsCharged: number; hostEarningsPaise: number; durationSeconds: number | null;
    endReason: string | null; createdAt: string | null;
    rating: { stars: number | null; skipped: boolean } | null;
};
type Props = {
    calls: { data: Call[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number };
    filters: Record<string, string>;
    can: { endCall: boolean };
    summary: { statuses: Record<string, number>; billedMinutes: number; coinsCharged: number; hostEarningsPaise: number; ratings?: { count: number; average: number | null; skipped: number } };
};

const ratingOptions: [string, string][] = [['rated', 'Rated'], ['5', '5 stars'], ['4', '4 stars'], ['3', '3 stars'], ['2', '2 stars'], ['1', '1 star'], ['skipped', 'Skipped'], ['unrated', 'Not rated']];
const statusOptions = ['ringing', 'ongoing', 'ended', 'rejected', 'missed', 'cancelled', 'failed'];
const number = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const amount = (minor: number) => new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' }).format(minor / 100);
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const duration = (seconds: number | null) => seconds === null ? '—' : `${Math.floor(seconds / 60)}m ${String(seconds % 60).padStart(2, '0')}s`;

export default function CallIndex({ calls, filters, summary, can }: Props) {
    const [ending, setEnding] = useState<Call | null>(null);
    const [endError, setEndError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const endCall = (reason: string) => {
        if (!ending) return;
        setBusy(true);
        setEndError(undefined);
        router.post(`/admin/calls/${ending.id}/end`, { reason }, {
            preserveScroll: true,
            onSuccess: () => setEnding(null),
            onError: (errors) => setEndError(errors.call ?? errors.reason ?? 'The call could not be ended.'),
            onFinish: () => setBusy(false),
        });
    };
    const [search, setSearch] = useState(filters.search ?? '');
    const [status, setStatus] = useState(filters.status ?? '');
    const [type, setType] = useState(filters.type ?? '');
    const [mode, setMode] = useState(filters.mode ?? '');
    const [rating, setRating] = useState(filters.rating ?? '');
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const apply = (event?: FormEvent) => { event?.preventDefault(); router.get('/admin/calls', { search: search.trim(), status, type, mode, rating, from, to, sort: filters.sort, direction: filters.direction, per_page: filters.per_page ?? '10' }, { preserveState: true, preserveScroll: true, replace: true }); };
    const clear = () => router.get('/admin/calls', {}, { replace: true });
    const query = new URLSearchParams(filters).toString();
    const total = Object.values(summary.statuses).reduce((sum, value) => sum + value, 0);

    return <AdminLayout><Head title="Calls" /><div className="space-y-6">
        <div><p className="text-sm font-medium text-[#705caa]">Operations</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Calls</h1><p className="mt-2 text-sm text-slate-500">Audio and video call sessions with per-minute billing and host earnings. Call media is never stored.</p></div>
        <section aria-label="Call summary" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <article className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">Calls</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{number(total)}</p><p className="mt-1 text-xs text-slate-400">{number(summary.statuses.ended ?? 0)} ended · {number(summary.statuses.missed ?? 0)} missed · {number(summary.statuses.rejected ?? 0)} rejected</p></article>
            <article className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">Billed minutes</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{number(summary.billedMinutes)}</p><p className="mt-1 text-xs text-slate-400">Prepaid minutes charged</p></article>
            <article className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">Coins charged</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{number(summary.coinsCharged)}</p><p className="mt-1 text-xs text-slate-400">Debited from callers</p></article>
            <article className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">Host earnings</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{amount(summary.hostEarningsPaise)}</p><p className="mt-1 text-xs text-slate-400">Accrued from calls</p></article>
        </section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel"><form noValidate onSubmit={apply} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4"><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>Search</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Member name or call id" className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300" /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Status<select value={status} onChange={(event) => setStatus(event.target.value)} className="h-11 min-w-36 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">All statuses</option>{statusOptions.map((option) => <option key={option} value={option}>{option}</option>)}</select></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Type<select value={type} onChange={(event) => setType(event.target.value)} className="h-11 min-w-32 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">All types</option><option value="audio">Audio</option><option value="video">Video</option></select></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Mode<select value={mode} onChange={(event) => setMode(event.target.value)} className="h-11 min-w-32 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">All modes</option><option value="direct">Direct</option><option value="random">Random</option></select></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Rating<select value={rating} onChange={(event) => setRating(event.target.value)} className="h-11 min-w-32 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">All ratings</option>{ratingOptions.map(([value, text]) => <option key={value} value={value}>{text}</option>)}</select></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">From<AdminDatePicker ariaLabel="From date" value={from} max={to || undefined} onChange={setFrom} /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">To<AdminDatePicker ariaLabel="Created to" value={to} min={from || undefined} max={new Date().toISOString().slice(0, 10)} onChange={setTo} /></label><div className="admin-table-toolbar-actions"><button className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white">Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600">Clear</button></div></form>
            <div role="region" aria-label="Calls table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[900px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">Call</th><th className="px-4 py-3">Caller</th><th className="px-4 py-3">Host</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Billing</th><th className="px-4 py-3">Duration</th><th className="px-4 py-3">Rating</th><th className="px-4 py-3">Created</th><th className="px-5 py-3 text-right">Actions</th></tr></thead><tbody className="divide-y divide-slate-100">{calls.data.map((row) => <tr key={row.id} className="hover:bg-violet-50/35"><td className="px-5 py-4"><p className="text-sm font-semibold text-slate-700">#{row.id}</p><p className="mt-1 text-[10px] capitalize text-slate-400">{row.type} · {row.mode}</p></td><td className="px-4 py-4 text-sm text-slate-600">{row.callerId ? row.callerName : 'Deleted account'}</td><td className="px-4 py-4 text-sm text-slate-600">{row.calleeId ? row.calleeName : 'Deleted account'}</td><td className="px-4 py-4"><AdminTableStatus status={row.status} />{row.endReason && <p className="mt-1 text-[10px] capitalize text-slate-400">{row.endReason.replace(/_/g, ' ')}</p>}</td><td className="px-4 py-4 text-sm text-slate-600">{row.isBillable ? <><p className="font-semibold text-slate-700">{number(row.coinsCharged)} coins</p><p className="mt-1 text-[10px] text-slate-400">{number(row.billedMinutes)} min × {number(row.rateCoinsPerMinute)}</p></> : <span className="text-slate-400">Free call</span>}</td><td className="px-4 py-4 text-sm text-slate-600">{duration(row.durationSeconds)}</td><td className="px-4 py-4 text-sm text-slate-600">{row.rating ? (row.rating.skipped ? <span className="text-slate-400">Skipped</span> : <span aria-label={`${row.rating.stars} out of 5 stars`} className="font-semibold text-amber-600">{'★'.repeat(row.rating.stars ?? 0)}<span className="text-slate-300">{'★'.repeat(5 - (row.rating.stars ?? 0))}</span></span>) : <span className="text-slate-400">—</span>}</td><td className="px-4 py-4 text-xs text-slate-500">{date(row.createdAt)}</td><td className="px-5 py-4 text-right"><Link href={`/admin/calls/${row.id}${query ? `?${query}` : ''}`} aria-label={`Review call ${row.id}`} title="Review call" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link>{can.endCall && (row.status === 'ringing' || row.status === 'ongoing') && <button type="button" aria-label={`End call ${row.id}`} title="End call" onClick={() => { setEndError(undefined); setEnding(row); }} className="admin-table-action ml-1 text-rose-600"><PhoneOff aria-hidden="true" className="size-4" /></button>}</td></tr>)}{!calls.data.length && <tr><td colSpan={9} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><PhoneCall className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No calls found</p><p className="mt-1 text-xs text-slate-400">Calls appear when members start audio or video calls.</p></td></tr>}</tbody></table></div>
            <AdminTablePagination pagination={calls} />
        </section>
        {ending && <AdminReasonDialog title={`End call #${ending.id}?`} description={ending.status === 'ongoing' ? 'Both members are disconnected now. The caller pays for the minutes already started and the host earns them, as after a normal hang-up.' : 'The ringing call is closed and nobody is billed.'} confirmLabel="End call" processing={busy} error={endError} onConfirm={endCall} onCancel={() => setEnding(null)} />}
    </div></AdminLayout>;
}
