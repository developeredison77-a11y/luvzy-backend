import type { OverviewTab as OverviewData, Period, ProviderStatus } from '@/types/accounts-analytics';
import { Link } from '@inertiajs/react';
import { Bar, CartesianGrid, ComposedChart, Legend, Line, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { ConnectionBadge } from './ProviderStatusCard';
import { BASE_URL, periodQuery } from './PeriodFilter';
import { istDateTime, num, rupeesFromPaise, shortDate } from './format';
import { axisTick, ChartFrame, chartColors, MetricGrid, Notice, Panel } from './shared';

export default function OverviewTab({ data, providers, period }: { data: OverviewData; providers: ProviderStatus[]; period: Period }) {
    const revenueData = data.dailyRevenue.map((row) => ({ ...row, label: shortDate(row.date) }));
    const usageData = data.dailyUsage.map((row) => ({ ...row, label: shortDate(row.date) }));
    return <div className="space-y-5 sm:space-y-6">
        <Panel id="ov-providers" title="Provider status" description="Last successful sync per provider. Open a tab to sync or change settings.">
            <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">{providers.map((status) => <li key={status.provider} className="rounded-xl border border-slate-100 bg-slate-50/50 p-3">
                <div className="flex flex-wrap items-center justify-between gap-2"><Link href={`${BASE_URL}?${new URLSearchParams(periodQuery(status.provider, period)).toString()}`} className="text-sm font-semibold text-violet-700 underline-offset-4 hover:underline">{status.label}</Link><ConnectionBadge connection={status.connection} /></div>
                <p className="mt-2 text-[11px] text-slate-500">Last success: <span className="font-semibold text-slate-700">{istDateTime(status.lastSuccessAt)}</span></p>
            </li>)}</ul>
        </Panel>

        <Panel id="ov-revenue" title="Revenue" description="Money received from members through the payment gateway. This is income, not a cost."><MetricGrid metrics={data.revenue} label="Revenue metrics" emptyMessage="No revenue figures for this period." /></Panel>
        <Panel id="ov-billed" title="Actual billed costs" description="Amounts providers actually charged, as the providers report them."><MetricGrid metrics={data.billed} label="Billed cost metrics" emptyMessage="No billed amounts are available." /></Panel>
        <Panel id="ov-estimates" title="Estimates" description="Calculated from usage and the prices configured in settings. These are not bills."><MetricGrid metrics={data.estimates} label="Estimated cost metrics" emptyMessage="No estimates are available." /></Panel>
        <Panel id="ov-usage" title="Usage" description="Volumes used, from provider reports or LUVZY records as labelled."><MetricGrid metrics={data.usage} label="Usage metrics" emptyMessage="No usage figures for this period." /></Panel>
        <Panel id="ov-balances" title="Balances" description="Prepaid balances reported by the provider."><MetricGrid metrics={data.balances} label="Balance metrics" emptyMessage="No balances are available." /></Panel>

        <div className="grid min-w-0 gap-5 xl:grid-cols-2">
            <Panel id="ov-rev-chart" title="Payment volume per day (revenue)" description="Captured payments per IST day, from the payment provider.">
                <ChartFrame label="Daily captured payment volume" empty={!revenueData.some((row) => row.capturedPaise !== null)} emptyMessage="No payment volume synced for this period.">
                    <ResponsiveContainer width="100%" height="100%"><ComposedChart data={revenueData} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={24} tick={axisTick} /><YAxis tickLine={false} axisLine={false} width={56} tick={axisTick} tickFormatter={(value: number) => `₹${num(value / 100)}`} /><Tooltip formatter={(value) => rupeesFromPaise(Number(value))} /><Bar dataKey="capturedPaise" name="Captured (revenue)" fill={chartColors.emerald} radius={[4, 4, 0, 0]} /></ComposedChart></ResponsiveContainer>
                </ChartFrame>
            </Panel>
            <Panel id="ov-usage-chart" title="SMS and video usage per day" description="SMS sent (app-recorded) and Agora standard minutes (estimate from provider usage, UTC days).">
                <ChartFrame label="Daily SMS sent and Agora standard minutes" empty={!usageData.some((row) => (row.smsSent ?? 0) > 0 || (row.agoraStandardMinutes ?? 0) > 0)} emptyMessage="No usage recorded for this period.">
                    <ResponsiveContainer width="100%" height="100%"><ComposedChart data={usageData} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={24} tick={axisTick} /><YAxis yAxisId="sms" allowDecimals={false} tickLine={false} axisLine={false} width={42} tick={axisTick} /><YAxis yAxisId="min" orientation="right" tickLine={false} axisLine={false} width={48} tick={axisTick} /><Tooltip /><Legend /><Bar yAxisId="sms" dataKey="smsSent" name="SMS sent" fill={chartColors.sky} radius={[4, 4, 0, 0]} /><Line yAxisId="min" type="monotone" dataKey="agoraStandardMinutes" name="Agora standard minutes (estimate)" stroke={chartColors.amber} strokeWidth={2} dot={false} strokeDasharray="5 3" connectNulls={false} /></ComposedChart></ResponsiveContainer>
                </ChartFrame>
            </Panel>
        </div>
        <Notice>Revenue and costs are never netted here. No profit or margin is calculated, because the provider figures use different currencies, days and levels of certainty.</Notice>
    </div>;
}
