import AdminTablePagination from '@/components/admin/AdminTablePagination';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import type { ApiTxtTab as ApiTxtData, Period, TabKey } from '@/types/accounts-analytics';
import { router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Bar, BarChart, CartesianGrid, Legend, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { istDateTime, num, rupees, shortDate, titleCase } from './format';
import { BASE_URL, periodQuery } from './PeriodFilter';
import { axisTick, ChartFrame, chartColors, EmptyState, inputClass, labelClass, MetricGrid, Notice, Panel, primaryButton, SourceBadge, TableShell, tdClass, thClass } from './shared';

const deliveryClass: Record<string, string> = { delivered: 'text-emerald-700', failed: 'text-rose-700', pending: 'text-amber-700', unknown: 'text-slate-500' };

export default function ApiTxtTab({ data, period, tab }: { data: ApiTxtData; period: Period; tab: TabKey }) {
    const { balance, webhook, logs, logFilters } = data;
    const [status, setStatus] = useState(logFilters.sms_status ?? '');
    const [delivery, setDelivery] = useState(logFilters.sms_delivery ?? '');
    const [purpose, setPurpose] = useState(logFilters.sms_purpose ?? '');
    const [last4, setLast4] = useState(logFilters.sms_last4 ?? '');
    const [last4Error, setLast4Error] = useState('');
    const daily = data.daily.map((row) => ({ ...row, label: shortDate(row.date) }));
    const history = data.balanceHistory.map((row) => ({ ...row, label: shortDate(row.date) }));

    const search = (event?: FormEvent) => {
        event?.preventDefault();
        if (last4 && !/^\d{4}$/.test(last4)) { setLast4Error('Enter exactly 4 digits.'); return; }
        setLast4Error('');
        const filters = { sms_status: status, sms_delivery: delivery, sms_purpose: purpose.trim(), sms_last4: last4 };
        router.get(BASE_URL, { ...periodQuery(tab, period), ...Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== '')) }, { preserveState: true, preserveScroll: true, replace: true });
    };
    const clear = () => { setStatus(''); setDelivery(''); setPurpose(''); setLast4(''); setLast4Error(''); router.get(BASE_URL, periodQuery(tab, period), { preserveState: true, preserveScroll: true, replace: true }); };

    return <div className="space-y-5 sm:space-y-6">
        <Panel id="sms-balance" title="Account balance" description="Prepaid balance reported by the APITXT balance API at the last sync." action={<SourceBadge source="provider" />}>
            {balance.value === null ? <EmptyState message="Balance unavailable" detail={balance.unavailableReason ?? 'No balance has been synced yet, or the provider is not configured.'} /> : <>
                <p className="text-3xl font-semibold tabular-nums text-[#24134b]">{balance.currency && balance.currency.toUpperCase() !== 'INR' ? `${num(balance.value, 2)} ${balance.currency}` : rupees(balance.value)}</p>
                <p className="mt-1 text-xs text-slate-500">Fetched {istDateTime(balance.fetchedAt)}</p>{balance.note && <p className="mt-1 text-xs text-amber-700">{balance.note}</p>}</>}
            <p className="mt-3 text-xs text-slate-500">Balance consumed is not shown: top-ups are unknown, so the figure would be invented.</p>
        </Panel>

        <Panel id="sms-metrics" title="SMS volume, delivery and cost" description="Sends are counted by LUVZY. Delivery results come from the provider delivery webhook. Charged amounts are what the provider billed per message.">
            <MetricGrid metrics={data.metrics} label="SMS metrics" emptyMessage="No SMS activity in this period." />
            <div className="mt-3 flex flex-wrap items-center gap-2 text-xs text-slate-600">{webhook.configured ? <span>Delivery webhook last received: <strong>{istDateTime(webhook.lastReceivedAt)}</strong></span> : <Notice tone="warning">The delivery webhook is not configured, so delivery figures stay pending or unavailable.</Notice>}</div>
            {webhook.silent && webhook.silentMessage && <div className="mt-2"><Notice tone="warning">{webhook.silentMessage}</Notice></div>}
        </Panel>

        <div className="grid min-w-0 gap-5 xl:grid-cols-2">
            <Panel id="sms-daily" title="SMS per day" description="Sent, delivered and failed, by IST day.">
                <ChartFrame label="Daily SMS sent, delivered and failed" empty={!daily.some((row) => row.sent + row.sendFailed > 0)} emptyMessage="No SMS in this period.">
                    <ResponsiveContainer width="100%" height="100%"><BarChart data={daily} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={24} tick={axisTick} /><YAxis allowDecimals={false} tickLine={false} axisLine={false} width={42} tick={axisTick} /><Tooltip /><Legend />
                        <Bar dataKey="delivered" name="Delivered" stackId="s" fill={chartColors.emerald} /><Bar dataKey="pending" name="Pending" stackId="s" fill={chartColors.amber} /><Bar dataKey="unknown" name="Unknown" stackId="s" fill={chartColors.slate} /><Bar dataKey="deliveryFailed" name="Delivery failed" stackId="s" fill={chartColors.rose} /><Bar dataKey="sendFailed" name="Send failed" stackId="s" fill="#9f1239" radius={[4, 4, 0, 0]} /></BarChart></ResponsiveContainer>
                </ChartFrame>
            </Panel>
            <Panel id="sms-balance-chart" title="Balance history" description="End-of-day balance from provider syncs.">
                <ChartFrame label="Balance history" empty={history.length === 0} emptyMessage="No balance history yet.">
                    <ResponsiveContainer width="100%" height="100%"><LineChart data={history} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={24} tick={axisTick} /><YAxis tickLine={false} axisLine={false} width={56} tick={axisTick} /><Tooltip formatter={(value) => rupees(Number(value))} /><Line type="monotone" dataKey="balance" name="Balance" stroke={chartColors.violet} strokeWidth={2.5} dot={false} /></LineChart></ResponsiveContainer>
                </ChartFrame>
            </Panel>
            <Panel id="sms-cost-chart" title="Cost per day" description="Provider-billed cost of sent messages." action={<SourceBadge source="billed" />}>
                <ChartFrame label="Daily SMS cost" empty={!daily.some((row) => row.cost > 0)} emptyMessage="No cost recorded in this period.">
                    <ResponsiveContainer width="100%" height="100%"><BarChart data={daily} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={24} tick={axisTick} /><YAxis tickLine={false} axisLine={false} width={48} tick={axisTick} /><Tooltip formatter={(value) => rupees(Number(value))} /><Bar dataKey="cost" name="Cost charged" fill={chartColors.teal} radius={[4, 4, 0, 0]} /></BarChart></ResponsiveContainer>
                </ChartFrame>
            </Panel>
            <Panel id="sms-purpose" title="By purpose" action={<SourceBadge source="app" />}>
                {data.byPurpose.length ? <TableShell label="SMS by purpose" minWidth={260}><thead className="bg-slate-50/70"><tr><th scope="col" className={thClass}>Purpose</th><th scope="col" className={`${thClass} text-right`}>SMS</th></tr></thead><tbody className="divide-y divide-slate-100">{data.byPurpose.map((row) => <tr key={row.purpose}><th scope="row" className={`${tdClass} font-medium`}>{titleCase(row.purpose)}</th><td className={`${tdClass} text-right tabular-nums`}>{num(row.count)}</td></tr>)}</tbody></TableShell> : <EmptyState message="No SMS in this period" />}
            </Panel>
        </div>

        <section aria-labelledby="sms-log-title" className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm">
            <div className="p-4 sm:p-6"><h2 id="sms-log-title" className="text-sm font-semibold text-[#24134b]">SMS log</h2><p className="mt-1 text-[11px] leading-4 text-slate-400">Each message sent by LUVZY in the selected period. Phone numbers show only the last 4 digits, and the OTP is never stored.</p></div>
            <form noValidate onSubmit={search} className="flex flex-wrap items-end gap-3 border-y border-slate-100 p-4">
                <label className={labelClass}>Send status<select value={status} onChange={(event) => setStatus(event.target.value)} className={`${inputClass} min-w-28`}><option value="">All</option><option value="sent">Sent</option><option value="failed">Failed</option></select></label>
                <label className={labelClass}>Delivery<select value={delivery} onChange={(event) => setDelivery(event.target.value)} className={`${inputClass} min-w-32`}><option value="">All</option><option value="delivered">Delivered</option><option value="pending">Pending</option><option value="failed">Failed</option><option value="unknown">Unknown</option></select></label>
                <label className={labelClass}>Purpose<input type="search" value={purpose} maxLength={40} onChange={(event) => setPurpose(event.target.value)} placeholder="For example login" className={`${inputClass} w-40`} /></label>
                <label className={labelClass}>Last 4 digits<input type="text" inputMode="numeric" maxLength={4} value={last4} onChange={(event) => { setLast4(event.target.value.replace(/\D/g, '')); setLast4Error(''); }} aria-invalid={Boolean(last4Error)} className={`${inputClass} w-24`} />{last4Error && <span role="alert" className="text-xs font-normal text-rose-700">{last4Error}</span>}</label>
                <div className="flex gap-2"><button type="submit" className={primaryButton}>Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600">Clear</button></div>
            </form>
            <div role="region" aria-label="SMS log table. Scroll horizontally to view all columns." tabIndex={0} className="overflow-x-auto"><table className="w-full min-w-[1000px] text-left text-xs">
                <thead className="bg-slate-50/70"><tr><th scope="col" className={`${thClass} px-5`}>Time (IST)</th><th scope="col" className={thClass}>Phone</th><th scope="col" className={thClass}>Purpose</th><th scope="col" className={thClass}>Send</th><th scope="col" className={thClass}>Delivery</th><th scope="col" className={`${thClass} text-right`}>Cost</th><th scope="col" className={thClass}>Request ID</th><th scope="col" className={thClass}>Detail</th></tr></thead>
                <tbody className="divide-y divide-slate-100">{logs.data.map((row) => <tr key={row.id} className="hover:bg-violet-50/35">
                    <td className={`${tdClass} whitespace-nowrap px-5`}>{istDateTime(row.createdAt)}</td>
                    <td className={`${tdClass} font-mono`}>{row.phone}</td>
                    <td className={tdClass}>{row.purpose ? titleCase(row.purpose) : '—'}</td>
                    <td className={tdClass}><AdminTableStatus status={row.status} /></td>
                    <td className={tdClass}>{row.deliveryStatus ? <><span className={`font-semibold capitalize ${deliveryClass[row.deliveryStatus]}`}>{row.deliveryStatus}</span>{row.deliveryRawStatus && <span className="block text-[11px] text-slate-400">{row.deliveryRawStatus}</span>}</> : <span className="text-slate-400">—</span>}</td>
                    <td className={`${tdClass} text-right tabular-nums`}>{row.cost === null ? '—' : row.currency && row.currency.toUpperCase() !== 'INR' ? `${num(row.cost, 4)} ${row.currency}` : rupees(row.cost)}</td>
                    <td className={`${tdClass} font-mono text-[11px]`}>{row.requestId ?? '—'}</td>
                    <td className={`${tdClass} max-w-64 text-[11px]`}>{[row.providerMessage, row.deliveryFailedReason, row.deliveryDescription].filter(Boolean).join(' · ') || '—'}</td>
                </tr>)}
                {!logs.data.length && <tr><td colSpan={8} className="px-6 py-10"><EmptyState message="No SMS match" detail="Messages appear here once OTPs are sent in this period." /></td></tr>}</tbody></table></div>
            {/* defaultPerPage 0: the server's default page size is not part of the contract, so per_page is always sent explicitly. */}
            <AdminTablePagination pagination={logs} pageParam="sms_page" defaultPerPage={0} label="SMS log pages" />
        </section>
    </div>;
}
