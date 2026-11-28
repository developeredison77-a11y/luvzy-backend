import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminLayout from '@/components/admin/AdminLayout';
import { Head, useForm } from '@inertiajs/react';
import { Check, X } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type Submission = { id: number; name: string; submittedAt: string | null; mediaUrl: string };
type PageData = { data: Submission[]; current_page: number; last_page: number; total: number };

function SubmissionCard({ submission }: { submission: Submission }) {
    const form = useForm({ decision: 'approved' as 'approved' | 'rejected', reason: '' });
    const [confirming, setConfirming] = useState<null | 'approved' | 'rejected'>(null);
    const decide = (decision: 'approved' | 'rejected') => (event: FormEvent) => {
        event.preventDefault();
        setConfirming(decision);
    };
    const sendDecision = (decision: 'approved' | 'rejected') => {
        form.transform((data) => ({ ...data, decision }));
        form.patch(`/admin/profile-image-reviews/${submission.id}`, { preserveScroll: true, onSuccess: () => setConfirming(null), onError: () => setConfirming(null) });
    };

    return <><article className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <img src={submission.mediaUrl} alt={`Pending profile photo submitted by ${submission.name}`} className="aspect-square w-full bg-slate-100 object-contain" />
        <div className="space-y-3 p-4">
            <div><h2 className="font-semibold text-slate-800">{submission.name}</h2><p className="text-xs text-slate-500">Member #{submission.id} · Submitted {submission.submittedAt ? new Date(submission.submittedAt).toLocaleString() : 'recently'}</p></div>
            <form onSubmit={(event) => event.preventDefault()} className="space-y-3">
                <label className="grid gap-1.5 text-xs font-semibold text-slate-600">Review note (required)<textarea value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} minLength={10} maxLength={1000} rows={3} className="rounded-lg border border-slate-200 p-2.5 text-sm font-normal" placeholder="Record the moderation decision." /></label>
                {form.errors.reason && <p role="alert" className="text-xs text-rose-700">{form.errors.reason}</p>}
                {form.errors.decision && <p role="alert" className="text-xs text-rose-700">{form.errors.decision}</p>}
                <div className="grid grid-cols-2 gap-2">
                    <button type="button" disabled={form.processing || form.data.reason.trim().length < 10} onClick={decide('approved')} className="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-emerald-700 px-3 text-sm font-semibold text-white disabled:opacity-50"><Check className="size-4" />Approve</button>
                    <button type="button" disabled={form.processing || form.data.reason.trim().length < 10} onClick={decide('rejected')} className="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-rose-700 px-3 text-sm font-semibold text-white disabled:opacity-50"><X className="size-4" />Reject</button>
                </div>
            </form>
        </div>
    </article>
    {confirming && <AdminConfirmDialog
        title={confirming === 'approved' ? `Approve ${submission.name}'s profile photo?` : `Reject ${submission.name}'s profile photo?`}
        description={<><p>{confirming === 'approved' ? 'This photo becomes the member\'s profile photo and replaces the current one.' : 'This photo is not used. The member\'s current approved profile photo stays in place.'}</p><p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Review note:</strong> {form.data.reason.trim()}</p></>}
        confirmLabel={confirming === 'approved' ? 'Approve photo' : 'Reject photo'} tone={confirming === 'approved' ? 'primary' : 'danger'}
        processing={form.processing} onConfirm={() => sendDecision(confirming)} onCancel={() => setConfirming(null)} />}
    </>;
}

export default function ProfileImageReviewPage({ submissions }: { submissions: PageData }) {
    return <AdminLayout><Head title="Profile photo review" /><div className="mx-auto max-w-7xl space-y-6">
        <header><p className="text-sm font-medium text-[#705caa]">Trust & safety</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Profile photo review</h1><p className="mt-2 text-sm text-slate-500">Review each member photo before it replaces their current approved profile photo. {submissions.total} awaiting review.</p></header>
        {submissions.data.length ? <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">{submissions.data.map((submission) => <SubmissionCard key={submission.id} submission={submission} />)}</div> : <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-12 text-center"><h2 className="font-semibold text-slate-700">No profile photos waiting</h2><p className="mt-2 text-sm text-slate-500">New member submissions will appear here when manual review is enabled.</p></div>}
    </div></AdminLayout>;
}
