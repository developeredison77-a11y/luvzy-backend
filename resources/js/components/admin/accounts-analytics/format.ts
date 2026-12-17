import type { Source, Unit } from '@/types/accounts-analytics';

const grouped = (max: number) => new Intl.NumberFormat('en-IN', { maximumFractionDigits: max });
const istDateTimeFormatter = new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Kolkata' });
const inrFormatter = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' });
const usdFormatter = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 2 });

export const num = (value: number, maxFraction = 0) => grouped(maxFraction).format(value);
export const rupeesFromPaise = (paise: number) => inrFormatter.format(paise / 100);
export const rupees = (value: number) => inrFormatter.format(value);
export const dollars = (value: number) => usdFormatter.format(value);
export const istDateTime = (value: string | null | undefined) => value ? `${istDateTimeFormatter.format(new Date(value))} IST` : '—';

export function duration(seconds: number): string {
    const total = Math.round(seconds);
    if (total < 60) return `${total} s`;
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    return hours > 0 ? `${num(hours)} h ${minutes} m` : `${minutes} m ${total % 60} s`;
}

export function durationMs(ms: number | null): string {
    if (ms === null) return '—';
    return ms < 1000 ? `${ms} ms` : duration(ms / 1000);
}

export function formatValue(value: number, unit: Unit): string {
    switch (unit) {
        case 'paise': return rupeesFromPaise(value);
        case 'inr': return rupees(value);
        case 'usd': return dollars(value);
        case 'percent': return `${num(value, 1)}%`;
        case 'seconds': return duration(value);
        case 'minutes': return `${num(value, 1)} min`;
        case 'standard_minutes': return `${num(value, 1)} std min`;
        default: return num(value, Number.isInteger(value) ? 0 : 2);
    }
}

/** Short label for a YYYY-MM-DD key, for chart axes. */
export function shortDate(date: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(date);
    if (!match) return date;
    return new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]))));
}

export const titleCase = (value: string) => value.replace(/_/g, ' ').replace(/^./, (char) => char.toUpperCase());

export const csrfToken = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

/** Inclusive day arithmetic on YYYY-MM-DD keys, in UTC so the result never shifts with the browser timezone. */
export function addDays(date: string, offset: number): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(date);
    if (!match) return date;
    const next = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]) + offset));
    return next.toISOString().slice(0, 10);
}

export const presets: { key: string; label: string }[] = [
    { key: 'today', label: 'Today' },
    { key: 'yesterday', label: 'Yesterday' },
    { key: 'last_7_days', label: 'Last 7 days' },
    { key: 'last_30_days', label: 'Last 30 days' },
    { key: 'this_month', label: 'This month' },
    { key: 'last_month', label: 'Last month' },
    { key: 'this_year', label: 'This year' },
    { key: 'custom', label: 'Custom' },
];

export const sourceMeta: Record<Source, { label: string; description: string; className: string }> = {
    provider: { label: 'Provider-reported', description: 'Reported by the provider API or webhook. Not calculated by LUVZY.', className: 'bg-violet-50 text-violet-800 ring-violet-200' },
    app: { label: 'App-recorded', description: 'Counted from LUVZY records such as calls, purchases and SMS logs.', className: 'bg-sky-50 text-sky-800 ring-sky-200' },
    config: { label: 'Configured', description: 'A value an administrator entered in the settings for this provider.', className: 'bg-slate-100 text-slate-700 ring-slate-300' },
    estimate: { label: 'Estimate', description: 'Calculated from usage and configured prices. Not a bill.', className: 'bg-amber-50 text-amber-800 ring-amber-300 outline outline-1 -outline-offset-2 outline-dashed outline-amber-500' },
    billed: { label: 'Actual billed', description: 'An amount the provider charged, as reported by the provider.', className: 'bg-emerald-50 text-emerald-800 ring-emerald-200' },
};
