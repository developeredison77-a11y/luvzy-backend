import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { AdminDetailPage } from '@/components/admin/AdminDetailPage';
import AdminReasonDialog from '@/components/admin/AdminReasonDialog';
import { Head, Link, router } from '@inertiajs/react';
import { PhoneOff } from 'lucide-react';
import { useState } from 'react';

type TimelineItem = { at: string | null; label: string; detail: string | null; tone: string };
type Participant = { id: number; name: string | null; phone: string | null; status: string } | null;
type LedgerEntry = { id: number; direction: string; units: number; referenceType: string | null; reason: string | null; createdAt: string | null };
type Call = {
    id: number; type: string; mode: string; status: string; isBillable: boolean; rateCoinsPerMinute: number; billedMinutes: number; coinsCharged: number;
    hostEarningsPaise: number; durationSeconds: number | null; endReason: string | null; createdAt: string | null; channel: string;
    commissionPercentage: string | null; coinValueInr: string | null; hostPlan: string | null; endedBy: string | null;
    ringExpiresAt: string | null; answeredAt: string | null; endedAt: string | null; fundedUntil: string | null;
    rating: { stars: number | null; comment: string | null; skipped: boolean; raterId: number | null; raterName: string | null; ratedId: number | null; ratedName: string | null; createdAt: string | null } | null;
};
type Props = {
    call: Call; participants: { caller: Participant; callee: Participant }; timeline: TimelineItem[]; ledger: LedgerEntry[] | null;
    filters: Record<string, string>; can: { viewUser: boolean; endCall: boolean };
};

const number = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const amount = (minor: number) => new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' }).format(minor / 100);
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const duration = (seconds: number | null) => seconds === null ? '—' : `${Math.floor(seconds / 60)}m ${String(seconds % 60).padStart(2, '0')}s`;
const toneClass: Record<string, string> = { success: 'text-emerald-700', danger: 'text-rose-700', warning: 'text-amber-700', neutral: 'text-slate-700' };

export default function CallShow({ call, participants, timeline, ledger, filters, can }: Props) {
    const back = new URLSearchParams(filters).toString();
    const [ending, setEnding] = useState(false);
    const [endError, setEndError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const active = call.status === 'ringing' || call.status === 'ongoing';
    const endCall = (reason: string) => {
        setBusy(true);
        setEndError(undefined);
        router.post(`/admin/calls/${call.id}/end`, { reason }, {
            preserveScroll: true,
            onSuccess: () => setEnding(false),
            onError: (errors) => setEndError(errors.call ?? errors.reason ?? 'The call could not be ended.'),
            onFinish: () => setBusy(false),
        });
    };
    const person = (participant: Participant) => participant ? (can.viewUser ? <Link href={`/admin/users/${participant.id}`} className="font-semibold text-violet-700 underline">{participant.name}</Link> : participant.name) : 'Account removed';

    return <AdminLayout><Head title={`Call ${call.id}`} /><AdminDetailPage backHref={`/admin/calls${back ? `?${back}` : ''}`} backLabel="Back to calls" eyebrow={`Call session · #${call.id}`} title={`${call.type === 'video' ? 'Video' : 'Audio'} call · ${call.mode}`} description={`Created ${date(call.createdAt)}`} actions={<div className="flex items-center gap-3"><AdminTableStatus status={call.status} />{can.endCall && active && <button type="button" onClick={() => { setEndError(undefined); setEnding(true); }} className="inline-flex h-10 items-center gap-2 rounded-xl bg-rose-600 px-4 text-sm font-semibold text-white hover:bg-rose-700"><PhoneOff aria-hidden="true" className="size-4" />End call</button>}</div>}>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Participants</h2><p className="admin-detail-section__description">Phone numbers are masked.</p></div></div><div className="admin-detail-section__body"><dl className="admin-detail-fields">
            <div className="admin-detail-field"><dt>Caller</dt><dd>{person(participants.caller)}</dd></div>
            <div className="admin-detail-field"><dt>Caller phone</dt><dd className="font-mono">{participants.caller?.phone ?? '—'}</dd></div>
            <div className="admin-detail-field"><dt>Caller status</dt><dd className="capitalize">{participants.caller?.status ?? '—'}</dd></div>
            <div className="admin-detail-field"><dt>Host</dt><dd>{person(participants.callee)}</dd></div>
            <div className="admin-detail-field"><dt>Host phone</dt><dd className="font-mono">{participants.callee?.phone ?? '—'}</dd></div>
            <div className="admin-detail-field"><dt>Host status</dt><dd className="capitalize">{participants.callee?.status ?? '—'}</dd></div>
        </dl></div></section>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Billing</h2><p className="admin-detail-section__description">Rate, commission and coin value are snapshots from when the call started.</p></div><div className="text-right"><p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Coins charged</p><p className="mt-1 text-xl font-semibold tabular-nums text-[#24134b]">{number(call.coinsCharged)}</p></div></div><div className="admin-detail-section__body"><dl className="admin-detail-fields">
            <div className="admin-detail-field"><dt>Billable</dt><dd>{call.isBillable ? 'Yes' : 'No · free call'}</dd></div>
            <div className="admin-detail-field"><dt>Rate</dt><dd>{call.isBillable ? `${number(call.rateCoinsPerMinute)} coins / minute` : '—'}</dd></div>
            <div className="admin-detail-field"><dt>Billed minutes</dt><dd>{number(call.billedMinutes)}</dd></div>
            <div className="admin-detail-field"><dt>Host earnings</dt><dd>{amount(call.hostEarningsPaise)}</dd></div>
            <div className="admin-detail-field"><dt>Host commission</dt><dd>{call.commissionPercentage ? `${call.commissionPercentage}%` : '—'}</dd></div>
            <div className="admin-detail-field"><dt>Coin value</dt><dd>{call.coinValueInr ? `INR ${call.coinValueInr} per coin` : '—'}</dd></div>
            <div className="admin-detail-field"><dt>Host plan</dt><dd>{call.hostPlan ?? '—'}</dd></div>
            <div className="admin-detail-field"><dt>Talk time</dt><dd>{duration(call.durationSeconds)}</dd></div>
            <div className="admin-detail-field"><dt>End reason</dt><dd className="capitalize">{call.endReason ? call.endReason.replace(/_/g, ' ') : '—'}{call.endedBy ? ` · by ${call.endedBy}` : ''}</dd></div>
        </dl></div></section>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Rating</h2><p className="admin-detail-section__description">The caller rates the host after a completed call. Ratings are read-only here.</p></div></div><div className="admin-detail-section__body">{call.rating ? <dl className="admin-detail-fields">
            <div className="admin-detail-field"><dt>Stars</dt><dd>{call.rating.skipped ? 'Skipped (no rating given)' : <span aria-label={`${call.rating.stars} out of 5 stars`} className="font-semibold text-amber-600">{'★'.repeat(call.rating.stars ?? 0)}<span className="text-slate-300">{'★'.repeat(5 - (call.rating.stars ?? 0))}</span> <span className="text-slate-700">{call.rating.stars} / 5</span></span>}</dd></div>
            <div className="admin-detail-field"><dt>Rated by</dt><dd>{call.rating.raterId ? (can.viewUser ? <Link href={`/admin/users/${call.rating.raterId}`} className="font-semibold text-violet-700 underline">{call.rating.raterName}</Link> : call.rating.raterName) : 'Account removed'}</dd></div>
            <div className="admin-detail-field"><dt>Host rated</dt><dd>{call.rating.ratedId ? (can.viewUser ? <Link href={`/admin/users/${call.rating.ratedId}`} className="font-semibold text-violet-700 underline">{call.rating.ratedName}</Link> : call.rating.ratedName) : 'Account removed'}</dd></div>
            <div className="admin-detail-field"><dt>Comment</dt><dd className="whitespace-pre-wrap break-words">{call.rating.comment ?? '—'}</dd></div>
            <div className="admin-detail-field"><dt>Rated at</dt><dd>{date(call.rating.createdAt)}</dd></div>
        </dl> : <p className="text-sm text-slate-500">This call has not been rated.</p>}</div></section>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Call timeline</h2></div></div><div className="admin-detail-section__body"><div className="divide-y divide-slate-100">{timeline.map((item, index) => <article key={`${item.at}-${index}`} className="py-4 first:pt-0 last:pb-0"><div className="flex flex-wrap items-center justify-between gap-2"><p className={`text-sm font-semibold capitalize ${toneClass[item.tone] ?? toneClass.neutral}`}>{item.label}</p><time className="text-xs text-slate-400">{date(item.at)}</time></div>{item.detail && <p className="mt-1 text-xs leading-5 text-slate-500">{item.detail}</p>}</article>)}</div></div></section>
        {ledger && <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Billing ledger entries</h2><p className="admin-detail-section__description">Caller debits and host earning credits posted for this call.</p></div></div><div className="admin-detail-section__body"><div className="overflow-x-auto"><table className="w-full min-w-[520px] text-left text-xs"><thead><tr className="border-y border-slate-100 bg-violet-50/50 text-[10px] uppercase tracking-wide text-slate-500"><th className="px-3 py-3 font-semibold">Entry</th><th className="px-3 py-3 font-semibold">Direction</th><th className="px-3 py-3 text-right font-semibold">Units</th><th className="px-3 py-3 font-semibold">Type</th><th className="px-3 py-3 font-semibold">Posted</th></tr></thead><tbody>{ledger.map((entry) => <tr key={entry.id} className="border-b border-slate-100 last:border-0"><td className="px-3 py-3 font-semibold text-slate-700">#{entry.id}</td><td className="px-3 py-3"><AdminTableStatus status={entry.direction} /></td><td className="px-3 py-3 text-right tabular-nums text-slate-700">{number(entry.units)}</td><td className="px-3 py-3 text-slate-500">{entry.referenceType ?? '—'}</td><td className="px-3 py-3 text-slate-500">{date(entry.createdAt)}</td></tr>)}{!ledger.length && <tr><td colSpan={5} className="px-3 py-5 text-center text-slate-400">No billing entries for this call.</td></tr>}</tbody></table></div></div></section>}
    </AdminDetailPage>{ending && <AdminReasonDialog title={`End call #${call.id}?`} description={call.status === 'ongoing' ? 'Both members are disconnected now. The caller pays for the minutes already started and the host earns them, as after a normal hang-up.' : 'The ringing call is closed and nobody is billed.'} confirmLabel="End call" processing={busy} error={endError} onConfirm={endCall} onCancel={() => setEnding(false)} />}</AdminLayout>;
}
