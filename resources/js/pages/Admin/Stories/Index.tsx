import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminReasonDialog from '@/components/admin/AdminReasonDialog';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, ArrowUpDown, Camera, Clock3, Eye, EyeOff, ShieldCheck, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

type Row = { id: number; userId: number; userName: string | null; mediaUrl: string; mediaAvailable: boolean; mediaType: string; mediaSizeBytes: number | null; caption: string | null; status: string; hidden: boolean; hiddenAt: string | null; hiddenReason: string | null; hiddenBySystem: boolean; deleted: boolean; deletedAt: string | null; createdAt: string | null; publishedAt: string | null; expiresAt: string | null; reportsCount: number; viewsCount: number; reactionsCount: number; commentsCount: number };
type Props = {
    stories: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number };
    filters: Record<string, string>;
    can: { approve: boolean; reject: boolean; remove: boolean; settings: boolean; reports: boolean };
    analytics: {
        summary: Record<string, number>;
        trend: { date: string; stories: number }[];
        statusDistribution: { status: string; count: number }[];
        mediaTypes: { mediaType: string; count: number }[];
        range: { from: string; to: string };
        summaryScope: 'all' | 'range';
        timezone: string;
    };
};

const fmt = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const date = (value: string | null, timezone: string) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone: timezone }).format(new Date(value)) : '—';
const reportDate = (value: string) => {
    const [year, month, day] = value.split('-').map(Number);
    return new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(year, month - 1, day)));
};
const statusLabels = ['All', 'Pending', 'Approved', 'Rejected', 'Removed', 'Expired'];

export default function StoryIndex({ stories, filters, can, analytics }: Props) {
    const [search, setSearch] = useState(filters.search ?? '');
    const [status, setStatus] = useState(filters.status ?? '');
    const [visibility, setVisibility] = useState(filters.visibility ?? '');
    const [deleted, setDeleted] = useState(filters.deleted ?? '');
    const [deleting, setDeleting] = useState<Row | null>(null);
    const [deleteError, setDeleteError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const apply = (event?: FormEvent) => {
        event?.preventDefault();
        router.get('/admin/stories', { search: search.trim(), status, visibility, deleted, from, to, per_page: filters.per_page ?? '10', sort: filters.sort, direction: filters.direction }, { preserveState: true, preserveScroll: true, replace: true });
    };
    const clear = () => router.get('/admin/stories', {}, { replace: true });
    const detailUrl = (id: number) => {
        const query = new URLSearchParams(filters).toString();
        return `/admin/stories/${id}${query ? `?${query}` : ''}`;
    };
    const activeSort = filters.sort ?? 'created_at';
    const activeDirection = filters.direction ?? (filters.status === 'pending' ? 'asc' : 'desc');
    const sortBy = (sort: 'created_at' | 'status' | 'media_type' | 'user') => {
        const direction = activeSort === sort && activeDirection === 'asc' ? 'desc' : 'asc';
        router.get('/admin/stories', { ...filters, page: 1, sort, direction }, { preserveScroll: true, replace: true });
    };
    const sortHeading = (label: string, sort: 'created_at' | 'status' | 'media_type' | 'user') => {
        const selected = activeSort === sort;
        const Icon = !selected ? ArrowUpDown : activeDirection === 'asc' ? ArrowUp : ArrowDown;
        return <button type="button" onClick={() => sortBy(sort)} aria-label={`Sort by ${label}${selected ? `, currently ${activeDirection === 'asc' ? 'ascending' : 'descending'}` : ''}`} className="inline-flex min-h-8 items-center gap-1.5 rounded-md text-left transition hover:text-violet-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-violet-500">{label}<Icon aria-hidden="true" className={`size-3.5 ${selected ? 'text-violet-600' : 'text-slate-300'}`} /></button>;
    };
    // Hide and show ask for confirmation first, like delete.
    const [confirmingVisibility, setConfirmingVisibility] = useState<Row | null>(null);
    const [visibilityError, setVisibilityError] = useState<string | undefined>();
    const toggleVisibility = (story: Row) => { setVisibilityError(undefined); setConfirmingVisibility(story); };
    const sendVisibility = (story: Row) => {
        setBusy(true);
        router.patch(`/admin/stories/${story.id}/visibility`, { hidden: !story.hidden }, {
            preserveScroll: true,
            onSuccess: () => setConfirmingVisibility(null),
            onError: (errors) => setVisibilityError(errors.hidden ?? 'The story visibility could not be changed.'),
            onFinish: () => setBusy(false),
        });
    };
    const confirmDelete = (reason: string) => {
        if (!deleting) return;
        setBusy(true);
        setDeleteError(undefined);
        router.delete(`/admin/stories/${deleting.id}`, {
            data: { reason },
            preserveScroll: true,
            onSuccess: () => setDeleting(null),
            onError: (errors) => setDeleteError(errors.reason ?? 'The story could not be deleted.'),
            onFinish: () => setBusy(false),
        });
    };
    const hasTrend = analytics.trend.some((item) => item.stories > 0);
    const tiles = [
        ['Total stories', 'totalStories', Camera], ['Pending approval', 'pendingStories', Clock3], ['Active', 'activeStories', ShieldCheck],
        ['Hidden', 'hiddenStories', EyeOff], ['Deleted', 'deletedStories', Trash2], ['Expired', 'expiredStories', Clock3],
        ['Rejected', 'rejectedStories', Trash2], ['Reported', 'reportedStories', ShieldCheck],
        ['Views', 'totalViews', Eye], ['Reactions', 'totalReactions', ShieldCheck], ['Comments', 'totalComments', Eye],
    ] as const;

    return <AdminLayout><Head title="Stories & moderation" /><div className="space-y-6">
        <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-end"><div><p className="text-sm font-medium text-[#705caa]">Trust & safety</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Stories & moderation</h1><p className="mt-2 text-sm text-slate-500">New stories stay private until an admin approves them. Review pending stories here, and hide, show, or delete any story.</p></div><span className="text-xs text-slate-400">Metrics: {analytics.summaryScope === 'all' ? 'all time' : `${analytics.range.from} to ${analytics.range.to}`} · {analytics.timezone}</span></div>
        <nav aria-label="Stories moderation" className="flex flex-wrap gap-2"><Link aria-current={!filters.status ? 'page' : undefined} href="/admin/stories" className={!filters.status ? 'rounded-xl bg-violet-700 px-4 py-2 text-sm font-semibold text-white' : 'rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600'}>Overview</Link>{(['pending', 'approved', 'rejected', 'expired'] as const).map((value) => <Link key={value} aria-current={filters.status === value ? 'page' : undefined} href={`/admin/stories?status=${value}`} className={filters.status === value ? 'rounded-xl bg-violet-700 px-4 py-2 text-sm font-semibold capitalize text-white' : 'rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold capitalize text-slate-600'}>{value === 'pending' ? 'Pending approval' : value}</Link>)}{can.reports && <Link href="/admin/story-reports" className="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">Reported stories</Link>}{can.settings && <Link href="/admin/stories/settings" className="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">Settings</Link>}</nav>
        <section aria-label="Story analytics" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">{tiles.map(([label, key, Icon]) => <article key={key} className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm shadow-violet-950/[.02]"><div className="flex items-center justify-between"><span className="text-xs font-medium text-slate-500">{label}</span><span className="grid size-8 place-items-center rounded-lg bg-violet-50 text-violet-700"><Icon className="size-4" /></span></div><p className="mt-3 text-2xl font-semibold tracking-tight text-[#24134b]">{fmt(analytics.summary[key] ?? 0)}</p></article>)}</section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02]"><header className="border-b border-slate-100 px-5 py-4"><h2 className="text-sm font-semibold text-[#24134b]">Story submissions</h2><p className="mt-1 text-xs text-slate-400">{analytics.summaryScope === 'all' ? 'Last 14 days' : `${analytics.range.from} to ${analytics.range.to}`} · submission date · {analytics.timezone}</p></header><div className="h-44 px-2 py-3 sm:px-5">{hasTrend ? <ResponsiveContainer width="100%" height="100%"><AreaChart data={analytics.trend} margin={{ top: 8, right: 10, left: -20, bottom: 0 }}><defs><linearGradient id="storyGradient" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stopColor="#7658f5" stopOpacity={0.2} /><stop offset="100%" stopColor="#7658f5" stopOpacity={0} /></linearGradient></defs><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="date" tickFormatter={reportDate} tickLine={false} axisLine={false} tick={{ fill: '#9892a6', fontSize: 10 }} minTickGap={22} /><YAxis allowDecimals={false} tickLine={false} axisLine={false} tick={{ fill: '#9892a6', fontSize: 10 }} /><Tooltip contentStyle={{ border: '1px solid #e9e5f5', borderRadius: 10, fontSize: 11 }} /><Area type="monotone" dataKey="stories" name="Stories" stroke="#7658f5" strokeWidth={2} fill="url(#storyGradient)" /></AreaChart></ResponsiveContainer> : <div className="grid h-full place-items-center text-sm text-slate-400">No stories recorded in this period</div>}</div></section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02] admin-table-panel"><form noValidate onSubmit={apply} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4">
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>Search ID or owner</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Story ID, user ID, or name" className="h-11 min-w-56 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300" /></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Status<select value={status} onChange={(event) => setStatus(event.target.value)} className="h-11 min-w-40 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">All statuses</option>{statusLabels.slice(1).map((label) => <option key={label} value={label.toLowerCase()}>{label}</option>)}</select></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Visibility<select value={visibility} onChange={(event) => setVisibility(event.target.value)} className="h-11 min-w-36 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">All stories</option><option value="visible">Visible</option><option value="hidden">Hidden</option></select></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Deleted<select value={deleted} onChange={(event) => setDeleted(event.target.value)} className="h-11 min-w-36 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">Hide deleted</option><option value="only">Only deleted</option></select></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>From</span><AdminDatePicker ariaLabel="From date" value={from} max={to || undefined} onChange={setFrom} /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>To · {analytics.timezone}</span><AdminDatePicker ariaLabel={`Stories created to · ${analytics.timezone}`} value={to} min={from || undefined} max={new Date().toISOString().slice(0, 10)} onChange={setTo} /></label>
            <div className="admin-table-toolbar-actions"><button className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white">Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-600">Clear</button></div>
        </form><div role="region" aria-label="Stories table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[1100px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-4 py-3">Story preview</th><th className="px-4 py-3">Owner</th><th aria-sort={activeSort === 'media_type' ? activeDirection === 'asc' ? 'ascending' : 'descending' : 'none'} className="px-4 py-3">{sortHeading('Type', 'media_type')}</th><th className="px-4 py-3">Caption</th><th aria-sort={activeSort === 'status' ? activeDirection === 'asc' ? 'ascending' : 'descending' : 'none'} className="px-4 py-3">{sortHeading('Status', 'status')}</th><th aria-sort={activeSort === 'created_at' ? activeDirection === 'asc' ? 'ascending' : 'descending' : 'none'} className="px-4 py-3">{sortHeading('Submitted', 'created_at')}</th><th className="px-4 py-3">Expires</th><th className="px-4 py-3">Reports</th><th className="px-4 py-3">Views · reactions · comments</th><th className="px-4 py-3 text-right">Actions</th></tr></thead><tbody className="divide-y divide-slate-100">{stories.data.map((story) => <tr key={story.id} className="hover:bg-violet-50/35"><td className="px-4 py-3"><Link href={detailUrl(story.id)} className="block w-12 overflow-hidden rounded-lg bg-slate-950">{!story.mediaAvailable ? <span className="grid h-14 w-full place-items-center bg-slate-100 text-[9px] font-semibold leading-tight text-slate-400">No media</span> : story.mediaType === 'video' ? <video src={story.mediaUrl} preload="metadata" className="h-14 w-full object-contain" /> : <img src={story.mediaUrl} alt="" loading="lazy" className="h-14 w-full object-cover" />}</Link><span className="mt-1 block text-[10px] text-slate-400">#{story.id}</span></td><td className="px-4 py-3 text-sm text-slate-600">{story.userName ?? `User #${story.userId}`}<small className="block text-[10px] text-slate-400">ID {story.userId}</small></td><td className="px-4 py-3 text-sm capitalize text-slate-600">{story.mediaType}</td><td className="max-w-48 px-4 py-3 text-xs text-slate-500"><span className="line-clamp-2">{story.caption || '—'}</span></td><td className="px-4 py-3"><div className="flex flex-wrap gap-1.5"><AdminTableStatus status={story.status} />{story.hidden && <AdminTableStatus status="hidden" />}{story.deleted && <AdminTableStatus status="deleted" />}</div>{story.hidden && (story.hiddenBySystem || story.hiddenReason) && <p className="mt-1.5 max-w-52 text-[11px] leading-4 text-slate-500" title={story.hiddenReason ?? undefined}>{story.hiddenBySystem && <strong className="font-semibold text-amber-700">Auto-hidden · </strong>}<span className="line-clamp-2">{story.hiddenReason ?? 'Hidden by the system.'}</span></p>}</td><td className="px-4 py-3 text-sm text-slate-500">{date(story.createdAt, analytics.timezone)}</td><td className="px-4 py-3 text-sm text-slate-500">{date(story.expiresAt, analytics.timezone)}</td><td className="px-4 py-3 text-sm text-slate-600">{story.reportsCount}</td><td className="px-4 py-3 text-xs text-slate-500">{story.viewsCount} · {story.reactionsCount} · {story.commentsCount}</td><td className="px-4 py-3 text-right"><div className="flex items-center justify-end gap-1.5"><Link href={detailUrl(story.id)} aria-label={`Review story ${story.id}`} title="Review story" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link>{can.remove && !story.deleted && story.status !== 'removed' && <button type="button" disabled={busy} onClick={() => toggleVisibility(story)} aria-label={`${story.hidden ? 'Show' : 'Hide'} story ${story.id}`} title={story.hidden ? 'Show story' : 'Hide story'} className="admin-table-action disabled:opacity-50">{story.hidden ? <Eye aria-hidden="true" className="size-4" /> : <EyeOff aria-hidden="true" className="size-4" />}</button>}{can.remove && !story.deleted && <button type="button" disabled={busy} onClick={() => { setDeleteError(undefined); setDeleting(story); }} aria-label={`Delete story ${story.id}`} title="Delete story" className="admin-table-action text-rose-600 disabled:opacity-50"><Trash2 aria-hidden="true" className="size-4" /></button>}</div></td></tr>)}{!stories.data.length && <tr><td colSpan={10} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Camera className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No stories match these filters</p><p className="mt-1 text-xs text-slate-400">Try changing or clearing the filters.</p></td></tr>}</tbody></table></div><AdminTablePagination pagination={stories} /></section>
        {confirmingVisibility && (confirmingVisibility.hidden
            ? <AdminConfirmDialog title={`Show story #${confirmingVisibility.id} again?`} description="Eligible members will see this story again right away, until it expires." confirmLabel="Show story" tone="primary" processing={busy} error={visibilityError} onConfirm={() => sendVisibility(confirmingVisibility)} onCancel={() => setConfirmingVisibility(null)} />
            : <AdminConfirmDialog title={`Hide story #${confirmingVisibility.id}?`} description="Members stop seeing this story right away, including anyone watching it now. Its owner still sees it as hidden, and you can show it again later." confirmLabel="Hide story" tone="warning" processing={busy} error={visibilityError} onConfirm={() => sendVisibility(confirmingVisibility)} onCancel={() => setConfirmingVisibility(null)} />)}
        {deleting && <AdminReasonDialog title={`Delete story #${deleting.id}?`} description="The story, its media, comments, reactions, views, reports and history are deleted permanently. This cannot be undone." confirmLabel="Delete story" processing={busy} error={deleteError} onConfirm={confirmDelete} onCancel={() => setDeleting(null)} />}
    </div></AdminLayout>;
}
