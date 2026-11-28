import AdminLayout from '@/components/admin/AdminLayout';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import { useContactRequestUpdates } from '@/components/admin/useContactRequestUpdates';
import { Head, Link, router } from '@inertiajs/react';
import { Eye, Mail } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type Row = { id: number; reference: string | null; subject: string; topic: string | null; memberId: number; memberName: string; memberRole: string | null; status: string; unreadCount: number; lastMessage: string | null; lastFromTeam: boolean; lastMessageAt: string | null };
type Props = {
    requests: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number };
    filters: { status: string; search: string };
    can: { viewMember: boolean };
};

const when = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const tabs: [string, string][] = [['open', 'Open'], ['resolved', 'Resolved'], ['all', 'All']];

export default function ContactRequestIndex({ requests, filters, can }: Props) {
    const [search, setSearch] = useState(filters.search ?? '');
    const go = (params: Record<string, string>) => router.get('/admin/contact-requests', params, { preserveState: true, preserveScroll: true, replace: true });
    const apply = (event: FormEvent) => { event.preventDefault(); go({ status: filters.status, search: search.trim() }); };
    // New requests and member messages appear without a reload.
    useContactRequestUpdates(() => router.reload({ only: ['requests', 'navigationCounts', 'flash'] }));

    return <AdminLayout><Head title="Contact Requests" /><div className="space-y-6">
        <div><p className="text-sm font-medium text-[#705caa]">Trust & safety</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Contact Requests</h1><p className="mt-2 text-sm text-slate-500">Members write to the team from the Contact us page. Replies appear to them as “LUVZY Support”.</p></div>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02] admin-table-panel">
            <form noValidate onSubmit={apply} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4">
                <div role="group" aria-label="Request status" className="flex gap-1 rounded-xl bg-slate-50 p-1">{tabs.map(([value, label]) => <button key={value} type="button" aria-pressed={filters.status === value} onClick={() => go({ status: value, search: filters.search })} className={`h-9 rounded-lg px-3 text-sm font-semibold ${filters.status === value ? 'bg-white text-violet-800 shadow-sm' : 'text-slate-500'}`}>{label}</button>)}</div>
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>User name, id, subject or reference</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search" className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300" /></label>
                <div className="admin-table-toolbar-actions"><button className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white hover:bg-[#5438e5]">Search</button></div>
            </form>
            <div role="region" aria-label="Contact requests. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[860px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">User</th><th className="px-4 py-3">Subject</th><th className="px-4 py-3">Last message</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Updated</th><th className="px-5 py-3 text-right">Open</th></tr></thead><tbody className="divide-y divide-slate-100">
                {requests.data.map((row) => <tr key={row.id} className="hover:bg-violet-50/35">
                    <td className="px-5 py-3.5">{can.viewMember ? <Link href={`/admin/users/${row.memberId}`} className="text-sm font-semibold text-violet-700 underline-offset-4 hover:underline">{row.memberName}</Link> : <span className="text-sm font-semibold text-slate-800">{row.memberName}</span>}<p className="mt-1 text-[11px] capitalize text-slate-400">{row.memberRole ?? 'member'} · #{row.memberId}</p></td>
                    <td className="max-w-[260px] px-4 py-3.5"><Link href={`/admin/contact-requests/${row.id}`} className="block truncate text-sm font-semibold text-slate-800 hover:text-violet-700">{row.subject}</Link><p className="mt-1 text-[11px] text-slate-400">{row.reference ?? `Request #${row.id}`}{row.topic && <span className="ml-1.5 rounded-full bg-violet-50 px-2 py-0.5 font-semibold text-violet-700">{row.topic}</span>}</p></td>
                    <td className="max-w-[300px] px-4 py-3.5 text-sm text-slate-600"><p className="truncate">{row.lastFromTeam && <span className="text-slate-400">You: </span>}{row.lastMessage ?? '—'}</p></td>
                    <td className="px-4 py-3.5">{row.unreadCount > 0 ? <span className="rounded-full bg-rose-50 px-2.5 py-1 text-xs font-semibold text-rose-700">{row.unreadCount} new</span> : <span className={`rounded-full px-2.5 py-1 text-xs font-semibold capitalize ${row.status === 'open' ? 'bg-violet-50 text-violet-700' : 'bg-slate-100 text-slate-500'}`}>{row.status}</span>}</td>
                    <td className="px-4 py-3.5 text-sm text-slate-500">{when(row.lastMessageAt)}</td>
                    <td className="px-5 py-3.5 text-right"><Link href={`/admin/contact-requests/${row.id}`} aria-label={`Open request ${row.subject} from ${row.memberName}`} title="Open request" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link></td>
                </tr>)}
                {requests.data.length === 0 && <tr><td colSpan={6} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Mail className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No requests here</p><p className="mt-1 text-xs text-slate-400">Requests appear when a member writes to us from Contact us.</p></td></tr>}
            </tbody></table></div>
            <AdminTablePagination pagination={requests} />
        </section>
    </div></AdminLayout>;
}
