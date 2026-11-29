import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminLayout from '@/components/admin/AdminLayout';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Coins, ReceiptText, Sparkles } from 'lucide-react';
import { useState } from 'react';

type Props = {
    booking: { id: number; reference: string; userId: number | null; user: string; gender: string; dates: string[]; dateStatuses: { date: string; status: string }[]; placementStatus: string; days: number; package: string; coins: number; status: string; paymentStatus: string; complimentary: boolean; createdAt: string | null; cancellationReason: string | null };
    profile: { id: number; name: string; status: string; gender: string | null } | null;
    pricingSnapshot: Record<string, unknown>;
    ledger: { direction: string; units: number; balanceAfter: number; referenceType: string; createdAt: string }[];
    history: { event: string; reason: string | null; details: Record<string, unknown>; createdAt: string }[];
    can: { viewUsers: boolean; cancel: boolean; refund: boolean };
};

export default function SpotlightBookingShow({ booking, profile, pricingSnapshot, ledger, history, can }: Props) {
    // The reason is still collected by the prompt; nothing is sent until the administrator confirms the dialog that follows.
    const [pendingReason, setPendingReason] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [confirmError, setConfirmError] = useState<string | undefined>();
    const cancel = () => {
        const reason = window.prompt('Cancellation reason (at least 10 characters):');
        if (!reason || reason.trim().length < 10) return;
        setConfirmError(undefined);
        setPendingReason(reason);
    };
    const sendCancel = (reason: string) => {
        setBusy(true);
        router.patch(`/admin/spotlight/bookings/${booking.id}/cancel`, { reason }, {
            preserveScroll: true,
            onSuccess: () => setPendingReason(null),
            onError: (errors) => setConfirmError(Object.values(errors)[0] ?? 'The booking could not be cancelled.'),
            onFinish: () => setBusy(false),
        });
    };
    return <AdminLayout><Head title={`Spotlight ${booking.reference}`} /><main className="mx-auto max-w-5xl space-y-5">
        <Link href="/admin/spotlight?tab=bookings" className="inline-flex items-center gap-2 text-sm font-semibold text-violet-700"><ArrowLeft className="size-4" /> Back to bookings</Link>
        <header className="flex flex-wrap items-start justify-between gap-4 rounded-2xl border border-violet-100 bg-white p-5"><div><p className="text-xs font-semibold uppercase tracking-widest text-violet-700">Booking detail</p><h1 className="mt-1 text-2xl font-bold text-[#24134b]">{booking.reference}</h1><p className="mt-1 text-sm capitalize text-slate-500">{booking.placementStatus} · {booking.complimentary ? 'complimentary' : booking.paymentStatus}</p></div>{booking.status === 'confirmed' && can.cancel && can.refund && <button type="button" onClick={cancel} className="rounded-xl border border-rose-200 px-4 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50">{booking.complimentary ? 'Cancel' : 'Cancel & refund'}</button>}</header>
        <section className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">{[['Member', booking.user], ['Gender category', booking.gender], ['Days / package', `${booking.days} · ${booking.package}`], booking.complimentary ? ['Coins', 'Chosen by admin · no coins charged'] : ['Coins charged', booking.coins.toLocaleString()]].map(([label, value]) => <article key={label} className="rounded-xl border border-violet-100 bg-white p-4"><p className="text-xs text-slate-500">{label}</p><p className="mt-1 font-semibold capitalize text-[#29183c]">{value}</p></article>)}</section>
        <section className="grid gap-4 lg:grid-cols-2"><article className="rounded-2xl border border-violet-100 bg-white p-5"><h2 className="flex items-center gap-2 font-semibold text-[#24134b]"><Sparkles className="size-4 text-violet-700" /> Placement</h2><ul className="mt-4 space-y-2 text-sm text-slate-600">{booking.dateStatuses.map(({ date, status }) => <li key={date} className="flex justify-between border-b border-slate-100 py-2"><span>{date}</span><span className="capitalize">{status}</span></li>)}</ul>{profile && <p className="mt-4 text-sm">Member status: <strong className="capitalize">{profile.status}</strong> {can.viewUsers && <Link className="ml-2 text-violet-700 underline" href={`/admin/users/${profile.id}`}>Open user</Link>}</p>}{booking.cancellationReason && <p className="mt-4 rounded-lg bg-rose-50 p-3 text-sm text-rose-800">Cancellation: {booking.cancellationReason}</p>}</article>
            <article className="rounded-2xl border border-violet-100 bg-white p-5"><h2 className="flex items-center gap-2 font-semibold text-[#24134b]"><Coins className="size-4 text-violet-700" /> Price snapshot</h2><pre className="mt-4 overflow-x-auto rounded-lg bg-slate-50 p-3 text-xs text-slate-600">{JSON.stringify(pricingSnapshot, null, 2)}</pre><h3 className="mt-5 flex items-center gap-2 text-sm font-semibold text-[#24134b]"><ReceiptText className="size-4" /> Wallet ledger</h3><div className="mt-2 space-y-2">{ledger.map((entry, index) => <p key={`${entry.referenceType}-${index}`} className="flex flex-wrap justify-between gap-2 rounded-lg border border-slate-100 p-3 text-xs"><span className="capitalize">{entry.direction} · {entry.referenceType}</span><strong>{entry.units.toLocaleString()} coins · balance {entry.balanceAfter.toLocaleString()}</strong></p>)}{ledger.length === 0 && <p className="text-sm text-slate-500">No ledger entries found.</p>}</div></article></section>
        <section className="rounded-2xl border border-violet-100 bg-white p-5"><h2 className="font-semibold text-[#24134b]">Admin history</h2><div className="mt-3 divide-y">{history.map((item, index) => <article key={`${item.event}-${index}`} className="py-3"><div className="flex flex-wrap justify-between gap-2 text-sm"><strong className="capitalize">{item.event.replaceAll('_', ' ')}</strong><time className="text-xs text-slate-500">{new Date(item.createdAt).toLocaleString()}</time></div><p className="mt-1 text-sm text-slate-600">{item.reason || 'No reason recorded.'}</p></article>)}{history.length === 0 && <p className="py-5 text-sm text-slate-500">No admin changes recorded for this booking.</p>}</div></section>
        {pendingReason !== null && <AdminConfirmDialog
            title={`Cancel Spotlight booking ${booking.reference}?`}
            description={<><p>{booking.complimentary ? 'This booking was chosen by admin and charged no coins, so nothing is refunded. The' : `The member is refunded ${booking.coins.toLocaleString()} coins and the`} dates ({booking.dates.join(', ')}) are freed. This cannot be undone.</p><p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Reason:</strong> {pendingReason.trim()}</p></>}
            confirmLabel={booking.complimentary ? 'Cancel' : 'Cancel & refund'} tone="danger" processing={busy} error={confirmError} onConfirm={() => sendCancel(pendingReason)} onCancel={() => setPendingReason(null)} />}
    </main></AdminLayout>;
}
