import type { AgoraConfig, ApiTxtConfig, ProviderKey, ProviderSettingsProps, RazorpayConfig, Tier } from '@/types/accounts-analytics';
import { router } from '@inertiajs/react';
import { Save, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { istDateTime } from './format';
import { inputClass, labelClass, primaryButton } from './shared';

type Field = { path: string[]; label: string; kind: 'number' | 'nullable' | 'select' | 'list'; help?: string; options?: { value: string; label: string }[]; step?: string };

const tiers: { key: Tier; label: string }[] = [{ key: 'audio', label: 'Audio' }, { key: 'hd', label: 'HD' }, { key: 'fhd', label: 'Full HD' }, { key: '2k', label: '2K' }, { key: '2k_plus', label: '2K+ / 4K' }];

const agoraFields: Field[] = [
    { path: ['package'], label: 'Agora package', kind: 'select', options: [{ value: 'free', label: 'Free (monthly free minutes apply)' }, { value: 'paid', label: 'Paid (no free quota)' }], help: 'Quota percentages are only shown for the free package.' },
    { path: ['free_minutes_per_month'], label: 'Free standard minutes per month', kind: 'number', help: 'Counted per UTC calendar month.' },
    { path: ['overage_usd_per_1000_standard'], label: 'Overage USD per 1000 standard minutes', kind: 'number', step: '0.01' },
    { path: ['usd_to_inr'], label: 'USD to INR rate', kind: 'nullable', step: '0.01', help: 'Leave empty to hide INR estimates.' },
    { path: ['quota_alert_thresholds'], label: 'Quota alert thresholds (percent, comma separated)', kind: 'list', help: 'For example 50, 75, 90, 100.' },
    ...tiers.map((tier): Field => ({ path: ['standard_ratios', tier.key], label: `Standard-minute ratio: ${tier.label}`, kind: 'number', step: '0.01' })),
    ...tiers.map((tier): Field => ({ path: ['prices_usd_per_1000', tier.key], label: `List price USD per 1000 min: ${tier.label}`, kind: 'number', step: '0.01' })),
];
const razorpayFields: Field[] = [
    { path: ['backfill_days'], label: 'Backfill days', kind: 'number', help: 'How far back the first syncs reach.' },
    { path: ['resync_days'], label: 'Re-sync days', kind: 'number', help: 'Recent days refreshed on every sync.' },
    { path: ['failure_rate_pct'], label: 'Failure rate alert (percent)', kind: 'number', step: '0.1' },
    { path: ['failure_min_attempts'], label: 'Minimum attempts for failure alert', kind: 'number' },
    { path: ['refund_alert_min_count'], label: 'Minimum refunds for refund alert', kind: 'number' },
    { path: ['refund_alert_pct'], label: 'Refund alert (percent of captured)', kind: 'number', step: '0.1' },
    { path: ['refund_alert_multiplier'], label: 'Refund spike multiplier', kind: 'number', step: '0.1' },
];
const apitxtFields: Field[] = [
    { path: ['low_balance_threshold'], label: 'Low balance alert below (INR)', kind: 'number', step: '0.01' },
    { path: ['daily_sms_threshold'], label: 'Daily SMS alert above', kind: 'number' },
    { path: ['unusual_multiplier'], label: 'Unusual usage multiplier', kind: 'number', step: '0.1' },
    { path: ['unusual_min_count'], label: 'Minimum SMS for unusual usage alert', kind: 'number' },
];
const fieldsByProvider: Record<string, Field[]> = { agora: agoraFields, razorpay: razorpayFields, apitxt: apitxtFields };

const getAt = (source: unknown, path: string[]): unknown => path.reduce<unknown>((current, key) => (current && typeof current === 'object' ? (current as Record<string, unknown>)[key] : undefined), source);
const pathKey = (path: string[]) => path.join('.');
const initialText = (value: unknown) => Array.isArray(value) ? value.join(', ') : value === null || value === undefined ? '' : String(value);

function setAt(target: Record<string, unknown>, path: string[], value: unknown) {
    let cursor = target;
    path.slice(0, -1).forEach((key) => { cursor[key] = (cursor[key] as Record<string, unknown> | undefined) ?? {}; cursor = cursor[key] as Record<string, unknown>; });
    cursor[path[path.length - 1]] = value;
}

type Settings = ProviderSettingsProps<AgoraConfig | RazorpayConfig | ApiTxtConfig>;
type Props = { provider: ProviderKey; label: string; settings: Settings; open: boolean; onClose: () => void };

export default function SettingsDialog({ provider, label, settings, open, onClose }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const fields = useMemo(() => fieldsByProvider[provider] ?? [], [provider]);
    const [enabled, setEnabled] = useState(settings.enabled);
    const [draft, setDraft] = useState<Record<string, string>>({});
    const [tierMap, setTierMap] = useState<{ field: string; tier: Tier }[]>([]);
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);

    useEffect(() => {
        if (!open) { if (dialog.current?.open) dialog.current.close(); return; }
        setEnabled(settings.enabled);
        setDraft(Object.fromEntries(fields.map((field) => [pathKey(field.path), initialText(getAt(settings.config, field.path))])));
        const map = (settings.config as Partial<AgoraConfig>).field_tier_map;
        setTierMap(map ? Object.entries(map).map(([field, tier]) => ({ field, tier })) : []);
        setReason('');
        setErrors({});
        if (dialog.current && !dialog.current.open) dialog.current.showModal();
        // Reset only when the dialog opens, so a background refresh never wipes an edit in progress.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const next: Record<string, string> = {};
        const config: Record<string, unknown> = {};
        for (const field of fields) {
            const key = pathKey(field.path);
            const raw = (draft[key] ?? '').trim();
            if (field.kind === 'select') { setAt(config, field.path, raw); continue; }
            if (field.kind === 'nullable' && raw === '') { setAt(config, field.path, null); continue; }
            if (field.kind === 'list') {
                const values = raw.split(',').map((part) => part.trim()).filter(Boolean).map(Number);
                if (!values.length || values.some((value) => !Number.isFinite(value) || value <= 0)) next[`config.${key}`] = 'Enter positive numbers separated by commas.';
                setAt(config, field.path, values);
                continue;
            }
            const value = Number(raw);
            if (raw === '' || !Number.isFinite(value) || value < 0) next[`config.${key}`] = 'Enter a number that is not negative.';
            setAt(config, field.path, value);
        }
        if (provider === 'agora') {
            const rows = tierMap.map((row) => ({ field: row.field.trim(), tier: row.tier })).filter((row) => row.field);
            if (new Set(rows.map((row) => row.field)).size !== rows.length) next['config.field_tier_map'] = 'Each usage field can only be listed once.';
            config.field_tier_map = Object.fromEntries(rows.map((row) => [row.field, row.tier]));
        }
        if (reason.trim() === '') next.reason = 'Enter a reason for the audit record.';
        setErrors(next);
        if (Object.keys(next).length) return;
        router.put(`/admin/accounts-analytics/providers/${encodeURIComponent(provider)}/settings`, { enabled, config: config as never, reason: reason.trim() }, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: () => onClose(),
            onError: (serverErrors) => setErrors(serverErrors),
        });
    };

    const error = (key: string) => errors[key] ? <span role="alert" className="text-xs font-normal text-rose-700">{errors[key]}</span> : null;
    const unknownErrors = Object.entries(errors).filter(([key]) => key !== 'reason' && key !== 'enabled' && !key.startsWith('config.'));

    return <dialog ref={dialog} aria-labelledby="aa-settings-title" onClose={onClose} onClick={(event) => { if (event.target === event.currentTarget) onClose(); }} className="admin-dialog admin-dialog--medium">
        <div className="admin-dialog__content">
            <div className="flex items-start justify-between gap-4"><div className="min-w-0"><h2 id="aa-settings-title" className="text-lg font-semibold text-[#24134b]">{label} settings</h2><p className="mt-1 text-sm text-slate-500">Thresholds and prices only. Credentials are never edited here. Changes are audited, and you may be asked to confirm with an authentication code.</p></div><button type="button" aria-label="Close settings dialog" onClick={onClose} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X aria-hidden="true" className="size-4" /></button></div>
            <form noValidate onSubmit={submit} className="mt-5 space-y-4">
                <label className="flex items-center gap-3 text-sm font-medium text-slate-700"><input type="checkbox" checked={enabled} onChange={(event) => setEnabled(event.target.checked)} className="size-4 accent-[#6c4dff]" />Sync this provider automatically</label>
                {error('enabled')}
                <div className="grid gap-4 sm:grid-cols-2">{fields.map((field) => {
                    const key = pathKey(field.path);
                    const fieldId = `aa-field-${key.replace(/\./g, '-')}`;
                    return <label key={key} htmlFor={fieldId} className={labelClass}>{field.label}
                        {field.kind === 'select'
                            ? <select id={fieldId} value={draft[key] ?? ''} onChange={(event) => setDraft({ ...draft, [key]: event.target.value })} className={inputClass}>{field.options?.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}</select>
                            : <input id={fieldId} type={field.kind === 'list' ? 'text' : 'number'} inputMode="decimal" min={0} step={field.step ?? '1'} value={draft[key] ?? ''} onChange={(event) => setDraft({ ...draft, [key]: event.target.value })} aria-invalid={Boolean(errors[`config.${key}`])} className={inputClass} />}
                        {field.help && <span className="text-xs font-normal text-slate-500">{field.help}</span>}
                        {error(`config.${key}`)}
                    </label>;
                })}</div>
                {provider === 'agora' && <fieldset className="rounded-xl border border-slate-200 p-3"><legend className="px-1 text-[11px] font-semibold text-slate-500">Agora usage field to billing tier</legend>
                    <p className="text-xs text-slate-500">Agora does not document this mapping, so it is an assumption you can correct. Usage in an unlisted field is shown as unmapped.</p>
                    <div className="mt-3 grid gap-2">{tierMap.map((row, index) => <div key={index} className="flex flex-wrap items-center gap-2">
                        <input aria-label={`Usage field name, row ${index + 1}`} value={row.field} maxLength={60} onChange={(event) => setTierMap(tierMap.map((item, at) => at === index ? { ...item, field: event.target.value } : item))} className={`${inputClass} min-w-0 flex-1`} />
                        <select aria-label={`Tier for ${row.field || `row ${index + 1}`}`} value={row.tier} onChange={(event) => setTierMap(tierMap.map((item, at) => at === index ? { ...item, tier: event.target.value as Tier } : item))} className={`${inputClass} w-36`}>{tiers.map((tier) => <option key={tier.key} value={tier.key}>{tier.label}</option>)}</select>
                        <button type="button" aria-label={`Remove ${row.field || `row ${index + 1}`}`} onClick={() => setTierMap(tierMap.filter((_, at) => at !== index))} className="grid size-10 place-items-center rounded-lg text-slate-400 hover:bg-slate-100"><X aria-hidden="true" className="size-4" /></button>
                    </div>)}</div>
                    <button type="button" onClick={() => setTierMap([...tierMap, { field: '', tier: 'audio' }])} className="mt-3 h-9 rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700">Add field</button>
                    {error('config.field_tier_map')}
                </fieldset>}
                <label className={labelClass}>Reason for change<textarea value={reason} maxLength={500} onChange={(event) => { setReason(event.target.value); setErrors((current) => ({ ...current, reason: '' })); }} aria-invalid={Boolean(errors.reason)} placeholder="Why are the settings changing" className="min-h-20 rounded-xl border border-[#e9e5f5] p-3 text-[13px] font-normal text-[#3b3156] focus-visible:outline-violet-300" /><span className="text-xs font-normal text-slate-500">Required for the audit record.</span>{error('reason')}</label>
                {unknownErrors.map(([key, message]) => <p key={key} role="alert" className="text-xs text-rose-700">{message}</p>)}
                <p className="text-[11px] text-slate-400">Last changed {settings.updatedAt ? `${istDateTime(settings.updatedAt)} by ${settings.updatedBy ?? 'a removed admin'}` : 'never. Defaults apply.'}</p>
                <div className="admin-dialog__actions"><button type="button" onClick={onClose} className="h-10 rounded-xl px-4 text-sm font-semibold text-slate-600 hover:bg-slate-50">Cancel</button><button type="submit" disabled={processing} className={primaryButton}><Save aria-hidden="true" className="size-4" />{processing ? 'Saving…' : 'Save settings'}</button></div>
            </form>
        </div>
    </dialog>;
}
