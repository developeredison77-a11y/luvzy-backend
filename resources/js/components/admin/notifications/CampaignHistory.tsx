import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { api, ApiError, Badge, dateTime, inputClass, Modal, number, ReasonDialog, secondaryButton, StatGrid, titleCase, type CampaignRow, type Stats } from '@/components/admin/notifications/shared';

type Meta = { current_page: number; last_page: number; total: number };
type Run = { id: number; status: string; scheduledFor: string | null; startedAt: string | null; completedAt: string | null; recipientCount: number; failureSummary: string | null; stats: Stats };
type Detail = { campaign: CampaignRow; runs: Run[]; skipReasons: Record<string, number> };

const STATUS_TONE: Record<string, 'slate' | 'green' | 'amber' | 'red' | 'violet'> = { completed: 'green', queued: 'violet', scheduled: 'violet', cancelled: 'slate', failed: 'red', expired: 'amber' };
const STATUSES = ['scheduled', 'queued', 'completed', 'cancelled', 'failed', 'expired'];

const audienceLabel = (campaign: CampaignRow) => {
    const base = campaign.audienceType === 'profile_type' ? (campaign.profileType === 'girl' ? 'Girls' : 'Boys') : campaign.audienceType === 'individual' ? `${campaign.targetCount} chosen member${campaign.targetCount === 1 ? '' : 's'}` : 'All members';
    const filters = [campaign.audienceFilters?.verification, campaign.audienceFilters?.activity].filter(Boolean).map((value) => titleCase(value).toLowerCase());
    return filters.length ? `${base} · ${filters.join(', ')}` : base;
};
const scheduleLabel = (campaign: CampaignRow) => {
    switch (campaign.scheduleType) {
        case 'once': return `Once · ${dateTime(campaign.scheduledAt)}`;
        case 'daily': return `Daily at ${campaign.dailySendTime ?? ''} UTC from ${campaign.startsOn ?? ''}`;
        case 'daily_range': return `Daily at ${campaign.dailySendTime ?? ''} UTC, ${campaign.startsOn ?? ''} to ${campaign.endsOn ?? ''}`;
        default: return 'Sent immediately';
    }
};
const cancellable = (campaign: CampaignRow) => campaign.status === 'scheduled' || campaign.status === 'queued';

/** Sends the cancel request; the server refuses once a run is sending. */
function useCancel(onDone: () => void) {
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState('');
    const cancel = (id: number, reason: string) => {
        setProcessing(true); setError('');
        router.patch(`/admin/notification-campaigns/${id}/cancel`, { reason }, {
            preserveScroll: true,
            onSuccess: onDone,
            onError: (errors) => setError(errors.reason ?? errors.message ?? 'The campaign could not be cancelled.'),
            onFinish: () => setProcessing(false),
        });
    };
    return { processing, error, cancel, reset: () => setError('') };
}

function CampaignDetail({ id, onClose, onChanged }: { id: number; onClose: () => void; onChanged: () => void }) {
    const [detail, setDetail] = useState<Detail | null>(null);
    const [failed, setFailed] = useState('');
    const [cancelling, setCancelling] = useState(false);
    const cancel = useCancel(() => { setCancelling(false); onChanged(); onClose(); });
    useEffect(() => {
        const controller = new AbortController();
        api<{ data: Detail }>('get', `/admin/notification-campaigns/${id}`, { signal: controller.signal }).then((payload) => setDetail(payload.data)).catch((error) => { if (!controller.signal.aborted) setFailed(error instanceof ApiError ? error.message : 'The campaign could not be loaded.'); });
        return () => controller.abort();
    }, [id]);
    const campaign = detail?.campaign;
    const skips = Object.entries(detail?.skipReasons ?? {});
    return <Modal size="xwide" eyebrow={`Campaign #${id}`} title={campaign?.title ?? 'Campaign details'} onClose={onClose} locked={cancel.processing}
        overlay={cancelling && campaign && <ReasonDialog title="Cancel this campaign?" description="Sends that have not started are stopped. Notifications already sent stay in members' inboxes." confirmLabel="Cancel campaign" tone="danger" processing={cancel.processing} error={cancel.error} onConfirm={(reason) => cancel.cancel(id, reason)} onCancel={() => { setCancelling(false); cancel.reset(); }} />}>
        {failed ? <p role="alert" className="mt-4 text-sm text-rose-700">{failed}</p> : !campaign || !detail ? <p className="mt-4 text-sm text-slate-500">Loading…</p> : <div className="mt-4 space-y-5">
            <div className="flex flex-wrap items-center gap-2"><Badge tone={STATUS_TONE[campaign.status] ?? 'slate'}>{titleCase(campaign.status)}</Badge><Badge tone={campaign.purpose === 'promotional' ? 'amber' : 'green'}>{titleCase(campaign.purpose)}</Badge>{cancellable(campaign) && <button type="button" onClick={() => setCancelling(true)} className={`${secondaryButton} ml-auto text-rose-700`}>Cancel campaign</button>}</div>
            <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">{[
                ['Audience', audienceLabel(campaign)], ['Schedule', scheduleLabel(campaign)], ['Next run', dateTime(campaign.nextRunAt)], ['Expires', dateTime(campaign.expiresAt)],
                ['Quiet hours', campaign.quietHoursStart && campaign.quietHoursEnd ? `${campaign.quietHoursStart} – ${campaign.quietHoursEnd}` : 'None'], ['Daily cap', campaign.frequencyCapPerDay ? String(campaign.frequencyCapPerDay) : 'Default'],
                ['Repeat window', campaign.dedupeHours !== null ? `${campaign.dedupeHours} h` : 'Default'], ['Opens', campaign.deepLink ?? 'The app'], ['Created', dateTime(campaign.createdAt)],
            ].map(([label, value]) => <div key={label} className="flex justify-between gap-3 border-b border-slate-100 py-1.5"><dt className="text-slate-500">{label}</dt><dd className="text-right font-medium text-slate-800">{value}</dd></div>)}</dl>
            <div><h3 className="mb-2 text-sm font-semibold text-[#24134b]">Totals</h3><StatGrid stats={campaign.stats} /><p className="mt-2 text-[11px] text-slate-400">“Accepted” means FCM accepted the push for sending. Delivery to the phone is not confirmed.</p></div>
            <div><h3 className="mb-2 text-sm font-semibold text-[#24134b]">Runs ({campaign.runsCount})</h3>
                {detail.runs.length === 0 ? <p className="text-sm text-slate-500">No run has started yet.</p> : <div className="admin-table-scroll overflow-x-auto rounded-xl border border-[#e9e5f5]"><table className="w-full min-w-[640px] text-left text-sm"><caption className="sr-only">Runs of this campaign</caption><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th scope="col" className="px-3 py-2">Run</th><th scope="col" className="px-3 py-2">Status</th><th scope="col" className="px-3 py-2">Started</th><th scope="col" className="px-3 py-2 text-right">Recipients</th><th scope="col" className="px-3 py-2 text-right">Stored</th><th scope="col" className="px-3 py-2 text-right">Accepted</th><th scope="col" className="px-3 py-2 text-right">Failed</th><th scope="col" className="px-3 py-2 text-right">Skipped</th></tr></thead>
                    <tbody className="divide-y divide-slate-100">{detail.runs.map((run) => <tr key={run.id}><td className="px-3 py-2">#{run.id}<span className="block text-[11px] text-slate-400">{dateTime(run.scheduledFor)}</span></td><td className="px-3 py-2"><Badge tone={STATUS_TONE[run.status] ?? 'slate'}>{titleCase(run.status)}</Badge>{run.failureSummary && <span className="mt-1 block max-w-48 text-[11px] text-rose-700">{run.failureSummary}</span>}</td><td className="px-3 py-2 text-xs text-slate-500">{dateTime(run.startedAt)}</td><td className="px-3 py-2 text-right">{number(run.recipientCount)}</td><td className="px-3 py-2 text-right">{number(run.stats.stored)}</td><td className="px-3 py-2 text-right">{number(run.stats.accepted)}</td><td className="px-3 py-2 text-right">{number(run.stats.failed)}</td><td className="px-3 py-2 text-right">{number(run.stats.skipped)}</td></tr>)}</tbody></table></div>}</div>
            <div><h3 className="mb-2 text-sm font-semibold text-[#24134b]">Why a notification or its push was skipped</h3>
                {skips.length === 0 ? <p className="text-sm text-slate-500">Nobody was skipped.</p> : <ul className="grid gap-2 sm:grid-cols-2">{skips.map(([reason, total]) => <li key={reason} className="flex justify-between rounded-lg border border-[#e9e5f5] px-3 py-2 text-sm"><span>{titleCase(reason)}</span><strong>{number(total)}</strong></li>)}</ul>}</div>
        </div>}
    </Modal>;
}

type Props = { initial: CampaignRow[]; refreshKey?: unknown };

/** Campaign history from the JSON endpoint: status filter, page by page, with detail and cancel. */
export default function CampaignHistory({ initial, refreshKey }: Props) {
    const [rows, setRows] = useState<CampaignRow[]>(initial);
    const [meta, setMeta] = useState<Meta | null>(null);
    const [status, setStatus] = useState('');
    const [page, setPage] = useState(1);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    const [reload, setReload] = useState(0);
    const [detailId, setDetailId] = useState<number | null>(null);
    const [cancelId, setCancelId] = useState<number | null>(null);
    const cancel = useCancel(() => { setCancelId(null); setReload((value) => value + 1); });
    const refresh = useCallback(() => setReload((value) => value + 1), []);

    const first = useRef(true);
    useEffect(() => { if (first.current) { first.current = false; return; } setPage(1); setReload((value) => value + 1); }, [refreshKey]);
    useEffect(() => {
        const controller = new AbortController();
        setLoading(true); setFailed(false);
        api<{ data: CampaignRow[]; meta: Meta }>('get', '/admin/notification-campaigns', { params: { per_page: 10, page, ...(status ? { status } : {}) }, signal: controller.signal })
            .then((payload) => { setRows(payload.data); setMeta(payload.meta); setLoading(false); })
            .catch(() => { if (!controller.signal.aborted) { setFailed(true); setLoading(false); } });
        return () => controller.abort();
    }, [status, page, reload]);

    const cancelTarget = rows.find((row) => row.id === cancelId);
    return <section aria-labelledby="campaign-history-title" className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm">
        <div className="flex flex-wrap items-end justify-between gap-3 border-b border-slate-100 px-5 py-4"><div><h2 id="campaign-history-title" className="text-base font-semibold text-[#24134b]">Campaign history</h2><p className="mt-1 text-xs text-slate-500">Counts come from stored notifications and FCM responses. “Accepted” is not delivery.</p></div>
            <label className="grid gap-1 text-[11px] font-semibold text-slate-500">Status<select value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }} className={`${inputClass} w-44`}><option value="">All statuses</option>{STATUSES.map((item) => <option key={item} value={item}>{titleCase(item)}</option>)}</select></label></div>
        {failed && <p role="alert" className="border-b border-rose-100 bg-rose-50 px-5 py-2 text-xs text-rose-700">The history could not be loaded. <button type="button" onClick={refresh} className="font-semibold underline">Try again</button></p>}
        <div role="region" aria-label="Campaign history table. Scroll horizontally to view all columns." tabIndex={0} className={`admin-table-scroll overflow-x-auto ${loading ? 'opacity-60' : ''}`} aria-busy={loading}>
            <table className="w-full min-w-[900px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th scope="col" className="px-5 py-3">Campaign</th><th scope="col" className="px-4 py-3">Audience</th><th scope="col" className="px-4 py-3">Schedule</th><th scope="col" className="px-4 py-3">Status</th><th scope="col" className="px-4 py-3 text-right">Stored</th><th scope="col" className="px-4 py-3 text-right">Accepted</th><th scope="col" className="px-4 py-3 text-right">Failed</th><th scope="col" className="px-4 py-3 text-right">Opened</th><th scope="col" className="px-5 py-3 text-right">Actions</th></tr></thead>
                <tbody className="divide-y divide-slate-100">{rows.map((campaign) => <tr key={campaign.id} className="hover:bg-violet-50/35"><td className="px-5 py-3"><p className="text-sm font-semibold text-slate-800">{campaign.title}</p><p className="mt-0.5 text-[11px] text-slate-400">#{campaign.id} · {titleCase(campaign.purpose)} · {dateTime(campaign.createdAt)}</p></td><td className="px-4 py-3 text-sm text-slate-600">{audienceLabel(campaign)}</td><td className="px-4 py-3 text-xs text-slate-600">{scheduleLabel(campaign)}</td><td className="px-4 py-3"><Badge tone={STATUS_TONE[campaign.status] ?? 'slate'}>{titleCase(campaign.status)}</Badge></td><td className="px-4 py-3 text-right text-sm">{number(campaign.stats.stored)}</td><td className="px-4 py-3 text-right text-sm">{number(campaign.stats.accepted)}</td><td className="px-4 py-3 text-right text-sm">{number(campaign.stats.failed)}</td><td className="px-4 py-3 text-right text-sm">{number(campaign.stats.opened)}</td>
                    <td className="px-5 py-3 text-right"><div className="inline-flex gap-2"><button type="button" onClick={() => setDetailId(campaign.id)} aria-label={`Details of ${campaign.title}, campaign ${campaign.id}`} className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-50">Details</button>{cancellable(campaign) && <button type="button" onClick={() => { cancel.reset(); setCancelId(campaign.id); }} aria-label={`Cancel ${campaign.title}, campaign ${campaign.id}`} className="rounded-lg border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50">Cancel</button>}</div></td></tr>)}
                    {rows.length === 0 && !loading && <tr><td colSpan={9} className="px-5 py-10 text-center text-sm text-slate-400">No campaigns{status ? ` with status ${status}` : ' yet'}.</td></tr>}</tbody></table></div>
        {meta && meta.last_page > 1 && <nav aria-label="Campaign history pages" className="flex items-center justify-between gap-3 border-t border-slate-100 px-5 py-3 text-xs text-slate-500"><span>Page {meta.current_page} of {meta.last_page} · {number(meta.total)} campaigns</span><span className="flex gap-2"><button type="button" aria-label="Previous page" disabled={page <= 1 || loading} onClick={() => setPage(page - 1)} className={`${secondaryButton} !h-9 !px-3`}><ChevronLeft aria-hidden="true" className="size-4" /></button><button type="button" aria-label="Next page" disabled={page >= meta.last_page || loading} onClick={() => setPage(page + 1)} className={`${secondaryButton} !h-9 !px-3`}><ChevronRight aria-hidden="true" className="size-4" /></button></span></nav>}
        {detailId !== null && <CampaignDetail id={detailId} onClose={() => setDetailId(null)} onChanged={refresh} />}
        {cancelId !== null && cancelTarget && <ReasonDialog title={`Cancel “${cancelTarget.title}”?`} description="Sends that have not started are stopped. Notifications already sent stay in members' inboxes." confirmLabel="Cancel campaign" tone="danger" processing={cancel.processing} error={cancel.error} onConfirm={(reason) => cancel.cancel(cancelTarget.id, reason)} onCancel={() => { setCancelId(null); cancel.reset(); }} />}
    </section>;
}
