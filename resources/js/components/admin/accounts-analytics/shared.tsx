import type { Metric, Source } from '@/types/accounts-analytics';
import { AlertCircle, Inbox, Loader2 } from 'lucide-react';
import type { ReactNode } from 'react';
import { formatValue, sourceMeta } from './format';

export const panelClass = 'min-w-0 rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-[0_12px_36px_-26px_rgba(52,31,94,.28)] sm:p-6';
export const inputClass = 'h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300 disabled:opacity-60';
export const labelClass = 'grid gap-1.5 text-[11px] font-semibold text-slate-500';
export const primaryButton = 'inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60';
export const secondaryButton = 'inline-flex h-10 items-center justify-center gap-2 rounded-xl border border-violet-200 bg-white px-4 text-[13px] font-semibold text-violet-800 hover:bg-violet-50 disabled:cursor-not-allowed disabled:opacity-60';
export const axisTick = { fill: '#9892a6', fontSize: 10 };
export const chartColors = { violet: '#6c4dff', teal: '#14b8a6', amber: '#f59e0b', rose: '#f43f5e', sky: '#0ea5e9', slate: '#94a3b8', emerald: '#10b981' };

export function SourceBadge({ source }: { source: Source }) {
    const meta = sourceMeta[source];
    return <span title={meta.description} className={`inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ring-inset ${meta.className}`}>{meta.label}</span>;
}

export function Panel({ title, description, action, children, id }: { title: string; description?: string; action?: ReactNode; children: ReactNode; id?: string }) {
    return <section className={panelClass} aria-labelledby={id}>
        <div className="flex flex-wrap items-start justify-between gap-3"><div className="min-w-0"><h2 id={id} className="text-sm font-semibold text-[#24134b]">{title}</h2>{description && <p className="mt-1 text-[11px] leading-4 text-slate-400">{description}</p>}</div>{action}</div>
        <div className="mt-4">{children}</div>
    </section>;
}

export function EmptyState({ message, detail }: { message: string; detail?: string }) {
    return <div className="grid h-full min-h-32 place-items-center rounded-xl border border-dashed border-slate-200 bg-slate-50/60 p-6 text-center"><div><span className="mx-auto grid size-10 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Inbox aria-hidden="true" className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">{message}</p>{detail && <p className="mt-1 text-xs text-slate-400">{detail}</p>}</div></div>;
}

export function LoadingState({ label = 'Loading…' }: { label?: string }) {
    return <div role="status" className="grid h-full min-h-32 place-items-center p-6 text-sm text-slate-500"><span className="inline-flex items-center gap-2"><Loader2 aria-hidden="true" className="size-4 animate-spin motion-reduce:animate-none" />{label}</span></div>;
}

export function ErrorState({ message, onRetry }: { message: string; onRetry?: () => void }) {
    return <div role="alert" className="grid min-h-32 place-items-center rounded-xl border border-rose-200 bg-rose-50 p-6 text-center"><div><AlertCircle aria-hidden="true" className="mx-auto size-5 text-rose-600" /><p className="mt-2 text-sm font-semibold text-rose-800">{message}</p>{onRetry && <button type="button" onClick={onRetry} className="mt-3 h-9 rounded-lg border border-rose-300 bg-white px-3 text-xs font-semibold text-rose-700">Try again</button>}</div></div>;
}

export function Notice({ tone = 'info', children }: { tone?: 'info' | 'warning'; children: ReactNode }) {
    const classes = tone === 'warning' ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-violet-100 bg-violet-50/60 text-slate-700';
    return <p className={`rounded-xl border px-3 py-2 text-xs leading-5 ${classes}`}>{children}</p>;
}

/** Fixed-height chart area that shows an empty state instead of an empty chart. */
export function ChartFrame({ empty, emptyMessage, height = 280, label, children }: { empty: boolean; emptyMessage: string; height?: number; label: string; children: ReactNode }) {
    return <div role="img" aria-label={label} style={{ height }} className="min-w-0">{empty ? <EmptyState message={emptyMessage} /> : children}</div>;
}

export function MetricCard({ metric }: { metric: Metric }) {
    const unavailable = metric.value === null;
    return <article className="flex min-w-0 flex-col rounded-2xl border border-[#e9e5f5] bg-gradient-to-br from-white to-violet-50/40 p-4 shadow-[0_12px_36px_-26px_rgba(52,31,94,.34)]">
        <div className="flex flex-wrap items-center justify-between gap-2"><p className="text-xs font-medium text-slate-500">{metric.label}</p><SourceBadge source={metric.source} /></div>
        {unavailable
            ? <><p className="mt-3 text-lg font-semibold leading-none text-slate-400">Unavailable</p><p className="mt-2 text-[11px] leading-4 text-slate-500">{metric.unavailableReason ?? 'No reason was provided.'}</p></>
            : <p className="mt-3 truncate text-[25px] font-semibold leading-none tracking-tight tabular-nums text-[#24134b]">{formatValue(metric.value as number, metric.unit)}</p>}
        {metric.kind === 'revenue' && <p className="mt-2 text-[10px] font-bold uppercase tracking-[.1em] text-emerald-700">Revenue</p>}
        {metric.kind === 'expense' && <p className="mt-2 text-[10px] font-bold uppercase tracking-[.1em] text-rose-700">Expense</p>}
        {metric.note && <p className="mt-2 text-[11px] leading-4 text-slate-400">{metric.note}</p>}
    </article>;
}

export function MetricGrid({ metrics, label, emptyMessage = 'No metrics to show.' }: { metrics: Metric[]; label: string; emptyMessage?: string }) {
    if (!metrics.length) return <EmptyState message={emptyMessage} />;
    return <div role="group" aria-label={label} className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,220px),1fr))] gap-3">{metrics.map((metric) => <MetricCard key={metric.key} metric={metric} />)}</div>;
}

export function TableShell({ label, minWidth = 640, children }: { label: string; minWidth?: number; children: ReactNode }) {
    return <div role="region" aria-label={`${label}. Scroll horizontally to view all columns.`} tabIndex={0} className="overflow-x-auto rounded-xl border border-slate-100"><table style={{ minWidth }} className="w-full text-left text-xs">{children}</table></div>;
}

export const thClass = 'px-3 py-2.5 text-[10px] font-bold uppercase tracking-[.1em] text-slate-400';
export const tdClass = 'px-3 py-2.5 text-slate-600';
