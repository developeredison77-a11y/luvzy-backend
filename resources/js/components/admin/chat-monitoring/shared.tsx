import UserProfileAvatar from '@/components/admin/UserProfileAvatar';
import type { ChatParticipant, ChatSide } from '@/types/chat-monitoring';
import { Check, CheckCheck } from 'lucide-react';
import type { ButtonHTMLAttributes, ComponentType, ReactNode } from 'react';

export const fieldClass = 'h-10 w-full min-w-0 rounded-xl border border-[#e5e0f2] bg-white px-3 text-slate-700 shadow-sm outline-none transition placeholder:text-slate-400 focus:border-violet-300 focus:ring-4 focus:ring-violet-100 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-400';

const buttonTones = {
    primary: 'bg-[#6c4dff] text-white shadow-sm shadow-violet-900/10 hover:bg-[#5b3df0]',
    secondary: 'border border-violet-200 bg-white text-violet-800 hover:bg-violet-50',
    ghost: 'text-slate-600 hover:bg-slate-100',
} as const;

export function Button({ tone = 'primary', size = 'md', icon: Icon, children, className = '', type = 'button', ...props }: ButtonHTMLAttributes<HTMLButtonElement> & { tone?: keyof typeof buttonTones; size?: 'sm' | 'md'; icon?: ComponentType<{ className?: string }> }) {
    const sizing = size === 'sm' ? 'h-8 gap-1.5 rounded-lg px-2.5' : 'h-10 gap-2 rounded-xl px-4';

    return <button type={type} {...props} className={`inline-flex shrink-0 items-center justify-center whitespace-nowrap transition disabled:cursor-not-allowed disabled:opacity-50 ${sizing} ${buttonTones[tone]} ${className}`}>
        {Icon && <Icon aria-hidden="true" className={size === 'sm' ? 'size-3.5' : 'size-4'} />}
        <span className={size === 'sm' ? 'text-xs font-semibold' : 'text-sm font-semibold'}>{children}</span>
    </button>;
}

export function EmptyState({ icon: Icon, title, detail, action }: { icon: ComponentType<{ className?: string }>; title: string; detail?: string; action?: ReactNode }) {
    return <div className="grid place-items-center rounded-xl border border-dashed border-slate-200 bg-slate-50/60 px-6 py-10 text-center">
        <span className="grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Icon className="size-5" /></span>
        <p className="mt-3 text-sm font-semibold text-slate-700">{title}</p>
        {detail && <p className="mt-1 max-w-sm text-xs leading-5 text-slate-500">{detail}</p>}
        {action && <div className="mt-4">{action}</div>}
    </div>;
}

export const number = (value: number) => new Intl.NumberFormat('en-IN').format(value);
export const dateTime = (value: string | null | undefined) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
export const timeOnly = (value: string) => new Intl.DateTimeFormat('en-IN', { hour: 'numeric', minute: '2-digit' }).format(new Date(value));
export const dayKey = (value: string) => { const d = new Date(value); return `${d.getFullYear()}-${d.getMonth()}-${d.getDate()}`; };
export const dayLabel = (value: string) => {
    const d = new Date(value);
    const today = new Date();
    const yesterday = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 1);
    if (dayKey(value) === dayKey(today.toISOString())) return 'Today';
    if (dayKey(value) === dayKey(yesterday.toISOString())) return 'Yesterday';
    return new Intl.DateTimeFormat('en-IN', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }).format(d);
};

export const ADMIN_BASE = '/admin/chat-monitoring';

export type FetchResult<T> = { status: number; ok: boolean; body: (T & { redirect?: string }) | null };

/** Same-origin JSON GET. Rejects only on network errors and aborts; HTTP errors come back as a result. */
export async function getJson<T>(url: string, signal: AbortSignal): Promise<FetchResult<T>> {
    const response = await fetch(url, { method: 'GET', credentials: 'same-origin', signal, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    let body: FetchResult<T>['body'] = null;
    try { body = await response.json(); } catch { body = null; }

    return { status: response.status, ok: response.ok, body };
}

export const isAbort = (error: unknown) => error instanceof DOMException && error.name === 'AbortError';

/** Escapes nothing by design: React renders each part as text. Splits on case-insensitive matches of the term. */
export function Highlight({ text, term }: { text: string; term: string }) {
    const needle = term.trim().toLowerCase();
    if (needle.length < 1) return <>{text}</>;
    const haystack = text.toLowerCase();
    const parts: ReactNode[] = [];
    let cursor = 0;
    let index = haystack.indexOf(needle);
    while (index !== -1) {
        if (index > cursor) parts.push(text.slice(cursor, index));
        parts.push(<mark key={index} className="rounded bg-amber-200/80 px-0.5 text-inherit">{text.slice(index, index + needle.length)}</mark>);
        cursor = index + needle.length;
        index = haystack.indexOf(needle, cursor);
    }
    if (cursor < text.length) parts.push(text.slice(cursor));

    return <>{parts}</>;
}

const statusLabels: Record<string, [string, string]> = {
    active: ['Active', 'bg-emerald-50 text-emerald-700 ring-emerald-200'],
    empty: ['No messages', 'bg-slate-50 text-slate-500 ring-slate-200'],
    blocked_chat: ['Chat blocked', 'bg-amber-50 text-amber-800 ring-amber-200'],
    blocked_all: ['Blocked', 'bg-rose-50 text-rose-700 ring-rose-200'],
    blocked: ['Blocked', 'bg-rose-50 text-rose-700 ring-rose-200'],
};

export function ConversationStatusBadge({ status }: { status: string }) {
    const [label, tone] = statusLabels[status] ?? [status.replace(/_/g, ' '), 'bg-slate-50 text-slate-600 ring-slate-200'];

    return <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-medium ring-1 ring-inset ${tone}`}>
        <span aria-hidden="true" className="size-1.5 shrink-0 rounded-full bg-current opacity-70" />{label}
    </span>;
}

export function PersonAvatar({ person, className = 'size-9' }: { person: ChatParticipant; className?: string }) {
    return <UserProfileAvatar src={person.photoUrl} name={person.name} className={`${className} rounded-full`} />;
}

export const sideName = (side: ChatSide) => side === 'boy' ? 'Boy' : 'Girl';

export function Ticks({ deliveredAt, readAt, onViolet }: { deliveredAt: string | null; readAt: string | null; onViolet: boolean }) {
    const state = readAt ? 'Read' : deliveredAt ? 'Delivered' : 'Sent';
    const tone = readAt ? (onViolet ? 'text-sky-200' : 'text-sky-500') : (onViolet ? 'text-white/70' : 'text-slate-400');
    const Icon = deliveredAt || readAt ? CheckCheck : Check;

    return <span title={`${state}${readAt ? ` ${dateTime(readAt)}` : deliveredAt ? ` ${dateTime(deliveredAt)}` : ''}`} className={`inline-flex ${tone}`}><Icon aria-label={state} className="size-3.5" /></span>;
}

export function LockedNotice({ redirect }: { redirect: string }) {
    return <div role="alert" className="grid place-items-center px-6 py-10 text-center">
        <div className="max-w-xs">
            <p className="text-sm font-semibold text-[#24134b]">Confirm your identity to view messages</p>
            <p className="mt-1 text-xs leading-5 text-slate-500">Message content needs a recent two-factor check. You will return here afterwards.</p>
            <a href={redirect} className="mt-4 inline-flex h-10 items-center justify-center rounded-xl bg-[#6c4dff] px-4 hover:bg-[#5b3df0]"><span className="text-sm font-semibold text-white">Confirm identity</span></a>
        </div>
    </div>;
}

export function PanelTitle({ children, hint }: { children: ReactNode; hint?: ReactNode }) {
    return <div><h3 className="text-[15px] font-semibold text-[#24134b]">{children}</h3>{hint && <p className="mt-0.5 text-xs leading-5 text-slate-500">{hint}</p>}</div>;
}
