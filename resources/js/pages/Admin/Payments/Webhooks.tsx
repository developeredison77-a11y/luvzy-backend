import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import AdminReasonDialog from '@/components/admin/AdminReasonDialog';
import { Head, Link, router } from '@inertiajs/react';
import { Check, RotateCw, Webhook } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type WebhookEvent = {
    id: number; eventId: string; type: string; orderId: string | null; paymentId: string | null; refundId: string | null; purchaseId: number | null;
    attempts: number; result: string | null; state: string; lastError: string | null; receivedAt: string | null; processedAt: string | null; failedAt: string | null;
};
type Monitoring = { pendingOverFiveMinutes: number; failedEvents: number; stuckProcessing: number; expiredLast24h: number; lastWebhookAt: string | null; currentMode: string | null; ledgerDiscrepancies: { total: number; checkedAt: string; checks: Record<string, number> } | null };
type PaymentAlert = { id: number; userId: number | null; adminUserId: number | null; status: string; purchaseId: number | null; rule: string; count: number; windowMinutes: number; lastSeenAt: string | null };
type Restriction = { id: number; userId: number; rule: string; reason: string; startsAt: string | null; endsAt: string | null; alertId: number | null };
type Discrepancy = { id: number; type: string; purchaseId: number | null; walletId: number | null; details: Record<string, string | number | boolean | null>; status: string; informational: boolean; repairable: boolean; detectedAt: string | null; lastSeenAt: string | null };
type Dialog = { url: string; field: 'note' | 'reason'; title: string; description: string; confirmLabel: string };
type Configuration = {
    enabled: boolean; mode: string; configured: boolean; webhookSecretConfigured: boolean;
    platforms: { platform: string; accepting: boolean; reason: string | null }[]; issues: string[];
};
type Props = {
    events: { data: WebhookEvent[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number };
    filters: Record<string, string>;
    eventTypes: string[];
    monitoring: Monitoring;
    alerts: PaymentAlert[];
    pinnedAlerts: PaymentAlert[];
    alertCounts: Record<string, number>;
    alertsMore: number;
    pinnedAlertsMore: number;
    restrictions: Restriction[];
    discrepancies: Discrepancy[];
    configuration: Configuration;
    can: { replay: boolean; review: boolean };
};

const stateOptions = ['pending', 'deferred', 'failed', 'processed'];
const reasonLabel: Record<string, string> = {
    disabled: 'Razorpay is switched off', not_configured: 'Keys are not configured', platform_disabled: 'Disabled for this platform', billing_not_enrolled: 'Google Play billing not enrolled',
};
const number = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';

function Card({ label, value, hint, alert = false }: { label: string; value: string; hint: string; alert?: boolean }) {
    return <article className={`rounded-2xl border bg-white p-4 shadow-sm ${alert ? 'border-rose-200' : 'border-[#e9e5f5]'}`}><p className="text-xs font-medium text-slate-500">{label}</p><p className={`mt-2 text-2xl font-semibold ${alert ? 'text-rose-700' : 'text-[#24134b]'}`}>{value}</p><p className="mt-1 text-xs text-slate-400">{hint}</p></article>;
}

const ruleLabel: Record<string, string> = {
    failed_orders_24h: 'Failed or cancelled orders', orders_1h: 'Orders created', credited_amount_24h: 'Credited amount (paise)', signature_failures_1h: 'Checkout signature failures', captured_after_expiry: 'Paid after the order expired', welcome_repeat: 'Welcome plan paid after another purchase',
    recharge_frequency_24h: 'Recharges in 24 hours', spend_after_large_credit: 'Coins spent soon after a large credit', refunds_disputes_90d: 'Refunds and disputes (90 days)', admin_adjustment_volume: 'Admin adjustments in 24 hours', admin_adjustment_large: 'Large admin adjustment (coins)',
    pair_coins_24h: 'Gift coins from one payer to one host (24 hours)', host_single_payer_share_7d: 'Share of a host\'s gifts from one payer (%, 7 days)', new_payer_to_host: 'Gift coins from a new payer to a host (24 hours)', host_earnings_spike: 'Host gift earnings spike (rupees, 24 hours)', host_short_paid_calls_24h: 'Very short paid calls answered by a host (24 hours)',
    play_void_unmatched: 'Google Play refund with no matching purchase (order ids in the log)',
};
const restrictionLabel: Record<string, string> = { signature_failures: 'Checkout signature failures', failed_payments: 'Failed or cancelled payments', order_burst: 'Order burst' };
const discrepancyLabel: Record<string, string> = {
    credited_without_ledger: 'Credited purchase without a ledger credit', ledger_without_credited_purchase: 'Ledger credit without a credited purchase', refund_clawback_mismatch: 'Refund clawback differs from the ledger',
    wallet_projection_mismatch: 'Wallet balance differs from the ledger', duplicate_payments: 'Duplicate payments (manual refund review)',
};
const windowLabel = (minutes: number) => minutes % 1440 === 0 ? `${minutes / 1440} d` : minutes % 60 === 0 ? `${minutes / 60} h` : `${minutes} min`;
const platformLabel: Record<string, string> = { website: 'Website', android: 'Android', ios: 'iOS' };

export default function PaymentWebhooks({ events, filters, eventTypes, monitoring, alerts, pinnedAlerts, alertCounts, alertsMore, pinnedAlertsMore, restrictions, discrepancies, configuration, can }: Props) {
    const [dialog, setDialog] = useState<Dialog | null>(null);
    const [dialogError, setDialogError] = useState<string | undefined>();
    const [working, setWorking] = useState(false);
    const [search, setSearch] = useState(filters.search ?? '');
    const [type, setType] = useState(filters.type ?? '');
    const [state, setState] = useState(filters.state ?? '');
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const apply = (event?: FormEvent) => { event?.preventDefault(); router.get('/admin/payments/webhooks', { search: search.trim(), type, state, from, to, per_page: filters.per_page ?? '25' }, { preserveState: true, preserveScroll: true, replace: true }); };
    const clear = () => router.get('/admin/payments/webhooks', {}, { replace: true });
    const replay = (id: number) => router.post(`/admin/payments/webhooks/${id}/replay`, {}, { preserveScroll: true });
    const review = (url: string) => router.post(url, {}, { preserveScroll: true });
    const base = '/admin/payments/monitoring';
    const openDialog = (next: Dialog) => { setDialogError(undefined); setDialog(next); };
    const confirmDialog = (text: string) => {
        if (!dialog) return;
        setWorking(true);
        router.post(dialog.url, { [dialog.field]: text }, {
            preserveScroll: true,
            onSuccess: () => setDialog(null),
            onError: (errors) => setDialogError(errors.note ?? errors.reason ?? 'The action could not be completed.'),
            onFinish: () => setWorking(false),
        });
    };
    const actionButton = 'rounded-lg border border-slate-200 px-2.5 py-1.5 text-[11px] font-semibold text-slate-600 hover:bg-slate-50';
    const alertActions = (alert: PaymentAlert) => can.review ? <td className="whitespace-nowrap py-2 text-right">{alert.status === 'open' && <button type="button" className={actionButton} onClick={() => review(`${base}/alerts/${alert.id}/acknowledge`)}>Acknowledge</button>}{' '}<button type="button" className={actionButton} onClick={() => openDialog({ url: `${base}/alerts/${alert.id}/resolve`, field: 'note', title: `Resolve alert #${alert.id}?`, description: 'Record what you found. The alert leaves the monitor and does not return unless the activity gets worse.', confirmLabel: 'Resolve alert' })}>Resolve</button></td> : null;

    return <AdminLayout><Head title="Payment webhooks" /><div className="space-y-6">
        <div><Link href="/admin/payments" className="text-sm font-medium text-[#705caa] hover:underline">Back to coin purchases</Link><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Payment webhooks</h1><p className="mt-2 text-sm text-slate-500">Razorpay events received by the server, how they were applied, and the payment configuration in effect.</p></div>
        <section aria-label="Webhook monitoring" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6">
            <Card label="Pending over 5 minutes" value={number(monitoring.pendingOverFiveMinutes)} hint="Stored but not yet applied" alert={monitoring.pendingOverFiveMinutes > 0} />
            <Card label="Failed events" value={number(monitoring.failedEvents)} hint="Gave up after retries; replay below" alert={monitoring.failedEvents > 0} />
            <Card label="Stuck in processing" value={number(monitoring.stuckProcessing)} hint={`Over 30 minutes${monitoring.currentMode ? `, ${monitoring.currentMode} mode` : ''}`} alert={monitoring.stuckProcessing > 0} />
            <Card label="Expired, last 24 hours" value={number(monitoring.expiredLast24h)} hint="Unpaid orders closed" />
            <Card label="Ledger discrepancies" value={monitoring.ledgerDiscrepancies ? number(monitoring.ledgerDiscrepancies.total) : 'Not run yet'} hint={monitoring.ledgerDiscrepancies ? `Daily audit, checked ${date(monitoring.ledgerDiscrepancies.checkedAt)}` : 'Daily audit has not run'} alert={(monitoring.ledgerDiscrepancies?.total ?? 0) > 0} />
            <Card label="Last webhook received" value={monitoring.lastWebhookAt ? date(monitoring.lastWebhookAt) : 'Never'} hint="Any event type" />
        </section>
        <section aria-label="Paid after expiry" className={`rounded-2xl border bg-white p-5 shadow-sm ${pinnedAlerts.length > 0 ? 'border-rose-200' : 'border-[#e9e5f5]'}`}>
            <h2 className="text-sm font-semibold text-[#24134b]">Paid after the order expired</h2>
            <p className="mt-1 text-xs text-slate-500">Money arrived for an order that could no longer be paid. The coins were credited; review each for a possible refund. Open and acknowledged alerts stay here until resolved.</p>
            {pinnedAlerts.length === 0 ? <p className="mt-3 text-sm text-slate-500">None.</p> : <div role="region" aria-label="Paid after expiry table" tabIndex={0} className="mt-3 overflow-x-auto"><table className="w-full min-w-[520px] text-left text-sm"><thead className="text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="py-2 pr-4">User</th><th className="py-2 pr-4">Purchase</th><th className="py-2 pr-4">Last seen</th><th className="py-2 pr-4">Status</th>{can.review && <th className="py-2 text-right">Actions</th>}</tr></thead><tbody className="divide-y divide-slate-100">{pinnedAlerts.map((alert) => <tr key={alert.id}><td className="py-2 pr-4">{alert.userId === null ? '—' : <Link href={`/admin/users/${alert.userId}`} className="font-semibold text-violet-700 underline">#{alert.userId}</Link>}</td><td className="py-2 pr-4">{alert.purchaseId === null ? '—' : <Link href={`/admin/payments/${alert.purchaseId}`} className="font-semibold text-violet-700 underline">#{alert.purchaseId}</Link>}</td><td className="py-2 pr-4 text-xs text-slate-500">{date(alert.lastSeenAt)}</td><td className="py-2 pr-4"><AdminTableStatus status={alert.status} /></td>{alertActions(alert)}</tr>)}</tbody></table></div>}
            {pinnedAlertsMore > 0 && <p className="mt-2 text-xs text-slate-500">and {number(pinnedAlertsMore)} more not shown (newest 50 listed)</p>}
        </section>
        <section aria-label="Payment alerts" className="rounded-2xl border border-[#e9e5f5] bg-white p-5 shadow-sm">
            <h2 className="text-sm font-semibold text-[#24134b]">Payment alerts</h2>
            <p className="mt-1 text-xs text-slate-500">Unusual payment activity. Open and acknowledged alerts stay listed until resolved. An alert never blocks anything by itself; temporary order pauses are listed below.</p>
            {Object.keys(alertCounts).length > 0 && <ul aria-label="Alerts per rule" className="mt-2 flex flex-wrap gap-2 text-xs text-slate-600">{Object.entries(alertCounts).map(([rule, total]) => <li key={rule} className="rounded-full bg-slate-100 px-2.5 py-1">{ruleLabel[rule] ?? rule}: <span className="font-semibold tabular-nums">{number(total)}</span></li>)}</ul>}
            {alerts.length === 0 ? <p className="mt-3 text-sm text-slate-500">No alerts.</p> : <div role="region" aria-label="Payment alerts table" tabIndex={0} className="mt-3 overflow-x-auto"><table className="w-full min-w-[520px] text-left text-sm"><thead className="text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="py-2 pr-4">User</th><th className="py-2 pr-4">Rule</th><th className="py-2 pr-4">Count</th><th className="py-2 pr-4">Window</th><th className="py-2 pr-4">Status</th><th className="py-2 pr-4">Last seen</th>{can.review && <th className="py-2 text-right">Actions</th>}</tr></thead><tbody className="divide-y divide-slate-100">{alerts.map((alert) => <tr key={alert.id}><td className="py-2 pr-4">{alert.userId === null ? '—' : <Link href={`/admin/users/${alert.userId}`} className="font-semibold text-violet-700 underline">#{alert.userId}</Link>}{alert.adminUserId !== null && <span className="block text-[11px] text-slate-500">by admin #{alert.adminUserId}</span>}</td><td className="py-2 pr-4 text-slate-700">{ruleLabel[alert.rule] ?? alert.rule}</td><td className="py-2 pr-4 tabular-nums text-slate-700">{number(alert.count)}</td><td className="py-2 pr-4 text-slate-600">{windowLabel(alert.windowMinutes)}</td><td className="py-2 pr-4"><AdminTableStatus status={alert.status} /></td><td className="py-2 pr-4 text-xs text-slate-500">{date(alert.lastSeenAt)}</td>{alertActions(alert)}</tr>)}</tbody></table></div>}
            {alertsMore > 0 && <p className="mt-2 text-xs text-slate-500">and {number(alertsMore)} more not shown (newest 50 listed)</p>}
        </section>
        <section aria-label="Active payment restrictions" className={`rounded-2xl border bg-white p-5 shadow-sm ${restrictions.length > 0 ? 'border-amber-200' : 'border-[#e9e5f5]'}`}>
            <h2 className="text-sm font-semibold text-[#24134b]">Active order restrictions</h2>
            <p className="mt-1 text-xs text-slate-500">Members who cannot start a new coin order for a short time. Payments for orders they already made, balances and spending are never affected. Lifting is immediate.</p>
            {restrictions.length === 0 ? <p className="mt-3 text-sm text-slate-500">None.</p> : <div role="region" aria-label="Active restrictions table" tabIndex={0} className="mt-3 overflow-x-auto"><table className="w-full min-w-[620px] text-left text-sm"><thead className="text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="py-2 pr-4">User</th><th className="py-2 pr-4">Rule</th><th className="py-2 pr-4">Started</th><th className="py-2 pr-4">Ends</th>{can.review && <th className="py-2 text-right">Actions</th>}</tr></thead><tbody className="divide-y divide-slate-100">{restrictions.map((row) => <tr key={row.id}><td className="py-2 pr-4"><Link href={`/admin/users/${row.userId}`} className="font-semibold text-violet-700 underline">#{row.userId}</Link></td><td className="py-2 pr-4 text-slate-700">{restrictionLabel[row.rule] ?? row.rule}<span className="block text-[11px] text-slate-500">{row.reason}</span></td><td className="py-2 pr-4 text-xs text-slate-500">{date(row.startsAt)}</td><td className="py-2 pr-4 text-xs text-slate-500">{date(row.endsAt)}</td>{can.review && <td className="py-2 text-right"><button type="button" className={actionButton} onClick={() => openDialog({ url: `${base}/restrictions/${row.id}/lift`, field: 'reason', title: `Lift the restriction for member #${row.userId}?`, description: 'The member can create coin orders again right away. Events before now are not counted again, for any rule.', confirmLabel: 'Lift restriction' })}>Lift</button></td>}</tr>)}</tbody></table></div>}
        </section>
        <section aria-label="Payment discrepancies" className={`rounded-2xl border bg-white p-5 shadow-sm ${discrepancies.some((row) => !row.informational) ? 'border-rose-200' : 'border-[#e9e5f5]'}`}>
            <h2 className="text-sm font-semibold text-[#24134b]">Audit findings</h2>
            <p className="mt-1 text-xs text-slate-500">Found by the daily consistency audit and kept until someone decides. A finding closes by itself when the audit no longer sees it. A wallet balance that differs from the ledger cannot be fixed in the app (a wallet adjustment moves the balance and the ledger together): investigate, then resolve the finding with a note. A resolved finding stays resolved while its facts are unchanged.</p>
            {discrepancies.length === 0 ? <p className="mt-3 text-sm text-slate-500">No open findings.</p> : <div role="region" aria-label="Audit findings table" tabIndex={0} className="mt-3 overflow-x-auto"><table className="w-full min-w-[720px] text-left text-sm"><thead className="text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="py-2 pr-4">Finding</th><th className="py-2 pr-4">Subject</th><th className="py-2 pr-4">Details</th><th className="py-2 pr-4">Status</th><th className="py-2 pr-4">Last seen</th>{can.review && <th className="py-2 text-right">Actions</th>}</tr></thead><tbody className="divide-y divide-slate-100">{discrepancies.map((row) => <tr key={row.id} className="align-top"><td className="py-2 pr-4 text-slate-700">{discrepancyLabel[row.type] ?? row.type}{row.informational && <span className="block text-[11px] text-slate-500">Informational</span>}</td><td className="py-2 pr-4">{row.purchaseId !== null ? <Link href={`/admin/payments/${row.purchaseId}`} className="font-semibold text-violet-700 underline">Purchase #{row.purchaseId}</Link> : row.walletId !== null ? <Link href={`/admin/wallets/${row.walletId}`} className="font-semibold text-violet-700 underline">Wallet #{row.walletId}</Link> : '—'}</td><td className="py-2 pr-4 text-[11px] leading-4 text-slate-500">{Object.entries(row.details).map(([key, value]) => <span key={key} className="block">{key}: {String(value)}</span>)}</td><td className="py-2 pr-4"><AdminTableStatus status={row.status} /></td><td className="py-2 pr-4 text-xs text-slate-500">{date(row.lastSeenAt)}</td>{can.review && <td className="whitespace-nowrap py-2 text-right">{row.status === 'open' && <button type="button" className={actionButton} onClick={() => review(`${base}/discrepancies/${row.id}/acknowledge`)}>Acknowledge</button>}{' '}<button type="button" className={actionButton} onClick={() => openDialog({ url: `${base}/discrepancies/${row.id}/resolve`, field: 'note', title: `Resolve finding #${row.id}?`, description: 'Record what was decided or done. If the next audit still finds it, it reopens.', confirmLabel: 'Resolve finding' })}>Resolve</button>{row.repairable && <>{' '}<button type="button" className={`${actionButton} inline-flex items-center gap-1`} onClick={() => openDialog({ url: `${base}/discrepancies/${row.id}/repair`, field: 'reason', title: `Repair finding #${row.id}?`, description: 'Runs the normal settlement for this purchase: it credits the member at most once (the ledger key prevents a second credit). Nothing is repaired if the wallet balance already differs from its ledger.', confirmLabel: 'Repair' })}><Check aria-hidden="true" className="size-3.5" />Repair</button></>}</td>}</tr>)}</tbody></table></div>}
        </section>
        <section aria-label="Razorpay configuration" className="rounded-2xl border border-[#e9e5f5] bg-white p-5 shadow-sm">
            <h2 className="text-sm font-semibold text-[#24134b]">Configuration</h2>
            <dl className="mt-3 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2 xl:grid-cols-4">
                <div><dt className="text-xs text-slate-500">Purchases enabled</dt><dd className="mt-1 font-medium text-slate-700">{configuration.enabled ? 'Yes' : 'No'}</dd></div>
                <div><dt className="text-xs text-slate-500">Mode</dt><dd className="mt-1 font-medium capitalize text-slate-700">{configuration.mode}</dd></div>
                <div><dt className="text-xs text-slate-500">API keys valid</dt><dd className="mt-1 font-medium text-slate-700">{configuration.configured ? 'Yes' : 'No'}</dd></div>
                <div><dt className="text-xs text-slate-500">Webhook secret set</dt><dd className="mt-1 font-medium text-slate-700">{configuration.webhookSecretConfigured ? 'Yes' : 'No'}</dd></div>
            </dl>
            <ul className="mt-4 flex flex-wrap gap-2">{configuration.platforms.map((row) => <li key={row.platform} className="rounded-xl border border-slate-100 bg-slate-50 px-3 py-2 text-xs"><span className="font-semibold text-slate-700">{platformLabel[row.platform] ?? row.platform}</span> <span className={row.accepting ? 'text-emerald-700' : 'text-rose-700'}>{row.accepting ? 'accepting payments' : `unavailable${row.reason ? ` · ${reasonLabel[row.reason] ?? row.reason}` : ''}`}</span></li>)}</ul>
            {configuration.issues.length > 0 && <ul role="status" className="mt-4 list-disc space-y-1 rounded-xl border border-amber-200 bg-amber-50 py-3 pl-8 pr-4 text-xs leading-5 text-amber-900">{configuration.issues.map((issue) => <li key={issue}>{issue}</li>)}</ul>}
        </section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel"><form noValidate onSubmit={apply} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4"><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>Search</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Order, payment, refund or event id" className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300" /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Event type<select value={type} onChange={(event) => setType(event.target.value)} className="h-11 min-w-44 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">All event types</option>{eventTypes.map((option) => <option key={option} value={option}>{option}</option>)}</select></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">State<select value={state} onChange={(event) => setState(event.target.value)} className="h-11 min-w-36 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="">All states</option>{stateOptions.map((option) => <option key={option} value={option}>{option}</option>)}</select></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">From<AdminDatePicker ariaLabel="From date" value={from} max={to || undefined} onChange={setFrom} /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">To<AdminDatePicker ariaLabel="Received to" value={to} min={from || undefined} max={new Date().toISOString().slice(0, 10)} onChange={setTo} /></label><div className="admin-table-toolbar-actions"><button className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white">Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600">Clear</button></div></form>
            <div role="region" aria-label="Webhook events table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[1000px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">Received</th><th className="px-4 py-3">Event</th><th className="px-4 py-3">Ids</th><th className="px-4 py-3">Purchase</th><th className="px-4 py-3">Attempts</th><th className="px-4 py-3">Result</th><th className="px-4 py-3">State</th><th className="px-4 py-3">Last error</th><th className="px-5 py-3 text-right">Actions</th></tr></thead><tbody className="divide-y divide-slate-100">{events.data.map((row) => <tr key={row.id} className="align-top hover:bg-violet-50/35"><td className="px-5 py-4 text-xs text-slate-500">{date(row.receivedAt)}</td><td className="px-4 py-4 font-mono text-xs font-semibold text-slate-700">{row.type}</td><td className="px-4 py-4 text-[10px] leading-4 text-slate-500"><p className="break-all">{row.orderId ?? '—'}</p>{row.paymentId && <p className="break-all">{row.paymentId}</p>}{row.refundId && <p className="break-all">{row.refundId}</p>}</td><td className="px-4 py-4 text-sm">{row.purchaseId ? <Link href={`/admin/payments/${row.purchaseId}`} className="font-semibold text-violet-700 underline">#{row.purchaseId}</Link> : <span className="text-slate-400">Unmatched</span>}</td><td className="px-4 py-4 text-sm tabular-nums text-slate-600">{row.attempts}</td><td className="px-4 py-4 text-xs text-slate-600">{row.result ?? '—'}</td><td className="px-4 py-4"><AdminTableStatus status={row.state} /></td><td className="max-w-[260px] px-4 py-4 text-xs text-rose-700"><span className="break-words">{row.lastError ?? '—'}</span></td><td className="px-5 py-4 text-right">{can.replay && row.state !== 'processed' && <button type="button" onClick={() => replay(row.id)} aria-label={`Replay event ${row.id}`} title="Replay event" className="admin-table-action"><RotateCw aria-hidden="true" className="size-4" /></button>}</td></tr>)}{!events.data.length && <tr><td colSpan={9} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Webhook className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No webhook events found</p><p className="mt-1 text-xs text-slate-400">Events appear when Razorpay delivers them to the webhook endpoint.</p></td></tr>}</tbody></table></div>
            <AdminTablePagination pagination={events} />
        </section>
    </div>{dialog && <AdminReasonDialog title={dialog.title} description={dialog.description} confirmLabel={dialog.confirmLabel} processing={working} error={dialogError} onConfirm={confirmDialog} onCancel={() => setDialog(null)} />}</AdminLayout>;
}
