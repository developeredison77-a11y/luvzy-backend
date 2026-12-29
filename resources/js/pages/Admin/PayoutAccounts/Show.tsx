import AdminLayout from '@/components/admin/AdminLayout';
import { AdminDetailField, AdminDetailPage, AdminDetailSection } from '@/components/admin/AdminDetailPage';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { Head, Link, useForm } from '@inertiajs/react';
import { Check, X } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';

type Account = { id: number; accountHolderName: string; bankName: string; accountNumber: string; ifscCode: string; status: string; verifiedAt: string | null; verifiedBy: string | null; createdAt: string | null; updatedAt: string | null };
type Host = { id: number; deleted: boolean; name: string | null; accountType: string | null; status: string | null; isVerified: boolean; isPaidHost: boolean; phoneNumber?: string | null };
type HistoryRow = { id: number; action: string; changedFields: string[]; actor: string; reason: string | null; createdAt: string | null };
type Props = { account: Account; host: Host; history: HistoryRow[]; can: { review: boolean; viewHost: boolean } };

const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const words = (value: string) => value.replace(/_/g, ' ');

export default function PayoutAccountShow({ account, host, history, can }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const form = useForm({ reason: '' });
    const verify = account.status !== 'verified';
    const title = (target: string) => target === 'verified' ? 'Verify account' : 'Withdraw verification';
    // What the admin saw when the dialog opened: a refresh after a failed save must not change the decision being sent.
    const [review, setReview] = useState<{ target: 'verified' | 'pending'; updatedAt: string | null }>({ target: 'verified', updatedAt: null });
    const errors = form.errors as Record<string, string>;
    const open = () => { form.reset(); form.clearErrors(); setReview({ target: verify ? 'verified' : 'pending', updatedAt: account.updatedAt }); dialog.current?.showModal(); };
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.transform((data) => ({ reason: data.reason, verification_status: review.target, expected_updated_at: review.updatedAt }));
        form.patch(`/admin/users/${host.id}/payout-account/verification`, { preserveScroll: true, onSuccess: () => { dialog.current?.close(); form.reset(); }, onError: (failed) => { if (failed.expected_updated_at) dialog.current?.close(); } });
    };
    const hostName = host.deleted ? 'Deleted account' : host.name ?? 'Unnamed host';

    return <AdminLayout><Head title={`Bank account ${account.id}`} /><AdminDetailPage backHref="/admin/payout-accounts" backLabel="Back to submissions" eyebrow={`Bank account submission · #${account.id}`} title={hostName} description={`User #${host.id} · Last updated ${date(account.updatedAt)}`} actions={<>
            <AdminTableStatus status={account.status} />
            {can.review && <button type="button" onClick={open} className={`h-10 rounded-xl px-3 text-sm font-semibold ${verify ? 'bg-[#6c4dff] text-white' : 'border border-rose-200 text-rose-700'}`}>{title(verify ? 'verified' : 'pending')}</button>}
        </>}>
        {errors.expected_updated_at && <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm leading-6 text-rose-800">{errors.expected_updated_at}</p>}
        <AdminDetailSection title="Bank details" description="Withdrawals are accepted only to a verified account. Changing bank details resets verification.">
            <dl className="admin-detail-fields">
                <AdminDetailField label="Account holder">{account.accountHolderName}</AdminDetailField>
                <AdminDetailField label="Bank">{account.bankName}</AdminDetailField>
                <AdminDetailField label="Account number"><span className="tabular-nums">{account.accountNumber}</span></AdminDetailField>
                <AdminDetailField label="IFSC"><span className="tabular-nums">{account.ifscCode}</span></AdminDetailField>
                <AdminDetailField label="Status"><span className="capitalize">{account.status}</span></AdminDetailField>
                <AdminDetailField label="Verified at">{date(account.verifiedAt)}</AdminDetailField>
                <AdminDetailField label="Verified by">{account.verifiedBy ?? '—'}</AdminDetailField>
                <AdminDetailField label="First added">{date(account.createdAt)}</AdminDetailField>
            </dl>
        </AdminDetailSection>
        <AdminDetailSection title="Host">
            <dl className="admin-detail-fields">
                <AdminDetailField label="Name">{!host.deleted && can.viewHost ? <Link href={`/admin/users/${host.id}`} className="font-semibold text-violet-700 hover:underline">{hostName}</Link> : hostName}</AdminDetailField>
                <AdminDetailField label="Account type"><span className="capitalize">{host.accountType ?? 'Not set'}</span></AdminDetailField>
                <AdminDetailField label="Account status"><span className="capitalize">{host.status ?? '—'}</span></AdminDetailField>
                <AdminDetailField label="Host verification">{host.isVerified ? 'Verified' : 'Not verified'}</AdminDetailField>
                <AdminDetailField label="Paid host">{host.isPaidHost ? 'Yes' : 'No'}</AdminDetailField>
                {host.phoneNumber !== undefined && <AdminDetailField label="Phone">{host.phoneNumber ?? '—'}</AdminDetailField>}
            </dl>
        </AdminDetailSection>
        <AdminDetailSection title="Review history">
            {history.length ? <div className="divide-y divide-slate-100">{history.map((item) => <div key={item.id} className="py-3 text-sm"><p className="font-semibold capitalize text-slate-700">{words(item.action)}</p><p className="mt-1 text-xs text-slate-400">{item.actor} · {date(item.createdAt)}{item.changedFields.length > 0 && ` · Changed: ${item.changedFields.map(words).join(', ')}`}</p>{item.reason && <p className="mt-1 break-words text-slate-600">{item.reason}</p>}</div>)}</div> : <p className="text-sm text-slate-500">No review history recorded.</p>}
        </AdminDetailSection>
    </AdminDetailPage>
        <dialog ref={dialog} aria-labelledby="payout-account-action-title" className="admin-dialog"><form noValidate onSubmit={submit} className="admin-dialog__content"><div className="flex items-start justify-between gap-3"><h2 id="payout-account-action-title" className="text-xl font-semibold text-[#24134b]">{title(review.target)}</h2><button type="button" aria-label="Close" onClick={() => dialog.current?.close()} className="shrink-0 rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X className="size-4" /></button></div><p className="mt-2 text-xs leading-5 text-slate-500">This decision needs a recent two-factor check and is recorded in the audit history.</p>
            <label className="mt-4 grid gap-1.5 text-xs font-semibold text-slate-600">Reason <span className="font-normal text-rose-600">Required · up to 1000 characters</span><textarea maxLength={1000} rows={3} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} className="w-full min-w-0 resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal" />{errors.reason && <small role="alert" className="text-rose-700">{errors.reason}</small>}</label>
            {['verification_status', 'status'].map((key) => errors[key] && <p key={key} role="alert" className="mt-2 text-xs text-rose-700">{errors[key]}</p>)}
            <div className="admin-dialog__actions mt-5 border-t border-slate-100 pt-4"><button type="button" onClick={() => dialog.current?.close()} className="h-10 rounded-lg border border-slate-200 px-4 text-sm font-semibold text-slate-600">Cancel</button><button aria-busy={form.processing} disabled={form.processing} className="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"><Check className="size-4" />{form.processing ? 'Saving…' : 'Confirm'}</button></div>
        </form></dialog>
    </AdminLayout>;
}
