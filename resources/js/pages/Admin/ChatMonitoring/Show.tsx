import AdminLayout from '@/components/admin/AdminLayout';
import { AdminDetailPage } from '@/components/admin/AdminDetailPage';
import ConversationTimeline from '@/components/admin/chat-monitoring/ConversationTimeline';
import MessageSearchPanel from '@/components/admin/chat-monitoring/MessageSearchPanel';
import ModerationPanel from '@/components/admin/chat-monitoring/ModerationPanel';
import { ADMIN_BASE, ConversationStatusBadge, dateTime, EmptyState, number, PanelTitle, PersonAvatar, sideName } from '@/components/admin/chat-monitoring/shared';
import { useConversationMessages } from '@/components/admin/chat-monitoring/useConversationMessages';
import { toChatDetail, type ChatParticipant, type ChatShowProps } from '@/types/chat-monitoring';
import { Head, Link } from '@inertiajs/react';
import { BadgeCheck, Lock } from 'lucide-react';
import { useMemo, useState } from 'react';

const panel = 'min-w-0 rounded-2xl border border-[#e9e5f5] bg-white shadow-[0_12px_36px_-26px_rgba(52,31,94,.28)]';

function Member({ person, side, canViewUsers }: { person: ChatParticipant; side: 'boy' | 'girl'; canViewUsers: boolean }) {
    const href = canViewUsers ? person.profileUrl : null;

    return <div className="flex min-w-0 items-center gap-3">
        <PersonAvatar person={person} className="size-12" />
        <div className="min-w-0">
            <p className="flex items-center gap-1.5 text-sm font-semibold text-slate-800"><span className="truncate">{person.name}</span>{person.isVerified && <BadgeCheck aria-label="Verified" className="size-4 shrink-0 text-violet-600" />}</p>
            <p className="mt-0.5 text-[11px] capitalize text-slate-500">{sideName(side)} · #{person.id}{person.status ? ` · ${person.status.replace(/_/g, ' ')}` : ''}</p>
            {href && <Link href={href} className="mt-0.5 inline-block text-[11px] font-semibold text-violet-700 underline-offset-4 hover:underline">View profile</Link>}
        </div>
    </div>;
}

export default function ChatMonitoringShow({ detail: payload, anchorMessageId, can, contentLocked, confirmUrl }: ChatShowProps) {
    const detail = useMemo(() => toChatDetail(payload), [payload]);
    const [tab, setTab] = useState<'search' | 'moderation'>(can.viewMessages ? 'search' : 'moderation');
    const messages = useConversationMessages(detail.id, can.viewMessages, anchorMessageId);
    const tabs: ['search' | 'moderation', string][] = [...(can.viewMessages ? [['search', 'Search'] as ['search', string]] : []), ['moderation', 'Moderation']];

    return <AdminLayout><Head title={`Conversation #${detail.id}`} />
        <AdminDetailPage backHref={ADMIN_BASE} backLabel="Back to chat monitoring" eyebrow="Chat monitoring" title={`Conversation #${detail.id}`} description="Read-only view. Opening messages does not mark them delivered or read." actions={<ConversationStatusBadge status={detail.status} />}>
            <section aria-label="Conversation members" className={`${panel} grid gap-5 p-5 md:grid-cols-2 xl:grid-cols-[1fr_1fr_auto]`}>
                <Member person={detail.participants.boy} side="boy" canViewUsers={can.viewUsers} />
                <Member person={detail.participants.girl} side="girl" canViewUsers={can.viewUsers} />
                <dl className="grid grid-cols-3 gap-x-6 gap-y-1 text-xs md:col-span-2 xl:col-span-1">
                    <div><dt className="text-slate-400">Started</dt><dd className="mt-0.5 font-medium text-slate-700">{dateTime(detail.createdAt)}</dd></div>
                    <div><dt className="text-slate-400">Last activity</dt><dd className="mt-0.5 font-medium text-slate-700">{dateTime(detail.lastActivityAt)}</dd></div>
                    <div><dt className="text-slate-400">Messages</dt><dd className="mt-0.5 font-medium tabular-nums text-slate-700">{number(detail.messageCount)}</dd></div>
                </dl>
            </section>

            <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,2fr)_minmax(320px,1fr)]">
                <section aria-label="Messages" className={`${panel} overflow-hidden`}>
                    <header className="flex items-center justify-between gap-3 border-b border-slate-100 px-5 py-3.5"><PanelTitle>Messages</PanelTitle>
                        <span className="flex items-center gap-3 text-[11px] text-slate-500"><span className="inline-flex items-center gap-1.5"><span className="size-2.5 rounded-full bg-slate-300" />Boy</span><span className="inline-flex items-center gap-1.5"><span className="size-2.5 rounded-full bg-[#6c4dff]" />Girl</span></span>
                    </header>
                    {can.viewMessages
                        ? <ConversationTimeline detail={detail} messages={messages} />
                        : <div className="p-5"><EmptyState icon={Lock} title="Message content is restricted" detail="Your role can see conversation details but not message content." /></div>}
                </section>

                <aside aria-label="Search and moderation" className={`${panel} p-5`}>
                    <div role="tablist" aria-label="Side panel" className="mb-4 flex gap-1 rounded-xl bg-slate-100 p-1">
                        {tabs.map(([key, label]) => <button key={key} type="button" role="tab" aria-selected={tab === key} onClick={() => setTab(key)} className={`h-8 flex-1 rounded-lg transition ${tab === key ? 'bg-white text-[#24134b] shadow-sm' : 'text-slate-500 hover:text-slate-700'}`}><span className="text-xs font-semibold">{label}</span></button>)}
                    </div>
                    {tab === 'search' && can.viewMessages
                        ? <MessageSearchPanel detail={detail} onOpen={messages.openMessage} />
                        : <ModerationPanel detail={detail} canViewMessages={can.viewMessages} canReviewReports={can.reviewReports} contentLocked={contentLocked} confirmUrl={confirmUrl} onJump={messages.openMessage} />}
                </aside>
            </div>
        </AdminDetailPage>
    </AdminLayout>;
}
