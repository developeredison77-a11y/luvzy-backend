import AdminLayout from '@/components/admin/AdminLayout';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { categoryLabel } from '@/components/admin/reportCategories';
import { Head, Link, router } from '@inertiajs/react';
import { Eye } from 'lucide-react';

type Row = { id: number; category: string; source: string | null; status: string; priority: string; escalationStatus: string | null; legalHold: boolean; createdAt: string | null };
type Props = {
    reports: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number };
    filters: { status: string };
};

const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const pretty = (value: string | null) => value ? value.replace(/_/g, ' ') : '—';

export default function ChildSafetyReportIndex({ reports, filters }: Props) {
    return <AdminLayout><Head title="Child safety reports" /><div className="space-y-6">
        <div><p className="text-sm font-medium text-rose-700">Restricted</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Child safety reports</h1><p className="mt-2 text-sm text-slate-500">Every view and action is recorded. Do not copy or share report content outside this page.</p></div>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel">
            <div className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4">
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Status<select value={filters.status} onChange={(event) => router.get('/admin/child-safety-reports', event.target.value ? { status: event.target.value } : {}, { preserveScroll: true, replace: true })} className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">All</option>{['open', 'under_review', 'resolved', 'dismissed'].map((value) => <option key={value} value={value}>{pretty(value)}</option>)}</select></label>
            </div>
            <div role="region" aria-label="Child safety reports table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[720px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">Report</th><th className="px-4 py-3">Category</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Escalation</th><th className="px-4 py-3">Submitted</th><th className="px-5 py-3 text-right">Actions</th></tr></thead>
                <tbody className="divide-y divide-slate-100">{reports.data.map((report) => <tr key={report.id}>
                    <td className="px-5 py-3.5"><Link href={`/admin/child-safety-reports/${report.id}`} className="text-sm font-semibold text-slate-800">#{report.id}</Link><p className="mt-1 text-[11px] capitalize text-slate-400">{pretty(report.source)}{report.legalHold ? ' · legal hold' : ''}</p></td>
                    <td className="px-4 py-3.5 text-sm text-slate-600">{categoryLabel(report.category)}</td>
                    <td className="px-4 py-3.5"><AdminTableStatus status={report.status} /></td>
                    <td className="px-4 py-3.5 text-sm capitalize text-slate-600">{pretty(report.escalationStatus)}</td>
                    <td className="px-4 py-3.5 text-sm text-slate-500">{date(report.createdAt)}</td>
                    <td className="px-5 py-3.5 text-right"><Link href={`/admin/child-safety-reports/${report.id}`} aria-label={`Review report ${report.id}`} title="Review report" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link></td>
                </tr>)}{reports.data.length === 0 && <tr><td colSpan={6} className="px-6 py-14 text-center text-sm text-slate-400">No child safety reports</td></tr>}</tbody></table></div>
            <AdminTablePagination pagination={reports} />
        </section>
    </div></AdminLayout>;
}
