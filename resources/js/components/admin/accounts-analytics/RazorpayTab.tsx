import type { Period, RazorpayTab as RazorpayData } from '@/types/accounts-analytics';
import { Bar, CartesianGrid, ComposedChart, Legend, Line, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { num, rupeesFromPaise, shortDate, titleCase } from './format';
import RazorpayTransactionsTable from './RazorpayTransactionsTable';
import { axisTick, ChartFrame, chartColors, EmptyState, MetricGrid, Notice, Panel, SourceBadge, TableShell, tdClass, thClass } from './shared';

const money = (value: number | null) => value === null ? 'Unavailable' : rupeesFromPaise(value);

export default function RazorpayTab({ data, period, canViewUsers }: { data: RazorpayData; period: Period; canViewUsers: boolean }) {
    const daily = data.daily.map((row) => ({ ...row, label: shortDate(row.date) }));
    const { reconciliation: recon, settlements } = data;
    const diffClass = (value: number | null) => value === null ? 'text-slate-400' : value === 0 ? 'text-emerald-700' : 'text-rose-700 font-semibold';

    return <div className="space-y-5 sm:space-y-6">
        <div className="flex flex-wrap items-center gap-2 text-xs text-slate-600">
            {data.mode ? <span className={`rounded-full px-2.5 py-1 text-[11px] font-bold uppercase ring-1 ring-inset ${data.mode === 'live' ? 'bg-emerald-50 text-emerald-700 ring-emerald-200' : 'bg-amber-50 text-amber-800 ring-amber-200'}`}>{data.mode} mode</span> : <span className="rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-semibold text-slate-600">Mode unknown</span>}
            <span>Currency {data.currency}. Data through <strong>{data.dataThrough ?? 'no sync yet'}</strong>. Days follow IST.</span>
            {data.mode === 'test' && <span className="text-amber-800">Test mode figures are not real money.</span>}
        </div>

        <Panel id="rzp-metrics" title="Payments" description="Payment volume is revenue received from members. Gateway charges are the actual fees billed by Razorpay and include GST."><MetricGrid metrics={data.metrics} label="Razorpay metrics" emptyMessage="No Razorpay data for this period. Run a sync first." /></Panel>

        <Panel id="rzp-daily" title="Daily payment volume (revenue)" description="Captured amount per day, with failed attempts.">
            <ChartFrame label="Daily captured volume and failed payments" empty={!daily.some((row) => row.attemptedCount > 0 || row.capturedPaise > 0)} emptyMessage="No payments in this period.">
                <ResponsiveContainer width="100%" height="100%"><ComposedChart data={daily} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={24} tick={axisTick} /><YAxis yAxisId="amt" tickLine={false} axisLine={false} width={56} tick={axisTick} tickFormatter={(value: number) => `₹${num(value / 100)}`} /><YAxis yAxisId="cnt" orientation="right" allowDecimals={false} tickLine={false} axisLine={false} width={36} tick={axisTick} /><Tooltip formatter={(value, name) => name === 'Failed payments' ? num(Number(value)) : rupeesFromPaise(Number(value))} /><Legend />
                    <Bar yAxisId="amt" dataKey="capturedPaise" name="Captured (revenue)" fill={chartColors.emerald} radius={[4, 4, 0, 0]} /><Bar yAxisId="amt" dataKey="refundsProcessedPaise" name="Refunds processed" fill={chartColors.amber} radius={[4, 4, 0, 0]} /><Line yAxisId="cnt" type="monotone" dataKey="failedCount" name="Failed payments" stroke={chartColors.rose} strokeWidth={2} dot={false} /></ComposedChart></ResponsiveContainer>
            </ChartFrame>
        </Panel>

        <div className="grid min-w-0 gap-5 xl:grid-cols-2">
            <Panel id="rzp-method" title="By payment method" action={<SourceBadge source="provider" />}>
                {data.byMethod.length ? <TableShell label="Payments by method" minWidth={320}><thead className="bg-slate-50/70"><tr><th scope="col" className={thClass}>Method</th><th scope="col" className={`${thClass} text-right`}>Payments</th><th scope="col" className={`${thClass} text-right`}>Captured amount</th></tr></thead><tbody className="divide-y divide-slate-100">{data.byMethod.map((row) => <tr key={row.method}><th scope="row" className={`${tdClass} font-medium capitalize`}>{row.method}</th><td className={`${tdClass} text-right tabular-nums`}>{num(row.count)}</td><td className={`${tdClass} text-right tabular-nums`}>{rupeesFromPaise(row.amountPaise)}</td></tr>)}</tbody></TableShell> : <EmptyState message="No payments by method" />}
            </Panel>
            <Panel id="rzp-status" title="By payment status" action={<SourceBadge source="provider" />}>
                {data.byStatus.length ? <TableShell label="Payments by status" minWidth={260}><thead className="bg-slate-50/70"><tr><th scope="col" className={thClass}>Status</th><th scope="col" className={`${thClass} text-right`}>Payments</th></tr></thead><tbody className="divide-y divide-slate-100">{data.byStatus.map((row) => <tr key={row.status}><th scope="row" className={`${tdClass} font-medium capitalize`}>{titleCase(row.status)}</th><td className={`${tdClass} text-right tabular-nums`}>{num(row.count)}</td></tr>)}</tbody></TableShell> : <EmptyState message="No payments by status" />}
            </Panel>
            <Panel id="rzp-refunds" title="Refunds" action={<SourceBadge source="provider" />}>
                {data.refunds.length ? <TableShell label="Refunds by status" minWidth={320}><thead className="bg-slate-50/70"><tr><th scope="col" className={thClass}>Status</th><th scope="col" className={`${thClass} text-right`}>Refunds</th><th scope="col" className={`${thClass} text-right`}>Amount</th></tr></thead><tbody className="divide-y divide-slate-100">{data.refunds.map((row) => <tr key={row.status}><th scope="row" className={`${tdClass} font-medium capitalize`}>{row.status}</th><td className={`${tdClass} text-right tabular-nums`}>{num(row.count)}</td><td className={`${tdClass} text-right tabular-nums`}>{rupeesFromPaise(row.amountPaise)}</td></tr>)}</tbody></TableShell> : <EmptyState message="No refunds in this period" />}
            </Panel>
            <Panel id="rzp-settlements" title="Settlements" action={<SourceBadge source="provider" />}>
                {settlements.count === 0 ? <EmptyState message="No settlements in this period" detail={data.mode === 'test' ? 'Test mode has no settlements.' : undefined} /> : <>
                    <dl className="grid gap-3 text-xs sm:grid-cols-2"><div><dt className="text-slate-500">Settlements</dt><dd className="mt-1 text-lg font-semibold tabular-nums text-[#24134b]">{num(settlements.count)}</dd></div><div><dt className="text-slate-500">Amount settled</dt><dd className="mt-1 text-lg font-semibold tabular-nums text-[#24134b]">{rupeesFromPaise(settlements.amountPaise)}</dd></div><div><dt className="text-slate-500">Fees</dt><dd className="mt-1 font-semibold tabular-nums text-slate-700">{rupeesFromPaise(settlements.feesPaise)}</dd></div><div><dt className="text-slate-500">Of which GST</dt><dd className="mt-1 font-semibold tabular-nums text-slate-700">{rupeesFromPaise(settlements.taxPaise)}</dd></div></dl>
                    {settlements.byStatus.length > 0 && <p className="mt-3 text-xs text-slate-500">{settlements.byStatus.map((row) => `${titleCase(row.status)}: ${num(row.count)}`).join(' · ')}</p>}</>}
            </Panel>
        </div>

        <Panel id="rzp-recon" title="Reconciliation with LUVZY purchases" description="Razorpay captured payments compared with coin purchases LUVZY credited, per IST day." action={<span className="flex gap-1.5"><SourceBadge source="provider" /><SourceBadge source="app" /></span>}>
            {recon.rows.length === 0 ? <EmptyState message="Nothing to reconcile in this period" /> : <TableShell label="Reconciliation by day" minWidth={760}>
                <thead className="bg-slate-50/70"><tr><th scope="col" className={thClass}>Date</th><th scope="col" className={`${thClass} text-right`}>Razorpay captured</th><th scope="col" className={`${thClass} text-right`}>Razorpay count</th><th scope="col" className={`${thClass} text-right`}>LUVZY credited</th><th scope="col" className={`${thClass} text-right`}>LUVZY count</th><th scope="col" className={`${thClass} text-right`}>Difference</th><th scope="col" className={`${thClass} text-right`}>Count diff</th></tr></thead>
                <tbody className="divide-y divide-slate-100">{recon.rows.map((row) => <tr key={row.date}><th scope="row" className={`${tdClass} font-medium`}>{row.date}</th><td className={`${tdClass} text-right tabular-nums`}>{money(row.apiCapturedPaise)}</td><td className={`${tdClass} text-right tabular-nums`}>{row.apiCapturedCount === null ? '—' : num(row.apiCapturedCount)}</td><td className={`${tdClass} text-right tabular-nums`}>{rupeesFromPaise(row.appPaidPaise)}</td><td className={`${tdClass} text-right tabular-nums`}>{num(row.appPaidCount)}</td><td className={`${tdClass} text-right tabular-nums ${diffClass(row.diffPaise)}`}>{row.diffPaise === null ? 'Not synced' : rupeesFromPaise(row.diffPaise)}</td><td className={`${tdClass} text-right tabular-nums ${diffClass(row.diffCount)}`}>{row.diffCount === null ? '—' : num(row.diffCount)}</td></tr>)}</tbody>
                <tfoot className="border-t border-slate-200 bg-slate-50/70 font-semibold"><tr><th scope="row" className={tdClass}>Total (synced days)</th><td className={`${tdClass} text-right tabular-nums`}>{money(recon.totals.apiCapturedPaise)}</td><td className={tdClass} /><td className={`${tdClass} text-right tabular-nums`}>{rupeesFromPaise(recon.totals.appPaidPaise)}</td><td className={tdClass} /><td className={`${tdClass} text-right tabular-nums ${diffClass(recon.totals.diffPaise)}`}>{money(recon.totals.diffPaise)}</td><td className={tdClass} /></tr></tfoot>
            </TableShell>}
            <p className="mt-3 text-xs leading-5 text-slate-500">{recon.note}</p>
        </Panel>

        <RazorpayTransactionsTable config={data.transactions} period={period} canViewUsers={canViewUsers} mode={data.mode} />

        <Notice>Gateway charges already include GST. GST is shown as "of which" and is never added on top.</Notice>
    </div>;
}
