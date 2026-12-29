import AdminLayout from '@/components/admin/AdminLayout';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { Head, Link } from '@inertiajs/react';
import { Eye, Landmark } from 'lucide-react';

type Status = 'all' | 'pending' | 'verified';
type Account = { id: number; hostId: number; hostName: string | null; hostDeleted: boolean; accountHolderName: string; bankName: string; accountNumber: string; ifscCode: string; status: string; submittedAt: string | null; createdAt: string | null; verifiedAt: string | null };
type Props = { accounts: { data: Account[]; from: number | null; to: number | null; total: number; per_page: number; current_page: number; last_page: number }; filters: { status: Status }; counts: Record<Status, number>; can: { viewHost: boolean } };

const tabs: { value: Status; label: string }[] = [{ value: 'pending', label: 'Pending' }, { value: 'verified', label: 'Verified' }, { value: 'all', label: 'All' }];
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';

export default function PayoutAccountIndex({ accounts, filters, counts, can }: Props) {
    return <AdminLayout><Head title="Bank account submissions" /><div className="space-y-6">
        <div><p className="text-sm font-medium text-[#705caa]">Host management</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Bank account submissions</h1><p className="mt-2 text-sm text-slate-500">Payout accounts saved by hosts, with full bank details. Every view is recorded in the audit history.</p></div>
        <section className="admin-table-panel overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm">
            <nav aria-label="Verification status" className="flex flex-wrap gap-2 border-b border-slate-100 p-4">{tabs.map((tab) => <Link key={tab.value} href={`/admin/payout-accounts?status=${tab.value}`} aria-current={filters.status === tab.value ? 'page' : undefined} className={`inline-flex h-10 items-center rounded-xl px-4 text-sm font-semibold ${filters.status === tab.value ? 'bg-[#6c4dff] text-white' : 'border border-slate-200 text-slate-600'}`}>{tab.label} ({counts[tab.value]})</Link>)}</nav>
            <div role="region" aria-label="Bank account submissions table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[1040px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">Host</th><th className="px-4 py-3">Account holder</th><th className="px-4 py-3">Bank</th><th className="px-4 py-3">Account number</th><th className="px-4 py-3">IFSC</th><th className="px-4 py-3">Submitted</th><th className="px-4 py-3">Status</th><th className="px-5 py-3 text-right">Actions</th></tr></thead><tbody className="divide-y divide-slate-100">{accounts.data.map((row) => <tr key={row.id} className="hover:bg-violet-50/35">
                <td className="px-5 py-4">{row.hostDeleted ? <p className="text-sm text-slate-600">Deleted account</p> : can.viewHost ? <Link href={`/admin/users/${row.hostId}`} className="text-sm font-semibold text-violet-700 hover:underline">{row.hostName ?? 'Unnamed host'}</Link> : <p className="text-sm text-slate-700">{row.hostName ?? 'Unnamed host'}</p>}<p className="mt-1 text-[10px] text-slate-400">#{row.hostId}</p></td>
                <td className="px-4 py-4 text-sm text-slate-700">{row.accountHolderName}</td>
                <td className="px-4 py-4 text-sm text-slate-700">{row.bankName}</td>
                <td className="whitespace-nowrap px-4 py-4 text-sm font-semibold tabular-nums text-[#24134b]">{row.accountNumber}</td>
                <td className="whitespace-nowrap px-4 py-4 text-sm tabular-nums text-slate-700">{row.ifscCode}</td>
                <td className="whitespace-nowrap px-4 py-4 text-sm text-slate-600">{date(row.submittedAt)}<p className="mt-1 text-[10px] text-slate-400">First added {date(row.createdAt)}</p></td>
                <td className="px-4 py-4"><AdminTableStatus status={row.status} />{row.verifiedAt && <p className="mt-1 whitespace-nowrap text-[10px] text-slate-400">{date(row.verifiedAt)}</p>}</td>
                <td className="px-5 py-4 text-right"><Link href={`/admin/payout-accounts/${row.id}`} aria-label={`View bank account ${row.id}`} title="View account" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link></td>
            </tr>)}{!accounts.data.length && <tr><td colSpan={8} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Landmark className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No bank accounts found</p><p className="mt-1 text-xs text-slate-400">Accounts appear when a host saves payout details.</p></td></tr>}</tbody></table></div>
            <AdminTablePagination pagination={accounts} defaultPerPage={20} pageSizes={[20]} />
        </section>
    </div></AdminLayout>;
}
