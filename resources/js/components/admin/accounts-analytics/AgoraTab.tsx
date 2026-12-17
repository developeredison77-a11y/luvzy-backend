import type { AgoraTab as AgoraData } from '@/types/accounts-analytics';
import { Bar, BarChart, CartesianGrid, ComposedChart, Legend, Line, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { num, shortDate } from './format';
import { axisTick, ChartFrame, chartColors, EmptyState, MetricGrid, Notice, Panel, SourceBadge, TableShell, tdClass, thClass } from './shared';

export default function AgoraTab({ data }: { data: AgoraData }) {
    const { quota } = data;
    const daily = data.daily.map((row) => ({ ...row, label: shortDate(row.date) }));
    const callsDaily = data.calls.daily.map((row) => ({ ...row, label: shortDate(row.date) }));
    const percent = quota.percent === null ? null : Math.min(100, quota.percent);
    const barColor = (quota.percent ?? 0) >= 90 ? 'bg-rose-500' : (quota.percent ?? 0) >= 75 ? 'bg-amber-500' : 'bg-violet-500';
    const { comparison } = data;

    return <div className="space-y-5 sm:space-y-6">
        <Panel id="agora-quota" title={`Free quota, ${quota.month}`} description={`Agora project ${data.project ? `${data.project.name} (${data.project.id})` : 'not resolved yet'}. Data through ${data.dataThrough ?? 'no sync yet'}. Months and days follow Agora (UTC), not IST.`}
            action={<SourceBadge source="estimate" />}>
            {!quota.applicable ? <Notice>The package is set to paid, so no free quota applies. Switch the package in settings if the project is on the free plan.</Notice> : quota.usedStandardMinutes === null ? <EmptyState message="Quota usage is unavailable" detail="No Agora usage has been synced for this month yet." /> : <>
                <div className="flex flex-wrap items-end justify-between gap-2"><p className="text-2xl font-semibold tabular-nums text-[#24134b]">{num(quota.usedStandardMinutes, 1)} <span className="text-sm font-medium text-slate-500">of {num(quota.freeMinutes)} standard minutes</span></p><p className="text-lg font-semibold tabular-nums text-slate-700">{quota.percent === null ? '—' : `${num(quota.percent, 1)}%`}</p></div>
                <div role="progressbar" aria-label="Free quota used this month" aria-valuemin={0} aria-valuemax={100} aria-valuenow={percent ?? 0} className="mt-3 h-3 overflow-hidden rounded-full bg-slate-100"><div style={{ width: `${percent ?? 0}%` }} className={`h-full rounded-full ${barColor}`} /></div>
                <dl className="mt-3 grid gap-3 text-xs sm:grid-cols-2"><div><dt className="text-slate-500">Remaining</dt><dd className="mt-1 font-semibold text-slate-700">{quota.remainingMinutes === null ? 'Unavailable' : `${num(quota.remainingMinutes, 1)} standard minutes`}</dd></div><div><dt className="text-slate-500">Projected month end</dt><dd className="mt-1 font-semibold text-slate-700">{quota.projectedStandardMinutes === null ? 'Unavailable: not enough data this month' : `${num(quota.projectedStandardMinutes, 1)} standard minutes`}</dd></div></dl>
            </>}
        </Panel>

        <Panel id="agora-usage" title="Usage reported by Agora" description="Minutes per tier, summed from Agora usage data."><MetricGrid metrics={data.usage} label="Agora usage metrics" emptyMessage="No Agora usage for this period." /></Panel>
        <Panel id="agora-estimates" title="Cost estimates" description="Calculated from usage and the prices in settings. Agora has no billing API, so there is no actual billed figure here. Check the Agora Console invoice.">
            <MetricGrid metrics={data.estimates} label="Agora cost estimates" emptyMessage="No estimates are available." />
            {!data.estimateComplete && <div className="mt-3"><Notice tone="warning">Usage from the start of the month is missing, so the billable-after-free-minutes estimate may be too low.</Notice></div>}
        </Panel>
        {data.notes.length > 0 && <Panel id="agora-notes" title="Notes and assumptions"><ul className="list-disc space-y-1.5 pl-5 text-xs leading-5 text-slate-600">{data.notes.map((note) => <li key={note}>{note}</li>)}</ul></Panel>}

        <Panel id="agora-daily" title="Daily usage by tier (minutes)" description="Agora UTC days. Unmapped means a usage field with no tier in settings.">
            <ChartFrame label="Daily Agora minutes per tier" empty={!daily.some((row) => (row.standard ?? 0) > 0 || (row.audio ?? 0) > 0)} emptyMessage="No Agora usage in this period.">
                <ResponsiveContainer width="100%" height="100%"><ComposedChart data={daily} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={24} tick={axisTick} /><YAxis tickLine={false} axisLine={false} width={48} tick={axisTick} /><Tooltip /><Legend />
                    <Bar dataKey="audio" name="Audio" stackId="m" fill={chartColors.violet} /><Bar dataKey="hd" name="HD" stackId="m" fill={chartColors.teal} /><Bar dataKey="fhd" name="Full HD" stackId="m" fill={chartColors.sky} /><Bar dataKey="k2" name="2K" stackId="m" fill={chartColors.amber} /><Bar dataKey="k2Plus" name="2K+" stackId="m" fill={chartColors.rose} /><Bar dataKey="unmapped" name="Unmapped" stackId="m" fill={chartColors.slate} />
                    <Line type="monotone" dataKey="standard" name="Standard minutes (estimate)" stroke="#24134b" strokeWidth={2} dot={false} strokeDasharray="5 3" /></ComposedChart></ResponsiveContainer>
            </ChartFrame>
            {daily.length > 0 && <details className="mt-4"><summary className="cursor-pointer text-xs font-semibold text-violet-700">Show daily table</summary><div className="mt-3"><TableShell label="Agora daily usage" minWidth={640}><thead className="bg-slate-50/70"><tr><th scope="col" className={thClass}>Date (UTC)</th>{['Audio', 'HD', 'Full HD', '2K', '2K+', 'Unmapped', 'Standard'].map((head) => <th key={head} scope="col" className={`${thClass} text-right`}>{head}</th>)}</tr></thead><tbody className="divide-y divide-slate-100">{data.daily.map((row) => <tr key={row.date}><th scope="row" className={`${tdClass} font-medium`}>{row.date}</th>{[row.audio, row.hd, row.fhd, row.k2, row.k2Plus, row.unmapped, row.standard].map((value, index) => <td key={index} className={`${tdClass} text-right tabular-nums`}>{value === null ? '—' : num(value, 1)}</td>)}</tr>)}</tbody></TableShell></div></details>}
        </Panel>

        <Panel id="agora-calls" title="Calls in the LUVZY app" description="Counted from LUVZY call records, so they can differ from Agora usage."><MetricGrid metrics={data.calls.metrics} label="App call metrics" emptyMessage="No calls in this period." />
            <div className="mt-4"><ChartFrame label="Daily calls and duration" height={240} empty={!callsDaily.some((row) => row.total > 0)} emptyMessage="No calls in this period.">
                <ResponsiveContainer width="100%" height="100%"><BarChart data={callsDaily} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={24} tick={axisTick} /><YAxis allowDecimals={false} tickLine={false} axisLine={false} width={42} tick={axisTick} /><Tooltip /><Legend /><Bar dataKey="completed" name="Completed calls" fill={chartColors.violet} radius={[4, 4, 0, 0]} /><Bar dataKey="total" name="All calls" fill={chartColors.slate} radius={[4, 4, 0, 0]} /></BarChart></ResponsiveContainer>
            </ChartFrame></div>
        </Panel>

        <Panel id="agora-compare" title="Agora minutes compared with app call minutes" action={<SourceBadge source="estimate" />}>
            {comparison.agoraMinutes === null ? <EmptyState message="Comparison unavailable" detail={comparison.note} /> : <>
                <dl className="grid gap-3 text-xs sm:grid-cols-3"><div><dt className="text-slate-500">Agora total minutes</dt><dd className="mt-1 text-lg font-semibold tabular-nums text-[#24134b]">{num(comparison.agoraMinutes, 1)}</dd></div><div><dt className="text-slate-500">App participant minutes</dt><dd className="mt-1 text-lg font-semibold tabular-nums text-[#24134b]">{num(comparison.appParticipantMinutes, 1)}</dd></div><div><dt className="text-slate-500">Ratio</dt><dd className="mt-1 text-lg font-semibold tabular-nums text-[#24134b]">{comparison.ratio === null ? 'Unavailable' : num(comparison.ratio, 2)}</dd></div></dl>
                <p className="mt-3 text-xs leading-5 text-slate-500">{comparison.note}</p></>}
        </Panel>
    </div>;
}
