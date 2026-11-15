import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, ArrowUpDown, Camera, Clock3, Eye, ShieldCheck, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Area, AreaChart, Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

type Row = { id: number; userId: number; mediaType: string; mediaSizeBytes: number | null; status: string; createdAt: string | null; expiresAt: string | null };
type Props = {
    stories: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number };
    filters: Record<string, string>;
    analytics: {
        summary: { activeStories: number; expiredStories: number; removedStories: number };
        trend: { date: string; stories: number }[];
        statusDistribution: { status: string; count: number }[];
        mediaTypes: { mediaType: string; count: number }[];
        range: { from: string; to: string };
        timezone: string;
    };
};

const fmt = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const date = (value: string | null, timezone: string) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone: timezone }).format(new Date(value)) : '—';
const reportDate = (value: string) => {
    const [year, month, day] = value.split('-').map(Number);

    return new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(year, month - 1, day)));
};

export default function StoryIndex({ stories, filters, analytics }: Props) {
    const [search, setSearch] = useState(filters.search ?? '');
    const [status] = useState(filters.status ?? '');
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const apply = (event?: FormEvent) => {
        event?.preventDefault();
        router.get('/admin/stories', { search: search.trim(), status, from, to, per_page: filters.per_page ?? '10', sort: filters.sort, direction: filters.direction }, { preserveState: true, preserveScroll: true, replace: true });
    };
    const clear = () => router.get('/admin/stories', {}, { replace: true });
    const detailUrl = (id: number) => {
        const query = new URLSearchParams(filters).toString();
        return `/admin/stories/${id}${query ? `?${query}` : ''}`;
    };
    const activeSort = filters.sort ?? 'created_at';
    const activeDirection = filters.direction ?? 'desc';
    const sortBy = (sort: 'created_at' | 'status' | 'media_type') => {
        const direction = activeSort === sort && activeDirection === 'asc' ? 'desc' : 'asc';
        router.get('/admin/stories', { ...filters, page: 1, sort, direction }, { preserveScroll: true, replace: true });
    };
    const sortHeading = (label: string, sort: 'created_at' | 'status' | 'media_type') => {
        const selected = activeSort === sort;
        const Icon = !selected ? ArrowUpDown : activeDirection === 'asc' ? ArrowUp : ArrowDown;

        return <button type="button" onClick={() => sortBy(sort)} aria-label={`Sort by ${label}${selected ? `, currently ${activeDirection === 'asc' ? 'ascending' : 'descending'}` : ''}`} className="inline-flex min-h-8 items-center gap-1.5 rounded-md text-left transition hover:text-violet-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-violet-500">
            {label}<Icon aria-hidden="true" className={`size-3.5 ${selected ? 'text-violet-600' : 'text-slate-300'}`} />
        </button>;
    };
    const hasTrend = analytics.trend.some((item) => item.stories > 0);
    const hasStatusData = analytics.statusDistribution.some((item) => item.count > 0);
    const hasMediaTypeData = analytics.mediaTypes.length > 0;

    return <AdminLayout><Head title="Stories" /><div className="space-y-6">
        <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-end"><div><p className="text-sm font-medium text-[#705caa]">Trust & safety</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Stories</h1><p className="mt-2 text-sm text-slate-500">Review story metadata and record removal decisions. Media is not served in this console.</p></div><span className="text-xs text-slate-400">Metadata only · no story content or media access</span></div>
        <section aria-label="Story analytics" className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">{([
            ['Active', analytics.summary.activeStories, ShieldCheck], ['Expired', analytics.summary.expiredStories, Clock3], ['Removed', analytics.summary.removedStories, Trash2],
        ] as const).map(([label, value, Icon]) => <article key={label} className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm shadow-violet-950/[.02]"><div className="flex items-center justify-between"><span className="text-xs font-medium text-slate-500">{label}</span><span className="grid size-8 place-items-center rounded-lg bg-violet-50 text-violet-700"><Icon className="size-4" /></span></div><p className="mt-3 text-2xl font-semibold tracking-tight text-[#24134b]">{fmt(value)}</p></article>)}</section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02]"><header className="border-b border-slate-100 px-5 py-4"><h2 className="text-sm font-semibold text-[#24134b]">Story creation trend</h2><p className="mt-1 text-xs text-slate-400">Creation date · {analytics.timezone} · {analytics.range.from} to {analytics.range.to}</p></header><div className="h-44 px-2 py-3 sm:px-5">{hasTrend ? <ResponsiveContainer width="100%" height="100%"><AreaChart data={analytics.trend} margin={{ top: 8, right: 10, left: -20, bottom: 0 }}><defs><linearGradient id="storyGradient" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stopColor="#7658f5" stopOpacity={0.2} /><stop offset="100%" stopColor="#7658f5" stopOpacity={0} /></linearGradient></defs><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="date" tickFormatter={reportDate} tickLine={false} axisLine={false} tick={{ fill: '#9892a6', fontSize: 10 }} minTickGap={22} /><YAxis allowDecimals={false} tickLine={false} axisLine={false} tick={{ fill: '#9892a6', fontSize: 10 }} /><Tooltip contentStyle={{ border: '1px solid #e9e5f5', borderRadius: 10, fontSize: 11 }} /><Area type="monotone" dataKey="stories" name="Stories" stroke="#7658f5" strokeWidth={2} fill="url(#storyGradient)" /></AreaChart></ResponsiveContainer> : <div className="grid h-full place-items-center text-sm text-slate-400">No stories recorded in this period</div>}</div></section>
        <section aria-label="Story status and media analytics" className="grid gap-4 lg:grid-cols-2">
            <article className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02]"><header className="border-b border-slate-100 px-5 py-4"><h2 className="text-sm font-semibold text-[#24134b]">Current status distribution</h2><p className="mt-1 text-xs text-slate-400">All stored stories · expiry is derived from expires_at</p></header><div className="h-48 px-3 py-4">{hasStatusData ? <ResponsiveContainer width="100%" height="100%"><BarChart data={analytics.statusDistribution} layout="vertical" margin={{ top: 2, right: 14, bottom: 2, left: 0 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" horizontal={false} /><XAxis type="number" allowDecimals={false} tickLine={false} axisLine={false} tick={{ fill: '#9892a6', fontSize: 10 }} /><YAxis type="category" dataKey="status" width={64} tickFormatter={(value: string) => value[0].toUpperCase() + value.slice(1)} tickLine={false} axisLine={false} tick={{ fill: '#716b7f', fontSize: 11 }} /><Tooltip formatter={(value) => [fmt(Number(value)), 'Stories']} contentStyle={{ border: '1px solid #e9e5f5', borderRadius: 10, fontSize: 11 }} /><Bar dataKey="count" name="Stories" fill="#7658f5" radius={[0, 6, 6, 0]} maxBarSize={20} /></BarChart></ResponsiveContainer> : <div className="grid h-full place-items-center text-sm text-slate-400">No story status records</div>}</div></article>
            <article className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02]"><header className="border-b border-slate-100 px-5 py-4"><h2 className="text-sm font-semibold text-[#24134b]">Media types in selected period</h2><p className="mt-1 text-xs text-slate-400">Story creation date · {analytics.timezone} · {analytics.range.from} to {analytics.range.to}</p></header><div className="h-48 px-3 py-4">{hasMediaTypeData ? <ResponsiveContainer width="100%" height="100%"><BarChart data={analytics.mediaTypes} layout="vertical" margin={{ top: 2, right: 14, bottom: 2, left: 0 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" horizontal={false} /><XAxis type="number" allowDecimals={false} tickLine={false} axisLine={false} tick={{ fill: '#9892a6', fontSize: 10 }} /><YAxis type="category" dataKey="mediaType" width={64} tickFormatter={(value: string) => value[0].toUpperCase() + value.slice(1)} tickLine={false} axisLine={false} tick={{ fill: '#716b7f', fontSize: 11 }} /><Tooltip formatter={(value) => [fmt(Number(value)), 'Stories']} contentStyle={{ border: '1px solid #e9e5f5', borderRadius: 10, fontSize: 11 }} /><Bar dataKey="count" name="Stories" fill="#9b84f8" radius={[0, 6, 6, 0]} maxBarSize={20} /></BarChart></ResponsiveContainer> : <div className="grid h-full place-items-center text-sm text-slate-400">No media metadata in this period</div>}</div></article>
        </section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02] admin-table-panel"><form noValidate onSubmit={apply} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4">
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>Search</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search" className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300" /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">From<AdminDatePicker ariaLabel="From date" value={from} max={to || undefined} onChange={setFrom} /></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Created to · {analytics.timezone}<AdminDatePicker ariaLabel={`Stories created to · ${analytics.timezone}`} value={to} min={from || undefined} max={new Date().toISOString().slice(0, 10)} onChange={setTo} /></label>
            <div className="admin-table-toolbar-actions"><button className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white">Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-600">Clear</button></div>
        </form><div role="region" aria-label="Stories table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[690px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">Story</th><th aria-sort={activeSort === 'media_type' ? activeDirection === 'asc' ? 'ascending' : 'descending' : 'none'} className="px-4 py-3">{sortHeading('Media type', 'media_type')}</th><th aria-sort={activeSort === 'status' ? activeDirection === 'asc' ? 'ascending' : 'descending' : 'none'} className="px-4 py-3">{sortHeading('Status', 'status')}</th><th aria-sort={activeSort === 'created_at' ? activeDirection === 'asc' ? 'ascending' : 'descending' : 'none'} className="px-4 py-3">{sortHeading(`Created · ${analytics.timezone}`, 'created_at')}</th><th className="px-4 py-3">Expires · {analytics.timezone}</th><th className="px-5 py-3 text-right">Actions</th></tr></thead><tbody className="divide-y divide-slate-100">{stories.data.map((story) => <tr key={story.id} className="hover:bg-violet-50/35"><td className="px-5 py-3.5"><Link href={detailUrl(story.id)} className="text-sm font-semibold text-slate-800">Story #{story.id}</Link><p className="mt-1 text-[11px] text-slate-400">Owner #{story.userId}</p></td><td className="px-4 py-3.5 text-sm capitalize text-slate-600">{story.mediaType}</td><td className="px-4 py-3.5"><AdminTableStatus status={story.status} /></td><td className="px-4 py-3.5 text-sm text-slate-500">{date(story.createdAt, analytics.timezone)}</td><td className="px-4 py-3.5 text-sm text-slate-500">{date(story.expiresAt, analytics.timezone)}</td><td className="px-5 py-3.5 text-right"><Link href={detailUrl(story.id)} aria-label={`View story ${story.id}`} title="View story" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link></td></tr>)}{!stories.data.length && <tr><td colSpan={6} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Camera className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No stories stored</p><p className="mt-1 text-xs text-slate-400">The existing client prototype keeps stories locally; this list fills when a backend writer is integrated.</p></td></tr>}</tbody></table></div>
        <AdminTablePagination pagination={stories} /></section>
    </div></AdminLayout>;
}
