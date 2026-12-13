import AdminLayout from '@/components/admin/AdminLayout';
import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import { AdminDetailPage } from '@/components/admin/AdminDetailPage';
import { Head, router, useForm } from '@inertiajs/react';
import { Check, X } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';

type History = { from: string | null; to: string; reason: string; actor: string; createdAt: string };
type PayoutAccount = { id: number; bankName: string; last4: string; verificationStatus: string; verifiedAt: string | null; updatedAt: string };
type Withdrawal = { id: number; reference: string; userId: number | null; amountMinor: number; currency: string; status: string; requestedAt: string; reviewedAt: string | null; reviewReason: string | null; reviewer: string | null; completedAt: string | null; settlementReference: string | null; payoutAccount: PayoutAccount | null; history: History[] };
type PayoutDetails = { accountHolderName: string; bankName: string; accountNumber: string; ifscCode: string; isDemo: boolean };
type Props = { withdrawal: Withdrawal; filters: Record<string, string>; can: { review: boolean; approve: boolean } };
const amount = (minor: number, currency: string) => new Intl.NumberFormat('en-IN', { style: 'currency', currency }).format(minor / 100);
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';

export default function WithdrawalShow({ withdrawal, filters, can }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const payoutRequest = useRef<AbortController | null>(null);
    const form = useForm({ status: 'rejected', reason: '' });
    const [payoutDetails, setPayoutDetails] = useState<PayoutDetails | null>(null);
    const [payoutDetailsLoading, setPayoutDetailsLoading] = useState(false);
    const [payoutDetailsError, setPayoutDetailsError] = useState<string | null>(null);
    const back = new URLSearchParams(filters).toString();
    // The review dialog hands over to a confirmation; nothing is sent until the administrator confirms there.
    const [confirming, setConfirming] = useState(false);
    const handoff = useRef(false);
    const reopenReview = () => { if (!dialog.current?.open) dialog.current?.showModal(); };
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.clearErrors();
        handoff.current = true;
        setConfirming(true);
        dialog.current?.close();
    };
    const cancelConfirm = () => { reopenReview(); setConfirming(false); };
    const sendReview = () => form.patch(`/admin/withdrawals/${withdrawal.id}/status`, {
        preserveScroll: true,
        onSuccess: () => { setConfirming(false); resetReview(); },
        onError: () => { reopenReview(); setConfirming(false); },
    });
    const loadPayoutDetails = async () => {
        payoutRequest.current?.abort();
        const controller = new AbortController();
        payoutRequest.current = controller;
        setPayoutDetails(null);
        setPayoutDetailsError(null);
        setPayoutDetailsLoading(true);

        try {
            const response = await fetch(`/admin/withdrawals/${withdrawal.id}/payout-details`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            });
            const payload = await response.json() as { payoutDetails?: PayoutDetails; redirect?: string };

            // Bank details need a recent two-factor check: go to the step-up page, which returns here afterwards.
            if (response.status === 423 && payload.redirect) {
                router.visit(payload.redirect);

                return;
            }

            if (!response.ok || !payload.payoutDetails) {
                setPayoutDetailsError(response.status === 404
                    ? 'No bank details are recorded for this request. You can still record the approval decision.'
                    : 'Bank details could not be loaded. Retry, or continue without them.');

                return;
            }

            setPayoutDetails(payload.payoutDetails);
        } catch {
            if (!controller.signal.aborted) {
                setPayoutDetailsError('Bank details could not be loaded. Retry, or continue without them.');
            }
        } finally {
            if (!controller.signal.aborted) setPayoutDetailsLoading(false);
        }
    };
    const openReview = (status: string) => {
        form.setData({ status, reason: '' });
        form.clearErrors();
        setPayoutDetails(null);
        setPayoutDetailsError(null);
        dialog.current?.showModal();
        if (status === 'approved') void loadPayoutDetails();
    };
    const closeReview = () => {
        payoutRequest.current?.abort();
        dialog.current?.close();
    };
    const resetReview = () => {
        payoutRequest.current?.abort();
        setPayoutDetails(null);
        setPayoutDetailsError(null);
        form.clearErrors();
    };
    const handleDialogClose = () => {
        // Closing to show the confirmation keeps the bank details and decision so the dialog can be reopened.
        if (handoff.current) { handoff.current = false; return; }
        resetReview();
    };
    const approving = form.data.status === 'approved';

    // Payout account verification and payout settlement (paid / failed): one dialog, one reason, every action audited.
    type PayoutAction = 'verify' | 'unverify' | 'paid' | 'failed';
    const actionDialog = useRef<HTMLDialogElement>(null);
    const [payoutAction, setPayoutAction] = useState<PayoutAction>('verify');
    const actionForm = useForm({ reason: '', settlement_reference: '' });
    const actionTitle = { verify: 'Verify payout account', unverify: 'Withdraw payout account verification', paid: 'Mark payout as paid', failed: 'Mark payout as failed' }[payoutAction];
    const openAction = (action: PayoutAction) => { setPayoutAction(action); actionForm.reset(); actionForm.clearErrors(); actionDialog.current?.showModal(); };
    const sendAction = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { actionDialog.current?.close(); actionForm.reset(); } };
        if (payoutAction === 'verify' || payoutAction === 'unverify') {
            actionForm.transform((data) => ({ reason: data.reason, verification_status: payoutAction === 'verify' ? 'verified' : 'pending', expected_updated_at: withdrawal.payoutAccount?.updatedAt }));
            actionForm.patch(`/admin/users/${withdrawal.userId}/payout-account/verification`, options);
        } else {
            actionForm.transform((data) => ({ reason: data.reason, status: payoutAction === 'paid' ? 'completed' : 'failed', settlement_reference: payoutAction === 'paid' ? data.settlement_reference : null }));
            actionForm.patch(`/admin/withdrawals/${withdrawal.id}/settlement`, options);
        }
    };

    return <AdminLayout><Head title={`Withdrawal ${withdrawal.id}`} /><AdminDetailPage backHref={`/admin/withdrawals${back ? `?${back}` : ''}`} backLabel="Back to requests" eyebrow={`Withdrawal request · #${withdrawal.id}`} title={withdrawal.reference} description={`User ${withdrawal.userId ? `#${withdrawal.userId}` : 'account removed'} · Requested ${date(withdrawal.requestedAt)}`} actions={<>
            <span className={`rounded-full px-3 py-1.5 text-xs font-semibold capitalize ${withdrawal.status === 'pending' ? 'bg-amber-50 text-amber-800' : 'bg-slate-100 text-slate-600'}`}>{withdrawal.status}</span>
            {withdrawal.status === 'pending' && can.review && <><button type="button" onClick={() => openReview('rejected')} className="h-10 rounded-xl border border-rose-200 px-3 text-sm font-semibold text-rose-700">Reject</button>{can.approve && <button type="button" onClick={() => openReview('approved')} className="h-10 rounded-xl bg-[#6c4dff] px-3 text-sm font-semibold text-white">Approve</button>}</>}
        </>}>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Request details</h2><p className="admin-detail-section__description">Review status and recorded approval information.</p></div><div className="text-right"><p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Requested amount</p><p className="mt-1 text-xl font-semibold tabular-nums text-[#24134b]">{amount(withdrawal.amountMinor, withdrawal.currency)}</p></div></div><div className="admin-detail-section__body"><dl className="admin-detail-fields"><div className="admin-detail-field"><dt>Review decision</dt><dd className="capitalize">{withdrawal.status}</dd></div><div className="admin-detail-field"><dt>Reviewed by</dt><dd>{withdrawal.reviewer ?? '—'}</dd></div><div className="admin-detail-field"><dt>Reviewed at</dt><dd>{date(withdrawal.reviewedAt)}</dd></div></dl>{withdrawal.reviewReason && <p className="mt-4 rounded-xl border border-slate-100 bg-slate-50 p-4 text-sm leading-6 text-slate-600"><strong className="text-slate-800">Decision reason:</strong> {withdrawal.reviewReason}</p>}</div></section>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Decision history</h2></div></div><div className="admin-detail-section__body"><div className="divide-y divide-slate-100">{withdrawal.history.map((item, index) => <article key={`${item.createdAt}-${index}`} className="py-4 first:pt-0 last:pb-0"><div className="flex flex-wrap items-center justify-between gap-2"><p className="text-sm font-semibold capitalize text-slate-700">{item.from ?? 'created'} → {item.to}</p><time className="text-xs text-slate-400">{date(item.createdAt)}</time></div><p className="mt-1 text-xs text-slate-500">{item.actor}</p><p className="mt-2 text-sm leading-6 text-slate-600">{item.reason}</p></article>)}{!withdrawal.history.length && <p className="py-6 text-center text-sm text-slate-400">No review decisions recorded.</p>}</div></div></section>
        {withdrawal.payoutAccount && <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Payout account</h2><p className="admin-detail-section__description">Withdrawals are accepted only to a verified account. Changing bank details resets verification.</p></div>{can.approve && withdrawal.userId && (withdrawal.payoutAccount.verificationStatus === 'verified' ? <button type="button" onClick={() => openAction('unverify')} className="h-10 rounded-xl border border-rose-200 px-3 text-sm font-semibold text-rose-700">Withdraw verification</button> : <button type="button" onClick={() => openAction('verify')} className="h-10 rounded-xl bg-[#6c4dff] px-3 text-sm font-semibold text-white">Verify account</button>)}</div><div className="admin-detail-section__body"><dl className="admin-detail-fields"><div className="admin-detail-field"><dt>Bank</dt><dd>{withdrawal.payoutAccount.bankName}</dd></div><div className="admin-detail-field"><dt>Account</dt><dd>•••• {withdrawal.payoutAccount.last4}</dd></div><div className="admin-detail-field"><dt>Verification</dt><dd className="capitalize">{withdrawal.payoutAccount.verificationStatus}</dd></div><div className="admin-detail-field"><dt>Verified at</dt><dd>{date(withdrawal.payoutAccount.verifiedAt)}</dd></div></dl></div></section>}
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Payout settlement</h2><p className="admin-detail-section__description">Record the outcome of the manual bank transfer so it cannot be paid twice.</p></div>{withdrawal.status === 'approved' && can.approve && <div className="flex gap-2"><button type="button" onClick={() => openAction('failed')} className="h-10 rounded-xl border border-rose-200 px-3 text-sm font-semibold text-rose-700">Mark failed</button><button type="button" onClick={() => openAction('paid')} className="h-10 rounded-xl bg-[#6c4dff] px-3 text-sm font-semibold text-white">Mark paid</button></div>}</div><div className="admin-detail-section__body"><dl className="admin-detail-fields"><div className="admin-detail-field"><dt>Payout state</dt><dd className="capitalize">{withdrawal.status === 'completed' ? 'Paid' : withdrawal.status === 'failed' ? 'Failed (funds released)' : withdrawal.status === 'approved' ? 'Awaiting transfer' : 'Not approved'}</dd></div><div className="admin-detail-field"><dt>Transfer reference</dt><dd>{withdrawal.settlementReference ?? '—'}</dd></div><div className="admin-detail-field"><dt>Paid at</dt><dd>{date(withdrawal.completedAt)}</dd></div></dl></div></section>
        <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-900">Approval records an internal review decision only. It does not initiate a transfer. After paying manually, mark the request paid with the bank reference, or failed to return the held amount to the host.</p>
    </AdminDetailPage>
    <dialog ref={dialog} aria-labelledby="withdrawal-review-title" onClose={handleDialogClose} className="admin-dialog"><form noValidate onSubmit={submit} className="admin-dialog__content"><div className="flex items-start justify-between gap-3"><div className="min-w-0"><p className="text-xs font-bold uppercase tracking-wider text-violet-700">Review request #{withdrawal.id}</p><h2 id="withdrawal-review-title" className="mt-1 text-xl font-semibold capitalize text-[#24134b]">{form.data.status}</h2>{form.errors.status && <p role="alert" className="text-xs text-rose-700">{form.errors.status}</p>}</div><button type="button" aria-label="Close" onClick={closeReview} className="shrink-0 rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X className="size-4" /></button></div><p className="mt-2 text-xs leading-5 text-slate-500">This decision is recorded in the audit history. Approval does not initiate a transfer.</p><div className="mt-4 flex flex-wrap items-end justify-between gap-2 rounded-xl border border-violet-100 bg-violet-50/60 px-3 py-3 sm:px-4"><div><p className="text-[10px] font-bold uppercase tracking-wider text-violet-700">Expected amount</p><p className="mt-1 text-lg font-semibold tabular-nums text-[#24134b]">{amount(withdrawal.amountMinor, withdrawal.currency)}</p></div><p className="text-[11px] text-slate-500">Requested amount · no fees or deductions recorded</p></div>{form.data.status === 'approved' && <section aria-label="Selected payout bank details" className="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 sm:p-4">{payoutDetailsLoading ? <p role="status" className="text-sm text-slate-500">Loading selected bank details… Approval can continue without them.</p> : payoutDetailsError ? <div><p role="status" className="text-sm leading-5 text-slate-600">{payoutDetailsError}</p>{payoutDetailsError.startsWith('Bank details could not be loaded') && <button type="button" onClick={() => void loadPayoutDetails()} className="mt-2 text-sm font-semibold text-violet-700 underline">Retry</button>}</div> : payoutDetails ? <><div className="flex flex-wrap items-center justify-between gap-2"><h3 className="text-sm font-semibold text-slate-800">Selected bank account</h3>{payoutDetails.isDemo && <span className="rounded-full bg-amber-100 px-2 py-1 text-[10px] font-bold uppercase tracking-wide text-amber-800">Demo details</span>}</div><dl className="mt-3 grid min-w-0 gap-3 sm:grid-cols-2"><div className="min-w-0"><dt className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Account holder</dt><dd className="mt-1 break-words text-sm text-slate-700">{payoutDetails.accountHolderName}</dd></div><div className="min-w-0"><dt className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Bank</dt><dd className="mt-1 break-words text-sm text-slate-700">{payoutDetails.bankName}</dd></div><div className="min-w-0"><dt className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Account number</dt><dd className="mt-1 break-all font-mono text-sm text-slate-700">{payoutDetails.accountNumber}</dd></div><div className="min-w-0"><dt className="text-[10px] font-bold uppercase tracking-wider text-slate-400">IFSC</dt><dd className="mt-1 break-all font-mono text-sm text-slate-700">{payoutDetails.ifscCode}</dd></div></dl></> : <p role="status" className="text-sm text-slate-600">Bank details are optional for this review decision.</p>}</section>}<label className="mt-5 grid gap-1.5 text-xs font-semibold text-slate-600">Decision reason <span className="font-normal text-rose-600">Required · up to 1000 characters</span><textarea maxLength={1000} rows={4} aria-invalid={Boolean(form.errors.reason)} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} className="w-full min-w-0 resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal" placeholder="Record the review basis." />{form.errors.reason && <small className="text-rose-700">{form.errors.reason}</small>}</label><div className="admin-dialog__actions mt-5 border-t border-slate-100 pt-4"><button type="button" onClick={closeReview} className="h-10 min-w-0 whitespace-nowrap rounded-lg border border-slate-200 px-2 text-xs font-semibold text-slate-600 sm:px-4 sm:text-sm">Cancel</button><button disabled={form.processing} className="inline-flex h-10 min-w-0 items-center justify-center gap-1 whitespace-nowrap rounded-lg bg-[#6c4dff] px-2 text-xs font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60 sm:gap-2 sm:px-4 sm:text-sm"><Check className="size-4" />{form.processing ? 'Saving…' : <><span className="sm:hidden">Confirm</span><span className="hidden sm:inline">Confirm decision</span></>}</button></div></form></dialog>
    <dialog ref={actionDialog} aria-labelledby="withdrawal-action-title" className="admin-dialog"><form noValidate onSubmit={sendAction} className="admin-dialog__content"><div className="flex items-start justify-between gap-3"><h2 id="withdrawal-action-title" className="text-xl font-semibold text-[#24134b]">{actionTitle}</h2><button type="button" aria-label="Close" onClick={() => actionDialog.current?.close()} className="shrink-0 rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X className="size-4" /></button></div><p className="mt-2 text-xs leading-5 text-slate-500">{payoutAction === 'paid' ? 'The request is closed as paid. This cannot be undone and the reference must be unique.' : payoutAction === 'failed' ? 'The transfer did not arrive. The held amount returns to the host’s available balance and the host is notified.' : 'This decision needs a recent two-factor check and is recorded in the audit history.'}</p>{payoutAction === 'paid' && <label className="mt-4 grid gap-1.5 text-xs font-semibold text-slate-600">Bank transfer (UTR) reference<input maxLength={120} value={actionForm.data.settlement_reference} onChange={(event) => actionForm.setData('settlement_reference', event.target.value)} className="h-10 w-full min-w-0 rounded-lg border border-slate-200 px-3 text-sm font-normal" />{actionForm.errors.settlement_reference && <small className="text-rose-700">{actionForm.errors.settlement_reference}</small>}</label>}<label className="mt-4 grid gap-1.5 text-xs font-semibold text-slate-600">Reason <span className="font-normal text-rose-600">Required · up to 1000 characters</span><textarea maxLength={1000} rows={3} value={actionForm.data.reason} onChange={(event) => actionForm.setData('reason', event.target.value)} className="w-full min-w-0 resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal" />{actionForm.errors.reason && <small className="text-rose-700">{actionForm.errors.reason}</small>}</label>{(actionForm.errors as Record<string, string>).status && <p role="alert" className="mt-2 text-xs text-rose-700">{(actionForm.errors as Record<string, string>).status}</p>}{(actionForm.errors as Record<string, string>).expected_updated_at && <p role="alert" className="mt-2 text-xs text-rose-700">{(actionForm.errors as Record<string, string>).expected_updated_at}</p>}{(actionForm.errors as Record<string, string>).verification_status && <p role="alert" className="mt-2 text-xs text-rose-700">{(actionForm.errors as Record<string, string>).verification_status}</p>}<div className="admin-dialog__actions mt-5 border-t border-slate-100 pt-4"><button type="button" onClick={() => actionDialog.current?.close()} className="h-10 rounded-lg border border-slate-200 px-4 text-sm font-semibold text-slate-600">Cancel</button><button disabled={actionForm.processing} className="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"><Check className="size-4" />{actionForm.processing ? 'Saving…' : 'Confirm'}</button></div></form></dialog>
    {confirming && <AdminConfirmDialog
        title={approving ? `Approve withdrawal #${withdrawal.id}?` : `Reject withdrawal #${withdrawal.id}?`}
        description={<><p>{approving
            ? `The request for ${amount(withdrawal.amountMinor, withdrawal.currency)} is marked approved and the decision is added to the audit history. No transfer is initiated and no payout is marked settled.${withdrawal.userId ? ' The host is notified.' : ''}`
            : `The request for ${amount(withdrawal.amountMinor, withdrawal.currency)} is marked rejected and any amount held for it becomes available in the host’s balance again.${withdrawal.userId ? ' The host is notified.' : ''}`}</p><p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Reason:</strong> {form.data.reason.trim()}</p></>}
        confirmLabel={approving ? 'Approve withdrawal' : 'Reject withdrawal'}
        tone={approving ? 'primary' : 'danger'}
        processing={form.processing} onConfirm={sendReview} onCancel={cancelConfirm} />}
    </AdminLayout>;
}
