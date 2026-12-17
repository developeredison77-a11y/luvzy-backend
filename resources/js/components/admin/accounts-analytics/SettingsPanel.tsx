import type { ProviderKey, ProviderSettingsProps } from '@/types/accounts-analytics';
import { Settings } from 'lucide-react';
import { useState } from 'react';
import { istDateTime, titleCase } from './format';
import { Panel, SourceBadge, secondaryButton } from './shared';
import SettingsDialog from './SettingsDialog';

type Flat = [string, string];
function flatten(value: unknown, prefix = ''): Flat[] {
    if (Array.isArray(value)) return [[prefix, value.join(', ')]];
    if (value && typeof value === 'object') return Object.entries(value as Record<string, unknown>).flatMap(([key, child]) => flatten(child, prefix ? `${prefix} / ${key}` : key));
    return [[prefix, value === null || value === undefined ? 'Not set' : String(value)]];
}

type Props = { provider: ProviderKey; label: string; settings: ProviderSettingsProps<object>; canManage: boolean };

export default function SettingsPanel({ provider, label, settings, canManage }: Props) {
    const [open, setOpen] = useState(false);
    const rows = flatten(settings.config);
    return <Panel id={`settings-${provider}`} title={`${label} settings`} description="Admin-entered thresholds and prices. Anything calculated from them is labelled Estimate."
        action={canManage && <button type="button" onClick={() => setOpen(true)} className={secondaryButton}><Settings aria-hidden="true" className="size-4" />Edit settings</button>}>
        <div className="mb-3 flex flex-wrap items-center gap-2 text-xs text-slate-600"><SourceBadge source="config" /><span>Automatic sync is <strong>{settings.enabled ? 'on' : 'off'}</strong>.</span><span className="text-slate-400">Last changed {settings.updatedAt ? `${istDateTime(settings.updatedAt)} by ${settings.updatedBy ?? 'a removed admin'}` : 'never. Defaults apply.'}</span></div>
        <details><summary className="cursor-pointer text-xs font-semibold text-violet-700">Show current values ({rows.length})</summary>
            <dl className="mt-3 grid gap-x-6 gap-y-2 text-xs sm:grid-cols-2 xl:grid-cols-3">{rows.map(([key, value]) => <div key={key} className="flex justify-between gap-3 border-b border-slate-100 pb-1.5"><dt className="min-w-0 text-slate-500">{titleCase(key)}</dt><dd className="shrink-0 font-semibold tabular-nums text-slate-700">{value}</dd></div>)}</dl>
        </details>
        {canManage && <SettingsDialog provider={provider} label={label} settings={settings as never} open={open} onClose={() => setOpen(false)} />}
    </Panel>;
}
