import AdminDatePicker from '@/components/admin/AdminDatePicker';
import type { Period, TabKey } from '@/types/accounts-analytics';
import { router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { presets } from './format';
import { labelClass, primaryButton } from './shared';

export const BASE_URL = '/admin/accounts-analytics';

/** The server rejects custom ranges longer than this many days (inclusive). */
const MAX_RANGE_DAYS = 366;

function rangeDays(from: string, to: string): number {
    const start = Date.parse(`${from}T00:00:00Z`);
    const end = Date.parse(`${to}T00:00:00Z`);
    return Number.isNaN(start) || Number.isNaN(end) ? 0 : Math.round((end - start) / 86_400_000) + 1;
}

/** Why a custom range cannot be applied, or null when it can. */
function rangeProblem(from: string, to: string): string | null {
    if (!from || !to) return 'Pick a start date and an end date.';
    if (to < from) return 'The end date must not be before the start date.';
    if (rangeDays(from, to) > MAX_RANGE_DAYS) return `Choose a range of at most ${MAX_RANGE_DAYS} days.`;
    return null;
}

/** Query for a tab link or a period change. Tab-specific filters (SMS log page and filters) are intentionally dropped. */
export function periodQuery(tab: TabKey, period: Pick<Period, 'preset' | 'from' | 'to'>, preset = period.preset, from = period.from, to = period.to): Record<string, string> {
    return preset === 'custom' ? { tab, preset, from, to } : { tab, preset };
}

export default function PeriodFilter({ tab, period }: { tab: TabKey; period: Period }) {
    const [from, setFrom] = useState(period.from);
    const [to, setTo] = useState(period.to);
    const [custom, setCustom] = useState(period.preset === 'custom');
    const serverErrors = (usePage().props as { errors?: Record<string, string> }).errors ?? {};
    const serverMessage = [serverErrors.from, serverErrors.to].filter(Boolean).join(' ');
    useEffect(() => { setFrom(period.from); setTo(period.to); setCustom(period.preset === 'custom'); }, [period.from, period.to, period.preset]);

    const visit = (query: Record<string, string>) => router.get(BASE_URL, query, { preserveState: true, preserveScroll: true, replace: true });
    const choose = (key: string) => {
        if (key === 'custom') { setCustom(true); return; }
        setCustom(false);
        visit(periodQuery(tab, period, key));
    };
    const problem = rangeProblem(from, to);
    const invalid = problem !== null;

    return <section aria-label="Date range" className="rounded-2xl border border-[#e9e5f5] bg-white p-3 shadow-sm sm:p-4">
        <div className="flex flex-wrap items-end justify-between gap-3">
            <div role="group" aria-label="Date presets" className="flex flex-wrap gap-2">{presets.map((preset) => {
                const active = preset.key === 'custom' ? custom : !custom && period.preset === preset.key;
                return <button key={preset.key} type="button" aria-pressed={active} onClick={() => choose(preset.key)} className={`h-10 rounded-xl px-3 text-[13px] font-semibold ${active ? 'bg-violet-700 text-white' : 'border border-violet-100 bg-white text-violet-800 hover:bg-violet-50'}`}>{preset.label}</button>;
            })}</div>
            <p className="text-xs text-slate-500">Showing <span className="font-semibold text-slate-700">{period.from}</span> to <span className="font-semibold text-slate-700">{period.to}</span> ({period.days} {period.days === 1 ? 'day' : 'days'}, IST)</p>
        </div>
        {custom && <form noValidate onSubmit={(event) => { event.preventDefault(); if (!invalid) visit(periodQuery(tab, period, 'custom', from, to)); }} className="mt-3 flex flex-wrap items-end gap-3 border-t border-slate-100 pt-3">
            <label className={labelClass}>From (IST)<AdminDatePicker ariaLabel="From date, IST" value={from} min={period.minDate} max={to || period.maxDate} onChange={setFrom} /></label>
            <label className={labelClass}>To (IST)<AdminDatePicker ariaLabel="To date, IST" value={to} min={from || period.minDate} max={period.maxDate} onChange={setTo} invalid={Boolean(from && to && problem)} /></label>
            <button type="submit" disabled={invalid} className={primaryButton}>Apply range</button>
            {problem ? <p role="alert" className="text-xs text-rose-700">{problem}</p> : serverMessage && <p role="alert" className="text-xs text-rose-700">{serverMessage}</p>}
        </form>}
    </section>;
}
