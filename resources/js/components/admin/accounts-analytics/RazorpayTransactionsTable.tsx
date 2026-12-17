import type { Period, RazorpayTab, RazorpayTransactionsResponse } from '@/types/accounts-analytics';
import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight, Search } from 'lucide-react';
import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { addDays, istDateTime, num, rupeesFromPaise, titleCase } from './format';
import { EmptyState, ErrorState, inputClass, labelClass, LoadingState, Notice, Panel, primaryButton, SourceBadge, TableShell, tdClass, thClass } from './shared';

type Draft = { search: string; status: string; method: string; minAmount: string; maxAmount: string; perPage: string };
const blank: Draft = { search: '', status: '', method: '', minAmount: '', maxAmount: '', perPage: '25' };
type Failure = { message: string; code?: string };

const pagerButton = 'grid size-10 place-items-center rounded-xl border border-[#e5e0f2] bg-white text-[#776b91] hover:bg-violet-50 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-white';
const toPaise = (rupees: string) => rupees.trim() === '' ? '' : String(Math.round(Number(rupees) * 100));

/** The live JSON endpoint accepts a bounded range, so a longer period is trimmed to its most recent days. */
function effectiveRange(period: Period, maxDays: number) {
    const trimmed = period.days > maxDays;
    return { trimmed, from: trimmed ? addDays(period.to, -(maxDays - 1)) : period.from, to: period.to };
}

export default function RazorpayTransactionsTable({ config, period, canViewUsers, mode }: { config: RazorpayTab['transactions']; period: Period; canViewUsers: boolean; mode: 'test' | 'live' | null }) {
    const range = effectiveRange(period, config.maxDays);
    const [draft, setDraft] = useState<Draft>(blank);
    const [applied, setApplied] = useState<Draft>(blank);
    const [page, setPage] = useState(1);
    const [state, setState] = useState<{ status: 'loading' | 'ready' | 'error'; body?: RazorpayTransactionsResponse; failure?: Failure }>({ status: 'loading' });
    const [reloadKey, setReloadKey] = useState(0);
    const controller = useRef<AbortController | null>(null);

    // A new period starts again from page 1.
    useEffect(() => { setPage(1); }, [range.from, range.to]);

    const load = useCallback(async () => {
        controller.current?.abort();
        const abort = new AbortController();
        controller.current = abort;
        setState((current) => ({ status: 'loading', body: current.body }));
        const params = new URLSearchParams({ preset: 'custom', from: range.from, to: range.to, page: String(page), per_page: applied.perPage });
        if (applied.search.trim()) params.set('search', applied.search.trim());
        if (applied.status) params.set('status', applied.status);
        if (applied.method) params.set('method', applied.method);
        const min = toPaise(applied.minAmount);
        const max = toPaise(applied.maxAmount);
        if (min !== '' && Number.isFinite(Number(min))) params.set('min_amount', min);
        if (max !== '' && Number.isFinite(Number(max))) params.set('max_amount', max);
        try {
            const response = await fetch(`${config.endpoint}?${params.toString()}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: abort.signal });
            const body = await response.json().catch(() => null) as (RazorpayTransactionsResponse & { message?: string; code?: string; errors?: Record<string, string[]> }) | null;
            if (response.ok && body && Array.isArray(body.data)) { setState({ status: 'ready', body }); return; }
            const firstValidation = body?.errors ? Object.values(body.errors)[0]?.[0] : undefined;
            setState({ status: 'error', failure: { message: firstValidation ?? body?.message ?? `The request failed (${response.status}).`, code: body?.code } });
        } catch (error) {
            if ((error as Error).name === 'AbortError') return;
            setState({ status: 'error', failure: { message: 'Could not reach the server. Check your connection and try again.' } });
        }
    }, [config.endpoint, range.from, range.to, page, applied]);

    useEffect(() => { void load(); return () => controller.current?.abort(); }, [load, reloadKey]);

    const apply = (event: FormEvent) => { event.preventDefault(); setPage(1); setApplied(draft); };
    const clear = () => { setDraft(blank); setApplied(blank); setPage(1); };
    const body = state.body;
    const meta = body?.meta;
    const loading = state.status === 'loading';
    const failureHint: Record<string, string> = { not_configured: 'Razorpay credentials are not configured on the server.', rate_limited: 'Razorpay is rate limiting requests. Wait a moment and try again.', auth_failed: 'Razorpay rejected the saved credentials.', unreachable: 'Razorpay could not be reached.' };

    return <Panel id="rzp-tx" title="Transactions (live from Razorpay)" description="Fetched from the Razorpay API on demand and cached for a few minutes. No payment rows are stored in LUVZY."
        action={<span className="flex flex-wrap items-center gap-1.5"><SourceBadge source="provider" />{(body?.mode ?? mode) && <span className="rounded-full bg-violet-50 px-2 py-0.5 text-[10px] font-bold uppercase text-violet-700 ring-1 ring-inset ring-violet-200">{body?.mode ?? mode}</span>}</span>}>
        {range.trimmed && <div className="mb-3"><Notice tone="warning">This table loads at most {config.maxDays} days at a time. Showing the latest {config.maxDays} days of the selected period: {range.from} to {range.to}. Pick a shorter period to see earlier payments.</Notice></div>}
        <form noValidate onSubmit={apply} className="flex flex-wrap items-end gap-3 border-b border-slate-100 pb-4">
            <label className={labelClass}>Payment or order ID<input type="search" value={draft.search} maxLength={40} onChange={(event) => setDraft({ ...draft, search: event.target.value })} placeholder="pay_… or order_…" className={`${inputClass} w-48`} /></label>
            <label className={labelClass}>Status<select value={draft.status} onChange={(event) => setDraft({ ...draft, status: event.target.value })} className={`${inputClass} min-w-32`}><option value="">All</option>{config.statuses.map((status) => <option key={status} value={status}>{titleCase(status)}</option>)}</select></label>
            <label className={labelClass}>Method<select value={draft.method} onChange={(event) => setDraft({ ...draft, method: event.target.value })} className={`${inputClass} min-w-32`}><option value="">All</option>{config.methods.map((method) => <option key={method} value={method}>{method.toUpperCase() === method ? method : titleCase(method)}</option>)}</select></label>
            <label className={labelClass}>Min amount (₹)<input type="number" inputMode="decimal" min={0} step="0.01" value={draft.minAmount} onChange={(event) => setDraft({ ...draft, minAmount: event.target.value })} className={`${inputClass} w-28`} /></label>
            <label className={labelClass}>Max amount (₹)<input type="number" inputMode="decimal" min={0} step="0.01" value={draft.maxAmount} onChange={(event) => setDraft({ ...draft, maxAmount: event.target.value })} className={`${inputClass} w-28`} /></label>
            <label className={labelClass}>Per page<select value={draft.perPage} onChange={(event) => setDraft({ ...draft, perPage: event.target.value })} className={`${inputClass} min-w-20`}>{['25', '50', '100'].map((size) => <option key={size} value={size}>{size}</option>)}</select></label>
            <div className="flex gap-2"><button type="submit" className={primaryButton}><Search aria-hidden="true" className="size-4" />Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600">Clear</button></div>
        </form>

        <div className="mt-4" aria-busy={loading}>
            {state.status === 'error' ? <ErrorState message={`${state.failure?.message ?? 'Transactions could not be loaded.'}${state.failure?.code && failureHint[state.failure.code] ? ` ${failureHint[state.failure.code]}` : ''}`} onRetry={() => setReloadKey((key) => key + 1)} />
                : !body ? <LoadingState label="Loading transactions from Razorpay…" />
                : <>
                    {loading && <p role="status" className="mb-2 text-xs text-slate-500">Refreshing…</p>}
                    {body.truncated && <div className="mb-3"><Notice tone="warning">Only the newest {num(body.cap)} payments in this range are loaded, so the list is incomplete. Narrow the dates or filters to see the rest.</Notice></div>}
                    {body.data.length === 0 ? <EmptyState message="No transactions match" detail="Try a wider date range or clear the filters." /> : <TableShell label="Razorpay transactions" minWidth={1120}>
                        <thead className="bg-slate-50/70"><tr><th scope="col" className={thClass}>Time (IST)</th><th scope="col" className={thClass}>Payment</th><th scope="col" className={`${thClass} text-right`}>Amount</th><th scope="col" className={thClass}>Status</th><th scope="col" className={thClass}>Method</th><th scope="col" className={`${thClass} text-right`}>Refunded</th><th scope="col" className={`${thClass} text-right`}>Fee (incl. GST)</th><th scope="col" className={thClass}>Customer</th><th scope="col" className={thClass}>LUVZY purchase</th><th scope="col" className={thClass}>Failure</th></tr></thead>
                        <tbody className="divide-y divide-slate-100">{body.data.map((row) => <tr key={row.id} className="hover:bg-violet-50/35">
                            <td className={`${tdClass} whitespace-nowrap`}>{istDateTime(row.createdAt)}</td>
                            <td className={tdClass}><span className="block font-mono text-[11px] text-slate-700">{row.id}</span>{row.orderId && <span className="block font-mono text-[11px] text-slate-400">{row.orderId}</span>}</td>
                            <td className={`${tdClass} text-right font-semibold tabular-nums text-slate-700`}>{row.currency === 'INR' ? rupeesFromPaise(row.amountPaise) : `${num(row.amountPaise / 100, 2)} ${row.currency}`}</td>
                            <td className={tdClass}><AdminTableStatus status={row.status} /></td>
                            <td className={`${tdClass} capitalize`}>{row.method ?? '—'}</td>
                            <td className={`${tdClass} text-right tabular-nums`}>{row.amountRefundedPaise > 0 ? <>{rupeesFromPaise(row.amountRefundedPaise)}{row.refundStatus && <span className="block text-[10px] uppercase text-slate-400">{row.refundStatus}</span>}</> : '—'}</td>
                            <td className={`${tdClass} text-right tabular-nums`}>{row.feePaise === null ? '—' : rupeesFromPaise(row.feePaise)}</td>
                            <td className={tdClass}>{row.customer ? (canViewUsers ? <Link href={`/admin/users/${row.customer.userId}`} className="font-semibold text-violet-700 underline-offset-4 hover:underline">{row.customer.name}</Link> : <span className="font-semibold">{row.customer.name}</span>) : null}{row.contactMasked && <span className="block text-[11px] text-slate-500">{row.contactMasked}</span>}{row.emailMasked && <span className="block text-[11px] text-slate-400">{row.emailMasked}</span>}{!row.customer && !row.contactMasked && !row.emailMasked && '—'}</td>
                            <td className={tdClass}>{row.localPurchase ? <><span className="font-semibold">#{row.localPurchase.id}</span><span className="block text-[11px] capitalize text-slate-400">{row.localPurchase.status}</span></> : <span className="text-slate-400">None</span>}</td>
                            <td className={`${tdClass} max-w-56`}>{row.errorCode || row.errorDescription ? <><span className="block font-mono text-[11px] text-rose-700">{row.errorCode}</span><span className="block text-[11px] text-slate-500">{row.errorDescription}</span></> : '—'}</td>
                        </tr>)}</tbody></TableShell>}
                    {meta && meta.total > 0 && <footer className="mt-4 flex flex-wrap items-center justify-between gap-3 text-sm text-slate-500">
                        <p>Showing <span className="font-semibold tabular-nums text-slate-700">{meta.from ?? 0}–{meta.to ?? 0}</span> of <span className="font-semibold tabular-nums text-slate-700">{num(meta.total)}</span></p>
                        <nav aria-label="Transaction pages" className="flex items-center gap-2">
                            <button type="button" aria-label="First page" disabled={loading || meta.current_page <= 1} onClick={() => setPage(1)} className={pagerButton}><ChevronsLeft aria-hidden="true" className="size-4" /></button>
                            <button type="button" aria-label="Previous page" disabled={loading || meta.current_page <= 1} onClick={() => setPage(meta.current_page - 1)} className={pagerButton}><ChevronLeft aria-hidden="true" className="size-4" /></button>
                            <span aria-current="page" className="px-2 text-xs tabular-nums">Page {meta.current_page} of {meta.last_page}</span>
                            <button type="button" aria-label="Next page" disabled={loading || meta.current_page >= meta.last_page} onClick={() => setPage(meta.current_page + 1)} className={pagerButton}><ChevronRight aria-hidden="true" className="size-4" /></button>
                            <button type="button" aria-label="Last page" disabled={loading || meta.current_page >= meta.last_page} onClick={() => setPage(meta.last_page)} className={pagerButton}><ChevronsRight aria-hidden="true" className="size-4" /></button>
                        </nav>
                    </footer>}
                    <p className="mt-3 text-[11px] text-slate-400">Fetched {istDateTime(body.fetchedAt)} · cached until {istDateTime(body.cachedUntil)} · phone and email are masked.</p>
                </>}
        </div>
    </Panel>;
}
