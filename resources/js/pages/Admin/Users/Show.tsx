import AdminLayout from '@/components/admin/AdminLayout';
import { AdminDetailField, AdminDetailPage, AdminDetailSection } from '@/components/admin/AdminDetailPage';
import UserProfileAvatar from '@/components/admin/UserProfileAvatar';
import { Head, Link, useForm } from '@inertiajs/react';
import { Ban, Check, Clock3, Pencil, ShieldCheck } from 'lucide-react';
import { useRef } from 'react';

type Props = {
    user: {
        id: number; name: string; profileImageUrl: string | null; status: string; createdAt: string | null;
        contact: { email: string } | null;
        profile: { accountType: string | null; city: string | null; occupation: string | null } | null;
        statusHistory: { from: string; to: string; reason: string; actor: string; createdAt: string | null }[];
    };
    filters: Record<string, string>;
    can: { suspend: boolean; edit: boolean };
};

const formatDate = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';

export default function UserShow({ user, filters, can }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const nextStatus = user.status === 'active' ? 'suspended' : 'active';
    const form = useForm({ status: nextStatus, reason: '' });
    const back = new URLSearchParams(filters).toString();
    const submit = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.patch(`/admin/users/${user.id}/status`, { preserveScroll: true, onSuccess: () => { dialog.current?.close(); form.reset('reason'); } });
    };

    return <AdminLayout><Head title={`User ${user.id}`} />
    <AdminDetailPage backHref={`/admin/users${back ? `?${back}` : ''}`} backLabel="Back to users" eyebrow={`User account · #${user.id}`} title={user.name} description={`Registered ${formatDate(user.createdAt)}`} leading={<UserProfileAvatar src={user.profileImageUrl} name={user.name} className="size-14 rounded-2xl" />} actions={<>
        <span className={`rounded-full px-3 py-1.5 text-xs font-semibold capitalize ${user.status === 'active' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'}`}>{user.status}</span>
        {can.edit && <Link href={`/admin/users/${user.id}/edit${back ? `?${back}` : ''}`} className="inline-flex h-10 items-center gap-2 rounded-xl border border-violet-200 px-4 text-sm font-semibold text-violet-800 hover:bg-violet-50"><Pencil className="size-4" />Edit details</Link>}
        {can.suspend && <button type="button" onClick={() => { form.setData({ status: nextStatus, reason: '' }); dialog.current?.showModal(); }} className={`inline-flex h-10 items-center gap-2 rounded-xl px-4 text-sm font-semibold ${nextStatus === 'suspended' ? 'bg-rose-600 text-white hover:bg-rose-700' : 'bg-emerald-600 text-white hover:bg-emerald-700'}`}>{nextStatus === 'suspended' ? <Ban className="size-4" /> : <Check className="size-4" />}{nextStatus === 'suspended' ? 'Suspend user' : 'Reactivate user'}</button>}
    </>}>
        <AdminDetailSection title="Profile overview" description="Account details available to your current admin permissions." icon={<ShieldCheck aria-hidden="true" className="size-4" />}>
            <dl className="admin-detail-fields"><AdminDetailField label="Email">{user.contact?.email ?? 'Restricted'}</AdminDetailField><AdminDetailField label="Account type"><span className="capitalize">{user.profile?.accountType ?? 'Not set or restricted'}</span></AdminDetailField><AdminDetailField label="Location and work">{user.profile ? [user.profile.city, user.profile.occupation].filter(Boolean).join(' · ') || 'Not provided' : 'Restricted'}</AdminDetailField></dl>
            {!user.profile && <p className="mt-4 flex items-center gap-2 rounded-xl border border-slate-100 bg-slate-50 px-3 py-2.5 text-xs text-slate-500"><ShieldCheck className="size-4 shrink-0 text-slate-400" />Profile fields require the `users.profile.view` permission.</p>}
        </AdminDetailSection>
        <AdminDetailSection title="Account status history" description="Administrative status changes and their recorded reasons." icon={<Clock3 aria-hidden="true" className="size-4" />}>
            {user.statusHistory.length ? <ol className="divide-y divide-slate-100">{user.statusHistory.map((entry, index) => <li key={`${entry.createdAt}-${index}`} className="grid gap-2 py-4 first:pt-0 last:pb-0 sm:grid-cols-[1fr_auto] sm:items-start"><div><p className="text-sm font-semibold text-slate-700"><span className="capitalize">{entry.from}</span><span className="mx-2 text-slate-300">→</span><span className="capitalize">{entry.to}</span></p><p className="mt-1 text-sm leading-6 text-slate-600">{entry.reason}</p><p className="mt-1 text-xs text-slate-400">By {entry.actor}</p></div><time className="text-xs text-slate-400">{formatDate(entry.createdAt)}</time></li>)}</ol> : <div className="rounded-xl bg-slate-50 px-4 py-8 text-center text-sm text-slate-400">No status changes recorded.</div>}
        </AdminDetailSection>
    </AdminDetailPage>

    <dialog ref={dialog} aria-labelledby="user-status-dialog-title" onClose={() => form.clearErrors()} className="admin-dialog">
        <form noValidate onSubmit={submit} className="admin-dialog__content"><p className="text-xs font-bold uppercase tracking-wider text-violet-700">Confirm account change</p><h2 id="user-status-dialog-title" aria-describedby={form.errors.status ? 'user-status-error' : undefined} className="mt-2 text-xl font-semibold text-[#24134b]">{nextStatus === 'suspended' ? 'Suspend this user?' : 'Reactivate this user?'}</h2>{form.errors.status && <p id="user-status-error" role="alert" className="text-xs text-rose-700">{form.errors.status}</p>}<p className="mt-2 text-sm leading-6 text-slate-500">A reason is required and will be retained in the administrative history.</p>
            <input type="hidden" name="status" value={form.data.status} /><label htmlFor="reason" className="mb-2 mt-5 block text-sm font-semibold text-slate-700">Reason <span className="text-rose-600">*</span></label><textarea id="reason" minLength={10} maxLength={1000} rows={4} aria-invalid={Boolean(form.errors.reason)} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} className="w-full resize-y rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" placeholder="Describe the operational reason (10–1000 characters)." />{form.errors.reason && <p role="alert" className="text-xs text-rose-700">{form.errors.reason}</p>}
            <div className="admin-dialog__actions mt-5"><button type="button" onClick={() => dialog.current?.close()} className="h-10 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-600">Cancel</button><button type="submit" disabled={form.processing} className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:opacity-60">{form.processing ? 'Saving…' : 'Confirm'}</button></div>
        </form>
    </dialog>
    </AdminLayout>;
}
