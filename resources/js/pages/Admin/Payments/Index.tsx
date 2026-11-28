import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import { Head, Link, router } from '@inertiajs/react';
import { Eye, ReceiptText } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type Purchase = {
    id: number; userId: number | null; userName: string | null; phone: string | null; packageName: string; totalCoins: number;
    amountMinor: number; currency: string; refundedMinor: number; status: string; orderId: string | null; paymentId: string | null;
    createdAt: string | null; paidAt: string | null;
};
type Props = {
    purchases: { data: Purchase[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number };
    filters: Record<string, string>;
    summary: { statuses: { status: string; purchases: number; amountMinor: number }[]; grossMinor: number; refundedMinor: number; coinsSold: number };
    can: { refund: boolean };
};

const statusOptions = ['created', 'processing', 'paid', 'failed', 'partially_refunded', 'refunded'];
const number = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const amount = (minor: number, currency: string) => new Intl.NumberFormat('en-IN', { style: 'currency', currency }).format(minor / 100);
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';

export default function PaymentIndex({ purchases, filters, summary }: Props) {
    const [search, setSearch] = useState(filters.search ?? '');
    const [status, setStatus] = useState(filters.status ?? '');
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const apply = (event?: FormEvent) => { event?.preventDefault(); router.get('/admin/payments', { search: search.trim(), status, from, to, sort: filters.sort, direction: filters.direction, per_page: filters.per_page ?? '10' }, { preserveState: true, preserveScroll: true, replace: true }); };
    const clear = () => router.get('/admin/payments', {}, { replace: true });
    const query = new URLSearchParams(filters).toString();
    const count = (keys: string[]) => summary.statuses.filter((row) => keys.includes(row.status)).reduce((total, row) => total + row.purchases, 0);

    return <AdminLayout><Head title="Coin purchases" /><div className="space-y-6">
        <div><p className="text-sm font-medium text-[#705caa]">Finance operations</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Coin purchases</h1><p className="mt-2 text-sm text-slate-500">Razorpay coin purchases and their payment status. Open a purchase to review its timeline or submit a refund.</p></div>
        <section aria-label="Coin purchase summary" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <article className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">Gross collected</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{amount(summary.grossMinor, 'INR')}</p><p className="mt-1 text-xs text-slate-400">{number(count(['paid', 'partially_refunded', 'refunded']))} paid purchases</p></article>
            <article className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">Coins sold</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{number(summary.coinsSold)}</p><p className="mt-1 text-xs text-slate-400">Credited to member wallets</p></article>
            <article className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">Refunded</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{amount(summary.refundedMinor, 'INR')}</p><p className="mt-1 text-xs text-slate-400">{number(count(['partially_refunded', 'refunded']))} refunded purchases</p></article>
            <article className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">Failed or unpaid</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{number(count(['failed', 'created', 'processing']))}</p><p className="mt-1 text-xs text-slate-400">Failed, created or processing orders</p></article>
        </section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel"><form noValidate onSubmit={apply} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4"><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>Search</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Member, order or payment id" className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300" /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Status<select value={status} onChange={(event) => setStatus(event.target.value)} className="h-11 min-w-40 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">All statuses</option>{statusOptions.map((option) => <option key={option} value={option}>{option.replace(/_/g, ' ')}</option>)}</select></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">From<AdminDatePicker ariaLabel="From date" value={from} max={to || undefined} onChange={setFrom} /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">To<AdminDatePicker ariaLabel="Created to" value={to} min={from || undefined} max={new Date().toISOString().slice(0, 10)} onChange={setTo} /></label><div className="admin-table-toolbar-actions"><button className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white">Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600">Clear</button></div></form>
            <div role="region" aria-label="Coin purchases table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[900px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">Purchase</th><th className="px-4 py-3">Member</th><th className="px-4 py-3">Package</th><th className="px-4 py-3">Amount</th><th className="px-4 py-3">Refunded</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Created</th><th className="px-5 py-3 text-right">Actions</th></tr></thead><tbody className="divide-y divide-slate-100">{purchases.data.map((row) => <tr key={row.id} className="hover:bg-violet-50/35"><td className="px-5 py-4"><p className="text-sm font-semibold text-slate-700">#{row.id}</p><p className="mt-1 break-all text-[10px] text-slate-400">{row.orderId ?? 'No order id'}</p></td><td className="px-4 py-4 text-sm text-slate-600">{row.userId ? <><p>{row.userName}</p><p className="mt-1 text-[10px] text-slate-400">{row.phone ?? `User #${row.userId}`}</p></> : 'Deleted account'}</td><td className="px-4 py-4 text-sm text-slate-600"><p>{row.packageName}</p><p className="mt-1 text-[10px] text-slate-400">{number(row.totalCoins)} coins</p></td><td className="px-4 py-4 text-sm font-semibold text-slate-700">{amount(row.amountMinor, row.currency)}</td><td className="px-4 py-4 text-sm text-slate-600">{row.refundedMinor > 0 ? amount(row.refundedMinor, row.currency) : '—'}</td><td className="px-4 py-4"><AdminTableStatus status={row.status} /></td><td className="px-4 py-4 text-xs text-slate-500">{date(row.createdAt)}</td><td className="px-5 py-4 text-right"><Link href={`/admin/payments/${row.id}${query ? `?${query}` : ''}`} aria-label={`Review purchase ${row.id}`} title="Review purchase" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link></td></tr>)}{!purchases.data.length && <tr><td colSpan={8} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><ReceiptText className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No coin purchases found</p><p className="mt-1 text-xs text-slate-400">Purchases appear when members start a Razorpay checkout.</p></td></tr>}</tbody></table></div>
            <AdminTablePagination pagination={purchases} />
        </section>
    </div></AdminLayout>;
}
