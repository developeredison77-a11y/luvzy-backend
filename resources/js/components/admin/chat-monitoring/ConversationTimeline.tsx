import type { ChatDetail, ChatMessage } from '@/types/chat-monitoring';
import { ArrowDown, Flag, Loader2, MessageSquareOff, X } from 'lucide-react';
import { Fragment, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Button, dateTime, dayKey, dayLabel, EmptyState, LockedNotice, PersonAvatar, sideName, Ticks, timeOnly } from './shared';
import type { useConversationMessages } from './useConversationMessages';

type Props = {
    detail: ChatDetail;
    messages: ReturnType<typeof useConversationMessages>;
};

function BubbleSkeleton({ right, wide }: { right: boolean; wide: string }) {
    return <div className={`flex items-end gap-2 ${right ? 'flex-row-reverse' : ''}`} aria-hidden="true">
        <span className="size-8 shrink-0 rounded-full bg-slate-100" />
        <div className={`h-12 animate-pulse rounded-2xl ${right ? 'rounded-br-md bg-violet-100' : 'rounded-bl-md bg-slate-100'} ${wide}`} />
    </div>;
}

function TimelineSkeleton() {
    const widths = ['w-56', 'w-40', 'w-64', 'w-48', 'w-72', 'w-44'];

    return <div className="space-y-4 p-5" role="status" aria-label="Loading messages">
        {widths.map((wide, index) => <BubbleSkeleton key={index} right={index % 2 === 1} wide={`${wide} max-w-[75%]`} />)}
    </div>;
}

export default function ConversationTimeline({ detail, messages }: Props) {
    const { items, hasOlder, hasNewer, loading, locked, error, notice, dismissNotice, view, loadOlder, loadNewer, jumpToLatest, retry } = messages;
    const scroller = useRef<HTMLDivElement>(null);
    const topSentinel = useRef<HTMLDivElement>(null);
    const bottomSentinel = useRef<HTMLDivElement>(null);
    const anchor = useRef<{ firstId: number; height: number; top: number } | null>(null);
    const [away, setAway] = useState(false);
    const [flashId, setFlashId] = useState<number | null>(null);

    const requestOlder = () => {
        const box = scroller.current;
        if (box && items[0]) anchor.current = { firstId: items[0].id, height: box.scrollHeight, top: box.scrollTop };
        loadOlder();
    };

    // Keep the reader's place when older messages are prepended.
    useLayoutEffect(() => {
        const box = scroller.current;
        const saved = anchor.current;
        if (box && saved && items[0] && items[0].id !== saved.firstId) {
            box.scrollTop = saved.top + (box.scrollHeight - saved.height);
            anchor.current = null;
        }
    }, [items]);

    // Reposition after a fresh window or an explicit jump.
    useLayoutEffect(() => {
        const box = scroller.current;
        if (!box || view.nonce === 0) return;
        if (view.kind === 'latest') { box.scrollTop = box.scrollHeight; return; }
        const target = view.id ? box.querySelector<HTMLElement>(`[data-message-id="${view.id}"]`) : null;
        target?.scrollIntoView({ block: 'center' });
    }, [view]);

    useEffect(() => {
        if (view.kind !== 'around' || !view.id) return undefined;
        setFlashId(view.id);
        const timer = window.setTimeout(() => setFlashId(null), 2000);

        return () => window.clearTimeout(timer);
    }, [view]);

    useEffect(() => {
        const box = scroller.current;
        const top = topSentinel.current;
        if (!box || !top || !hasOlder || loading !== 'idle' || error || locked || items.length === 0) return undefined;
        const observer = new IntersectionObserver((entries) => { if (entries.some((entry) => entry.isIntersecting)) requestOlder(); }, { root: box, rootMargin: '120px 0px 0px 0px' });
        observer.observe(top);

        return () => observer.disconnect();
        // requestOlder only reads refs and the first item, which are covered by `items`.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [hasOlder, loading, error, locked, items]);

    useEffect(() => {
        const box = scroller.current;
        const bottom = bottomSentinel.current;
        if (!box || !bottom || !hasNewer || loading !== 'idle' || error || locked || items.length === 0) return undefined;
        const observer = new IntersectionObserver((entries) => { if (entries.some((entry) => entry.isIntersecting)) loadNewer(); }, { root: box, rootMargin: '0px 0px 120px 0px' });
        observer.observe(bottom);

        return () => observer.disconnect();
    }, [hasNewer, loading, error, locked, items, loadNewer]);

    const onScroll = () => {
        const box = scroller.current;
        if (!box) return;
        const next = box.scrollHeight - box.scrollTop - box.clientHeight > 320;
        setAway((current) => current === next ? current : next);
    };

    const participant = (message: ChatMessage) => detail.participants[message.side];
    const showJump = hasNewer || away;

    return <div className="relative">
        {notice && <div role="status" className="flex items-center justify-between gap-3 border-b border-amber-100 bg-amber-50 px-5 py-2 text-xs text-amber-800">
            <span>{notice}</span>
            <button type="button" onClick={dismissNotice} aria-label="Dismiss notice" className="grid size-6 shrink-0 place-items-center rounded-md hover:bg-amber-100"><X aria-hidden="true" className="size-3.5" /></button>
        </div>}
        {error && items.length > 0 && loading === 'idle' && <p role="alert" className="border-b border-rose-100 bg-rose-50 px-5 py-2 text-xs text-rose-700">{error}</p>}
        <div ref={scroller} onScroll={onScroll} role="log" aria-label="Conversation messages" aria-busy={loading !== 'idle'} className="h-[calc(100vh-17rem)] min-h-[420px] overflow-y-auto overscroll-contain px-4 py-4 sm:px-5">
            {locked ? <LockedNotice redirect={locked} />
                : loading === 'initial' && items.length === 0 ? <TimelineSkeleton />
                    : error && items.length === 0 ? <EmptyState icon={MessageSquareOff} title="Messages could not be loaded" detail={error} action={<Button tone="secondary" onClick={() => void retry()}>Try again</Button>} />
                        : items.length === 0 ? <EmptyState icon={MessageSquareOff} title="No messages yet" detail="Nothing has been sent in this conversation." />
                            : <>
                                <div ref={topSentinel} className="h-px" aria-hidden="true" />
                                {hasOlder && <div className="flex justify-center py-2">
                                    {error && loading === 'idle'
                                        ? <Button size="sm" tone="secondary" onClick={requestOlder}>Retry loading older messages</Button>
                                        : loading === 'older' ? <div className="w-full space-y-4 py-2"><BubbleSkeleton right={false} wide="w-52 max-w-[70%]" /><BubbleSkeleton right wide="w-40 max-w-[60%]" /></div>
                                            : <Button size="sm" tone="ghost" onClick={requestOlder}>Load older messages</Button>}
                                </div>}
                                {!hasOlder && <p className="py-2 text-center text-[11px] text-slate-400">Start of conversation</p>}
                                <ol className="space-y-1">
                                    {items.map((message, index) => {
                                        const previous = items[index - 1];
                                        const newDay = !previous || dayKey(previous.createdAt) !== dayKey(message.createdAt);
                                        const groupStart = newDay || previous.senderId !== message.senderId;
                                        const girl = message.side === 'girl';
                                        const person = participant(message);

                                        return <Fragment key={message.id}>
                                            {newDay && <li className="flex justify-center py-3" aria-hidden="false"><span className="rounded-full bg-slate-100 px-3 py-1 text-[11px] font-medium text-slate-500">{dayLabel(message.createdAt)}</span></li>}
                                            <li data-message-id={message.id} className={`flex items-end gap-2 ${girl ? 'flex-row-reverse' : ''} ${groupStart && !newDay ? 'pt-3' : ''}`}>
                                                <span className="w-8 shrink-0">{groupStart && <PersonAvatar person={person} className="size-8" />}</span>
                                                <div className={`flex min-w-0 max-w-[78%] flex-col ${girl ? 'items-end' : 'items-start'}`}>
                                                    {groupStart && <p className="mb-1 px-1 text-[11px] text-slate-500"><span className="font-semibold text-slate-700">{person.name}</span> · {sideName(message.side)}</p>}
                                                    <div className={`rounded-2xl px-3.5 py-2 transition-shadow ${girl ? 'rounded-br-md bg-[#6c4dff] text-white' : 'rounded-bl-md bg-slate-100 text-slate-800'} ${flashId === message.id ? 'ring-4 ring-amber-300/80' : ''}`}>
                                                        <p className="whitespace-pre-wrap break-words text-sm leading-6 [overflow-wrap:anywhere]">{message.body}</p>
                                                        <div className={`mt-0.5 flex items-center justify-end gap-1.5 text-[10px] ${girl ? 'text-white/70' : 'text-slate-400'}`}>
                                                            {message.reported && <span title="This message was reported" className={`inline-flex items-center gap-1 rounded-full px-1.5 py-px font-semibold ${girl ? 'bg-white/20 text-white' : 'bg-rose-50 text-rose-700'}`}><Flag aria-hidden="true" className="size-2.5" />Reported</span>}
                                                            <time dateTime={message.createdAt} title={dateTime(message.createdAt)}>{timeOnly(message.createdAt)}</time>
                                                            <Ticks deliveredAt={message.deliveredAt} readAt={message.readAt} onViolet={girl} />
                                                        </div>
                                                    </div>
                                                </div>
                                            </li>
                                        </Fragment>;
                                    })}
                                </ol>
                                <div ref={bottomSentinel} className="h-px" aria-hidden="true" />
                                {hasNewer && loading === 'newer' && <div className="space-y-4 py-3"><BubbleSkeleton right={false} wide="w-52 max-w-[70%]" /></div>}
                                {hasNewer && error && loading === 'idle' && <div className="flex justify-center py-2"><Button size="sm" tone="secondary" onClick={loadNewer}>Retry loading newer messages</Button></div>}
                            </>}
        </div>
        {loading === 'initial' && items.length > 0 && <div className="pointer-events-none absolute inset-x-0 top-3 flex justify-center"><span className="inline-flex items-center gap-2 rounded-full bg-white px-3 py-1.5 text-xs text-slate-600 shadow ring-1 ring-slate-200"><Loader2 aria-hidden="true" className="size-3.5 animate-spin" />Loading messages</span></div>}
        {showJump && items.length > 0 && !locked && <div className="pointer-events-none absolute inset-x-0 bottom-4 flex justify-center"><Button size="sm" icon={ArrowDown} onClick={jumpToLatest} className="pointer-events-auto shadow-lg">Jump to latest</Button></div>}
    </div>;
}
