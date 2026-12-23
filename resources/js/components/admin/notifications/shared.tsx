import axios from 'axios';
import { X } from 'lucide-react';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';

/** Counts the server returns for a template, campaign, run or automatic type (NotificationDeliveryStats). */
export type Stats = { recipients: number; stored: number; skipped: number; queued: number; accepted: number; failed: number; pushSkipped: number; opened: number; clicked: number };

export type TemplateRow = {
    id: number; key: string | null; kind: 'campaign' | 'automatic'; category: string | null; purpose: 'promotional' | 'transactional'; enabled: boolean;
    boysEnabled: boolean; girlsEnabled: boolean; title: string; message: string; titleBoys: string | null; messageBoys: string | null; titleGirls: string | null; messageGirls: string | null;
    imagePath: string | null; imageUrl: string | null; deepLink: string | null; placeholders: string[]; deletable: boolean; createdAt: string | null; updatedAt: string | null; stats: Stats;
};

export type CampaignRow = {
    id: number; templateId: number | null; title: string; purpose: string; audienceType: string; profileType: string | null; audienceFilters: { verification?: string; activity?: string };
    targetCount: number; scheduleType: string; scheduledAt: string | null; startsOn: string | null; endsOn: string | null; dailySendTime: string | null; nextRunAt: string | null; expiresAt: string | null;
    quietHoursStart: string | null; quietHoursEnd: string | null; frequencyCapPerDay: number | null; dedupeHours: number | null; imageUrl: string | null; deepLink: string | null; status: string;
    deliveredCount: number; runsCount: number; createdAt: string | null; stats: Stats;
};

export type TemplateOptions = {
    categories: string[]; purposes: string[]; deepLinks: string[]; placeholders: string[]; audiences: string[]; maxIndividualRecipients: number;
    image: { maxKb: number; maxPixels: number; types: string[] }; quietHoursTimezone: string;
    defaults: { frequencyCapPerDay: number; dedupeHours: number; activeDays: number };
};

/** Same screens the server allows (NotificationDeepLink). Used where a page does not receive the template options. */
export const FALLBACK_TEMPLATE_OPTIONS: Pick<TemplateOptions, 'deepLinks' | 'image'> = {
    deepLinks: ['/home', '/calls', '/wallet', '/earnings', '/notifications', '/settings', '/host-plans', '/spotlight', '/referrals', '/chats'],
    image: { maxKb: 1024, maxPixels: 2048, types: ['jpg', 'png', 'webp'] },
};

/** Matches NotificationPushPayload::LINK_PATTERN, so an invalid custom link is caught before the request. */
export const DEEP_LINK_PATTERN = /^\/(home|calls|wallet|earnings|notifications|settings|host-plans|spotlight|referrals|chats(\/\d+)?|profile\/\d+)$/;

export const STAT_LABELS: [keyof Stats, string, string][] = [
    ['stored', 'Stored in app', 'Saved in the member\'s notification centre.'],
    ['accepted', 'Accepted by FCM', 'FCM accepted the push for sending. This does not confirm the phone received it.'],
    ['failed', 'Failed', 'Push could not be sent.'],
    ['skipped', 'Skipped', 'Not sent: a switch, preference, block or limit stopped it.'],
    ['pushSkipped', 'Push skipped', 'Stored in the app, but no push was sent (for example no registered device).'],
    ['opened', 'Opened', 'The member opened the notification in the app.'],
    ['clicked', 'Clicked', 'The member tapped the notification and followed its link.'],
];

export const number = (value: number) => new Intl.NumberFormat('en-IN').format(value);
export const dateTime = (value: string | null | undefined) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
export const titleCase = (value: string | null | undefined) => (value ?? '').replace(/_/g, ' ').replace(/^\w/, (letter) => letter.toUpperCase());

export const inputClass = 'h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-normal text-slate-800 outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100 disabled:bg-slate-50 disabled:text-slate-400';
export const textareaClass = 'w-full resize-y rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal text-slate-800 outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100';
export const primaryButton = 'inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white hover:bg-[#5438e5] disabled:cursor-not-allowed disabled:opacity-60';
export const secondaryButton = 'inline-flex h-10 items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 text-sm font-semibold text-slate-600 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60';

export class ApiError extends Error {
    constructor(message: string, readonly status: number, readonly errors: Record<string, string[]>) { super(message); }
    /** The message of one field, else the general message. */
    for(field: string): string { return this.errors[field]?.[0] ?? this.message; }
}

/**
 * JSON call with the session cookie and CSRF token (axios sends both). A 423 means the sensitive action needs a fresh
 * MFA check: the page goes to the confirmation screen, which returns here afterwards.
 */
export async function api<T>(method: 'get' | 'post' | 'put' | 'patch' | 'delete', url: string, options: { params?: Record<string, unknown>; data?: unknown; signal?: AbortSignal } = {}): Promise<T> {
    try {
        const response = await axios.request<T>({ method, url, params: options.params, data: options.data, signal: options.signal, headers: { Accept: 'application/json' } });
        return response.data;
    } catch (error) {
        if (axios.isCancel(error)) throw error;
        if (axios.isAxiosError(error)) {
            const body = error.response?.data as { message?: string; redirect?: string; errors?: Record<string, string[]> } | undefined;
            if (error.response?.status === 423 && body?.redirect) window.location.assign(body.redirect);
            throw new ApiError(body?.message ?? 'The request failed. Try again.', error.response?.status ?? 0, body?.errors ?? {});
        }
        throw new ApiError('The request failed. Try again.', 0, {});
    }
}

/** Accessible on/off switch in the style of the other admin pages. */
export function Toggle({ checked, onChange, label, disabled = false, title }: { checked: boolean; onChange: (next: boolean) => void; label: string; disabled?: boolean; title?: string }) {
    return <button type="button" role="switch" aria-checked={checked} aria-label={label} title={title} disabled={disabled} onClick={() => onChange(!checked)} className="inline-flex min-h-9 shrink-0 items-center rounded-lg px-1 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500 disabled:cursor-not-allowed disabled:opacity-50">
        <span aria-hidden="true" className={`relative block h-6 w-10 rounded-full transition-colors ${checked ? 'bg-emerald-500' : 'bg-slate-300'}`}><span className={`absolute left-0.5 top-1 size-4 rounded-full bg-white shadow-sm transition-transform ${checked ? 'translate-x-[22px]' : ''}`} /></span>
    </button>;
}

export function Badge({ children, tone = 'slate' }: { children: ReactNode; tone?: 'slate' | 'green' | 'amber' | 'red' | 'violet' }) {
    const tones = { slate: 'bg-slate-100 text-slate-700', green: 'bg-emerald-50 text-emerald-700', amber: 'bg-amber-50 text-amber-800', red: 'bg-rose-50 text-rose-700', violet: 'bg-violet-50 text-violet-800' } as const;
    return <span className={`inline-flex items-center rounded-full px-2.5 py-1 text-[11px] font-semibold ${tones[tone]}`}>{children}</span>;
}

export function Field({ label, error, hint, children, className = '' }: { label: string; error?: string; hint?: string; children: ReactNode; className?: string }) {
    return <label className={`grid gap-1.5 text-xs font-semibold text-slate-600 ${className}`}><span>{label}{hint && <span className="ml-1 font-normal text-slate-400">{hint}</span>}</span>{children}{error && <small role="alert" className="font-normal text-rose-700">{error}</small>}</label>;
}

/** Six counters of a template, campaign, run or automatic type. Accepted is never called "delivered". */
export function StatGrid({ stats, compact = false }: { stats: Stats; compact?: boolean }) {
    return <dl className={`grid gap-2 ${compact ? 'grid-cols-3 sm:grid-cols-7' : 'grid-cols-2 sm:grid-cols-4 lg:grid-cols-7'}`}>
        {STAT_LABELS.map(([key, label, help]) => <div key={key} title={help} className="rounded-xl border border-[#e9e5f5] bg-white px-3 py-2"><dt className="text-[11px] font-medium text-slate-500">{label}</dt><dd className="mt-0.5 text-lg font-semibold text-[#24134b]">{number(stats[key])}</dd></div>)}
    </dl>;
}

/**
 * Native modal dialog in the admin dialog style. `overlay` is a confirmation or reason dialog shown on top: it must be
 * rendered inside this dialog because an open modal makes the rest of the page inert. While it is open (and for one
 * tick after) Escape closes only the overlay.
 */
export function Modal({ title, eyebrow, size = 'medium', onClose, children, overlay, locked = false }: { title: string; eyebrow?: string; size?: 'medium' | 'wide' | 'xwide'; onClose: () => void; children: ReactNode; overlay?: ReactNode; locked?: boolean }) {
    const id = useId();
    const ref = useRef<HTMLDialogElement>(null);
    const guard = useRef(false);
    const hasOverlay = Boolean(overlay);
    useEffect(() => { const dialog = ref.current; if (dialog && !dialog.open) dialog.showModal(); }, []);
    useEffect(() => {
        if (hasOverlay) { guard.current = true; return; }
        const timer = window.setTimeout(() => { guard.current = false; }, 0);
        return () => window.clearTimeout(timer);
    }, [hasOverlay]);
    const width = size === 'xwide' ? 'min(960px, calc(100vw - 24px))' : undefined;
    return <dialog ref={ref} aria-labelledby={`${id}-title`} style={width ? { width } : undefined} className={`admin-dialog ${size === 'medium' ? 'admin-dialog--medium' : 'admin-dialog--wide'}`} onCancel={(event) => { event.preventDefault(); if (!guard.current && !locked) onClose(); }}>
        <div className="admin-dialog__content">
            <div className="flex items-start justify-between gap-3"><div className="min-w-0">{eyebrow && <p className="text-xs font-bold uppercase tracking-wider text-violet-700">{eyebrow}</p>}<h2 id={`${id}-title`} className="mt-1 text-xl font-semibold text-[#24134b]">{title}</h2></div><button type="button" aria-label="Close" disabled={locked} onClick={onClose} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100 disabled:opacity-50"><X aria-hidden="true" className="size-4" /></button></div>
            {children}
        </div>
        {overlay}
    </dialog>;
}

type ReasonDialogProps = {
    title: string; description: ReactNode; confirmLabel: string; tone?: 'danger' | 'primary'; minLength?: number; maxLength?: number;
    processing?: boolean; error?: string; onConfirm: (reason: string) => void; onCancel: () => void;
};

/** Confirms a change and records why (minimum length enforced here and by the server). Escape and Cancel close only this dialog. */
export function ReasonDialog({ title, description, confirmLabel, tone = 'primary', minLength = 10, maxLength = 1000, processing = false, error, onConfirm, onCancel }: ReasonDialogProps) {
    const id = useId();
    const [reason, setReason] = useState('');
    const box = useRef<HTMLFormElement>(null);
    const field = useRef<HTMLTextAreaElement>(null);
    const latest = useRef({ onCancel, processing });
    latest.current = { onCancel, processing };
    const length = reason.trim().length;
    const valid = length >= minLength && length <= maxLength;

    useEffect(() => {
        const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        field.current?.focus();
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); if (!latest.current.processing) latest.current.onCancel(); return; }
            if (event.key !== 'Tab' || !box.current) return;
            const items = [...box.current.querySelectorAll<HTMLElement>('textarea, button:not([disabled])')];
            if (!items.length) return;
            const first = items[0], last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
            else if (!box.current.contains(document.activeElement)) { event.preventDefault(); first.focus(); }
        };
        window.addEventListener('keydown', onKey, true);
        return () => { window.removeEventListener('keydown', onKey, true); opener?.focus(); };
    }, []);

    return <div className="fixed inset-0 z-50 grid place-items-center bg-[#24134b]/40 p-4" onMouseDown={(event) => { if (event.target === event.currentTarget && !processing) onCancel(); }}>
        <form ref={box} noValidate role="alertdialog" aria-modal="true" aria-labelledby={`${id}-title`} aria-describedby={`${id}-description`} onSubmit={(event) => { event.preventDefault(); if (valid && !processing) onConfirm(reason.trim()); }} className="max-h-[90dvh] w-full max-w-md space-y-4 overflow-y-auto rounded-2xl border border-[#e9e5f5] bg-white p-6 shadow-xl shadow-violet-950/10">
            <div><h2 id={`${id}-title`} className="text-lg font-semibold text-[#24134b]">{title}</h2><div id={`${id}-description`} className="mt-1 text-sm text-slate-500">{description}</div></div>
            <div><label htmlFor={`${id}-reason`} className="mb-2 block text-xs font-semibold text-slate-600">Reason (required, {minLength}–{maxLength} characters)</label>
                <textarea ref={field} id={`${id}-reason`} rows={3} maxLength={maxLength} value={reason} onChange={(event) => setReason(event.target.value)} aria-invalid={Boolean(error)} aria-describedby={`${id}-count`} placeholder="Record why this change is being made." className={textareaClass} />
                <p id={`${id}-count`} className={`mt-1 text-[11px] ${length > 0 && length < minLength ? 'text-amber-700' : 'text-slate-400'}`}>{length}/{minLength} characters minimum</p>
                {error && <p role="alert" className="mt-1 text-xs text-rose-700">{error}</p>}</div>
            <div className="flex justify-end gap-2"><button type="button" onClick={onCancel} disabled={processing} className={secondaryButton}>Cancel</button><button type="submit" disabled={!valid || processing} className={`inline-flex h-10 items-center justify-center rounded-xl px-4 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50 ${tone === 'danger' ? 'bg-rose-600 hover:bg-rose-700' : 'bg-violet-700 hover:bg-violet-800'}`}>{processing ? 'Working…' : confirmLabel}</button></div>
        </form>
    </div>;
}
