import AdminDatePicker from '@/components/admin/AdminDatePicker';
import { router, usePage } from '@inertiajs/react';
import { RotateCw } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';

type Filters = { from: string; to: string; minDate: string; maxDate: string };

export default function AnalyticsFilterBar({ filters }: { filters: Filters }) {
    const { props } = usePage<{ errors?: Record<string, string | string[]> }>();
    const [from, setFrom] = useState(filters.from);
    const [to, setTo] = useState(filters.to);
    const formError = Object.values(props.errors ?? {}).flat().join(' ');

    useEffect(() => {
        setFrom(filters.from);
        setTo(filters.to);
    }, [filters]);

    const apply = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        router.get('/admin/dashboard', { from, to }, { preserveState: true, preserveScroll: true, replace: true });
    };

    return <form noValidate onSubmit={apply} aria-label="Dashboard date range" className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-[0_12px_36px_-24px_rgba(52,31,94,.28)] sm:p-5">
        <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div className="grid min-w-0 flex-1 gap-3 sm:grid-cols-2 sm:max-w-2xl">
                <label className="grid min-w-0 gap-1.5 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                    Start date
                    <AdminDatePicker ariaLabel="Dashboard start date" value={from} min={filters.minDate} max={to} onChange={setFrom} />
                </label>
                <label className="grid min-w-0 gap-1.5 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                    End date
                    <AdminDatePicker ariaLabel="Dashboard end date" value={to} min={from} max={filters.maxDate} onChange={setTo} />
                </label>
            </div>
            <div className="flex items-center justify-between gap-3 sm:justify-end">
                <p className="text-[11px] text-slate-400">All charts use this date range.</p>
                <div className="flex shrink-0 items-center gap-2">
                    <button type="button" onClick={() => router.reload()} aria-label="Refresh dashboard" title="Refresh dashboard" className="grid size-10 place-items-center rounded-xl border border-slate-200 text-slate-600 hover:bg-violet-50 hover:text-violet-700"><RotateCw aria-hidden="true" className="size-4" /></button>
                    <button type="submit" disabled={!from || !to || from > to} className="h-10 rounded-xl bg-[#6c4dff] px-4 text-xs font-semibold text-white transition hover:bg-[#5438e5] disabled:cursor-not-allowed disabled:opacity-50">Apply dates</button>
                </div>
            </div>
        </div>
        {formError && <p role="alert" className="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800">{formError}</p>}
    </form>;
}
