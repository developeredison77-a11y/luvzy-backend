import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import AnalyticsFilterBar from '@/components/admin/AnalyticsFilterBar';
import { Head } from '@inertiajs/react';
import {
    Activity, ArrowUpRight, Coins, CreditCard, PhoneCall, ReceiptText, ShieldAlert, Sparkles, Users, Wallet,
    type LucideIcon,
} from 'lucide-react';
import {
    Area, AreaChart, CartesianGrid, Legend, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import type { ReactNode } from 'react';

type Filters = { from: string; to: string; minDate: string; maxDate: string };
type TrendPoint = { bucket: string; label: string; registrations: number };
type LedgerTrend = {
    assetType: string;
    unitCode: string;
    points: { bucket: string; label: string; credits: number; debits: number; creditedUnits: string; debitedUnits: string }[];
};
type PaymentMetrics = {
    purchases: number; coinsSold: number; coinsClawedBack: number; clawbackShortfall: number; refundedPurchases: number;
    byCurrency: { currency: string; purchases: number; grossMinor: number; refundedMinor: number; coinsSold: number }[];
};
type UsageMetrics = { coinsConsumedByCalls: number; coinsConsumedByChat: number; hostEarningsFromCallsPaise: number; hostEarningsFromChatPaise: number; hostEarningsAccruedPaise: number };
type EarningsMetrics = { totalPaise: number; hostPaise: number; companyPaise: number };
type CallMetrics = { total: number; statuses: Record<string, number>; types: Record<string, number>; billedMinutes: number; coinsCharged: number; hostEarningsPaise: number };
type Props = {
    filters: Filters;
    range: { from: string; to: string; timezone: string };
    generatedAt: string;
    can: { usersView: boolean; reportsReview: boolean; walletsView: boolean; withdrawalsReview: boolean; storiesModerate: boolean; paymentsView: boolean; callsView: boolean };
    summary: {
        totalUsers: number;
        newUsersInPeriod: number;
        previousPeriodNewUsers: number;
        newUsersChangePercent: number | null;
        adminAccounts: number;
        accountStatuses: Record<string, number>;
    };
    registrations: TrendPoint[];
    walletLedgerTrend: LedgerTrend[] | null;
    availability: Record<string, { available: boolean; reason: string }>;
    metrics: {
        moderation?: { openUserReports: number; openStoryReports: number; urgentUserReports: number; urgentStoryReports: number };
        stories?: { active: number; expired: number; removed: number; createdInPeriod: number };
        finance?: {
            wallets?: {
                balances: { assetType: string; unitCode: string; balanceUnits: string }[];
                ledgerEntriesInPeriod: number;
                creditsInPeriod: number;
                debitsInPeriod: number;
            };
            withdrawals?: { pendingCount: number; requestedInPeriod: number; statusCounts: Record<string, number> };
            payments?: PaymentMetrics;
            usage?: UsageMetrics;
            earnings?: EarningsMetrics;
        };
        calls?: CallMetrics;
    };
    recentUsers: { id: number; status: string; createdAt: string | null }[];
    recentLedgerEntries: {
        id: number; direction: string; units: string; assetType: string; unitCode: string;
        referenceType: string | null; createdAt: string | null;
    }[];
    recentWithdrawals: { id: number; reference: string; currency: string; status: string; requestedAt: string | null }[];
};

const panelClass = 'min-w-0 rounded-2xl border border-[#e9e5f5] bg-white p-5 shadow-[0_12px_36px_-26px_rgba(52,31,94,.28)] sm:p-6';
const number = (value: number | string) => new Intl.NumberFormat('en-IN', { maximumFractionDigits: 0 }).format(Number(value));
const money = (minor: number, currency = 'INR') => new Intl.NumberFormat('en-IN', { style: 'currency', currency }).format(minor / 100);
const moneyByCurrency = (rows: PaymentMetrics['byCurrency'], pick: (row: PaymentMetrics['byCurrency'][number]) => number) => rows.length ? rows.map((row) => money(pick(row), row.currency)).join(' · ') : money(0);
const dateTime = (value: string | null, timezone: string) => value
    ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: timezone }).format(new Date(value))
    : '—';

function MetricCard({ title, value, detail, icon: Icon, href }: {
    title: string; value: string; detail: string; icon: LucideIcon; href?: string;
}) {
    const content = <>
        <div className="flex items-start justify-between gap-3">
            <div className="min-w-0"><p className="text-xs font-medium text-slate-500">{title}</p><p className="mt-3 truncate text-[27px] font-semibold leading-none tracking-tight tabular-nums text-[#24134b]">{value}</p></div>
            <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-[#f1edff] text-[#6c4dff]"><Icon aria-hidden="true" className="size-[18px]" /></span>
        </div>
        <p className="mt-3 text-[11px] text-slate-400">{detail}</p>
    </>;
    const className = 'block rounded-2xl border border-[#e9e5f5] bg-gradient-to-br from-white to-violet-50/40 p-4 shadow-[0_12px_36px_-26px_rgba(52,31,94,.34)] sm:p-5';
    return href ? <a href={href} className={`${className} transition hover:-translate-y-0.5 motion-reduce:transition-none`}>{content}</a> : <article className={className}>{content}</article>;
}

function SectionHeading({ title, description, action }: { title: string; description: string; action?: ReactNode }) {
    return <div className="flex flex-wrap items-start justify-between gap-3"><div><h2 className="text-sm font-semibold text-[#24134b]">{title}</h2><p className="mt-1 text-[11px] leading-4 text-slate-400">{description}</p></div>{action}</div>;
}

export default function Dashboard({ filters, range, generatedAt, can, summary, registrations, walletLedgerTrend, availability, metrics, recentUsers, recentLedgerEntries, recentWithdrawals }: Props) {
    const walletActivity = [...(walletLedgerTrend ?? []).reduce((buckets, series) => {
        for (const point of series.points) {
            const bucket = buckets.get(point.bucket) ?? { bucket: point.bucket, label: point.label, credits: 0, debits: 0 };
            bucket.credits += point.credits;
            bucket.debits += point.debits;
            buckets.set(point.bucket, bucket);
        }
        return buckets;
    }, new Map<string, { bucket: string; label: string; credits: number; debits: number }>()).values()];
    const generatedLabel = dateTime(generatedAt, range.timezone);
    const cards = [
        { title: 'Total members', value: number(summary.totalUsers), detail: 'Registered member accounts', icon: Users, href: can.usersView ? '/admin/users' : undefined },
        { title: 'New registrations', value: number(summary.newUsersInPeriod), detail: `${range.from} – ${range.to}`, icon: ArrowUpRight, href: can.usersView ? '/admin/users' : undefined },
        ...(can.walletsView && metrics.finance?.wallets ? [{ title: 'Wallet ledger entries', value: number(metrics.finance.wallets.ledgerEntriesInPeriod), detail: 'Credits and debits in selected range', icon: Wallet }] : []),
        ...(can.withdrawalsReview && metrics.finance?.withdrawals ? [{ title: 'Pending withdrawals', value: number(metrics.finance.withdrawals.pendingCount), detail: 'Current requests awaiting review', icon: CreditCard, href: '/admin/withdrawals' }] : []),
        ...(can.paymentsView && metrics.finance?.payments ? [
            { title: 'Purchase collections', value: moneyByCurrency(metrics.finance.payments.byCurrency, (row) => row.grossMinor), detail: `${number(metrics.finance.payments.purchases)} paid purchases in selected range`, icon: ReceiptText, href: '/admin/payments' },
            { title: 'Coins sold', value: number(metrics.finance.payments.coinsSold), detail: 'Credited from paid purchases', icon: Coins, href: '/admin/payments' },
            { title: 'Purchase refunds', value: moneyByCurrency(metrics.finance.payments.byCurrency, (row) => row.refundedMinor), detail: `${number(metrics.finance.payments.refundedPurchases)} purchases refunded · ${number(metrics.finance.payments.coinsClawedBack)} coins clawed back`, icon: CreditCard, href: '/admin/payments' },
        ] : []),
        ...(can.walletsView && metrics.finance?.earnings ? [
            { title: 'Total earnings', value: money(metrics.finance.earnings.totalPaise), detail: 'Value of coins spent on paid chats and calls in selected range', icon: Coins },
            { title: 'Host earned', value: money(metrics.finance.earnings.hostPaise), detail: 'Host share credited for those chats and calls', icon: Wallet },
            { title: 'LUVZY earned', value: money(metrics.finance.earnings.companyPaise), detail: 'Total earnings minus host earned', icon: Sparkles },
        ] : []),
        ...(can.reportsReview && metrics.moderation ? [{ title: 'Open reports', value: number(metrics.moderation.openUserReports + metrics.moderation.openStoryReports), detail: 'User and story reports', icon: ShieldAlert, href: '/admin/reports' }] : []),
    ];

    return <AdminLayout>
        <Head title="Dashboard" />
        <div className="space-y-5 sm:space-y-6">
            <header className="flex flex-wrap items-end justify-between gap-3">
                <div><p className="text-sm font-semibold text-violet-700">Workspace overview</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Dashboard</h1><p className="mt-2 text-sm text-slate-500">Live metrics from records currently stored in LUVZY.</p></div>
                <div className="flex items-center gap-2 rounded-full border border-violet-100 bg-white px-3 py-2 text-[11px] font-semibold text-violet-800"><span className="size-2 rounded-full bg-emerald-500" />Updated {generatedLabel}</div>
            </header>

            <AnalyticsFilterBar filters={filters} />

            <section aria-label="Key performance indicators" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {cards.map((card) => <MetricCard key={card.title} {...card} />)}
            </section>

            <div className="grid min-w-0 gap-5 xl:grid-cols-2">
                <section className={panelClass} aria-labelledby="registration-trend-title">
                    <SectionHeading title="Member registrations" description={`Accounts created per day · ${range.from} to ${range.to}`} />
                    <div className="mt-5 h-[280px] min-w-0">
                        {registrations.length ? <ResponsiveContainer width="100%" height="100%"><AreaChart data={registrations} margin={{ top: 8, right: 8, bottom: 0, left: -16 }}><defs><linearGradient id="registrationFill" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stopColor="#6c4dff" stopOpacity={0.22} /><stop offset="95%" stopColor="#6c4dff" stopOpacity={0} /></linearGradient></defs><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={24} tick={{ fill: '#9892a6', fontSize: 10 }} /><YAxis allowDecimals={false} tickLine={false} axisLine={false} width={42} tick={{ fill: '#9892a6', fontSize: 10 }} /><Tooltip /><Area type="monotone" dataKey="registrations" name="Registrations" stroke="#6c4dff" fill="url(#registrationFill)" strokeWidth={2.5} activeDot={{ r: 4 }} /></AreaChart></ResponsiveContainer> : <EmptyState message="No registration records in this date range." />}
                    </div>
                </section>

                <section className={panelClass} aria-labelledby="wallet-activity-title">
                    <SectionHeading title="Wallet ledger activity" description={can.walletsView ? `Stored credit and debit entries · ${range.from} to ${range.to}` : 'Requires wallet viewing permission'} />
                    <div className="mt-5 h-[280px] min-w-0">
                        {!can.walletsView ? <EmptyState message="Wallet activity is restricted for your account." /> : walletActivity.length ? <ResponsiveContainer width="100%" height="100%"><LineChart data={walletActivity} margin={{ top: 8, right: 8, bottom: 0, left: -16 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={24} tick={{ fill: '#9892a6', fontSize: 10 }} /><YAxis allowDecimals={false} tickLine={false} axisLine={false} width={42} tick={{ fill: '#9892a6', fontSize: 10 }} /><Tooltip /><Legend /><Line type="monotone" dataKey="credits" name="Credit entries" stroke="#6c4dff" strokeWidth={2} dot={false} /><Line type="monotone" dataKey="debits" name="Debit entries" stroke="#14b8a6" strokeWidth={2} dot={false} /></LineChart></ResponsiveContainer> : <EmptyState message="No wallet ledger entries in this date range." />}
                    </div>
                </section>
            </div>

            <div className="grid min-w-0 gap-5 xl:grid-cols-2">
                <section className={panelClass}>
                    <SectionHeading title="Account status" description="Current member accounts grouped by stored status" />
                    <div className="mt-4 space-y-3">{Object.entries(summary.accountStatuses).length ? Object.entries(summary.accountStatuses).map(([status, count]) => <div key={status} className="flex items-center justify-between gap-3 border-b border-slate-100 pb-3 last:border-0 last:pb-0"><AdminTableStatus status={status} /><strong className="tabular-nums text-slate-800">{number(count)}</strong></div>) : <EmptyState message="No member accounts have been recorded." />}</div>
                    <p className="mt-5 text-[11px] text-slate-400">Administrator accounts: {number(summary.adminAccounts)}</p>
                </section>

                {can.walletsView && <section className={`${panelClass} overflow-hidden`}>
                    <SectionHeading title="Wallet balances" description="Current balances from wallet accounts, grouped by asset" />
                    <div className="mt-4 overflow-x-auto"><table className="w-full min-w-[360px] text-left text-xs"><thead><tr className="border-y border-slate-100 bg-violet-50/50 text-[10px] uppercase tracking-wide text-slate-500"><th className="px-3 py-3 font-semibold">Asset</th><th className="px-3 py-3 font-semibold">Unit</th><th className="px-3 py-3 text-right font-semibold">Balance units</th></tr></thead><tbody>{metrics.finance?.wallets?.balances.map((balance) => <tr key={`${balance.assetType}-${balance.unitCode}`} className="border-b border-slate-100 last:border-0"><td className="px-3 py-3 text-slate-600">{balance.assetType}</td><td className="px-3 py-3 text-slate-600">{balance.unitCode}</td><td className="px-3 py-3 text-right font-semibold tabular-nums text-[#24134b]">{number(balance.balanceUnits)}</td></tr>)}{!metrics.finance?.wallets?.balances.length && <tr><td colSpan={3} className="px-3 py-5 text-center text-slate-400">No wallet accounts recorded.</td></tr>}</tbody></table></div>
                </section>}
            </div>

            {can.usersView && <section className={`${panelClass} overflow-hidden`}>
                <SectionHeading title="Recent registrations" description="Most recently created member accounts" action={<a href="/admin/users" className="inline-flex min-h-9 items-center rounded-md text-xs font-semibold text-violet-700 hover:text-violet-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">View members</a>} />
                <div className="mt-4 overflow-x-auto"><table className="w-full min-w-[400px] text-left text-xs"><thead><tr className="border-y border-slate-100 bg-violet-50/50 text-[10px] uppercase tracking-wide text-slate-500"><th className="px-3 py-3 font-semibold">Member ID</th><th className="px-3 py-3 font-semibold">Status</th><th className="px-3 py-3 font-semibold">Registered</th></tr></thead><tbody>{recentUsers.map((user) => <tr key={user.id} className="border-b border-slate-100 last:border-0"><td className="px-3 py-3 font-semibold text-slate-700">#{user.id}</td><td className="px-3 py-3"><AdminTableStatus status={user.status} /></td><td className="px-3 py-3 text-slate-500">{dateTime(user.createdAt, range.timezone)}</td></tr>)}{!recentUsers.length && <tr><td colSpan={3} className="px-3 py-5 text-center text-slate-400">No member records found.</td></tr>}</tbody></table></div>
            </section>}

            {can.walletsView && <section className={`${panelClass} overflow-hidden`}>
                <SectionHeading title="Recent wallet ledger entries" description={`Actual balance ledger entries · ${range.from} to ${range.to}`} />
                <div className="mt-4 overflow-x-auto"><table className="w-full min-w-[620px] text-left text-xs"><thead><tr className="border-y border-slate-100 bg-violet-50/50 text-[10px] uppercase tracking-wide text-slate-500"><th className="px-3 py-3 font-semibold">Entry</th><th className="px-3 py-3 font-semibold">Asset</th><th className="px-3 py-3 font-semibold">Direction</th><th className="px-3 py-3 text-right font-semibold">Units</th><th className="px-3 py-3 font-semibold">Reference type</th><th className="px-3 py-3 font-semibold">Created</th></tr></thead><tbody>{recentLedgerEntries.map((entry) => <tr key={entry.id} className="border-b border-slate-100 last:border-0"><td className="px-3 py-3 font-semibold text-slate-700">#{entry.id}</td><td className="px-3 py-3 text-slate-600">{entry.assetType} · {entry.unitCode}</td><td className="px-3 py-3"><AdminTableStatus status={entry.direction} /></td><td className="px-3 py-3 text-right tabular-nums text-slate-700">{number(entry.units)}</td><td className="px-3 py-3 text-slate-500">{entry.referenceType ?? '—'}</td><td className="px-3 py-3 text-slate-500">{dateTime(entry.createdAt, range.timezone)}</td></tr>)}{!recentLedgerEntries.length && <tr><td colSpan={6} className="px-3 py-5 text-center text-slate-400">No ledger entries in this date range.</td></tr>}</tbody></table></div>
            </section>}

            <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Operational metrics">
                {can.reportsReview && metrics.moderation && <OperationalCard title="Open user reports" value={metrics.moderation.openUserReports} detail={`${number(metrics.moderation.urgentUserReports)} urgent`} icon={ShieldAlert} />}
                {can.reportsReview && metrics.moderation && <OperationalCard title="Open story reports" value={metrics.moderation.openStoryReports} detail={`${number(metrics.moderation.urgentStoryReports)} urgent`} icon={ShieldAlert} />}
                {can.storiesModerate && metrics.stories && <OperationalCard title="Active stories" value={metrics.stories.active} detail={`${number(metrics.stories.createdInPeriod)} created in range`} icon={Sparkles} />}
                {can.callsView && metrics.calls && <OperationalCard title="Calls" value={metrics.calls.total} detail={`${number(metrics.calls.statuses.ended ?? 0)} ended · ${number(metrics.calls.statuses.missed ?? 0)} missed · ${number(metrics.calls.statuses.rejected ?? 0)} rejected`} icon={PhoneCall} />}
                {can.callsView && metrics.calls && <OperationalCard title="Billed call minutes" value={metrics.calls.billedMinutes} detail={`${number(metrics.calls.coinsCharged)} coins charged to callers`} icon={PhoneCall} />}
                {can.walletsView && metrics.finance?.usage && <OperationalCard title="Coins consumed" value={metrics.finance.usage.coinsConsumedByCalls + metrics.finance.usage.coinsConsumedByChat} detail={`${number(metrics.finance.usage.coinsConsumedByCalls)} calls · ${number(metrics.finance.usage.coinsConsumedByChat)} chat extensions`} icon={Coins} />}
                {can.walletsView && metrics.finance?.usage && <OperationalCard title="Host earnings accrued" value={money(metrics.finance.usage.hostEarningsAccruedPaise)} detail={`${money(metrics.finance.usage.hostEarningsFromCallsPaise)} calls · ${money(metrics.finance.usage.hostEarningsFromChatPaise)} chat`} icon={Wallet} />}
                {can.withdrawalsReview && metrics.finance?.withdrawals && <OperationalCard title="Withdrawal requests" value={metrics.finance.withdrawals.pendingCount} detail={`${number(metrics.finance.withdrawals.requestedInPeriod)} requested in range`} icon={Wallet} />}
            </section>

            {can.withdrawalsReview && <section className={`${panelClass} overflow-hidden`}>
                <SectionHeading title="Recent withdrawal requests" description={`Requests recorded · ${range.from} to ${range.to}`} action={<a href="/admin/withdrawals" className="inline-flex min-h-9 items-center rounded-md text-xs font-semibold text-violet-700 hover:text-violet-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">Review withdrawals</a>} />
                <div className="mt-4 overflow-x-auto"><table className="w-full min-w-[500px] text-left text-xs"><thead><tr className="border-y border-slate-100 bg-violet-50/50 text-[10px] uppercase tracking-wide text-slate-500"><th className="px-3 py-3 font-semibold">Request</th><th className="px-3 py-3 font-semibold">Currency</th><th className="px-3 py-3 font-semibold">Status</th><th className="px-3 py-3 font-semibold">Requested</th></tr></thead><tbody>{recentWithdrawals.map((withdrawal) => <tr key={withdrawal.id} className="border-b border-slate-100 last:border-0"><td className="px-3 py-3 font-semibold text-slate-700">{withdrawal.reference}</td><td className="px-3 py-3 text-slate-600">{withdrawal.currency}</td><td className="px-3 py-3"><AdminTableStatus status={withdrawal.status} /></td><td className="px-3 py-3 text-slate-500">{dateTime(withdrawal.requestedAt, range.timezone)}</td></tr>)}{!recentWithdrawals.length && <tr><td colSpan={4} className="px-3 py-5 text-center text-slate-400">No withdrawal requests in this date range.</td></tr>}</tbody></table></div>
            </section>}

            <section className={panelClass}>
                <div className="flex items-center gap-2"><Activity aria-hidden="true" className="size-4 text-violet-700" /><h2 className="text-sm font-semibold text-[#24134b]">Data availability</h2></div>
                <p className="mt-1 text-[11px] text-slate-400">Metrics marked unavailable stay that way until their source events are stored by the application.</p>
                <div className="mt-4 grid gap-3 md:grid-cols-3">{[
                    ['Payments and collections', availability.payments],
                    ['Call and chat activity', availability.callsAndChat],
                    ['Recognized revenue', availability.recognizedRevenue],
                ].map(([label, item]) => <div key={label as string} className="rounded-xl border border-slate-100 bg-slate-50/60 p-4"><p className="text-xs font-semibold text-slate-700">{label as string}</p>{label === 'Payments and collections' && can.paymentsView && metrics.finance?.payments && <p className="mt-2 text-[11px] font-semibold leading-5 text-slate-700">{moneyByCurrency(metrics.finance.payments.byCurrency, (row) => row.grossMinor)} gross · {number(metrics.finance.payments.purchases)} purchases · {number(metrics.finance.payments.coinsSold)} coins sold</p>}{label === 'Call and chat activity' && can.callsView && metrics.calls && <p className="mt-2 text-[11px] font-semibold leading-5 text-slate-700">{number(metrics.calls.total)} calls · {number(metrics.calls.billedMinutes)} billed minutes · {number(metrics.calls.coinsCharged)} coins charged</p>}<p className="mt-2 text-[11px] leading-5 text-slate-500">{(item as { reason: string }).reason}</p></div>)}</div>
            </section>
        </div>
    </AdminLayout>;
}

function EmptyState({ message }: { message: string }) {
    return <div className="grid h-full min-h-40 place-items-center rounded-xl bg-slate-50/70 px-4 text-center text-xs text-slate-400">{message}</div>;
}

function OperationalCard({ title, value, detail, icon: Icon }: { title: string; value: number | string; detail: string; icon: LucideIcon }) {
    return <article className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-[0_12px_36px_-26px_rgba(52,31,94,.28)]"><div className="flex items-center gap-2"><span className="grid size-8 place-items-center rounded-lg bg-violet-50 text-violet-700"><Icon aria-hidden="true" className="size-4" /></span><p className="text-xs font-semibold text-slate-600">{title}</p></div><p className="mt-3 text-xl font-semibold tabular-nums text-[#24134b]">{typeof value === 'number' ? number(value) : value}</p><p className="mt-1 text-[10px] text-slate-400">{detail}</p></article>;
}
