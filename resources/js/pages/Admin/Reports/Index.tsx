import AdminLayout from '@/components/admin/AdminLayout';
import { categoryLabel } from '@/components/admin/reportCategories';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle, Eye, FileWarning, ShieldCheck } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

type ReportRow = { id: number; reportedUserId: number | null; category: string; status: string; priority: string; messageCount: number; createdAt: string | null };
type Props = {
    reports: { data: ReportRow[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number };
    filters: Record<string, string>;
    analytics: { summary: { matchingReports: number; openReports: number; urgentReports: number; resolvedInRange: number }; trend: { date: string; reports: number }[]; statuses: { status: string; count: number }[]; range: { from: string; to: string } };
};

const fmt = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const pretty = (value: string) => value.replace('_', ' ');
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium' }).format(new Date(value)) : '—';

export default function ReportIndex({ reports, filters, analytics }: Props) {
    const [search, setSearch] = useState(filters.search ?? '');
    const [status, setStatus] = useState(filters.status ?? '');
    const [priority, setPriority] = useState(filters.priority ?? '');
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const apply = (event?: FormEvent) => { event?.preventDefault(); router.get('/admin/reports', { search: search.trim(), status, priority, from, to, per_page: filters.per_page ?? '10', sort: filters.sort, direction: filters.direction }, { preserveState: true, preserveScroll: true, replace: true }); };
    const clear = () => {
        setSearch('');
        setStatus('');
        setPriority('');
        setFrom('');
        setTo('');
        router.get('/admin/reports', {}, { preserveScroll: true, preserveState: true, replace: true });
    };
    const trend = analytics.trend.some((item) => item.reports > 0);
    const sortUrl = (sort: string) => { const query = new URLSearchParams({ ...filters, sort, direction: filters.sort === sort && filters.direction === 'asc' ? 'desc' : 'asc' }); return `/admin/reports?${query}`; };
    const detailUrl = (id: number) => { const query = new URLSearchParams(filters).toString(); return `/admin/reports/${id}${query ? `?${query}` : ''}`; };

    return <AdminLayout><Head title="Reports" /><div className="space-y-6">
        <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-end"><div><p className="text-sm font-medium text-[#705caa]">Trust & safety</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">User reports</h1><p className="mt-2 text-sm text-slate-500">Review reporter descriptions and record every resolution step.</p></div><p className="text-xs text-slate-400">Participant identities remain separately restricted.</p></div>
        <section aria-label="Report analytics" className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">{([
            ['Matching reports', analytics.summary.matchingReports, FileWarning], ['Open', analytics.summary.openReports, ShieldCheck], ['High priority open', analytics.summary.urgentReports, AlertTriangle], ['Resolved in range', analytics.summary.resolvedInRange, ShieldCheck],
        ] as [string, number, LucideIcon][]).map(([label, value, Icon]) => <article key={label} className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm shadow-violet-950/[.02]"><div className="flex items-center justify-between"><span className="text-xs font-medium text-slate-500">{label}</span><span className="grid size-8 place-items-center rounded-lg bg-violet-50 text-violet-700"><Icon className="size-4" /></span></div><p className="mt-3 text-2xl font-semibold tracking-tight text-[#24134b]">{fmt(value)}</p></article>)}</section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02]"><header className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4"><div><h2 className="text-sm font-semibold text-[#24134b]">Report volume</h2><p className="mt-1 text-xs text-slate-400">Submitted date · {analytics.range.from} to {analytics.range.to}</p></div><div className="flex flex-wrap gap-2">{analytics.statuses.map((item) => <span key={item.status} className="rounded-full bg-slate-50 px-2.5 py-1 text-[10px] capitalize text-slate-500">{pretty(item.status)} <strong className="ml-1 text-slate-700">{fmt(item.count)}</strong></span>)}</div></header><div className="h-44 px-2 py-3 sm:px-5">{trend ? <ResponsiveContainer width="100%" height="100%"><AreaChart data={analytics.trend} margin={{ top: 8, right: 10, left: -20, bottom: 0 }}><defs><linearGradient id="reportGradient" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stopColor="#7658f5" stopOpacity={0.2} /><stop offset="100%" stopColor="#7658f5" stopOpacity={0} /></linearGradient></defs><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="date" tickFormatter={(value: string) => new Date(`${value}T00:00:00`).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })} tickLine={false} axisLine={false} tick={{ fill: '#9892a6', fontSize: 10 }} minTickGap={22} /><YAxis allowDecimals={false} tickLine={false} axisLine={false} tick={{ fill: '#9892a6', fontSize: 10 }} /><Tooltip contentStyle={{ border: '1px solid #e9e5f5', borderRadius: 10, fontSize: 11 }} /><Area type="monotone" dataKey="reports" name="Reports" stroke="#7658f5" strokeWidth={2} fill="url(#reportGradient)" /></AreaChart></ResponsiveContainer> : <div className="grid h-full place-items-center text-sm text-slate-400">No reports recorded in this period</div>}</div></section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02] admin-table-panel">
            <form noValidate onSubmit={apply} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4">
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>Search</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search" className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300" /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">From<AdminDatePicker ariaLabel="From date" value={from} max={to || undefined} onChange={setFrom} /></label>
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">To<AdminDatePicker ariaLabel="Report to date" value={to} min={from || undefined} max={new Date().toISOString().slice(0, 10)} onChange={setTo} /></label>
                
                <div className="admin-table-toolbar-actions"><button className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white hover:bg-[#5438e5]">Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-600">Clear</button></div>
            </form>
            <div role="region" aria-label="User reports table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[720px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">Report</th><th className="px-4 py-3"><Link href={sortUrl('category')} className="inline-flex min-h-9 items-center rounded-md hover:text-violet-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">Category</Link></th><th className="px-4 py-3"><Link href={sortUrl('priority')} className="inline-flex min-h-9 items-center rounded-md hover:text-violet-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">Priority</Link></th><th className="px-4 py-3"><Link href={sortUrl('status')} className="inline-flex min-h-9 items-center rounded-md hover:text-violet-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">Status</Link></th><th className="px-4 py-3"><Link href={sortUrl('created_at')} className="inline-flex min-h-9 items-center rounded-md hover:text-violet-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">Submitted</Link></th><th className="px-5 py-3 text-right">Actions</th></tr></thead><tbody className="divide-y divide-slate-100">{reports.data.map((report) => <tr key={report.id} className="hover:bg-violet-50/35"><td className="px-5 py-3.5"><Link href={detailUrl(report.id)} className="text-sm font-semibold text-slate-800">#{report.id}</Link><p className="mt-1 text-[11px] text-slate-400">Reported account {report.reportedUserId ? `#${report.reportedUserId}` : 'unavailable'}</p>{report.messageCount > 0 && <span className="mt-1 inline-block rounded-full bg-violet-50 px-2 py-0.5 text-[10px] font-semibold text-violet-700">{report.messageCount} {report.messageCount === 1 ? 'message' : 'messages'}</span>}</td><td className="px-4 py-3.5 text-sm capitalize text-slate-600">{categoryLabel(report.category)}</td><td className="px-4 py-3.5"><AdminTableStatus status={report.priority} /></td><td className="px-4 py-3.5"><AdminTableStatus status={report.status} /></td><td className="px-4 py-3.5 text-sm text-slate-500">{date(report.createdAt)}</td><td className="px-5 py-3.5 text-right"><Link href={detailUrl(report.id)} aria-label={`Review report ${report.id}`} title="Review report" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link></td></tr>)}{reports.data.length === 0 && <tr><td colSpan={6} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><FileWarning className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No reports found</p><p className="mt-1 text-xs text-slate-400">Reports will appear when the connected user reporting workflow stores them.</p></td></tr>}</tbody></table></div>
            <AdminTablePagination pagination={reports} />
        </section>
    </div></AdminLayout>;
}
