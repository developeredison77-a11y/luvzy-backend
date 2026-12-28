import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import { AdminDetailField, AdminDetailPage, AdminDetailSection } from '@/components/admin/AdminDetailPage';
import AdminLayout from '@/components/admin/AdminLayout';
import { categoryLabel } from '@/components/admin/reportCategories';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState, type FormEvent, type ReactNode } from 'react';

type Report = {
    id: number; category: string; source: string | null; status: string; priority: string; createdAt: string | null;
    reporterId: number | null; reporterName: string | null; reportedUserId: number | null; reportedUserName: string | null;
    description: string | null; contentSnapshot: string | null; callId: number | null; storyId: number | null; commentId: number | null;
    escalationStatus: string | null; escalatedAt: string | null; escalatedBy: string | null; authorityReportedAt: string | null; authorityReference: string | null; legalHold: boolean;
    messages: { id: number; conversationId: number; senderId: number; senderName: string | null; body: string; sentAt: string | null }[];
    history: { from: string; to: string; reason: string; actor: string; createdAt: string | null }[];
};
type Props = { report: Report; can: { viewUsers: boolean; viewStories: boolean; viewCalls: boolean } };

const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const pretty = (value: string | null) => value ? value.replace(/_/g, ' ') : '—';
const transitions: Record<string, string[]> = { open: ['under_review', 'resolved', 'dismissed'], under_review: ['open', 'resolved', 'dismissed'], resolved: ['under_review'], dismissed: ['under_review'] };
const inputClass = 'w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm';
const buttonClass = 'h-11 w-full rounded-xl bg-[#6c4dff] text-sm font-semibold text-white hover:bg-[#5438e5] disabled:opacity-50';

const Problem = ({ message }: { message?: string }) => message ? <p role="alert" className="text-xs text-rose-700">{message}</p> : null;
const Evidence = ({ children }: { children: ReactNode }) => <p className="whitespace-pre-wrap break-words rounded-xl bg-slate-50 px-3 py-2 text-sm leading-6 text-slate-700">{children}</p>;

export default function ChildSafetyReportShow({ report, can }: Props) {
    const base = `/admin/child-safety-reports/${report.id}`;
    const status = useForm({ status: transitions[report.status]?.[0] ?? 'under_review', reason: '' });
    const escalation = useForm({ escalation_status: report.escalationStatus ?? 'escalated', authority_reference: '' });
    const [holding, setHolding] = useState(false);
    const [confirmingHold, setConfirmingHold] = useState(false);
    const [holdError, setHoldError] = useState<string>();
    const user = (id: number | null, name: string | null) => id === null ? 'Account unavailable' : can.viewUsers ? <Link href={`/admin/users/${id}`} className="text-violet-700 hover:underline">{name ?? `User #${id}`}</Link> : name ?? `User #${id}`;
    const saveStatus = (event: FormEvent) => { event.preventDefault(); status.patch(`${base}/status`, { preserveScroll: true, onSuccess: () => status.reset('reason') }); };
    const saveEscalation = (event: FormEvent) => { event.preventDefault(); escalation.patch(`${base}/escalation`, { preserveScroll: true, onSuccess: () => escalation.reset('authority_reference') }); };
    const toggleHold = () => router.patch(`${base}/legal-hold`, { legal_hold: !report.legalHold }, { preserveScroll: true, onStart: () => { setHolding(true); setHoldError(undefined); }, onError: (errors) => setHoldError(errors.legal_hold), onFinish: () => { setHolding(false); setConfirmingHold(false); } });

    return <AdminLayout><Head title={`Child safety report #${report.id}`} /><AdminDetailPage backHref="/admin/child-safety-reports" backLabel="Back to child safety reports" eyebrow={`Restricted · report #${report.id}`} title={categoryLabel(report.category)} description={`Submitted ${date(report.createdAt)}`}>
        <AdminDetailSection title="Report overview" description="Every view of this page is recorded.">
            <dl className="grid gap-4 sm:grid-cols-2">
                <AdminDetailField label="Reported user">{user(report.reportedUserId, report.reportedUserName)}</AdminDetailField>
                <AdminDetailField label="Reporter">{user(report.reporterId, report.reporterName)}</AdminDetailField>
                <AdminDetailField label="Status"><span className="capitalize">{pretty(report.status)}</span></AdminDetailField>
                <AdminDetailField label="Where it was reported"><span className="capitalize">{pretty(report.source)}</span></AdminDetailField>
                {report.callId !== null && <AdminDetailField label="Call">{can.viewCalls ? <Link href={`/admin/calls/${report.callId}`} className="text-violet-700 hover:underline">Call #{report.callId}</Link> : `Call #${report.callId}`}</AdminDetailField>}
                {report.storyId !== null && <AdminDetailField label="Story">{can.viewStories ? <Link href={`/admin/stories/${report.storyId}`} className="text-violet-700 hover:underline">Story #{report.storyId}</Link> : `Story #${report.storyId}`}{report.commentId !== null ? ` · comment #${report.commentId}` : ''}</AdminDetailField>}
            </dl>
        </AdminDetailSection>
        <AdminDetailSection title="Submitted content" description="Do not copy, download or forward this content.">
            <div className="space-y-3">
                <Evidence>{report.description?.trim() || 'No additional details were submitted.'}</Evidence>
                {report.contentSnapshot !== null && <><h3 className="text-xs font-semibold text-slate-600">Reported comment</h3><Evidence>{report.contentSnapshot}</Evidence></>}
                {report.messages.map((message) => <div key={message.id}><p className="mb-1 text-xs text-slate-500">{message.senderName ?? `User #${message.senderId}`} · conversation #{message.conversationId} · {date(message.sentAt)}</p><Evidence>{message.body}</Evidence></div>)}
            </div>
        </AdminDetailSection>
        <div className="grid gap-5 lg:grid-cols-2">
            <AdminDetailSection title="Review status" description="A reason is required and kept in the review history.">
                <form noValidate onSubmit={saveStatus} className="space-y-3">
                    <select aria-label="Move report to" value={status.data.status} onChange={(event) => status.setData('status', event.target.value)} className={`${inputClass} capitalize`}>{(transitions[report.status] ?? []).map((value) => <option key={value} value={value}>{pretty(value)}</option>)}</select>
                    <Problem message={status.errors.status} />
                    <textarea aria-label="Decision reason" maxLength={1000} rows={3} value={status.data.reason} onChange={(event) => status.setData('reason', event.target.value)} placeholder="Decision reason" className={inputClass} />
                    <Problem message={status.errors.reason} />
                    <button disabled={status.processing} className={buttonClass}>Record decision</button>
                </form>
            </AdminDetailSection>
            <AdminDetailSection title="Escalation" description="Record what was done; LUVZY does not contact any authority from here.">
                <dl className="mb-4 grid gap-3 sm:grid-cols-2">
                    <AdminDetailField label="Current"><span className="capitalize">{pretty(report.escalationStatus)}</span></AdminDetailField>
                    <AdminDetailField label="Escalated">{date(report.escalatedAt)}{report.escalatedBy ? ` by ${report.escalatedBy}` : ''}</AdminDetailField>
                    <AdminDetailField label="Reported to authority">{date(report.authorityReportedAt)}</AdminDetailField>
                    <AdminDetailField label="Authority reference">{report.authorityReference ?? '—'}</AdminDetailField>
                </dl>
                <form noValidate onSubmit={saveEscalation} className="space-y-3">
                    <select aria-label="Escalation status" value={escalation.data.escalation_status} onChange={(event) => escalation.setData('escalation_status', event.target.value)} className={`${inputClass} capitalize`}>{['escalated', 'authority_reported', 'closed_no_action'].map((value) => <option key={value} value={value}>{pretty(value)}</option>)}</select>
                    <Problem message={escalation.errors.escalation_status} />
                    <input aria-label="Authority reference (optional)" maxLength={255} value={escalation.data.authority_reference} onChange={(event) => escalation.setData('authority_reference', event.target.value)} placeholder="Authority reference (optional, stored encrypted)" className={inputClass} />
                    <Problem message={escalation.errors.authority_reference} />
                    <button disabled={escalation.processing} className={buttonClass}>Save escalation</button>
                </form>
            </AdminDetailSection>
        </div>
        <AdminDetailSection title="Legal hold" description="While held, this evidence and any linked story are not purged.">
            <p className="mb-3 text-sm text-slate-700">{report.legalHold ? 'Legal hold is on.' : 'No legal hold.'}</p>
            <button type="button" disabled={holding} onClick={() => setConfirmingHold(true)} className="h-11 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-700">{report.legalHold ? 'Release legal hold' : 'Apply legal hold'}</button>
            <Problem message={holdError} />
        </AdminDetailSection>
        <AdminDetailSection title="Review history">
            {report.history.length ? <ol className="divide-y divide-slate-100">{report.history.map((entry, index) => <li key={index} className="py-3"><p className="text-sm font-semibold capitalize text-slate-700">{pretty(entry.from)} → {pretty(entry.to)}</p><p className="mt-1 text-sm text-slate-600">{entry.reason}</p><p className="mt-1 text-xs text-slate-400">By {entry.actor} · {date(entry.createdAt)}</p></li>)}</ol> : <p className="text-sm text-slate-400">No review actions have been recorded.</p>}
        </AdminDetailSection>
        {confirmingHold && <AdminConfirmDialog
            title={report.legalHold ? 'Release the legal hold?' : 'Apply a legal hold?'}
            description={<p>{report.legalHold ? 'The evidence becomes subject to the normal retention purge again.' : 'The evidence is kept until the hold is released.'}</p>}
            confirmLabel="Confirm" tone="warning" processing={holding} onConfirm={toggleHold} onCancel={() => setConfirmingHold(false)} />}
    </AdminDetailPage></AdminLayout>;
}
