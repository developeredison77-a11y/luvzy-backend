import { Link, router, usePage } from '@inertiajs/react';
import { ArrowRight, BarChart3, CalendarCheck2, CalendarDays, Coins, Gauge, PieChart, Sparkles, TicketCheck } from 'lucide-react';
import { useMemo, useState, type ComponentType } from 'react';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { Button, Card, EmptyState, MAX_WINDOW_DAYS, coin, daysBetween, explicitParams, fieldClass, shiftDay, shortDay, todayIn, weekdayLabel, type SpotlightFilters, type SpotlightMetrics } from './shared';

type Props = {
    metrics: SpotlightMetrics;
    trend: { date: string; bookings: number }[];
    upcomingAvailableDates: { date: string; gender: 'boy' | 'girl' }[];
    filters: SpotlightFilters;
    timezone: string;
};

const percent = (part: number, whole: number) => (whole > 0 ? Math.round((part / whole) * 100) : 0);

function Kpi({ label, value, hint, icon: Icon, accent }: { label: string; value: string | number; hint: string; icon: ComponentType<{ className?: string }>; accent: string }) {
    return <article className="flex min-w-0 flex-col rounded-2xl border border-[#e9e5f5] bg-gradient-to-br from-white to-violet-50/40 p-4 shadow-[0_12px_36px_-26px_rgba(52,31,94,.34)]">
        <div className="flex items-center justify-between gap-2"><p className="text-xs font-medium text-slate-500">{label}</p><span className={`grid size-8 place-items-center rounded-lg ${accent}`}><Icon className="size-4" /></span></div>
        <p className="mt-3 truncate text-[26px] font-semibold leading-none tracking-tight tabular-nums text-[#24134b]">{value}</p>
        <p className="mt-2 text-[11px] leading-4 text-slate-400">{hint}</p>
    </article>;
}

function Meter({ label, value, total, color }: { label: string; value: number; total: number; color: string }) {
    const share = percent(value, total);
    return <li>
        <div className="flex items-baseline justify-between gap-3 text-sm"><span className="text-slate-600">{label}</span><span className="tabular-nums"><strong className="font-semibold text-[#24134b]">{coin(value)}</strong><span className="ml-1.5 text-xs text-slate-400">{share}%</span></span></div>
        <div className="mt-1.5 h-2 overflow-hidden rounded-full bg-slate-100" aria-hidden="true"><div className={`h-full rounded-full ${color}`} style={{ width: `${share}%` }} /></div>
    </li>;
}

export default function OverviewTab({ metrics, trend, upcomingAvailableDates, filters, timezone }: Props) {
    const today = todayIn(timezone);
    const url = explicitParams(usePage().url);
    const custom = url.has('from') || url.has('to');
    const [from, setFrom] = useState(filters.from);
    const [to, setTo] = useState(filters.to);
    const visit = (params: Record<string, string>) => router.get('/admin/spotlight', { tab: 'dashboard', ...params }, { preserveScroll: true });
    const presets = [
        { label: 'Last 7 days', from: shiftDay(today, -6), to: today },
        { label: 'Last 30 days', from: shiftDay(today, -29), to: today },
        { label: 'Last 90 days', from: shiftDay(today, -89), to: today },
        { label: 'Next 30 days', from: today, to: shiftDay(today, 29) },
    ];
    const windowError = !from || !to ? 'Pick both dates.' : from > to ? '"From" must be on or before "To".' : daysBetween(from, to) > MAX_WINDOW_DAYS ? `Pick a window of ${MAX_WINDOW_DAYS} days or less.` : '';
    // The server reads next week's open dates only from slots inside the window, so they are reliable only when the window covers next week.
    const openDatesReliable = filters.from <= shiftDay(today, 1) && filters.to >= shiftDay(today, 7);
    const activePreset =custom ? presets.find((preset) => preset.from === filters.from && preset.to === filters.to)?.label : 'Default';
    const windowTotal = useMemo(() => trend.reduce((sum, item) => sum + item.bookings, 0), [trend]);
    const peak = useMemo(() => trend.reduce<{ date: string; bookings: number } | null>((best, item) => (item.bookings > (best?.bookings ?? 0) ? item : best), null), [trend]);
    const refundRate = percent(metrics.coinsRefunded, metrics.coinsCharged);
    const presetClass = (active: boolean) => `h-8 rounded-lg px-3 transition ${active ? 'bg-violet-700 text-white' : 'border border-[#e5e0f2] bg-white text-slate-600 hover:border-violet-200 hover:bg-violet-50 hover:text-violet-800'}`;

    return <div className="space-y-5">
        <section className={`flex flex-wrap items-end justify-between gap-4 rounded-2xl border border-[#e9e5f5] bg-white px-5 py-4 shadow-[0_12px_36px_-26px_rgba(52,31,94,.28)]`} aria-label="Reporting window">
            <div className="min-w-0">
                <p className="text-xs font-semibold text-slate-600">Reporting window</p>
                <p className="mt-0.5 text-sm font-semibold text-[#24134b]">{shortDay(filters.from)} – {shortDay(filters.to)} <span className="font-normal text-slate-400">· {trend.length} days</span></p>
                <div className="mt-3 flex flex-wrap gap-2">
                    <button type="button" onClick={() => visit({})} className={presetClass(activePreset === 'Default')}><span className="text-xs font-semibold">Default</span></button>
                    {presets.map((preset) => <button key={preset.label} type="button" onClick={() => visit({ from: preset.from, to: preset.to })} className={presetClass(activePreset === preset.label)}><span className="text-xs font-semibold">{preset.label}</span></button>)}
                </div>
            </div>
            <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => { event.preventDefault(); if (!windowError) visit({ from, to }); }}>
                <label className="grid gap-1"><span className="text-[11px] font-semibold text-slate-500">From</span><span className="text-sm"><input type="date" value={from} max={to || undefined} onChange={(event) => setFrom(event.target.value)} className={`${fieldClass} w-40`} /></span></label>
                <label className="grid gap-1"><span className="text-[11px] font-semibold text-slate-500">To</span><span className="text-sm"><input type="date" value={to} min={from || undefined} onChange={(event) => setTo(event.target.value)} className={`${fieldClass} w-40`} /></span></label>
                <Button type="submit" tone="secondary" disabled={Boolean(windowError) || (from === filters.from && to === filters.to)}>Apply</Button>
                {windowError && from && to && <p role="alert" className="basis-full text-right text-xs text-rose-700">{windowError}</p>}
            </form>
        </section>

        <section className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,190px),1fr))] gap-3" aria-label="Key figures">
            <Kpi label="Total bookings" value={coin(metrics.totalBookings)} hint="All time, boys and girls" icon={TicketCheck} accent="bg-violet-50 text-violet-700" />
            <Kpi label="Live today" value={coin(metrics.active)} hint="Bookings featured right now" icon={Sparkles} accent="bg-emerald-50 text-emerald-700" />
            <Kpi label="Upcoming" value={coin(metrics.upcoming)} hint="Confirmed with future dates" icon={CalendarDays} accent="bg-sky-50 text-sky-700" />
            <Kpi label="Net coins" value={coin(metrics.netCoins)} hint="Charged minus refunded, all time" icon={Coins} accent="bg-amber-50 text-amber-700" />
            <Kpi label="Occupancy" value={`${metrics.occupancyRate}%`} hint="Reserved slots in this window" icon={Gauge} accent="bg-fuchsia-50 text-fuchsia-700" />
        </section>

        <div className="grid gap-5 xl:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]">
            <Card title="Bookings trend" icon={BarChart3} description="New bookings per day, by the date they were made." action={<div className="flex gap-5 text-right"><div><p className="text-[11px] text-slate-400">In window</p><p className="text-sm font-semibold tabular-nums text-[#24134b]">{coin(windowTotal)}</p></div><div><p className="text-[11px] text-slate-400">Busiest day</p><p className="text-sm font-semibold text-[#24134b]">{peak ? `${shortDay(peak.date)} · ${peak.bookings}` : '—'}</p></div></div>}>
                {windowTotal === 0
                    ? <EmptyState icon={BarChart3} title="No bookings in this window" detail="Pick a longer or earlier reporting window to see activity." />
                    : <div role="img" aria-label={`Bar chart of daily bookings from ${shortDay(filters.from)} to ${shortDay(filters.to)}. ${windowTotal} bookings in total.`} className="h-64 min-w-0">
                        <ResponsiveContainer width="100%" height="100%">
                            <BarChart data={trend} margin={{ top: 4, right: 4, bottom: 0, left: -24 }}>
                                <CartesianGrid vertical={false} stroke="#f1eef9" />
                                <XAxis dataKey="date" tickFormatter={shortDay} tick={{ fill: '#9892a6', fontSize: 10 }} tickLine={false} axisLine={false} minTickGap={18} />
                                <YAxis allowDecimals={false} tick={{ fill: '#9892a6', fontSize: 10 }} tickLine={false} axisLine={false} />
                                <Tooltip cursor={{ fill: '#f5f3ff' }} labelFormatter={(value) => weekdayLabel(String(value))} formatter={(value) => [value, 'Bookings']} contentStyle={{ borderRadius: 12, border: '1px solid #e9e5f5', fontSize: 12 }} />
                                <Bar dataKey="bookings" fill="#6c4dff" radius={[4, 4, 0, 0]} maxBarSize={22} />
                            </BarChart>
                        </ResponsiveContainer>
                    </div>}
            </Card>

            <Card title="Coins" icon={Coins} description="Wallet entries for Spotlight, all time.">
                <dl className="space-y-3 text-sm">
                    <div className="flex items-baseline justify-between gap-3"><dt className="text-slate-500">Charged</dt><dd className="font-semibold tabular-nums text-[#24134b]">{coin(metrics.coinsCharged)}</dd></div>
                    <div className="flex items-baseline justify-between gap-3"><dt className="text-slate-500">Refunded</dt><dd className="font-semibold tabular-nums text-rose-700">− {coin(metrics.coinsRefunded)}</dd></div>
                    <div className="flex items-baseline justify-between gap-3 border-t border-slate-100 pt-3"><dt className="font-semibold text-slate-700">Net</dt><dd className="text-lg font-semibold tabular-nums text-[#24134b]">{coin(metrics.netCoins)}</dd></div>
                </dl>
                <div className="mt-5 rounded-xl bg-slate-50 p-3">
                    <div className="flex justify-between text-xs"><span className="text-slate-500">Refund rate</span><strong className="tabular-nums text-slate-700">{refundRate}%</strong></div>
                    <div className="mt-2 h-2 overflow-hidden rounded-full bg-white" aria-hidden="true"><div className="h-full rounded-full bg-rose-400" style={{ width: `${refundRate}%` }} /></div>
                </div>
            </Card>
        </div>

        <div className="grid gap-5 lg:grid-cols-3">
            <Card title="Booking status" icon={PieChart} description="Share of all bookings. A booking can be live and upcoming at once.">
                <ul className="space-y-4">
                    <Meter label="Live today" value={metrics.active} total={metrics.totalBookings} color="bg-emerald-500" />
                    <Meter label="Upcoming" value={metrics.upcoming} total={metrics.totalBookings} color="bg-sky-500" />
                    <Meter label="Completed" value={metrics.completed} total={metrics.totalBookings} color="bg-slate-400" />
                    <Meter label="Cancelled" value={metrics.cancelled} total={metrics.totalBookings} color="bg-rose-400" />
                </ul>
            </Card>

            <Card title="Who is featured" icon={TicketCheck} description="Boys buy Spotlight. Girls are chosen by the team.">
                <div className="flex h-3 overflow-hidden rounded-full bg-slate-100" aria-hidden="true">
                    <div className="bg-indigo-500" style={{ width: `${percent(metrics.boys, metrics.boys + metrics.girls)}%` }} />
                    <div className="bg-pink-400" style={{ width: `${percent(metrics.girls, metrics.boys + metrics.girls)}%` }} />
                </div>
                <dl className="mt-5 grid grid-cols-2 gap-3">
                    <div className="rounded-xl border border-indigo-100 bg-indigo-50/50 p-3"><dt className="flex items-center gap-1.5 text-xs text-indigo-700"><span className="size-2 rounded-full bg-indigo-500" />Boys</dt><dd className="mt-1 text-xl font-semibold tabular-nums text-[#24134b]">{coin(metrics.boys)}</dd></div>
                    <div className="rounded-xl border border-pink-100 bg-pink-50/50 p-3"><dt className="flex items-center gap-1.5 text-xs text-pink-700"><span className="size-2 rounded-full bg-pink-400" />Girls</dt><dd className="mt-1 text-xl font-semibold tabular-nums text-[#24134b]">{coin(metrics.girls)}</dd></div>
                </dl>
            </Card>

            <Card title="Open dates this week" icon={CalendarCheck2} description="Boys slots free to book in the next 7 days." action={<Link href="/admin/spotlight?tab=calendar" className="inline-flex items-center gap-1 text-xs font-semibold text-violet-700 hover:text-violet-900">Calendar<ArrowRight className="size-3.5" /></Link>}>
                {!openDatesReliable
                    ? <EmptyState icon={CalendarCheck2} title="Not covered by this window" detail="This window does not include the next 7 days. Choose Default or Next 30 days, or open the calendar." action={<Button tone="secondary" size="sm" onClick={() => visit({})}>Use default window</Button>} />
                    : upcomingAvailableDates.length === 0
                    ? <EmptyState icon={CalendarCheck2} title="Fully booked" detail="No open boys slots in the next seven days." />
                    : <ul className="grid grid-cols-2 gap-2">{upcomingAvailableDates.map((item) => <li key={`${item.date}-${item.gender}`} className="flex items-center gap-2 rounded-xl border border-emerald-100 bg-emerald-50/50 px-3 py-2 text-sm text-emerald-900"><span className="size-1.5 rounded-full bg-emerald-500" aria-hidden="true" />{weekdayLabel(item.date)}</li>)}</ul>}
            </Card>
        </div>
    </div>;
}
