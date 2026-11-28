import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminLayout from '@/components/admin/AdminLayout';
import { AdminDetailPage } from '@/components/admin/AdminDetailPage';
import { useContactRequestUpdates } from '@/components/admin/useContactRequestUpdates';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Check, CheckCheck } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';

type Message = { id: number; fromTeam: boolean; adminName: string | null; body: string; createdAt: string | null; readAt: string | null };
type HostPlan = { id: number | null; name: string | null; isPaidHost: boolean; selectedAt: string | null; nextChangeAt: string | null; intervalDays: number; options: { id: number; name: string }[] };
type Props = {
    request: {
        id: number; reference: string | null; subject: string; topic: string | null; status: string; createdAt: string | null; resolvedAt: string | null;
        member: { id: number; name: string; role: string | null; city: string | null; status: string; hostPlan: HostPlan | null } | null;
        messages: Message[];
    };
    can: { viewMember: boolean; manageHostPlan: boolean };
};

const when = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const inputClass = 'w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100';

export default function ContactRequestShow({ request, can }: Props) {
    const replyForm = useForm({ body: '' });
    const member = request.member;
    const plan = member?.hostPlan ?? null;
    const defaultReason = `Requested in contact request #${request.id}`;
    const planForm = useForm({ plan_id: '', reason: defaultReason });
    const resetForm = useForm({ reason: defaultReason });
    const [confirming, setConfirming] = useState<'plan' | 'reset' | null>(null);
    const listRef = useRef<HTMLOListElement>(null);
    const lastId = request.messages.at(-1)?.id;
    useEffect(() => { listRef.current?.scrollTo({ top: listRef.current.scrollHeight }); }, [lastId]);
    // Member messages (and their "Seen") appear while the request is open.
    useContactRequestUpdates((requestId) => {
        if ((requestId === null || requestId === request.id) && !replyForm.processing) router.reload({ only: ['request', 'navigationCounts', 'flash'] });
    });

    const send = (event: FormEvent) => {
        event.preventDefault();
        if (!replyForm.data.body.trim()) { replyForm.setError('body', 'Type a reply first.'); return; }
        replyForm.post(`/admin/contact-requests/${request.id}/messages`, { preserveScroll: true, onSuccess: () => replyForm.reset('body') });
    };
    const setStatus = (status: 'open' | 'resolved') => router.patch(`/admin/contact-requests/${request.id}/status`, { status }, { preserveScroll: true });
    const askPlanChange = (event: FormEvent) => {
        event.preventDefault();
        planForm.clearErrors();
        if (!planForm.data.plan_id) { planForm.setError('plan_id', 'Choose a plan.'); return; }
        if (planForm.data.reason.trim().length < 5) { planForm.setError('reason', 'Give a reason of at least 5 characters.'); return; }
        setConfirming('plan');
    };
    const changePlan = () => planForm.patch(`/admin/users/${member!.id}/host-plan`, { preserveScroll: true, onSuccess: () => { setConfirming(null); planForm.reset('plan_id'); }, onError: () => setConfirming(null) });
    const resetWait = () => resetForm.patch(`/admin/users/${member!.id}/host-plan-wait`, { preserveScroll: true, onFinish: () => setConfirming(null) });
    const chosenPlan = plan?.options.find((option) => String(option.id) === planForm.data.plan_id);

    return <AdminLayout><Head title={`Contact request · ${request.subject}`} /><AdminDetailPage backHref="/admin/contact-requests" backLabel="Back to Contact Requests" eyebrow={`${request.reference ?? `Contact request #${request.id}`}${request.topic ? ` · ${request.topic}` : ''} · ${when(request.createdAt)}`} title={request.subject} description={member ? `From ${member.name} · ${member.role ?? 'member'}${member.city ? ` · ${member.city}` : ''} · account ${member.status}` : 'From a deleted member'}
        actions={request.status === 'open'
            ? <button type="button" onClick={() => setStatus('resolved')} className="h-10 rounded-xl border border-slate-200 bg-white px-4 text-sm font-semibold text-slate-700 hover:bg-slate-50">Mark resolved</button>
            : <button type="button" onClick={() => setStatus('open')} className="h-10 rounded-xl border border-slate-200 bg-white px-4 text-sm font-semibold text-slate-700 hover:bg-slate-50">Reopen</button>}>
        <div className="grid gap-5 lg:grid-cols-[minmax(0,1.4fr)_minmax(280px,.6fr)]">
            <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Conversation</h2><p className="admin-detail-section__description">{request.status === 'resolved' ? `Resolved ${when(request.resolvedAt)}. A new message from the member reopens it.` : 'The member sees your replies as “LUVZY Support”.'}</p></div></div><div className="admin-detail-section__body">
                <ol ref={listRef} aria-label="Messages" className="max-h-[520px] space-y-3 overflow-y-auto pr-1">
                    {request.messages.map((message) => <li key={message.id} className={`flex ${message.fromTeam ? 'justify-end' : 'justify-start'}`}>
                        <div className={`max-w-[80%] rounded-2xl px-4 py-2.5 text-sm ${message.fromTeam ? 'bg-[#6c4dff] text-white' : 'bg-slate-100 text-slate-800'}`}>
                            <p className="whitespace-pre-wrap break-words">{message.body}</p>
                            <p className={`mt-1 flex items-center gap-1 text-[10px] ${message.fromTeam ? 'text-violet-100' : 'text-slate-400'}`}>{message.fromTeam ? `${message.adminName} · ` : ''}{when(message.createdAt)}{message.fromTeam && (message.readAt ? <CheckCheck aria-label="Seen by member" className="size-3.5" /> : <Check aria-label="Sent" className="size-3.5" />)}</p>
                        </div>
                    </li>)}
                    {request.messages.length === 0 && <li className="py-8 text-center text-sm text-slate-400">No messages yet.</li>}
                </ol>
                <form noValidate onSubmit={send} className="mt-4 space-y-2 border-t border-slate-100 pt-4">
                    <label htmlFor="contact-reply" className="block text-xs font-semibold text-slate-600">Reply</label>
                    <textarea id="contact-reply" rows={3} maxLength={2000} value={replyForm.data.body} onChange={(event) => { replyForm.setData('body', event.target.value); replyForm.clearErrors('body'); }} onKeyDown={(event) => { if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) send(event); }} aria-invalid={Boolean(replyForm.errors.body)} aria-describedby={replyForm.errors.body ? 'contact-reply-error' : undefined} placeholder="Write a reply to the member" className={`resize-y ${inputClass}`} />
                    {replyForm.errors.body && <p id="contact-reply-error" role="alert" className="text-xs text-rose-700">{replyForm.errors.body}</p>}
                    <div className="flex items-center justify-between gap-3"><small className="text-xs text-slate-400">Ctrl/⌘ + Enter to send. Never ask members for OTPs or passwords.</small><button disabled={replyForm.processing} className="h-10 rounded-xl bg-[#6c4dff] px-5 text-sm font-semibold text-white hover:bg-[#5438e5] disabled:opacity-50">{replyForm.processing ? 'Sending…' : 'Send reply'}</button></div>
                </form>
            </div></section>
            <div className="space-y-5">
                <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">User</h2></div></div><div className="admin-detail-section__body space-y-2 text-sm text-slate-700">
                    {member ? <>
                        <p><span className="block text-[10px] font-bold uppercase tracking-wider text-slate-400">Name</span>{can.viewMember ? <Link href={`/admin/users/${member.id}`} className="font-semibold text-violet-700 underline-offset-4 hover:underline">{member.name}</Link> : member.name}</p>
                        <p className="text-xs capitalize text-slate-500">{member.role ?? 'member'} · #{member.id} · account {member.status}</p>
                    </> : <p className="text-slate-400">This member's account was deleted.</p>}
                </div></section>
                {member && plan && <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Host plan</h2><p className="admin-detail-section__description">Members pay her at this plan's rates.</p></div></div><div className="admin-detail-section__body space-y-4 text-sm text-slate-700">
                    <div className="rounded-xl border border-slate-100 bg-slate-50/70 p-3">
                        <p className="font-semibold">{plan.name ?? 'No plan'}</p>
                        <p className="mt-1 text-xs text-slate-500">{plan.selectedAt ? `Changed ${when(plan.selectedAt)}` : 'Default plan from sign-up'}</p>
                        <p className="mt-1 text-xs text-slate-500">{plan.nextChangeAt ? `Plan-change wait: she can switch herself on ${when(plan.nextChangeAt)}.` : 'No wait: she can switch plans herself now.'}</p>
                        {!plan.isPaidHost && <p className="mt-1 text-xs text-amber-700">Earning is switched off for her account.</p>}
                    </div>
                    {can.manageHostPlan ? <>
                        <form noValidate onSubmit={askPlanChange} className="space-y-3">
                            <div><label htmlFor="host-plan" className="mb-1.5 block text-xs font-semibold text-slate-600">Change her plan to</label>
                                <select id="host-plan" value={planForm.data.plan_id} onChange={(event) => { planForm.setData('plan_id', event.target.value); planForm.clearErrors('plan_id'); }} aria-invalid={Boolean(planForm.errors.plan_id)} aria-describedby={planForm.errors.plan_id ? 'host-plan-error' : undefined} className={`h-11 bg-white ${inputClass}`}>
                                    <option value="">Choose a plan</option>
                                    {plan.options.filter((option) => option.id !== plan.id).map((option) => <option key={option.id} value={option.id}>{option.name}</option>)}
                                </select>
                                {planForm.errors.plan_id && <p id="host-plan-error" role="alert" className="mt-1.5 text-xs text-rose-700">{planForm.errors.plan_id}</p>}</div>
                            <div><label htmlFor="host-plan-reason" className="mb-1.5 block text-xs font-semibold text-slate-600">Reason (audit log)</label>
                                <input id="host-plan-reason" maxLength={500} value={planForm.data.reason} onChange={(event) => { planForm.setData('reason', event.target.value); planForm.clearErrors('reason'); }} aria-invalid={Boolean(planForm.errors.reason)} className={`h-11 ${inputClass}`} />
                                {planForm.errors.reason && <p role="alert" className="mt-1.5 text-xs text-rose-700">{planForm.errors.reason}</p>}</div>
                            <button disabled={planForm.processing || !plan.isPaidHost} className="h-10 w-full rounded-xl bg-[#6c4dff] text-sm font-semibold text-white hover:bg-[#5438e5] disabled:opacity-50">Change plan</button>
                            <p className="text-xs text-slate-400">A change starts a new {plan.intervalDays}-day wait; reset it below if she should be able to switch again sooner.</p>
                        </form>
                        <div className="border-t border-slate-100 pt-4">
                            <p className="text-xs font-semibold text-slate-600">Plan-change restriction</p>
                            {resetForm.errors.reason && <p role="alert" className="mt-1.5 text-xs text-rose-700">{resetForm.errors.reason}</p>}
                            <button type="button" disabled={!plan.nextChangeAt || resetForm.processing} onClick={() => setConfirming('reset')} className="mt-2 h-10 w-full rounded-xl border border-slate-200 bg-white text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">Reset plan-change wait</button>
                            {!plan.nextChangeAt && <p className="mt-1.5 text-xs text-slate-400">There is no wait to reset.</p>}
                        </div>
                    </> : <p className="text-xs text-slate-400">Changing a member's plan needs the “Update users” permission.</p>}
                </div></section>}
            </div>
        </div>
        {confirming === 'plan' && member && <AdminConfirmDialog title={`Change ${member.name}'s plan to ${chosenPlan?.name ?? 'this plan'}?`} description={<p>Members will pay her at the {chosenPlan?.name} rates from now on. She is notified, and a new {plan?.intervalDays}-day plan-change wait starts.</p>} confirmLabel="Change plan" tone="primary" processing={planForm.processing} onConfirm={changePlan} onCancel={() => setConfirming(null)} />}
        {confirming === 'reset' && member && <AdminConfirmDialog title={`Reset ${member.name}'s plan-change wait?`} description={<p>She can switch plans herself right away. Her next own change starts a new wait. She is notified.</p>} confirmLabel="Reset wait" tone="warning" processing={resetForm.processing} onConfirm={resetWait} onCancel={() => setConfirming(null)} />}
    </AdminDetailPage></AdminLayout>;
}
