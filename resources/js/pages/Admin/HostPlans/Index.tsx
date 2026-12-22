import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminLayout from '@/components/admin/AdminLayout';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { Head, router, useForm } from '@inertiajs/react';
import { BadgeDollarSign, Check, Pencil, Plus, Search, Trash2, X } from 'lucide-react';
import { useRef, useState, type FormEvent, type SyntheticEvent } from 'react';

type Plan = {
    id: number; name: string; slug: string; description: string | null; chat_message_limit: number;
    chat_coins_per_package: number; audio_coins_per_minute: number; video_coins_per_minute: number;
    commission_percentage: string; minimum_lifetime_withdrawal_minor: number; is_active: boolean; is_default: boolean; sort_order: number;
    hostsCount: number; createdAt: string | null; updatedAt: string | null;
};
type Props = {
    plans: { data: Plan[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number };
    filters: Record<string, string>;
    settings: { minimum_change_interval_days: number; chat_low_message_warning_threshold: number };
    summary: { activePlans: number; assignedHosts: number };
    messagingSummary: { messagesSent: number; allowanceConsumed: number; extensionPurchases: number; extensionCoins: number };
};

const blank = { name: '', slug: '', description: '', chat_message_limit: 20, chat_coins_per_package: 10, audio_coins_per_minute: 20, video_coins_per_minute: 40, commission_percentage: '30.00', minimum_lifetime_withdrawal_rupees: '0', is_active: true, is_default: false, sort_order: 1, confirm_negative_margin: false, reason: '' };
const rupeesLabel = (minor: number) => minor === 0 ? 'None' : `₹${(minor / 100).toLocaleString('en-IN')}`;
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const inputClass = 'mt-1 block h-10 w-full rounded-lg border border-slate-200 px-3 text-sm text-slate-800 outline-none focus:border-violet-400 focus:ring-2 focus:ring-violet-100';

export default function HostPlans({ plans, filters, settings, summary, messagingSummary }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const [editing, setEditing] = useState<number | null>(null);
    const [search, setSearch] = useState(filters.search ?? '');
    const [status, setStatus] = useState(filters.status ?? '');
    const form = useForm({ ...blank });
    const intervalForm = useForm({ minimum_change_interval_days: settings.minimum_change_interval_days, chat_low_message_warning_threshold: settings.chat_low_message_warning_threshold, reason: '' });
    // Every change asks for confirmation first; nothing is sent until the administrator confirms.
    const [confirming, setConfirming] = useState<null | { kind: 'plan' } | { kind: 'interval' } | { kind: 'delete'; plan: Plan }>(null);
    const [deleting, setDeleting] = useState(false);
    // Escape inside the plan confirmation must not also close the plan dialog underneath it.
    const confirmGuard = useRef(false);
    const openConfirm = (next: NonNullable<typeof confirming>) => { confirmGuard.current = true; setConfirming(next); };
    const closeConfirm = () => { setConfirming(null); window.setTimeout(() => { confirmGuard.current = false; }, 0); };
    const keepOpenWhileConfirming = (event: SyntheticEvent) => { if (confirmGuard.current) event.preventDefault(); };
    const refresh = (query: Record<string, string>) => router.get('/admin/host-plans', query, { preserveState: true, preserveScroll: true, replace: true });
    const submitFilters = (event: FormEvent) => { event.preventDefault(); refresh({ search: search.trim(), status, sort: filters.sort ?? 'sort_order', direction: filters.direction ?? 'asc', per_page: filters.per_page ?? '10' }); };
    const create = () => { setEditing(null); form.setData({ ...blank, sort_order: (plans.data.at(-1)?.sort_order ?? 0) + 1 }); form.clearErrors(); dialog.current?.showModal(); };
    const edit = (plan: Plan) => {
        setEditing(plan.id);
        form.setData({ name: plan.name, slug: plan.slug, description: plan.description ?? '', chat_message_limit: plan.chat_message_limit, chat_coins_per_package: plan.chat_coins_per_package, audio_coins_per_minute: plan.audio_coins_per_minute, video_coins_per_minute: plan.video_coins_per_minute, commission_percentage: plan.commission_percentage, minimum_lifetime_withdrawal_rupees: String(plan.minimum_lifetime_withdrawal_minor / 100), is_active: plan.is_active, is_default: plan.is_default, sort_order: plan.sort_order, confirm_negative_margin: false, reason: '' });
        form.clearErrors(); dialog.current?.showModal();
    };
    const submit = (event: FormEvent) => { event.preventDefault(); openConfirm({ kind: 'plan' }); };
    const sendPlan = () => {
        const options = { preserveScroll: true, onSuccess: () => { closeConfirm(); dialog.current?.close(); }, onError: () => closeConfirm() };
        form.transform(({ minimum_lifetime_withdrawal_rupees, ...data }) => ({ ...data, minimum_lifetime_withdrawal_minor: Math.round(Number(minimum_lifetime_withdrawal_rupees || 0) * 100) }));
        if (editing === null) form.post('/admin/host-plans', options);
        else form.patch(`/admin/host-plans/${editing}`, options);
    };
    const submitInterval = (event: FormEvent) => { event.preventDefault(); openConfirm({ kind: 'interval' }); };
    const sendInterval = () => intervalForm.patch('/admin/host-plans/settings', { preserveScroll: true, onSuccess: closeConfirm, onError: closeConfirm });
    const sort = (key: string) => refresh({ ...filters, sort: key, direction: filters.sort === key && filters.direction === 'asc' ? 'desc' : 'asc', page: '1' });
    const remove = (plan: Plan) => openConfirm({ kind: 'delete', plan });
    const sendDelete = (plan: Plan) => router.delete(`/admin/host-plans/${plan.id}`, { preserveScroll: true, onStart: () => setDeleting(true), onSuccess: closeConfirm, onError: closeConfirm, onFinish: () => setDeleting(false) });
    const reasonText = (value: string) => value.trim() ? ` Reason: “${value.trim()}”` : '';

    return <AdminLayout>
        <Head title="Host Plans" />
        <main className="mx-auto max-w-[1500px] space-y-5 px-4 py-6 sm:px-6 lg:px-8">
            <header className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
                <div className="min-w-0 flex-1"><p className="text-xs font-bold uppercase tracking-[.18em] text-violet-600">Host management</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Interaction plans</h1><p className="mt-1 max-w-2xl text-sm text-slate-500">Manage approved chat packages and audio/video rates. Price changes apply to future host selections.</p></div>
                <button type="button" onClick={create} className="inline-flex h-10 shrink-0 items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white hover:bg-violet-700"><Plus aria-hidden="true" className="size-4" />Create plan</button>
            </header>

            <section className="grid gap-3 sm:grid-cols-2"><Metric label="Active plans" value={summary.activePlans} /><Metric label="Paid hosts" value={summary.assignedHosts} /></section>

            <section aria-label="Messaging activity" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <Metric label="Messages" value={messagingSummary.messagesSent} />
                <Metric label="Allowance consumed" value={messagingSummary.allowanceConsumed} />
                <Metric label="Extensions purchased" value={messagingSummary.extensionPurchases} />
                <Metric label="Coins spent on extensions" value={messagingSummary.extensionCoins} />
            </section>

            <form onSubmit={submitInterval} className="grid gap-4 rounded-2xl border border-violet-100 bg-white p-4 shadow-sm lg:grid-cols-[minmax(0,1fr)_7rem_9rem_minmax(14rem,1.2fr)_auto] lg:items-end">
                <div className="min-w-0"><h2 className="text-sm font-bold text-slate-800">Host plan and chat settings</h2><p className="mt-1 text-xs text-slate-500">Set the host plan change interval and low message warning threshold.</p></div>
                <Field label="Change days" error={intervalForm.errors.minimum_change_interval_days}><input type="number" min={0} max={3650} value={intervalForm.data.minimum_change_interval_days} onChange={(event) => intervalForm.setData('minimum_change_interval_days', Number(event.target.value))} className={inputClass} /></Field>
                <Field label="Warn at messages" error={intervalForm.errors.chat_low_message_warning_threshold}><input type="number" min={0} max={1000} value={intervalForm.data.chat_low_message_warning_threshold} onChange={(event) => intervalForm.setData('chat_low_message_warning_threshold', Number(event.target.value))} className={inputClass} /></Field>
                <Field label="Change reason" error={intervalForm.errors.reason}><input required maxLength={1000} value={intervalForm.data.reason} onChange={(event) => intervalForm.setData('reason', event.target.value)} className={inputClass} /></Field>
                <button disabled={intervalForm.processing} className="h-10 w-full whitespace-nowrap rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white transition hover:bg-[#5438e5] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-violet-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 lg:w-auto">{intervalForm.processing ? 'Saving…' : 'Save interval'}</button>
            </form>

            <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <form onSubmit={submitFilters} className="flex flex-col gap-3 border-b border-slate-100 p-4 sm:flex-row">
                    <label className="relative min-w-0 flex-1"><Search className="absolute left-3 top-3 size-4 text-slate-400" /><input aria-label="Search host plans" placeholder="Search name or slug" value={search} onChange={(event) => setSearch(event.target.value)} className="h-10 w-full rounded-lg border border-slate-200 pl-9 pr-3 text-sm" /></label>
                    <select aria-label="Filter by status" value={status} onChange={(event) => { setStatus(event.target.value); refresh({ ...filters, status: event.target.value }); }} className="h-10 w-full rounded-xl border border-slate-200 px-3 text-sm sm:w-auto"><option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option></select>
                    <button className="h-10 shrink-0 whitespace-nowrap rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white transition hover:bg-[#5438e5] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-violet-500 focus-visible:ring-offset-2">Search</button>
                </form>
                {plans.data.length ? <div className="overflow-x-auto"><table className="w-full min-w-[1080px] text-left text-sm">
                    <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr>{[['name','Plan'],['sort_order','Chat package'],['sort_order','Audio / min'],['sort_order','Video / min'],['sort_order','Commission'],['sort_order','Min. withdrawn'],['sort_order','Hosts'],['updated_at','Status']].map(([key,label],index) => <th key={`${label}-${index}`} className="px-4 py-3">{index < 5 || index === 7 ? <button type="button" onClick={() => sort(key)} className="inline-flex min-h-9 items-center rounded-md py-1 font-bold transition-colors hover:text-violet-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">{label}</button> : label}</th>)}<th className="px-4 py-3">Actions</th></tr></thead>
                    <tbody className="divide-y divide-slate-100">{plans.data.map((plan) => <tr key={plan.id} className="align-top hover:bg-violet-50/30">
                        <td className="px-4 py-4"><div className="flex items-center gap-2 font-semibold text-slate-900">{plan.name}{plan.is_default && <span className="rounded-full bg-violet-100 px-2 py-0.5 text-[10px] font-bold text-violet-800">DEFAULT</span>}</div><div className="mt-1 text-xs text-slate-500">{plan.slug}</div><details className="mt-2 text-xs text-violet-700"><summary className="cursor-pointer">Details</summary><p className="mt-1 max-w-xs text-slate-600">{plan.description || 'No description.'}<br />Created {date(plan.createdAt)}<br />Updated {date(plan.updatedAt)}</p></details></td>
                        <td className="px-4 py-4"><strong>{plan.chat_coins_per_package} coins</strong><div className="text-xs text-slate-500">{plan.chat_message_limit} messages</div></td><td className="px-4 py-4">{plan.audio_coins_per_minute} coins</td><td className="px-4 py-4">{plan.video_coins_per_minute} coins</td><td className="px-4 py-4">{plan.commission_percentage}%</td><td className="px-4 py-4">{rupeesLabel(plan.minimum_lifetime_withdrawal_minor)}</td><td className="px-4 py-4">{plan.hostsCount}</td><td className="px-4 py-4"><AdminTableStatus status={plan.is_active ? 'active' : 'inactive'} /></td>
                        <td className="px-4 py-4"><div className="flex items-center gap-1"><button type="button" aria-label={`Edit ${plan.name}`} onClick={() => edit(plan)} className="grid size-9 place-items-center rounded-lg text-violet-700 hover:bg-violet-100"><Pencil className="size-4" /></button>{plan.hostsCount === 0 && !plan.is_default && <button type="button" aria-label={`Delete ${plan.name}`} onClick={() => remove(plan)} className="grid size-9 place-items-center rounded-lg text-rose-700 hover:bg-rose-50"><Trash2 className="size-4" /></button>}</div></td>
                    </tr>)}</tbody>
                </table></div> : <div className="px-6 py-14 text-center"><BadgeDollarSign className="mx-auto size-10 text-violet-300" /><h2 className="mt-3 font-semibold text-slate-800">No host plans found</h2><p className="mt-1 text-sm text-slate-500">Create a plan or change your search filters.</p></div>}
                <AdminTablePagination pagination={plans} />
            </section>
        </main>
        <dialog ref={dialog} aria-labelledby="host-plan-dialog-title" onCancel={keepOpenWhileConfirming} className="admin-dialog w-[min(760px,calc(100%-24px))] max-w-none rounded-2xl p-0 backdrop:bg-slate-950/50">
            <form onSubmit={submit} className="p-5 sm:p-6"><div className="flex items-start justify-between gap-4"><div className="min-w-0"><h2 id="host-plan-dialog-title" className="text-lg font-bold text-slate-900">{editing === null ? 'Create host plan' : 'Edit host plan'}</h2><p className="mt-1 text-sm text-slate-500">Rates and commission are server-managed plan settings.</p></div><button type="button" aria-label="Close" onClick={() => dialog.current?.close()} className="grid size-9 shrink-0 place-items-center rounded-lg text-slate-500 hover:bg-slate-100"><X aria-hidden="true" className="size-4" /></button></div>
                <div className="mt-5 grid gap-4 sm:grid-cols-2">
                    <Field label="Plan name" error={form.errors.name}><input required maxLength={120} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} className={inputClass} /></Field>
                    <Field label="Slug" error={form.errors.slug}><input required maxLength={140} pattern="[a-z0-9]+(?:-[a-z0-9]+)*" value={form.data.slug} onChange={(event) => form.setData('slug', event.target.value)} className={inputClass} /></Field>
                    <Field label="Chat package message count" error={form.errors.chat_message_limit}><input type="number" min={1} max={1000000} value={form.data.chat_message_limit} onChange={(event) => form.setData('chat_message_limit', Number(event.target.value))} className={inputClass} /></Field>
                    <Field label="Chat coins per package" error={form.errors.chat_coins_per_package}><input type="number" min={1} max={1000000000} value={form.data.chat_coins_per_package} onChange={(event) => form.setData('chat_coins_per_package', Number(event.target.value))} className={inputClass} /></Field>
                    <Field label="Audio coins per minute" error={form.errors.audio_coins_per_minute}><input type="number" min={1} max={1000000000} value={form.data.audio_coins_per_minute} onChange={(event) => form.setData('audio_coins_per_minute', Number(event.target.value))} className={inputClass} /></Field>
                    <Field label="Video coins per minute" error={form.errors.video_coins_per_minute}><input type="number" min={1} max={1000000000} value={form.data.video_coins_per_minute} onChange={(event) => form.setData('video_coins_per_minute', Number(event.target.value))} className={inputClass} /></Field>
                    <Field label="Host commission (%)" error={form.errors.commission_percentage}><input type="number" min={0} max={100} step="0.01" value={form.data.commission_percentage} onChange={(event) => form.setData('commission_percentage', event.target.value)} className={inputClass} /></Field>
                    <Field label="Minimum lifetime withdrawals (₹)" error={(form.errors as Record<string, string | undefined>).minimum_lifetime_withdrawal_minor}><input type="number" min={0} step="1" value={form.data.minimum_lifetime_withdrawal_rupees} onChange={(event) => form.setData('minimum_lifetime_withdrawal_rupees', event.target.value)} className={inputClass} /></Field>
                    <Field label="Sort order" error={form.errors.sort_order}><input type="number" min={0} max={1000000} value={form.data.sort_order} onChange={(event) => form.setData('sort_order', Number(event.target.value))} className={inputClass} /></Field>
                    <label className="sm:col-span-2 text-xs font-semibold text-slate-600">Description<textarea maxLength={2000} rows={3} value={form.data.description} onChange={(event) => form.setData('description', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 p-3 text-sm font-normal" />{form.errors.description && <small className="block text-rose-700">{form.errors.description}</small>}</label>
                    <label className="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" checked={form.data.is_active} onChange={(event) => form.setData('is_active', event.target.checked)} className="size-4 accent-violet-600" />Active for future selections</label>
                    <label className="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" checked={form.data.is_default} onChange={(event) => form.setData('is_default', event.target.checked)} className="size-4 accent-violet-600" />Set as default plan</label>
                    {form.errors.confirm_negative_margin && <label className="sm:col-span-2 flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"><input type="checkbox" checked={form.data.confirm_negative_margin} onChange={(event) => form.setData('confirm_negative_margin', event.target.checked)} className="mt-0.5 size-4 accent-violet-600" /><span><b>Confirm negative margin.</b> {form.errors.confirm_negative_margin}</span></label>}
                    <label className="sm:col-span-2 text-xs font-semibold text-slate-600">Change reason (required)<textarea required maxLength={1000} rows={2} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 p-3 text-sm font-normal" />{form.errors.reason && <small className="block text-rose-700">{form.errors.reason}</small>}</label>
                </div>
                {Object.entries(form.errors).filter(([key]) => key !== 'name' && key !== 'slug' && key !== 'description' && key !== 'chat_message_limit' && key !== 'chat_coins_per_package' && key !== 'audio_coins_per_minute' && key !== 'video_coins_per_minute' && key !== 'commission_percentage' && key !== 'minimum_lifetime_withdrawal_minor' && key !== 'sort_order' && key !== 'reason' && key !== 'confirm_negative_margin').map(([key, error]) => <p key={key} role="alert" className="mt-2 text-sm text-rose-700">{error}</p>)}
                <div className="admin-dialog__actions mt-5 border-t border-slate-100 pt-4"><button type="button" onClick={() => dialog.current?.close()} className="h-10 rounded-lg border border-slate-200 px-4 text-sm font-semibold text-slate-600">Cancel</button><button disabled={form.processing} className="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-[#6c4dff] px-4 text-sm font-semibold text-white transition hover:bg-[#5438e5] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-violet-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"><Check aria-hidden="true" className="size-4" />{form.processing ? 'Saving…' : 'Save plan'}</button></div>
            </form>
            {confirming?.kind === 'plan' && <AdminConfirmDialog title={editing === null ? `Create plan “${form.data.name.trim()}”?` : `Update plan “${form.data.name.trim()}”?`} description={`${form.data.commission_percentage}% host commission. Chat: ${form.data.chat_coins_per_package} coins per ${form.data.chat_message_limit} messages. Audio ${form.data.audio_coins_per_minute} and video ${form.data.video_coins_per_minute} coins per minute. ${form.data.is_active ? 'Active' : 'Inactive'} for future selections${form.data.is_default ? ', set as the default plan' : ''}.${reasonText(form.data.reason)}`} confirmLabel={editing === null ? 'Create plan' : 'Update plan'} tone="primary" processing={form.processing} onConfirm={sendPlan} onCancel={closeConfirm} />}
        </dialog>
        {confirming?.kind === 'interval' && <AdminConfirmDialog title="Save host plan and chat settings?" description={`Hosts must wait ${intervalForm.data.minimum_change_interval_days} days between plan changes, and the low message warning shows at ${intervalForm.data.chat_low_message_warning_threshold} messages.${reasonText(intervalForm.data.reason)}`} confirmLabel="Save settings" tone="warning" processing={intervalForm.processing} onConfirm={sendInterval} onCancel={closeConfirm} />}
        {confirming?.kind === 'delete' && <AdminConfirmDialog title={`Delete plan “${confirming.plan.name}”?`} description="This plan has no hosts and is not the default. Deleting it removes it for good and cannot be undone." confirmLabel="Delete plan" tone="danger" processing={deleting} onConfirm={() => sendDelete(confirming.plan)} onCancel={closeConfirm} />}
    </AdminLayout>;
}

function Metric({ label, value }: { label: string; value: number }) { return <div className="rounded-2xl border border-violet-100 bg-white p-4 shadow-sm"><p className="text-xs font-semibold uppercase tracking-wide text-slate-500">{label}</p><p className="mt-2 text-2xl font-bold text-slate-900">{value.toLocaleString('en-IN')}</p></div>; }
function Field({ label, error, children }: { label: string; error?: string; children: React.ReactNode }) { return <label className="text-xs font-semibold text-slate-600">{label}{children}{error && <small className="mt-1 block text-rose-700">{error}</small>}</label>; }
