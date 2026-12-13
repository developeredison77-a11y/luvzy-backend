import AdminLayout from '@/components/admin/AdminLayout';
import { AdminDetailPage } from '@/components/admin/AdminDetailPage';
import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminReasonDialog from '@/components/admin/AdminReasonDialog';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Camera, Eye, EyeOff, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type Comment = { id: number; userName: string; body: string; replyCount: number; createdAt: string | null };
type Story = {
    id: number; userId: number; userName: string | null; mediaType: 'image' | 'video'; mediaSizeBytes: number | null;
    caption: string | null; status: string; createdAt: string | null; publishedAt: string | null; expiresAt: string | null;
    rejectionReason: string | null; lifetimeDays: number; approvedBy: string | null; mediaUrl: string; mediaAvailable: boolean;
    hidden: boolean; hiddenAt: string | null; hiddenBy: string | null; hiddenBySystem: boolean; hiddenReason: string | null; deleted: boolean; deletedAt: string | null; deletedBy: string | null;
    comments: Comment[]; history: { from: string; to: string; reason: string; actor: string; createdAt: string | null }[];
};
type Props = { story: Story; can: { approve: boolean; reject: boolean; remove: boolean }; filters: Record<string, string>; timezone: string };
const date = (value: string | null, timezone: string) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: timezone }).format(new Date(value)) : '—';
const bytes = (value: number | null) => value === null ? 'Not recorded' : new Intl.NumberFormat('en-IN', { style: 'unit', unit: 'byte', unitDisplay: 'short' }).format(value);

export default function StoryShow({ story, can, filters, timezone }: Props) {
    const form = useForm({ status: 'approved', reason: '' });
    const [commentReason, setCommentReason] = useState('');
    const [removingComment, setRemovingComment] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [deleteError, setDeleteError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    // Every action asks for confirmation first; nothing is sent until the administrator confirms.
    const [confirming, setConfirming] = useState<null | { kind: 'visibility' } | { kind: 'moderation' } | { kind: 'comment'; comment: Comment }>(null);
    const [confirmError, setConfirmError] = useState<string | undefined>();
    const query = new URLSearchParams(filters).toString();
    const askToConfirm = (next: NonNullable<typeof confirming>) => { setConfirmError(undefined); setConfirming(next); };
    const submit = (event: FormEvent<HTMLFormElement>) => { event.preventDefault(); askToConfirm({ kind: 'moderation' }); };
    const sendModeration = () => form.patch(`/admin/stories/${story.id}/status`, {
        preserveScroll: true,
        onSuccess: () => setConfirming(null),
        onError: (errors) => setConfirmError(errors.status ?? errors.reason ?? 'The moderation action could not be saved.'),
    });
    const removeComment = (event: FormEvent<HTMLFormElement>, comment: Comment) => { event.preventDefault(); askToConfirm({ kind: 'comment', comment }); };
    const sendCommentRemoval = (id: number) => {
        setRemovingComment(id);
        router.delete(`/admin/stories/${story.id}/comments/${id}`, {
            data: { reason: commentReason },
            preserveScroll: true,
            onSuccess: () => { setConfirming(null); setCommentReason(''); },
            onError: (errors) => setConfirmError(errors.reason ?? 'The comment could not be removed.'),
            onFinish: () => setRemovingComment(null),
        });
    };
    const toggleVisibility = () => {
        setBusy(true);
        router.patch(`/admin/stories/${story.id}/visibility`, { hidden: !story.hidden }, {
            preserveScroll: true,
            onSuccess: () => setConfirming(null),
            onError: (errors) => setConfirmError(errors.hidden ?? 'The story visibility could not be changed.'),
            onFinish: () => setBusy(false),
        });
    };
    const confirmDelete = (reason: string) => {
        setBusy(true);
        setDeleteError(undefined);
        router.delete(`/admin/stories/${story.id}`, {
            data: { reason },
            preserveScroll: true,
            onSuccess: () => setDeleting(false),
            onError: (errors) => setDeleteError(errors.reason ?? 'The story could not be deleted.'),
            onFinish: () => setBusy(false),
        });
    };
    const pending = story.status === 'pending' && !story.deleted;
    const mayApprove = pending && can.approve;
    const mayReject = pending && can.reject;
    const mayRemove = can.remove && pending;
    const mayChangeVisibility = can.remove && !story.deleted && story.status !== 'removed';

    return <AdminLayout><Head title={`Story #${story.id}`} /><AdminDetailPage backHref={`/admin/stories${query ? `?${query}` : ''}`} backLabel="Back to stories" eyebrow="Stories & moderation" title={`Story #${story.id}`} description={`Submitted ${date(story.createdAt, timezone)} · ${timezone}`} leading={<span className="grid size-12 place-items-center rounded-xl border border-violet-100 bg-violet-50 text-violet-700"><Camera aria-hidden="true" className="size-5" /></span>} actions={<div className="flex flex-wrap gap-1.5"><AdminTableStatus status={story.status} />{story.hidden && <AdminTableStatus status="hidden" />}{story.deleted && <AdminTableStatus status="deleted" />}</div>}>
        <nav aria-label="Stories moderation" className="mb-5 flex flex-wrap gap-2"><Link href="/admin/stories" className="rounded-xl bg-violet-700 px-4 py-2 text-sm font-semibold text-white">Stories</Link><Link href="/admin/story-reports" className="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">Reported stories</Link><Link href="/admin/stories/settings" className="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">Settings</Link></nav>
        <div className={`grid gap-[18px] ${pending ? 'lg:grid-cols-[minmax(0,1.15fr)_minmax(300px,.85fr)]' : ''}`}>
            <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Story preview</h2><p className="admin-detail-section__description">Private media visible to authorized moderators only.</p></div></div><div className="admin-detail-section__body">{story.mediaAvailable ? <div className="mx-auto max-w-sm overflow-hidden rounded-2xl bg-slate-950">{story.mediaType === 'video' ? <video className="max-h-[560px] w-full object-contain" src={story.mediaUrl} controls preload="metadata" /> : <img className="max-h-[560px] w-full object-contain" src={story.mediaUrl} alt={`Submitted story ${story.id}`} />}</div> : <div role="status" className="mx-auto grid max-w-sm place-items-center gap-2 rounded-2xl border border-dashed border-slate-200 bg-slate-50 px-6 py-14 text-center"><Camera aria-hidden="true" className="size-6 text-slate-300" /><p className="text-sm font-semibold text-slate-600">Media no longer available</p><p className="text-xs leading-5 text-slate-400">The file was removed after the story expired or was removed. The story record and history are kept.</p></div>}{story.caption && <p className="mt-4 whitespace-pre-wrap text-sm leading-6 text-slate-700">{story.caption}</p>}<dl className="admin-detail-fields mt-5">{[['Owner', story.userName ?? `User #${story.userId}`], ['Owner ID', `#${story.userId}`], ['Media type', story.mediaType], ['Media size', bytes(story.mediaSizeBytes)], ['Submitted', date(story.createdAt, timezone)], ['Published', date(story.publishedAt, timezone)], ['Expires', date(story.expiresAt, timezone)], ['Approved by', story.approvedBy ?? (story.publishedAt ? 'System' : '—')], ...(story.hidden ? [['Hidden', `${date(story.hiddenAt, timezone)} by ${story.hiddenBySystem ? 'System (auto-hidden after reports)' : story.hiddenBy ?? 'an administrator'}`], ...(story.hiddenReason ? [['Hidden reason', story.hiddenReason]] : [])] : []), ...(story.deleted ? [['Deleted', `${date(story.deletedAt, timezone)}${story.deletedBy ? ` by ${story.deletedBy}` : ''}`]] : [])].map(([label, value]) => <div key={label} className="admin-detail-field"><dt>{label}</dt><dd className="capitalize">{value}</dd></div>)}</dl>{story.rejectionReason && <p className="mt-4 rounded-xl bg-rose-50 p-4 text-sm text-rose-800"><strong>Rejection reason:</strong> {story.rejectionReason}</p>}</div></section>
            {pending && <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Moderation action</h2><p className="admin-detail-section__description">Waiting for review. Approval publishes it now and it expires after {story.lifetimeDays} {story.lifetimeDays === 1 ? 'day' : 'days'}. Rejection keeps the media private.</p></div></div><div className="admin-detail-section__body"><form onSubmit={submit} className="space-y-4"><label className="grid gap-2 text-xs font-semibold text-slate-600">Action<select value={form.data.status} onChange={(event) => form.setData('status', event.target.value)} className="h-11 rounded-xl border border-slate-200 bg-white px-3 text-sm font-medium">{pending && <><option value="approved" disabled={!can.approve}>Approve and publish</option><option value="rejected" disabled={!can.reject}>Reject submission</option></>}<option value="removed" disabled={!mayRemove}>Remove story</option></select></label><div><label htmlFor="story-reason" className="mb-2 block text-xs font-semibold text-slate-600">{form.data.status === 'rejected' ? 'Reason (shown to the member)' : form.data.status === 'approved' ? 'Note (optional)' : 'Moderation reason (required)'}</label><textarea id="story-reason" maxLength={1000} rows={4} aria-invalid={Boolean(form.errors.reason)} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} placeholder="Record the moderation basis and policy context." className="w-full resize-y rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" />{form.errors.reason && <p role="alert" className="mt-2 text-xs text-rose-700">{form.errors.reason}</p>}</div><button disabled={form.processing || (form.data.status !== 'approved' && form.data.reason.trim().length === 0) || !(form.data.status === 'approved' ? mayApprove : form.data.status === 'rejected' ? mayReject : mayRemove)} className={`h-11 w-full rounded-xl text-sm font-semibold text-white disabled:opacity-50 ${form.data.status === 'approved' ? 'bg-violet-700 hover:bg-violet-800' : form.data.status === 'rejected' ? 'bg-amber-600 hover:bg-amber-700' : 'bg-rose-600 hover:bg-rose-700'}`}>{form.processing ? 'Saving…' : `Confirm ${form.data.status}`}</button>{form.errors.status && <p role="alert" className="text-xs text-rose-700">{form.errors.status}</p>}</form></div></section>}
        </div>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Visibility & deletion</h2><p className="admin-detail-section__description">{story.deleted ? 'This story was deleted. It is hidden from every member; its record and media are retained.' : story.hidden ? 'Hidden: members cannot see or interact with this story. Its owner still sees it as hidden.' : 'New stories go live only after approval. A live story is visible to eligible members until it expires; hide it to take it down while you review.'}</p></div></div><div className="admin-detail-section__body flex flex-wrap gap-3">{mayChangeVisibility && <button type="button" disabled={busy} onClick={() => askToConfirm({ kind: 'visibility' })} className="inline-flex h-11 items-center gap-2 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">{story.hidden ? <Eye aria-hidden="true" className="size-4" /> : <EyeOff aria-hidden="true" className="size-4" />}{story.hidden ? 'Show story' : 'Hide story'}</button>}{can.remove && !story.deleted && <button type="button" disabled={busy} onClick={() => { setDeleteError(undefined); setDeleting(true); }} className="inline-flex h-11 items-center gap-2 rounded-xl bg-rose-50 px-4 text-sm font-semibold text-rose-700 hover:bg-rose-100 disabled:opacity-50"><Trash2 aria-hidden="true" className="size-4" />Delete story</button>}{!can.remove && <p className="text-sm text-slate-500">You do not have permission to change story visibility.</p>}</div></section>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><div><h2 className="admin-detail-section__title">Comments & replies</h2><p className="admin-detail-section__description">{story.comments.length} latest top-level comments · Replies are removed with their parent.</p></div></div><div className="admin-detail-section__body space-y-3">{story.comments.map((comment) => <article key={comment.id} className="rounded-xl border border-slate-100 p-4"><div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-start"><div className="min-w-0"><p className="text-sm font-semibold text-slate-800">{comment.userName}</p><p className="mt-1 whitespace-pre-wrap break-words text-sm leading-6 text-slate-600">{comment.body}</p><p className="mt-2 text-xs text-slate-400">{date(comment.createdAt, timezone)} · {comment.replyCount} replies</p></div>{can.remove && <form onSubmit={(event) => removeComment(event, comment)} className="flex shrink-0 gap-2"><input aria-label={`Removal reason for comment ${comment.id}`} value={commentReason} onChange={(event) => setCommentReason(event.target.value)} placeholder="Reason" className="h-9 w-40 rounded-lg border border-slate-200 px-2 text-xs" /><button type="submit" disabled={removingComment === comment.id || commentReason.trim().length === 0} className="inline-flex h-9 items-center gap-1 rounded-lg bg-rose-50 px-3 text-xs font-semibold text-rose-700 disabled:opacity-50"><Trash2 className="size-3.5" />{removingComment === comment.id ? 'Removing…' : 'Remove'}</button></form>}</div></article>)}{!story.comments.length && <p className="rounded-xl bg-slate-50 px-4 py-8 text-center text-sm text-slate-400">No comments.</p>}</div></section>
        <section className="admin-detail-section"><div className="admin-detail-section__header"><h2 className="admin-detail-section__title">Moderation history</h2></div><div className="admin-detail-section__body">{story.history.length ? <ol className="divide-y divide-slate-100">{story.history.map((entry, index) => <li key={`${entry.createdAt}-${index}`} className="grid gap-2 py-4 first:pt-0 last:pb-0 sm:grid-cols-[1fr_auto] sm:items-start"><div><p className="text-sm font-semibold capitalize text-slate-700">{entry.from} <span className="mx-1 text-slate-300">→</span> {entry.to}</p><p className="mt-1 text-sm leading-6 text-slate-600">{entry.reason}</p><p className="mt-1 text-xs text-slate-400">By {entry.actor}</p></div><time className="text-xs text-slate-400">{date(entry.createdAt, timezone)}</time></li>)}</ol> : <p className="rounded-xl bg-slate-50 px-4 py-8 text-center text-sm text-slate-400">No moderation actions recorded.</p>}</div></section>
        {confirming?.kind === 'visibility' && (story.hidden
            ? <AdminConfirmDialog title={`Show story #${story.id} again?`} description="Eligible members will see this story again right away, until it expires." confirmLabel="Show story" tone="primary" processing={busy} error={confirmError} onConfirm={toggleVisibility} onCancel={() => setConfirming(null)} />
            : <AdminConfirmDialog title={`Hide story #${story.id}?`} description="Members stop seeing this story right away, including anyone watching it now. Its owner still sees it as hidden, and you can show it again later." confirmLabel="Hide story" tone="warning" processing={busy} error={confirmError} onConfirm={toggleVisibility} onCancel={() => setConfirming(null)} />)}
        {confirming?.kind === 'moderation' && <AdminConfirmDialog
            title={form.data.status === 'approved' ? `Approve and publish story #${story.id}?` : form.data.status === 'rejected' ? `Reject story #${story.id}?` : `Remove story #${story.id}?`}
            description={<><p>{form.data.status === 'approved' ? 'The story goes live for eligible members right away and expires after the configured story lifetime.' : form.data.status === 'rejected' ? 'The story stays private and its owner sees the rejection reason.' : 'Members lose access right away and the media file is deleted. This cannot be undone.'}</p>{form.data.reason.trim() && <p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Reason:</strong> {form.data.reason.trim()}</p>}</>}
            confirmLabel={form.data.status === 'approved' ? 'Approve and publish' : form.data.status === 'rejected' ? 'Reject story' : 'Remove story'}
            tone={form.data.status === 'approved' ? 'primary' : form.data.status === 'rejected' ? 'warning' : 'danger'}
            processing={form.processing} error={confirmError} onConfirm={sendModeration} onCancel={() => setConfirming(null)} />}
        {confirming?.kind === 'comment' && <AdminConfirmDialog title="Remove this comment?" description={`The comment by ${confirming.comment.userName}${confirming.comment.replyCount ? ` and its ${confirming.comment.replyCount} ${confirming.comment.replyCount === 1 ? 'reply' : 'replies'}` : ''} will disappear for members right away.`} confirmLabel="Remove comment" processing={removingComment === confirming.comment.id} error={confirmError} onConfirm={() => sendCommentRemoval(confirming.comment.id)} onCancel={() => setConfirming(null)} />}
        {deleting && <AdminReasonDialog title={`Delete story #${story.id}?`} description="The story, its media, comments, reactions, views, reports and history are deleted permanently. This cannot be undone." confirmLabel="Delete story" processing={busy} error={deleteError} onConfirm={confirmDelete} onCancel={() => setDeleting(false)} />}
    </AdminDetailPage></AdminLayout>;
}
