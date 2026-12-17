import type { ButtonHTMLAttributes, ComponentType, ReactNode } from 'react';

export type Gender = 'boy' | 'girl';
export type Booking = { id: number; reference: string; userId: number | null; user: string; gender: Gender; dates: string[]; dateStatuses: { date: string; status: string }[]; placementStatus: string; days: number; package: string; coins: number; status: string; paymentStatus: string; complimentary: boolean; createdAt: string | null; cancellationReason: string | null };
export type GirlResult = { id: number; name: string; phone: string | null; city: string | null; photoUrl: string | null };
export type Slot = { date: string; gender: Gender; status: string; bookingId: number | null; reason: string | null };
export type SpotlightSettings = { enabled: boolean; visible: boolean; pricing: Record<string, number>; minimum_days: number; maximum_days: number; advance_days: number; timezone: string; cancellation_policy: string };
export type SpotlightMetrics = { totalBookings: number; active: number; upcoming: number; completed: number; cancelled: number; coinsCharged: number; coinsRefunded: number; netCoins: number; occupancyRate: number; boys: number; girls: number };
export type SpotlightFilters = { from: string; to: string; search: string; status: string; gender: string; sort: string; direction: string };
export type SpotlightCan = { viewAnalytics: boolean; viewUsers: boolean; manageSettings: boolean; manageCalendar: boolean; cancel: boolean; refund: boolean };
export type BookingPage = { data: Booking[]; links: { url: string | null; label: string; active: boolean }[]; total: number; from: number | null; to: number | null; per_page?: number; current_page?: number; last_page?: number };

export const coin = (value: number) => new Intl.NumberFormat('en-IN').format(value);
export const parseDay = (iso: string) => new Date(`${iso}T00:00:00`);
export const dayLabel = (iso: string) => parseDay(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
export const shortDay = (iso: string) => parseDay(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
export const weekdayLabel = (iso: string) => parseDay(iso).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' });
export const isoDay = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

/** Today's date (YYYY-MM-DD) in the Spotlight timezone, so calendar boundaries match the server. */
export function todayIn(timezone: string): string {
    try {
        const parts = new Intl.DateTimeFormat('en-US', { timeZone: timezone || 'UTC', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
        const part = (type: string) => parts.find((item) => item.type === type)?.value ?? '';
        return `${part('year')}-${part('month')}-${part('day')}`;
    } catch {
        return isoDay(new Date());
    }
}

/** Query parameters the administrator actually set (the server echoes defaults for the rest). Pass Inertia's `usePage().url`. */
export function explicitParams(url: string): URLSearchParams {
    return new URLSearchParams(url.split('?')[1] ?? '');
}

export const shiftDay = (iso: string, days: number) => { const date = parseDay(iso); date.setDate(date.getDate() + days); return isoDay(date); };
export const daysBetween = (from: string, to: string) => Math.round((parseDay(to).getTime() - parseDay(from).getTime()) / 86_400_000);
/** The index page rejects windows longer than this (SpotlightController::index). */
export const MAX_WINDOW_DAYS = 366;

export const cardClass = 'min-w-0 rounded-2xl border border-[#e9e5f5] bg-white shadow-[0_12px_36px_-26px_rgba(52,31,94,.28)]';
export const fieldClass = 'h-10 w-full min-w-0 rounded-xl border border-[#e5e0f2] bg-white px-3 text-slate-700 shadow-sm outline-none transition placeholder:text-slate-400 focus:border-violet-300 focus:ring-4 focus:ring-violet-100 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-400';
export const textAreaClass = 'w-full min-w-0 resize-y rounded-xl border border-[#e5e0f2] bg-white px-3 py-2.5 text-slate-700 shadow-sm outline-none transition placeholder:text-slate-400 focus:border-violet-300 focus:ring-4 focus:ring-violet-100 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-400';

export function Card({ title, description, icon: Icon, action, children, className = '', bodyClassName = 'p-5' }: { title?: string; description?: ReactNode; icon?: ComponentType<{ className?: string }>; action?: ReactNode; children: ReactNode; className?: string; bodyClassName?: string }) {
    return <section className={`${cardClass} ${className}`}>
        {title && <header className="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 px-5 py-4">
            <div className="flex min-w-0 items-start gap-3">
                {Icon && <span className="grid size-9 shrink-0 place-items-center rounded-xl bg-violet-50 text-violet-700"><Icon className="size-[18px]" /></span>}
                <div className="min-w-0"><h2 className="text-[15px] font-semibold text-[#24134b]">{title}</h2>{description && <p className="mt-0.5 text-xs leading-5 text-slate-500">{description}</p>}</div>
            </div>
            {action}
        </header>}
        <div className={bodyClassName}>{children}</div>
    </section>;
}

/** Label + control + hint. Text size sits on wrappers because the global `button, input { font: inherit }` beats utility classes. */
export function Field({ label, hint, error, htmlFor, children, className = '' }: { label: ReactNode; hint?: ReactNode; error?: string; htmlFor?: string; children: ReactNode; className?: string }) {
    return <div className={`grid min-w-0 content-start gap-1.5 ${className}`}>
        <label htmlFor={htmlFor} className="text-xs font-semibold text-slate-600">{label}</label>
        <div className="text-sm">{children}</div>
        {error ? <p role="alert" className="text-xs text-rose-700">{error}</p> : hint && <p className="text-[11px] leading-4 text-slate-400">{hint}</p>}
    </div>;
}

const buttonTones = {
    primary: 'bg-[#6c4dff] text-white shadow-sm shadow-violet-900/10 hover:bg-[#5b3df0]',
    secondary: 'border border-violet-200 bg-white text-violet-800 hover:bg-violet-50',
    ghost: 'text-slate-600 hover:bg-slate-100',
    danger: 'border border-rose-200 bg-white text-rose-700 hover:bg-rose-50',
} as const;

export function Button({ tone = 'primary', size = 'md', icon: Icon, children, className = '', type = 'button', ...props }: ButtonHTMLAttributes<HTMLButtonElement> & { tone?: keyof typeof buttonTones; size?: 'sm' | 'md'; icon?: ComponentType<{ className?: string }> }) {
    const sizing = size === 'sm' ? 'h-8 gap-1.5 rounded-lg px-2.5' : 'h-10 gap-2 rounded-xl px-4';
    return <button type={type} {...props} className={`inline-flex shrink-0 items-center justify-center whitespace-nowrap transition disabled:cursor-not-allowed disabled:opacity-50 ${sizing} ${buttonTones[tone]} ${className}`}>
        {Icon && <Icon aria-hidden="true" className={size === 'sm' ? 'size-3.5' : 'size-4'} />}
        <span className={size === 'sm' ? 'text-xs font-semibold' : 'text-sm font-semibold'}>{children}</span>
    </button>;
}

export const statusTones: Record<string, string> = {
    active: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
    upcoming: 'bg-sky-50 text-sky-700 ring-sky-200',
    reserved: 'bg-sky-50 text-sky-700 ring-sky-200',
    confirmed: 'bg-violet-50 text-violet-700 ring-violet-200',
    completed: 'bg-slate-100 text-slate-600 ring-slate-200',
    cancelled: 'bg-rose-50 text-rose-700 ring-rose-200',
    refunded: 'bg-rose-50 text-rose-700 ring-rose-200',
    blocked: 'bg-amber-50 text-amber-800 ring-amber-200',
    available: 'bg-emerald-50/60 text-emerald-700 ring-emerald-200',
    paid: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
    complimentary: 'bg-fuchsia-50 text-fuchsia-700 ring-fuchsia-200',
};

export function StatusBadge({ status, label }: { status: string; label?: string }) {
    return <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-0.5 text-[11px] font-semibold capitalize ring-1 ring-inset ${statusTones[status] ?? 'bg-slate-50 text-slate-600 ring-slate-200'}`}>
        <span aria-hidden="true" className="size-1.5 shrink-0 rounded-full bg-current opacity-70" />{label ?? status.replace(/_/g, ' ')}
    </span>;
}

export function CategoryBadge({ gender }: { gender: Gender | string }) {
    const girl = gender === 'girl';
    return <span className={`inline-flex items-center whitespace-nowrap rounded-md px-2 py-0.5 text-[11px] font-semibold ${girl ? 'bg-pink-50 text-pink-700' : 'bg-indigo-50 text-indigo-700'}`}>{girl ? 'Girl' : 'Boy'}</span>;
}

export function EmptyState({ icon: Icon, title, detail, action }: { icon: ComponentType<{ className?: string }>; title: string; detail?: string; action?: ReactNode }) {
    return <div className="grid place-items-center rounded-xl border border-dashed border-slate-200 bg-slate-50/60 px-6 py-10 text-center">
        <span className="grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Icon className="size-5" /></span>
        <p className="mt-3 text-sm font-semibold text-slate-700">{title}</p>
        {detail && <p className="mt-1 max-w-sm text-xs leading-5 text-slate-500">{detail}</p>}
        {action && <div className="mt-4">{action}</div>}
    </div>;
}
