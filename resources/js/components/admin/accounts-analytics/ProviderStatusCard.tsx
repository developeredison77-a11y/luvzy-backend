import type { ProviderStatus, SyncLog } from '@/types/accounts-analytics';
import { Loader2, RefreshCw } from 'lucide-react';
import { durationMs, istDateTime, num } from './format';
import { Panel, primaryButton } from './shared';
import type { SyncFeedback } from './useSyncStatus';

const connectionMeta: Record<ProviderStatus['connection'], { label: string; className: string }> = {
    ok: { label: 'Connected', className: 'bg-emerald-50 text-emerald-700 ring-emerald-200' },
    error: { label: 'Connection error', className: 'bg-rose-50 text-rose-700 ring-rose-200' },
    never_synced: { label: 'Never synced', className: 'bg-slate-50 text-slate-600 ring-slate-200' },
    not_configured: { label: 'Not configured', className: 'bg-amber-50 text-amber-800 ring-amber-200' },
    disabled: { label: 'Disabled', className: 'bg-slate-100 text-slate-600 ring-slate-300' },
};

export function ConnectionBadge({ connection }: { connection: ProviderStatus['connection'] }) {
    const meta = connectionMeta[connection];
    return <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-medium ring-1 ring-inset ${meta.className}`}><span aria-hidden="true" className="size-1.5 rounded-full bg-current opacity-70" />{meta.label}</span>;
}

function SyncResult({ log }: { log: SyncLog }) {
    const failed = log.status === 'failed';
    const tone = failed ? 'border-rose-200 bg-rose-50 text-rose-900' : log.status === 'partial' ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-emerald-200 bg-emerald-50 text-emerald-900';
    return <div role="status" className={`rounded-xl border px-3 py-2 text-xs leading-5 ${tone}`}>
        <p className="font-semibold">Sync {log.status === 'partial' ? 'finished partially' : log.status}{log.durationMs !== null ? ` in ${durationMs(log.durationMs)}` : ''}.</p>
        {log.error ? <p>{log.error.message} <span className="opacity-70">({log.error.code})</span></p> : <p>{num(log.recordsFetched)} {log.recordsFetched === 1 ? 'record' : 'records'} fetched, {num(log.snapshotsWritten)} daily {log.snapshotsWritten === 1 ? 'row' : 'rows'} written, {num(log.apiCalls)} API {log.apiCalls === 1 ? 'call' : 'calls'}{log.windowFrom && log.windowTo ? `, ${log.windowFrom} to ${log.windowTo}` : ''}.</p>}
        {log.status === 'partial' && <p>The rest continues on the next sync.</p>}
    </div>;
}

type Props = { status: ProviderStatus; canSync: boolean; starting: boolean; feedback?: SyncFeedback; pollError: boolean; onSync: () => void };

export default function ProviderStatusCard({ status, canSync, starting, feedback, pollError, onSync }: Props) {
    const running = status.activeSync !== null;
    const busy = running || starting;
    const blocked = !status.enabled || !status.configured;
    const blockedReason = !status.enabled ? 'This provider is disabled in its settings.' : !status.configured ? 'Add the provider credentials in the server environment first.' : '';
    const active = status.activeSync;

    return <Panel id={`status-${status.provider}`} title={`${status.label} connection`} description="Data is synced in the background. This page reads the stored results."
        action={canSync && <button type="button" onClick={onSync} disabled={busy || blocked} title={blockedReason || undefined} aria-describedby={blocked ? `blocked-${status.provider}` : undefined} className={primaryButton}>{busy ? <Loader2 aria-hidden="true" className="size-4 animate-spin motion-reduce:animate-none" /> : <RefreshCw aria-hidden="true" className="size-4" />}{busy ? 'Syncing…' : 'Sync now'}</button>}>
        <dl className="grid gap-3 text-xs sm:grid-cols-2 xl:grid-cols-4">
            <div><dt className="font-medium text-slate-500">Connection</dt><dd className="mt-1.5"><ConnectionBadge connection={status.connection} />{status.mode && <span className="ml-2 rounded-full bg-violet-50 px-2 py-0.5 text-[10px] font-bold uppercase text-violet-700 ring-1 ring-inset ring-violet-200">{status.mode} mode</span>}</dd></div>
            <div><dt className="font-medium text-slate-500">Last successful sync</dt><dd className="mt-1.5 font-semibold text-slate-700">{istDateTime(status.lastSuccessAt)}</dd></div>
            <div><dt className="font-medium text-slate-500">Last attempt</dt><dd className="mt-1.5 font-semibold text-slate-700">{istDateTime(status.lastAttemptAt)}</dd></div>
            <div><dt className="font-medium text-slate-500">Failed attempts in a row</dt><dd className="mt-1.5 font-semibold tabular-nums text-slate-700">{num(status.consecutiveFailures)}</dd></div>
        </dl>
        {status.lastError && status.connection !== 'ok' && <p role="alert" className="mt-3 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs leading-5 text-rose-800"><span className="font-semibold">Last error:</span> {status.lastError.message} <span className="opacity-70">({status.lastError.code})</span></p>}
        {status.configurationIssues.length > 0 && <ul className="mt-3 list-disc space-y-1 rounded-xl border border-amber-200 bg-amber-50 py-2 pl-7 pr-3 text-xs leading-5 text-amber-900">{status.configurationIssues.map((issue) => <li key={issue}>{issue}</li>)}</ul>}
        {blocked && canSync && <p id={`blocked-${status.provider}`} className="mt-3 text-xs text-slate-500">Sync now is unavailable. {blockedReason}</p>}
        <div aria-live="polite" className="mt-3 space-y-2">
            {running && active && <p role="status" className="inline-flex items-center gap-2 rounded-xl border border-violet-200 bg-violet-50 px-3 py-2 text-xs font-medium text-violet-900"><Loader2 aria-hidden="true" className="size-3.5 animate-spin motion-reduce:animate-none" />{active.status === 'queued' ? 'Queued, waiting for a worker' : 'Processing'}{active.trigger === 'manual' && active.requestedBy ? ` (requested by ${active.requestedBy})` : ''}. Results appear here when it finishes.</p>}
            {pollError && running && <p className="text-xs text-amber-800">Could not check progress just now. Retrying.</p>}
            {!running && feedback?.kind === 'result' && <SyncResult log={feedback.log} />}
            {feedback?.kind === 'error' && <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800">{feedback.message}</p>}
        </div>
    </Panel>;
}
