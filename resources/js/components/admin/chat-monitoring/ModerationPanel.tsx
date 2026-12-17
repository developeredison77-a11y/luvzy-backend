import type { ChatDetail } from '@/types/chat-monitoring';
import { Link } from '@inertiajs/react';
import { Ban, FileWarning } from 'lucide-react';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { dateTime, LockedNotice, PanelTitle } from './shared';

type Props = {
    detail: ChatDetail;
    canViewMessages: boolean;
    canReviewReports: boolean;
    contentLocked?: boolean;
    confirmUrl?: string | null;
    onJump: (id: number) => void;
};

const text = (value: string) => value.replace(/_/g, ' ');

export default function ModerationPanel({ detail, canViewMessages, canReviewReports, contentLocked = false, confirmUrl = null, onJump }: Props) {
    const { boy, girl } = detail.participants;
    const nameOf = (id: number | null) => id === boy.id ? boy.name : id === girl.id ? girl.name : id ? `User #${id}` : 'Unknown';
    const reported = detail.moderation?.reportedMessages ?? [];
    const reports = detail.moderation?.reports ?? [];
    const blocks = detail.moderation?.blocks ?? [];
    const restricted = detail.moderation?.restricted ?? false;
    const summary = detail.moderation?.reportSummary;
    const sub = 'mb-2 text-[11px] font-bold uppercase tracking-wider text-slate-400';

    return <div className="space-y-6">
        <PanelTitle hint="Reports and blocks recorded for this pair of members.">Moderation</PanelTitle>

        {restricted && <p role="note" className="rounded-xl bg-amber-50 px-3 py-2.5 text-xs leading-5 text-amber-800">Restricted: report details need the report review permission. Only counts are shown.</p>}

        {contentLocked && confirmUrl && reported.length > 0 && <div className="rounded-xl border border-slate-100"><LockedNotice redirect={confirmUrl} /></div>}

        <section aria-label="Reported messages">
            <p className={sub}>Reported messages ({restricted ? summary?.reportedMessages ?? 0 : reported.length})</p>
            {restricted ? null : reported.length === 0 ? <p className="rounded-xl bg-slate-50 px-3 py-3 text-xs text-slate-500">No messages from this conversation have been reported.</p>
                : <ul className="space-y-2">{reported.map((row) => <li key={`${row.reportId}-${row.chatMessageId ?? row.sentAt}`} className="rounded-xl border border-slate-100 p-3">
                    <div className="flex flex-wrap items-center justify-between gap-2"><span className="text-xs font-semibold capitalize text-slate-700">{text(row.category)}</span><AdminTableStatus status={row.reportStatus} /></div>
                    <p className="mt-1 text-[11px] text-slate-400">{nameOf(row.senderId)} · {dateTime(row.sentAt)}</p>
                    {row.snapshot && <p className="mt-2 whitespace-pre-wrap break-words rounded-lg bg-slate-50 px-2.5 py-2 text-[13px] leading-5 text-slate-700">{row.snapshot}</p>}
                    {!row.originalAvailable && <p className="mt-2 text-[11px] text-amber-700">The original message is no longer available. Only the report snapshot remains.</p>}
                    <div className="mt-2 flex flex-wrap items-center gap-3 text-xs">
                        {row.originalAvailable && row.chatMessageId && canViewMessages && <button type="button" onClick={() => onJump(row.chatMessageId as number)} className="font-semibold text-violet-700 underline-offset-4 hover:underline">Jump to message</button>}
                        {canReviewReports && <Link href={`/admin/reports/${row.reportId}`} className="font-semibold text-violet-700 underline-offset-4 hover:underline">Open report #{row.reportId}</Link>}
                    </div>
                </li>)}</ul>}
        </section>

        <section aria-label="Reports between members">
            <p className={sub}>Reports between members ({restricted ? summary?.reportsBetween ?? 0 : reports.length})</p>
            {restricted ? null : reports.length === 0 ? <p className="rounded-xl bg-slate-50 px-3 py-3 text-xs text-slate-500">No reports between these members.</p>
                : <ul className="divide-y divide-slate-100 rounded-xl border border-slate-100">{reports.map((row) => <li key={row.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5">
                    <div className="min-w-0"><p className="flex items-center gap-1.5 text-xs font-semibold capitalize text-slate-700"><FileWarning aria-hidden="true" className="size-3.5 text-violet-600" />{text(row.category)}</p><p className="mt-0.5 text-[11px] text-slate-400">{row.reporterId !== null && row.reportedId !== null ? `${nameOf(row.reporterId)} reported ${nameOf(row.reportedId)} · ` : ''}{dateTime(row.createdAt)}</p></div>
                    <div className="flex items-center gap-2"><AdminTableStatus status={row.status} />{canReviewReports && <Link href={`/admin/reports/${row.id}`} className="text-xs font-semibold text-violet-700 underline-offset-4 hover:underline">#{row.id}</Link>}</div>
                </li>)}</ul>}
        </section>

        <section aria-label="Blocks">
            <p className={sub}>Blocks ({blocks.length})</p>
            {blocks.length === 0 ? <p className="rounded-xl bg-slate-50 px-3 py-3 text-xs text-slate-500">Neither member has blocked the other.</p>
                : <ul className="divide-y divide-slate-100 rounded-xl border border-slate-100">{blocks.map((row, index) => <li key={`${row.blockerId ?? 'x'}-${row.scope}-${index}`} className="flex items-start gap-2 px-3 py-2.5">
                    <Ban aria-hidden="true" className="mt-0.5 size-3.5 shrink-0 text-amber-600" />
                    <p className="text-xs leading-5 text-slate-600">{row.blockerId !== undefined && row.blockedId !== undefined ? <><span className="font-semibold text-slate-700">{nameOf(row.blockerId)}</span> blocked <span className="font-semibold text-slate-700">{nameOf(row.blockedId)}</span></> : <span className="font-semibold text-slate-700">One member blocked the other</span>} ({row.scope === 'chat' ? 'chat only' : 'full block'}){row.since && <span className="text-slate-400"> · since {dateTime(row.since)}</span>}</p>
                </li>)}</ul>}
        </section>

        <p className="rounded-xl bg-slate-50 px-3 py-2.5 text-[11px] leading-5 text-slate-500">Deleted messages are not retained, so only reported snapshots can be shown. No suspicious-activity signal is recorded for chats.</p>
    </div>;
}
