import type { Alert } from '@/types/accounts-analytics';
import { router } from '@inertiajs/react';
import { BellRing, Check } from 'lucide-react';
import { useState } from 'react';
import { istDateTime, num } from './format';
import { Panel } from './shared';

const severityClass: Record<Alert['severity'], string> = {
    critical: 'bg-rose-50 text-rose-700 ring-rose-200',
    warning: 'bg-amber-50 text-amber-800 ring-amber-200',
    info: 'bg-sky-50 text-sky-800 ring-sky-200',
};

export default function AlertsPanel({ alerts, canAcknowledge, providerLabels }: { alerts: Alert[]; canAcknowledge: boolean; providerLabels: Record<string, string> }) {
    const [pending, setPending] = useState<number | null>(null);
    if (!alerts.length) return null;
    const acknowledge = (alert: Alert) => {
        setPending(alert.id);
        router.patch(`/admin/accounts-analytics/alerts/${alert.id}/acknowledge`, {}, { preserveScroll: true, preserveState: true, onFinish: () => setPending(null) });
    };

    return <Panel id="alerts-title" title={`Open alerts (${alerts.length})`} description="Raised from synced data. An alert closes itself when the condition clears.">
        <ul className="grid gap-2">{alerts.map((alert) => <li key={alert.id} className="flex flex-wrap items-start justify-between gap-3 rounded-xl border border-slate-100 bg-slate-50/50 p-3">
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-2"><BellRing aria-hidden="true" className="size-3.5 text-slate-400" /><span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ring-1 ring-inset ${severityClass[alert.severity]}`}>{alert.severity}</span><span className="text-[11px] font-semibold text-slate-500">{providerLabels[alert.provider] ?? alert.provider}</span></div>
                <p className="mt-1.5 text-sm font-semibold text-[#24134b]">{alert.title}</p>
                <p className="mt-0.5 text-xs leading-5 text-slate-600">{alert.message}</p>
                <p className="mt-1 text-[11px] text-slate-400">First seen {istDateTime(alert.firstSeenAt)} · last seen {istDateTime(alert.lastSeenAt)} · {num(alert.occurrences)} {alert.occurrences === 1 ? 'time' : 'times'}</p>
            </div>
            {alert.acknowledgedAt ? <span className="inline-flex items-center gap-1 text-[11px] font-medium text-slate-500"><Check aria-hidden="true" className="size-3.5" />Acknowledged {istDateTime(alert.acknowledgedAt)}</span>
                : canAcknowledge && <button type="button" onClick={() => acknowledge(alert)} disabled={pending === alert.id} aria-label={`Acknowledge alert: ${alert.title}`} className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-60">{pending === alert.id ? 'Saving…' : 'Acknowledge'}</button>}
        </li>)}</ul>
    </Panel>;
}
