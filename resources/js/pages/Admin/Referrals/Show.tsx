import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { AdminDetailField, AdminDetailPage, AdminDetailSection } from '@/components/admin/AdminDetailPage';
import { count, eventLabels, holdBasisLabels, holdReasonLabels, holdReleaseLabels, reversalReasonLabels, rewardStatusLabels, riskFlagLabels, rupees, when } from '@/pages/Admin/Referrals/referralLabels';
import type { ReferralAffectedEarnings, ReferralEventRow, ReferralLedgerEntry, ReferralMember, ReferralPurchase, ReferralRewardDetail } from '@/types/admin';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useId, useRef, useState, type FormEvent, type ReactNode } from 'react';

type Props = {
    referral: {
        id: number; source: string; status: 'pending' | 'qualified'; createdAt: string | null; qualifiedAt: string | null;
        qualifyingMinor: number; retainedMinor: number; thresholdMinor: number; riskLevel: 'none' | 'weak' | 'strong'; riskFlags: string[];
        suspicious: boolean; reviewedAt: string | null; reviewedBy: string | null; lastEvaluatedAt: string | null;
        referrerAccountType: string; referredAccountType: string;
    };
    code: { id: number | null; code: string | null; isActive: boolean; disabledReason: string | null };
    referrer: ReferralMember | null;
    friend: ReferralMember | null;
    purchases: ReferralPurchase[];
    cumulative: { qualifyingMinor: number | null; retainedMinor: number | null; deferred: boolean; truncated: boolean };
    reward: ReferralRewardDetail | null;
    ledger: ReferralLedgerEntry[];
    events: ReferralEventRow[];
    affectedEarnings: ReferralAffectedEarnings | null;
    can: { manage: boolean; viewUsers: boolean; viewPayments: boolean; approveWithdrawals: boolean };
};

type ActionSpec = {
    key: string;
    url: string;
    payload: Record<string, unknown>;
    title: string;
    description: ReactNode;
    confirmLabel: string;
    tone: 'primary' | 'danger';
    noteLabel: string;
    noteRequired: boolean;
};

const MIN_NOTE = 3;
const buttonClass = 'inline-flex h-10 items-center justify-center rounded-xl border px-4 text-sm font-semibold';

/** Confirmation with a note field. Same look as the other admin dialogs; the note is sent to the server and audited. */
function ActionDialog({ action, processing, error, onConfirm, onCancel }: { action: ActionSpec; processing: boolean; error?: string; onConfirm: (note: string) => void; onCancel: () => void }) {
    const [note, setNote] = useState('');
    const id = useId();
    const field = useRef<HTMLTextAreaElement>(null);
    const trimmed = note.trim();
    const valid = action.noteRequired ? trimmed.length >= MIN_NOTE : true;
    useEffect(() => {
        field.current?.focus();
        const onKey = (event: KeyboardEvent) => { if (event.key === 'Escape' && !processing) onCancel(); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onCancel, processing]);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (valid && !processing) onConfirm(trimmed);
    };

    return <div className="fixed inset-0 z-50 grid place-items-center bg-[#24134b]/40 p-4" onMouseDown={(event) => { if (event.target === event.currentTarget && !processing) onCancel(); }}>
        <form role="alertdialog" aria-modal="true" aria-labelledby={`${id}-title`} aria-describedby={`${id}-description`} onSubmit={submit} className="w-full max-w-md space-y-4 rounded-2xl border border-[#e9e5f5] bg-white p-6 shadow-xl shadow-violet-950/10">
            <div><h2 id={`${id}-title`} className="text-lg font-semibold text-[#24134b]">{action.title}</h2><div id={`${id}-description`} className="mt-1 text-sm text-slate-500">{action.description}</div></div>
            <div><label htmlFor={`${id}-note`} className="mb-2 block text-xs font-semibold text-slate-600">{action.noteLabel}{action.noteRequired ? ' (required, at least 3 characters)' : ' (optional)'}</label><textarea ref={field} id={`${id}-note`} rows={4} maxLength={1000} value={note} onChange={(event) => setNote(event.target.value)} aria-invalid={Boolean(error)} placeholder="Recorded in the audit log. Do not include sensitive member information." className="w-full resize-y rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" />{error && <p role="alert" className="mt-2 text-xs text-rose-700">{error}</p>}</div>
            <div className="flex justify-end gap-2"><button type="button" onClick={onCancel} disabled={processing} className="h-10 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-600 disabled:opacity-50">Cancel</button><button type="submit" disabled={!valid || processing} className={`h-10 rounded-xl px-4 text-sm font-semibold text-white disabled:opacity-50 ${action.tone === 'danger' ? 'bg-rose-600 hover:bg-rose-700' : 'bg-violet-700 hover:bg-violet-800'}`}>{processing ? 'Working…' : action.confirmLabel}</button></div>
        </form>
    </div>;
}

const eventDetail = (event: ReferralEventRow): string | null => {
    const data = event.data;
    if (!data) return null;
    const parts: string[] = [];
    const list = (value: unknown) => Array.isArray(value) ? value.map(String) : [];
    if (data.flags) parts.push(list(data.flags).map((flag) => riskFlagLabels[flag] ?? flag).join(', '));
    if (data.reasons) parts.push(list(data.reasons).map((reason) => holdReasonLabels[reason] ?? reason).join(', '));
    if (typeof data.reason === 'string') parts.push(reversalReasonLabels[data.reason] ?? data.reason.replace(/_/g, ' '));
    if (typeof data.coins === 'number') parts.push(`${count(data.coins)} coins`);
    if (typeof data.reversed_units === 'number') parts.push(`${count(data.reversed_units)} coins taken back`);
    if (typeof data.shortfall === 'number' && data.shortfall > 0) parts.push(`${count(data.shortfall)} coins already spent`);
    if (typeof data.total === 'number') parts.push(`${rupees(data.total)} of host earnings`);
    if (typeof data.basis === 'string') parts.push(holdBasisLabels[data.basis] ?? data.basis);
    if (typeof data.qualifying_minor === 'number') parts.push(`${rupees(data.qualifying_minor)} counted`);
    if (typeof data.play_qualified_count === 'number') parts.push(`${count(data.play_qualified_count)} earlier Google Play friends`);

    return parts.filter(Boolean).join(' · ') || null;
};

export default function ReferralShow({ referral, code, referrer, friend, purchases, cumulative, reward, ledger, events, affectedEarnings, can }: Props) {
    const [action, setAction] = useState<ActionSpec | null>(null);
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const [note, setNote] = useState('');
    const [noteError, setNoteError] = useState<string | undefined>();

    const send = (spec: ActionSpec, text: string, done: () => void, fail: (message: string) => void) => {
        setProcessing(true);
        router.post(spec.url, { ...spec.payload, note: text }, {
            preserveScroll: true,
            // A redirect to the identity check (expired step-up) is also a successful visit; only a redirect back here counts as done.
            onSuccess: (page) => {
                if (page.component === 'Admin/Referrals/Show') done();
                else if (!page.component.startsWith('Admin/Mfa/')) fail('Not saved.');
            },
            onError: (errors) => fail(Object.values(errors)[0] || 'Not saved.'),
            onFinish: () => setProcessing(false),
        });
    };
    const confirm = (text: string) => {
        if (action) send(action, text, () => { setAction(null); setError(undefined); }, setError);
    };
    const addNote = (event: FormEvent) => {
        event.preventDefault();
        const text = note.trim();
        if (text.length < MIN_NOTE) { setNoteError('Enter at least 3 characters.'); return; }
        setNoteError(undefined);
        send({ url: `/admin/referrals/${referral.id}/notes`, payload: {} } as ActionSpec, text, () => setNote(''), setNoteError);
    };

    const open = (spec: ActionSpec) => { setError(undefined); setAction(spec); };
    const rewardUrl = (verb: string) => `/admin/referrals/rewards/${reward?.id}/${verb}`;
    const friendName = friend?.name ?? 'the friend';
    const referrerName = referrer?.name ?? 'the referrer';
    const progress = Math.min(100, Math.floor((referral.qualifyingMinor / Math.max(1, referral.thresholdMinor)) * 100));
    const personLink = (member: ReferralMember | null) => !member ? 'Account removed' : can.viewUsers ? <Link href={`/admin/users/${member.id}`} className="font-semibold text-violet-700 underline">{member.name ?? `User #${member.id}`}</Link> : (member.name ?? `User #${member.id}`);
    const activeHolds = reward?.holdReasons ?? [];
    const affected = affectedEarnings;
    const blockedResolve = (affected?.activeCount ?? 0) > 0 && !can.approveWithdrawals;

    return <AdminLayout><Head title={`Referral ${referral.id}`} /><AdminDetailPage backHref="/admin/referrals" backLabel="Back to referrals" eyebrow={`Referral · #${referral.id}`} title={`${referrerName} invited ${friendName}`} description={`Signed up ${when(referral.createdAt)} through the ${referral.source} with code ${code.code ?? '—'}`} actions={<>
        <AdminTableStatus status={referral.status === 'qualified' ? 'qualified' : 'in progress'} />
        {reward && <AdminTableStatus status={rewardStatusLabels[reward.status] ?? reward.status} />}
        {referral.suspicious && <span className="inline-flex rounded-full bg-rose-600 px-2.5 py-1 text-[10px] font-semibold uppercase text-white">Suspicious</span>}
    </>}>
        {reward?.noLongerQualifies && <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs leading-5 text-rose-900">Friend no longer qualifies: the counted payments are now below the threshold, so approval will be refused. Reject the reward instead.</p>}
        {reward?.caseStatus === 'open' && <p role="status" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-900">Open case: {reward.caseReason === 'dispute_pending' ? 'a payment of this friend is in dispute. No coins have been taken back.' : `the reward was reversed${reward.reversalReason ? ` (${reversalReasonLabels[reward.reversalReason] ?? reward.reversalReason})` : ''}.`} Review it and resolve the case when it is handled.</p>}

        {can.manage && <AdminDetailSection title="Actions" description="Every action asks for a note and is recorded in the audit log. A recent identity check is needed.">
            <div className="flex flex-wrap gap-2">
                {reward?.canApprove && <button type="button" onClick={() => open({ key: 'approve', url: rewardUrl('approve'), payload: {}, title: `Approve the reward of ${count(reward.coins)} coins?`, description: <><p>{count(reward.coins)} coins are credited to {referrerName} now. Caps and fraud flags do not block approval, but the friend must still have {rupees(reward.thresholdMinor)} of counted payments. This cannot be undone.</p>{(reward.capUsage.approvalReachesCap || reward.capUsage.approvalExceedsCap) && <p className="mt-2 font-semibold text-amber-800">Cap warning: {reward.capUsage.approvalExceedsCap ? 'approving goes over' : 'approving reaches'} the referrer's reward cap (this month {count(reward.capUsage.month)} of {count(reward.capUsage.monthlyCap)}, lifetime {count(reward.capUsage.lifetime)}{reward.capUsage.lifetimeCap === null ? ', no lifetime limit' : ` of ${count(reward.capUsage.lifetimeCap)}`}).</p>}</>, confirmLabel: 'Approve and credit', tone: 'primary', noteLabel: 'Approval note', noteRequired: true })} className={`${buttonClass} border-violet-700 bg-violet-700 text-white hover:bg-violet-800`}>Approve reward</button>}
                {reward?.canVoid && <button type="button" onClick={() => open({ key: 'void', url: rewardUrl('void'), payload: {}, title: 'Reject this reward?', description: <p>No coins are credited and the reward is closed. This is final: {friendName} cannot earn it again. The referrer is told it was not approved; your note stays internal.</p>, confirmLabel: 'Reject reward', tone: 'danger', noteLabel: 'Reason (internal)', noteRequired: true })} className={`${buttonClass} border-rose-200 text-rose-700 hover:bg-rose-50`}>Reject reward</button>}
                {reward?.canResolveCase && blockedResolve && <p role="note" className="w-full rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-900">Resolving this case releases {rupees(affected?.activeHeldPaise ?? 0)} of held host earnings, so it needs the withdrawal approval permission. Ask an administrator who can approve withdrawals.</p>}{reward?.canResolveCase && <button type="button" disabled={blockedResolve} onClick={() => open({ key: 'resolve', url: rewardUrl('resolve-case'), payload: {}, title: 'Resolve this case?', description: <p>{(affected?.activeCount ?? 0) > 0 ? `Releases ${affected?.activeCount} hold${affected?.activeCount === 1 ? '' : 's'} totaling ${rupees(affected?.activeHeldPaise ?? 0)} for ${affected?.activeHostCount} host${affected?.activeHostCount === 1 ? '' : 's'}; no coins or earnings move. ` : ''}Closes the case. No coins are moved.</p>, confirmLabel: 'Resolve case', tone: 'primary', noteLabel: 'Resolution note', noteRequired: true })} className={`${buttonClass} border-slate-200 text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50`}>Resolve case</button>}
                {referral.suspicious && <button type="button" onClick={() => open({ key: 'review', url: `/admin/referrals/${referral.id}/review`, payload: {}, title: 'Mark as reviewed?', description: <p>The referral stops counting as suspicious until a new fraud flag appears.</p>, confirmLabel: 'Mark reviewed', tone: 'primary', noteLabel: 'Review note', noteRequired: false })} className={`${buttonClass} border-slate-200 text-slate-700 hover:bg-slate-50`}>Mark reviewed</button>}
                {code.id !== null && (code.isActive
                    ? <button type="button" onClick={() => open({ key: 'disable', url: `/admin/referrals/codes/${code.id}/active`, payload: { active: 0 }, title: `Disable code ${code.code}?`, description: <p>New sign-ups with this code are refused. Referrals already made keep counting.</p>, confirmLabel: 'Disable code', tone: 'danger', noteLabel: 'Reason', noteRequired: true })} className={`${buttonClass} border-rose-200 text-rose-700 hover:bg-rose-50`}>Disable code</button>
                    : <button type="button" onClick={() => open({ key: 'enable', url: `/admin/referrals/codes/${code.id}/active`, payload: { active: 1 }, title: `Enable code ${code.code}?`, description: <p>New members can sign up with this code again.</p>, confirmLabel: 'Enable code', tone: 'primary', noteLabel: 'Note', noteRequired: false })} className={`${buttonClass} border-slate-200 text-slate-700 hover:bg-slate-50`}>Enable code</button>)}
            </div>
            <form noValidate onSubmit={addNote} className="mt-5 grid gap-2"><label htmlFor="referral-note" className="text-xs font-semibold text-slate-600">Add a note</label><textarea id="referral-note" rows={3} maxLength={1000} value={note} onChange={(event) => { setNote(event.target.value); setNoteError(undefined); }} aria-invalid={Boolean(noteError)} placeholder="Visible to admins in the timeline below." className="w-full resize-y rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" />{noteError && <p role="alert" className="text-xs text-rose-700">{noteError}</p>}<div><button disabled={processing || note.trim().length === 0} className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:opacity-50">Add note</button></div></form>
        </AdminDetailSection>}

        <AdminDetailSection title="People" description="Phone numbers are masked. Open the member for full details.">
            <dl className="admin-detail-fields">
                <AdminDetailField label="Referrer">{personLink(referrer)}</AdminDetailField>
                <AdminDetailField label="Referrer phone"><span className="font-mono">{referrer?.phone ?? '—'}</span></AdminDetailField>
                <AdminDetailField label="Referrer account"><span className="capitalize">{referrer?.status ?? '—'} · {referral.referrerAccountType} at sign-up</span></AdminDetailField>
                <AdminDetailField label="Friend">{personLink(friend)}</AdminDetailField>
                <AdminDetailField label="Friend phone"><span className="font-mono">{friend?.phone ?? '—'}</span></AdminDetailField>
                <AdminDetailField label="Friend account"><span className="capitalize">{friend?.status ?? '—'} · {referral.referredAccountType} at sign-up</span></AdminDetailField>
            </dl>
        </AdminDetailSection>

        <AdminDetailSection title="Attribution" description="Set once when the friend signed up. It cannot change.">
            <dl className="admin-detail-fields">
                <AdminDetailField label="Referral code"><span className="font-mono">{code.code ?? '—'}</span> {code.isActive ? <span className="text-xs text-emerald-700">Active</span> : <span className="text-xs text-rose-700">Disabled{code.disabledReason ? `: ${code.disabledReason}` : ''}</span>}</AdminDetailField>
                <AdminDetailField label="Source"><span className="capitalize">{referral.source}</span></AdminDetailField>
                <AdminDetailField label="Signed up">{when(referral.createdAt)}</AdminDetailField>
                <AdminDetailField label="Reached the threshold">{when(referral.qualifiedAt)}</AdminDetailField>
                <AdminDetailField label="Last checked">{when(referral.lastEvaluatedAt)}</AdminDetailField>
                <AdminDetailField label="Fraud review">{referral.reviewedAt ? `Reviewed ${when(referral.reviewedAt)}${referral.reviewedBy ? ` by ${referral.reviewedBy}` : ''}` : 'Not reviewed'}</AdminDetailField>
            </dl>
        </AdminDetailSection>

        <AdminDetailSection title="Payments" description={`Only live Razorpay and Google Play (INR) payments of the friend count. Spent so far: ${rupees(referral.qualifyingMinor)} of ${rupees(referral.thresholdMinor)}.`}>
            <div aria-hidden="true" className="mb-4 h-2 w-full max-w-md overflow-hidden rounded-full bg-slate-100"><div className="h-full rounded-full bg-violet-500" style={{ width: `${progress}%` }} /></div>
            <dl className="admin-detail-fields">
                <AdminDetailField label="Counted now">{cumulative.qualifyingMinor === null ? 'Could not be checked' : rupees(cumulative.qualifyingMinor)}</AdminDetailField>
                <AdminDetailField label="Kept after refunds (not lost in disputes)">{cumulative.retainedMinor === null ? 'Could not be checked' : rupees(cumulative.retainedMinor)}</AdminDetailField>
                <AdminDetailField label="Stored at last check">{rupees(referral.qualifyingMinor)}</AdminDetailField>
            </dl>
            {cumulative.deferred && <p role="status" className="mt-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">The Razorpay mode could not be determined, so the payments could not be checked right now.</p>}
            <div className="mt-4 overflow-x-auto"><table className="w-full min-w-[720px] text-left text-xs"><thead><tr className="border-y border-slate-100 bg-violet-50/50 text-[10px] uppercase tracking-wide text-slate-500"><th className="px-3 py-3 font-semibold">Purchase</th><th className="px-3 py-3 font-semibold">Paid</th><th className="px-3 py-3 text-right font-semibold">Amount</th><th className="px-3 py-3 text-right font-semibold">Refunded</th><th className="px-3 py-3 font-semibold">Status</th><th className="px-3 py-3 font-semibold">Counts?</th></tr></thead><tbody className="divide-y divide-slate-100">
                {purchases.map((purchase) => <tr key={purchase.id}>
                    <td className="px-3 py-3">{can.viewPayments ? <Link href={`/admin/payments/${purchase.id}`} className="font-semibold text-violet-700 underline">#{purchase.id}</Link> : <span className="font-semibold">#{purchase.id}</span>}<p className="mt-0.5 text-[10px] capitalize text-slate-400">{purchase.provider}{purchase.mode ? ` · ${purchase.mode}` : ''}</p></td>
                    <td className="px-3 py-3 text-slate-500">{when(purchase.paidAt ?? purchase.createdAt)}</td>
                    <td className="px-3 py-3 text-right tabular-nums">{rupees(purchase.amountMinor)}</td>
                    <td className="px-3 py-3 text-right tabular-nums">{purchase.refundedMinor > 0 ? rupees(purchase.refundedMinor) : '—'}</td>
                    <td className="px-3 py-3"><AdminTableStatus status={purchase.status} />{purchase.disputeStatus && <p className="mt-1 text-[10px] capitalize text-amber-700">Dispute {purchase.disputeStatus.replace(/_/g, ' ')}</p>}</td>
                    <td className="px-3 py-3">{purchase.counted ? <span className="font-semibold text-emerald-700">Counted</span> : <span className="text-slate-500">Not counted{purchase.reason ? `: ${purchase.reason}` : ''}</span>}</td>
                </tr>)}
                {!purchases.length && <tr><td colSpan={6} className="px-3 py-8 text-center text-slate-400">The friend has no purchases yet.</td></tr>}
            </tbody></table></div>
            {cumulative.truncated && <p className="mt-2 text-xs text-slate-400">Only the latest purchases are listed.</p>}
        </AdminDetailSection>

        <AdminDetailSection title="Reward" description={reward ? 'Snapshot taken when the friend reached the threshold.' : 'No reward yet. It is created the moment the friend reaches the threshold.'}>
            {reward ? <>
                <dl className="admin-detail-fields">
                    <AdminDetailField label="Status">{rewardStatusLabels[reward.status] ?? reward.status}</AdminDetailField>
                    <AdminDetailField label="Coins">{count(reward.coins)}</AdminDetailField>
                    <AdminDetailField label="Threshold at the time">{rupees(reward.thresholdMinor)}</AdminDetailField>
                    <AdminDetailField label="Counted at the time">{rupees(reward.qualifyingMinor)}</AdminDetailField>
                    <AdminDetailField label="Qualified with Google Play">{reward.playQualified ? 'Yes' : 'No'}</AdminDetailField>
                    {reward.creditedAt && <AdminDetailField label="Credited">{when(reward.creditedAt)}{reward.approvedBy ? ` · approved by ${reward.approvedBy}` : ''}</AdminDetailField>}
                    {reward.voidedAt && <AdminDetailField label="Rejected">{when(reward.voidedAt)}{reward.voidedBy ? ` by ${reward.voidedBy}` : ''}</AdminDetailField>}
                    {reward.status === 'reversed' && <>
                        <AdminDetailField label="Reversed">{when(reward.reversedAt)}{reward.reversalReason ? ` · ${reversalReasonLabels[reward.reversalReason] ?? reward.reversalReason}` : ''}</AdminDetailField>
                        <AdminDetailField label="Coins taken back">{count(reward.reversedUnits)}</AdminDetailField>
                        <AdminDetailField label="Shortfall (already spent)">{reward.reversalShortfall > 0 ? `${count(reward.reversalShortfall)} coins` : '0'}</AdminDetailField>
                    </>}
                    {reward.caseStatus !== 'none' && <AdminDetailField label="Case"><span className="capitalize">{reward.caseStatus}</span>{reward.caseReason ? ` · ${reward.caseReason.replace(/_/g, ' ')}` : ''}{reward.caseResolvedAt ? ` · resolved ${when(reward.caseResolvedAt)}${reward.caseResolvedBy ? ` by ${reward.caseResolvedBy}` : ''}` : ''}</AdminDetailField>}
                </dl>
                {activeHolds.length > 0 && <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-xs text-amber-900"><p className="font-semibold">Waiting for approval because</p><ul className="mt-1 list-disc space-y-0.5 pl-4">{activeHolds.map((reason) => <li key={reason}>{holdReasonLabels[reason] ?? reason}</li>)}</ul></div>}
                <h3 className="mt-5 text-sm font-semibold text-slate-700">Ledger entries</h3>
                <div className="mt-2 overflow-x-auto"><table className="w-full min-w-[520px] text-left text-xs"><thead><tr className="border-y border-slate-100 bg-violet-50/50 text-[10px] uppercase tracking-wide text-slate-500"><th className="px-3 py-3 font-semibold">Entry</th><th className="px-3 py-3 font-semibold">Direction</th><th className="px-3 py-3 text-right font-semibold">Coins</th><th className="px-3 py-3 text-right font-semibold">Balance after</th><th className="px-3 py-3 font-semibold">Date</th></tr></thead><tbody className="divide-y divide-slate-100">
                    {ledger.map((entry) => <tr key={entry.id}><td className="px-3 py-3"><p className="font-semibold">#{entry.id}</p><p className="mt-0.5 text-[10px] text-slate-400">{entry.reason ?? entry.type}</p></td><td className="px-3 py-3 capitalize">{entry.direction}</td><td className="px-3 py-3 text-right tabular-nums">{entry.direction === 'debit' ? '−' : '+'}{count(entry.units)}</td><td className="px-3 py-3 text-right tabular-nums">{count(entry.balanceAfter)}</td><td className="px-3 py-3 text-slate-500">{when(entry.createdAt)}</td></tr>)}
                    {!ledger.length && <tr><td colSpan={5} className="px-3 py-8 text-center text-slate-400">No coins have been posted for this reward.</td></tr>}
                </tbody></table></div>
            </> : null}
        </AdminDetailSection>

        {affected && affected.holds.length > 0 && <AdminDetailSection title="Affected host earnings" description="Host earnings paid with this reward's coins. Held amounts stay in the host's balance but cannot be withdrawn. No coins or earnings are moved by a hold or a release.">
            <p className="mb-3 text-sm text-slate-600">{affected.activeCount > 0 ? `${affected.activeCount} active hold${affected.activeCount === 1 ? '' : 's'}: ${rupees(affected.activeHeldPaise)} for ${affected.activeHostCount} host${affected.activeHostCount === 1 ? '' : 's'}.` : 'No active holds.'}{affected.releasedCount > 0 ? ` ${affected.releasedCount} released.` : ''}</p>
            <div className="overflow-x-auto"><table className="w-full min-w-[760px] text-left text-xs"><thead><tr className="border-y border-slate-100 bg-violet-50/50 text-[10px] uppercase tracking-wide text-slate-500"><th className="px-3 py-3 font-semibold">Host</th><th className="px-3 py-3 font-semibold">Source</th><th className="px-3 py-3 font-semibold">Basis</th><th className="px-3 py-3 text-right font-semibold">Coins spent</th><th className="px-3 py-3 text-right font-semibold">Reward coins</th><th className="px-3 py-3 text-right font-semibold">Host earning</th><th className="px-3 py-3 text-right font-semibold">Held</th><th className="px-3 py-3 font-semibold">State</th></tr></thead><tbody className="divide-y divide-slate-100">
                {affected.holds.map((hold) => <tr key={hold.id}><td className="px-3 py-3">{can.viewUsers ? <Link href={`/admin/users/${hold.hostUserId}`} className="font-semibold text-violet-700 underline">User #{hold.hostUserId}</Link> : `User #${hold.hostUserId}`}</td><td className="px-3 py-3">{hold.source}<p className="mt-0.5 text-[10px] text-slate-400">{when(hold.spentAt)}</p></td><td className="px-3 py-3">{holdBasisLabels[hold.basis] ?? hold.basis}</td><td className="px-3 py-3 text-right tabular-nums">{count(hold.coinsSpent)}</td><td className="px-3 py-3 text-right tabular-nums">{count(hold.rewardCoins)}</td><td className="px-3 py-3 text-right tabular-nums">{rupees(hold.earningPaise)}</td><td className="px-3 py-3 text-right font-semibold tabular-nums">{rupees(hold.heldPaise)}</td><td className="px-3 py-3">{hold.status === 'active' ? <span className="font-semibold text-amber-700">Held</span> : <span className="text-slate-500">Released{hold.releaseReason ? `: ${holdReleaseLabels[hold.releaseReason] ?? hold.releaseReason}` : ''}</span>}</td></tr>)}
            </tbody></table></div>
        </AdminDetailSection>}

        <AdminDetailSection title="Fraud signals" description="Flag codes only. Raw device, network and payment details are never stored or shown.">
            {referral.riskLevel === 'none' ? <p className="text-sm text-slate-500">No signals found.</p> : <div><p className="text-sm font-semibold capitalize text-slate-700">{referral.riskLevel} risk{referral.suspicious ? ' · suspicious' : ''}</p><ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-slate-600">{referral.riskFlags.map((flag) => <li key={flag}>{riskFlagLabels[flag] ?? flag} <span className="font-mono text-[10px] text-slate-400">{flag}</span></li>)}</ul></div>}
        </AdminDetailSection>

        <AdminDetailSection title="Timeline" description="Everything that happened to this referral, newest first.">
            <div className="divide-y divide-slate-100">{events.map((event) => {
                const detail = eventDetail(event);

                return <article key={event.id} className="py-4 first:pt-0 last:pb-0"><div className="flex flex-wrap items-center justify-between gap-2"><p className="text-sm font-semibold text-slate-700">{eventLabels[event.type] ?? event.type.replace(/_/g, ' ')}</p><time className="text-xs text-slate-400">{when(event.createdAt)}</time></div>{event.actor && <p className="mt-1 text-xs text-slate-500">{event.actor}</p>}{detail && <p className="mt-1 text-xs text-slate-500">{detail}</p>}{event.note && <p className="mt-2 whitespace-pre-wrap text-sm leading-6 text-slate-600">{event.note}</p>}</article>;
            })}{!events.length && <p className="text-sm text-slate-400">No events yet.</p>}</div>
        </AdminDetailSection>
    </AdminDetailPage>
        {action && <ActionDialog key={action.key} action={action} processing={processing} error={error} onConfirm={confirm} onCancel={() => { setAction(null); setError(undefined); }} />}
    </AdminLayout>;
}
