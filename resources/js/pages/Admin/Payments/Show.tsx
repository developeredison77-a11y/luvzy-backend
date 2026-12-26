import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { AdminDetailPage } from '@/components/admin/AdminDetailPage';
import { Head, Link, useForm } from '@inertiajs/react';
import { Check, RefreshCw, X } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';

type TimelineItem = { at: string | null; label: string; detail: string | null; tone: string };
type Refund = { id: number; amountMinor: number; reason: string; state: string; providerRefundId: string | null; failureMessage: string | null; admin: string; createdAt: string | null };
type LedgerEntry = { id: number; direction: string; units: number; balanceAfter: number; referenceType: string | null; reason: string | null; createdAt: string | null };
type Purchase = {
    id: number; userId: number | null; userName: string | null; phone: string | null; userStatus: string | null; packageName: string; totalCoins: number;
    amountMinor: number; currency: string; refundedMinor: number; refundableMinor: number; status: string; orderId: string | null; paymentId: string | null;
    provider: string; providerLabel: string; isGooglePlay: boolean; playConsumedAt: string | null; purchaseTokenStored: boolean; failureCode: string | null; failureReason: string | null; coinsClawedBack: number; clawbackShortfall: number;
    createdAt: string | null; paidAt: string | null; updatedAt: string | null;
    mode: string | null; platform: string | null; reconciledAt: string | null; reconcileAttempts: number; playReportStatus: string | null; disputeStatus: string | null; disputeLabel: string | null;
    package: { id: number | null; code: string; name: string; coins: number; bonusCoins: number; totalCoins: number };
};
type WebhookEvent = { id: number; type: string; receivedAt: string | null; result: string | null; attempts: number; state: string };
type Props = {
    webhookEvents: WebhookEvent[]; purchase: Purchase; refunds: Refund[]; timeline: TimelineItem[]; ledger: LedgerEntry[]; refundPendingWebhook: boolean;
    filters: Record<string, string>; can: { refund: boolean; viewUser: boolean; gatewayConfigured: boolean; reconcile: boolean; reconcileAvailable: boolean };
};

const number = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const amount = (minor: number, currency: string) => new Intl.NumberFormat('en-IN', { style: 'currency', currency }).format(minor / 100);
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const toneClass: Record<string, string> = { success: 'text-emerald-700', danger: 'text-rose-700', warning: 'text-amber-700', neutral: 'text-slate-700' };
const refundStateLabel: Record<string, string> = {
    pending_webhook: 'Refund pending webhook', processed: 'Refund processed', failed: 'Refund rejected', processing: 'Refund in flight', unknown: 'Outcome unknown',
};
/** Parse a rupee amount typed as digits with up to two decimals into integer paise; null when invalid. */
const toMinor = (value: string): number | null => {
    const match = /^(\d{1,9})(?:\.(\d{1,2}))?$/.exec(value.trim());
    return match ? Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0')) : null;
};

export default function PaymentShow({ purchase, refunds, timeline, ledger, webhookEvents, refundPendingWebhook, filters, can }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const form = useForm({ amount: '', rupees: '', reason: '', idempotency_key: '' });
    const [confirming, setConfirming] = useState(false);
    const reconcileForm = useForm({});
    const reconcile = () => reconcileForm.post(`/admin/payments/${purchase.id}/reconcile`, { preserveScroll: true });
    const back = new URLSearchParams(filters).toString();
    const canRefund = can.refund && purchase.refundableMinor > 0;
    const minor = toMinor(form.data.rupees);
    const amountError = form.errors.amount ?? (form.data.rupees !== '' && (minor === null || minor < 1 || minor > purchase.refundableMinor) ? `Enter an amount from 0.01 up to ${amount(purchase.refundableMinor, purchase.currency)}.` : undefined);
    const openRefund = () => {
        form.setData({ amount: '', rupees: '', reason: '', idempotency_key: window.crypto.randomUUID() });
        form.clearErrors();
        dialog.current?.showModal();
    };
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (minor === null || minor < 1 || minor > purchase.refundableMinor) return;
        // The refund form is a native modal dialog that would cover the confirmation, so step out of it first.
        dialog.current?.close();
        setConfirming(true);
    };
    const backToForm = () => {
        setConfirming(false);
        if (dialog.current && !dialog.current.open) dialog.current.showModal();
    };
    const sendRefund = () => {
        if (minor === null) return;
        form.transform((data) => ({ amount: minor, reason: data.reason, idempotency_key: data.idempotency_key }));
        form.post(`/admin/payments/${purchase.id}/refunds`, { preserveScroll: true, onSuccess: () => setConfirming(false), onError: backToForm });
    };

    return <AdminLayout><Head title={`Purchase ${purchase.id}`} /><AdminDetailPage backHref={`/admin/payments${back ? `?${back}` : ''}`} backLabel="Back to purchases" eyebrow={`Coin purchase · #${purchase.id}`} title={`${purchase.packageName} · ${amount(purchase.amountMinor, purchase.currency)}`} description={`${purchase.userId ? `${purchase.userName} (user #${purchase.userId})` : 'Account removed'} · Created ${date(purchase.createdAt)}`} actions={<>
            <AdminTableStatus status={purchase.status} />
            {can.reconcile && !purchase.isGooglePlay && <button type="button" onClick={reconcile} disabled={reconcileForm.processing || !can.reconcileAvailable} title={can.reconcileAvailable ? 'Ask Razorpay what happened to this order' : 'Razorpay is not configured or is in a different mode than this purchase'} className="inline-flex h-10 items-center gap-2 rounded-xl border border-violet-200 bg-white px-3 text-sm font-semibold text-violet-800 hover:bg-violet-50 disabled:cursor-not-allowed disabled:opacity-60"><RefreshCw aria-hidden="true" className={`size-4 ${reconcileForm.processing ? 'animate-spin' : ''}`} />{reconcileForm.processing ? 'Reconciling...' : 'Reconcile now'}</button>}
            {canRefund && !purchase.isGooglePlay && <button type="button" onClick={openRefund} disabled={!can.gatewayConfigured} title={can.gatewayConfigured ? undefined : 'Razorpay is not configured'} className="h-10 rounded-xl bg-[#6c4dff] px-3 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60">Refund</button>}
        </>}>
        {purchase.isGooglePlay && <p role="status" className="rounded-xl border border-sky-200 bg-sky-50 px-4 py-3 text-xs leading-5 text-sky-900">Google Play purchases are refunded in Play Console. Refunds arrive here automatically through the voided-purchases check; there is no Razorpay refund or reconcile action for this purchase.</p>}
        {refundPendingWebhook && <p role="status" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-900">A refund was accepted by Razorpay and is waiting for the refund.processed webhook. Coins are clawed back when it arrives; the amounts below update then.</p>}
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Purchase details</h2><p className="admin-detail-section__description">Package snapshot taken when the order was created.</p></div><div className="text-right"><p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Amount paid</p><p className="mt-1 text-xl font-semibold tabular-nums text-[#24134b]">{amount(purchase.amountMinor, purchase.currency)}</p></div></div><div className="admin-detail-section__body"><dl className="admin-detail-fields">
            <div className="admin-detail-field"><dt>Member</dt><dd>{purchase.userId ? (can.viewUser ? <Link href={`/admin/users/${purchase.userId}`} className="font-semibold text-violet-700 underline">{purchase.userName}</Link> : purchase.userName) : 'Account removed'}</dd></div>
            <div className="admin-detail-field"><dt>Phone</dt><dd className="font-mono">{purchase.phone ?? '—'}</dd></div>
            <div className="admin-detail-field"><dt>Account status</dt><dd className="capitalize">{purchase.userStatus ?? '—'}</dd></div>
            <div className="admin-detail-field"><dt>Package</dt><dd>{purchase.package.name} <span className="text-slate-400">({purchase.package.code})</span></dd></div>
            <div className="admin-detail-field"><dt>Coins</dt><dd>{number(purchase.package.coins)} + {number(purchase.package.bonusCoins)} bonus = {number(purchase.package.totalCoins)}</dd></div>
            <div className="admin-detail-field"><dt>Paid at</dt><dd>{date(purchase.paidAt)}</dd></div>
            <div className="admin-detail-field"><dt>Provider</dt><dd>{purchase.providerLabel}</dd></div>
            {purchase.isGooglePlay
                ? <div className="admin-detail-field"><dt>Google order id</dt><dd className="font-mono">{purchase.paymentId ?? '—'}</dd></div>
                : <>
                    <div className="admin-detail-field"><dt>Razorpay order id</dt><dd className="font-mono">{purchase.orderId ?? '—'}</dd></div>
                    <div className="admin-detail-field"><dt>Razorpay payment id</dt><dd className="font-mono">{purchase.paymentId ?? '—'}</dd></div>
                </>}
            <div className="admin-detail-field"><dt>Mode</dt><dd>{purchase.mode ? <span className={`rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase ring-1 ring-inset ${purchase.mode === 'live' ? 'bg-emerald-50 text-emerald-700 ring-emerald-200' : 'bg-amber-50 text-amber-700 ring-amber-200'}`}>{purchase.mode}</span> : 'Not recorded'}</dd></div>
            {purchase.isGooglePlay && <div className="admin-detail-field"><dt>Consumed at</dt><dd>{date(purchase.playConsumedAt)}</dd></div>}
            {purchase.isGooglePlay && <div className="admin-detail-field"><dt>Purchase token stored</dt><dd>{purchase.purchaseTokenStored ? 'Yes' : 'No'}</dd></div>}
            <div className="admin-detail-field"><dt>Platform</dt><dd className="capitalize">{purchase.platform ?? 'Not recorded'}</dd></div>
            <div className="admin-detail-field"><dt>Last reconciled</dt><dd>{purchase.reconciledAt ? `${date(purchase.reconciledAt)} · ${purchase.reconcileAttempts} ${purchase.reconcileAttempts === 1 ? 'attempt' : 'attempts'}` : 'Never'}</dd></div>
            {purchase.playReportStatus && <div className="admin-detail-field"><dt>Google Play report</dt><dd className="capitalize">{purchase.playReportStatus.replace(/_/g, ' ')}</dd></div>}
            {purchase.disputeLabel && <div className="admin-detail-field"><dt>Dispute</dt><dd>{purchase.disputeLabel}</dd></div>}
        </dl>{purchase.failureReason && <p className="mt-4 rounded-xl border border-slate-100 bg-slate-50 p-4 text-sm leading-6 text-slate-600"><strong className="text-slate-800">Failure{purchase.failureCode ? ` (${purchase.failureCode})` : ''}:</strong> {purchase.failureReason}</p>}</div></section>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Refunds and clawback</h2><p className="admin-detail-section__description">Settled amounts come from Razorpay webhooks.</p></div></div><div className="admin-detail-section__body"><dl className="admin-detail-fields">
            <div className="admin-detail-field"><dt>Refunded</dt><dd>{amount(purchase.refundedMinor, purchase.currency)}</dd></div>
            <div className="admin-detail-field"><dt>Still refundable</dt><dd>{amount(purchase.refundableMinor, purchase.currency)}</dd></div>
            <div className="admin-detail-field"><dt>Coins clawed back</dt><dd>{number(purchase.coinsClawedBack)}</dd></div>
            <div className="admin-detail-field"><dt>Clawback shortfall</dt><dd>{purchase.clawbackShortfall > 0 ? `${number(purchase.clawbackShortfall)} coins already spent` : '0'}</dd></div>
        </dl>
            <div className="mt-5 divide-y divide-slate-100">{refunds.map((refund) => <article key={refund.id} className="py-4 first:pt-0 last:pb-0"><div className="flex flex-wrap items-center justify-between gap-2"><p className="text-sm font-semibold text-slate-700">{amount(refund.amountMinor, purchase.currency)} · {refundStateLabel[refund.state] ?? refund.state}</p><time className="text-xs text-slate-400">{date(refund.createdAt)}</time></div><p className="mt-1 text-xs text-slate-500">{refund.admin}{refund.providerRefundId ? ` · ${refund.providerRefundId}` : ''}</p><p className="mt-2 text-sm leading-6 text-slate-600">{refund.reason}</p>{refund.failureMessage && <p className="mt-1 text-xs text-rose-700">{refund.failureMessage}</p>}</article>)}{!refunds.length && <p className="py-4 text-center text-sm text-slate-400">No admin refunds requested.</p>}</div></div></section>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Status timeline</h2><p className="admin-detail-section__description">Order, webhook, failure and refund events.</p></div></div><div className="admin-detail-section__body"><div className="divide-y divide-slate-100">{timeline.map((item, index) => <article key={`${item.at}-${index}`} className="py-4 first:pt-0 last:pb-0"><div className="flex flex-wrap items-center justify-between gap-2"><p className={`text-sm font-semibold ${toneClass[item.tone] ?? toneClass.neutral}`}>{item.label}</p><time className="text-xs text-slate-400">{date(item.at)}</time></div>{item.detail && <p className="mt-1 text-xs leading-5 text-slate-500">{item.detail}</p>}</article>)}</div></div></section>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Webhook events</h2><p className="admin-detail-section__description">Razorpay events stored for this purchase. Replay failed events from the webhook monitor.</p></div><Link href="/admin/payments/webhooks" className="text-xs font-semibold text-violet-700 underline">Open monitor</Link></div><div className="admin-detail-section__body"><div className="overflow-x-auto"><table className="w-full min-w-[520px] text-left text-xs"><thead><tr className="border-y border-slate-100 bg-violet-50/50 text-[10px] uppercase tracking-wide text-slate-500"><th className="px-3 py-3 font-semibold">Event</th><th className="px-3 py-3 font-semibold">Received</th><th className="px-3 py-3 font-semibold">Result</th><th className="px-3 py-3 text-right font-semibold">Attempts</th><th className="px-3 py-3 font-semibold">State</th></tr></thead><tbody>{webhookEvents.map((event) => <tr key={event.id} className="border-b border-slate-100 last:border-0"><td className="px-3 py-3 font-mono text-slate-700">{event.type}</td><td className="px-3 py-3 text-slate-500">{date(event.receivedAt)}</td><td className="px-3 py-3 text-slate-500">{event.result ?? '—'}</td><td className="px-3 py-3 text-right tabular-nums text-slate-500">{event.attempts}</td><td className="px-3 py-3"><AdminTableStatus status={event.state} /></td></tr>)}{!webhookEvents.length && <tr><td colSpan={5} className="px-3 py-8 text-center text-slate-400">No webhook events received for this purchase.</td></tr>}</tbody></table></div></div></section>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Ledger entries</h2><p className="admin-detail-section__description">Wallet postings for this purchase.</p></div></div><div className="admin-detail-section__body"><div className="overflow-x-auto"><table className="w-full min-w-[520px] text-left text-xs"><thead><tr className="border-y border-slate-100 bg-violet-50/50 text-[10px] uppercase tracking-wide text-slate-500"><th className="px-3 py-3 font-semibold">Entry</th><th className="px-3 py-3 font-semibold">Direction</th><th className="px-3 py-3 text-right font-semibold">Coins</th><th className="px-3 py-3 text-right font-semibold">Balance after</th><th className="px-3 py-3 font-semibold">Type</th><th className="px-3 py-3 font-semibold">Posted</th></tr></thead><tbody>{ledger.map((entry) => <tr key={entry.id} className="border-b border-slate-100 last:border-0"><td className="px-3 py-3 font-semibold text-slate-700">#{entry.id}</td><td className="px-3 py-3"><AdminTableStatus status={entry.direction} /></td><td className="px-3 py-3 text-right tabular-nums text-slate-700">{number(entry.units)}</td><td className="px-3 py-3 text-right tabular-nums text-slate-500">{number(entry.balanceAfter)}</td><td className="px-3 py-3 text-slate-500">{entry.referenceType ?? '—'}</td><td className="px-3 py-3 text-slate-500">{date(entry.createdAt)}</td></tr>)}{!ledger.length && <tr><td colSpan={6} className="px-3 py-5 text-center text-slate-400">No wallet entries for this purchase.</td></tr>}</tbody></table></div></div></section>
        {!purchase.isGooglePlay && <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-900">Submitting a refund asks Razorpay to return money to the customer. Coins are removed from the member wallet only when the refund.processed webhook arrives, and only up to the coins still in the wallet.</p>}
    </AdminDetailPage>
    <dialog ref={dialog} aria-labelledby="refund-title" className="admin-dialog"><form noValidate onSubmit={submit} className="admin-dialog__content"><div className="flex items-start justify-between gap-3"><div className="min-w-0"><p className="text-xs font-bold uppercase tracking-wider text-violet-700">Purchase #{purchase.id}</p><h2 id="refund-title" className="mt-1 text-xl font-semibold text-[#24134b]">Refund purchase</h2></div><button type="button" aria-label="Close" onClick={() => dialog.current?.close()} className="shrink-0 rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X className="size-4" /></button></div><p className="mt-2 text-xs leading-5 text-slate-500">This decision is recorded in the audit log. Razorpay refunds cannot be undone.</p><div className="mt-4 flex flex-wrap items-end justify-between gap-2 rounded-xl border border-violet-100 bg-violet-50/60 px-3 py-3 sm:px-4"><div><p className="text-[10px] font-bold uppercase tracking-wider text-violet-700">Refundable now</p><p className="mt-1 text-lg font-semibold tabular-nums text-[#24134b]">{amount(purchase.refundableMinor, purchase.currency)}</p></div><button type="button" onClick={() => form.setData('rupees', (purchase.refundableMinor / 100).toFixed(2))} className="text-xs font-semibold text-violet-700 underline">Refund full remaining</button></div>
        <label className="mt-5 grid gap-1.5 text-xs font-semibold text-slate-600">Refund amount ({purchase.currency}) <span className="font-normal text-slate-400">Up to two decimals</span><input inputMode="decimal" aria-invalid={Boolean(amountError)} value={form.data.rupees} onChange={(event) => form.setData('rupees', event.target.value)} className="h-10 w-full min-w-0 rounded-lg border border-slate-200 px-3 text-sm font-normal" placeholder="0.00" />{amountError && <small role="alert" className="text-rose-700">{amountError}</small>}</label>
        <label className="mt-4 grid gap-1.5 text-xs font-semibold text-slate-600">Refund reason <span className="font-normal text-rose-600">Required · up to 1000 characters</span><textarea maxLength={1000} rows={4} aria-invalid={Boolean(form.errors.reason)} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} className="w-full min-w-0 resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal" placeholder="Record the basis for this refund." />{form.errors.reason && <small className="text-rose-700">{form.errors.reason}</small>}</label>
        <div className="admin-dialog__actions mt-5 border-t border-slate-100 pt-4"><button type="button" onClick={() => dialog.current?.close()} className="h-10 min-w-0 whitespace-nowrap rounded-lg border border-slate-200 px-2 text-xs font-semibold text-slate-600 sm:px-4 sm:text-sm">Cancel</button><button disabled={form.processing || minor === null || form.data.reason.trim().length === 0} className="inline-flex h-10 min-w-0 items-center justify-center gap-1 whitespace-nowrap rounded-lg bg-[#6c4dff] px-2 text-xs font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60 sm:gap-2 sm:px-4 sm:text-sm"><Check className="size-4" />{form.processing ? 'Submitting…' : 'Submit refund'}</button></div></form></dialog>
    {confirming && minor !== null && <AdminConfirmDialog
        title={`Refund ${amount(minor, purchase.currency)} for purchase #${purchase.id}?`}
        description={<><p>Razorpay is asked to return this amount to the customer. A Razorpay refund cannot be undone. Coins are taken back from {purchase.userName ?? 'the member'}'s wallet once Razorpay confirms the refund, up to the coins still in the wallet.</p><p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Reason:</strong> {form.data.reason.trim()}</p></>}
        confirmLabel="Refund" tone="danger" processing={form.processing} onConfirm={sendRefund} onCancel={backToForm} />}
    </AdminLayout>;
}
