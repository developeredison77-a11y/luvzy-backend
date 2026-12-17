import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import { useForm } from '@inertiajs/react';
import { Coins, FileText, Info, RotateCcw, Save, SlidersHorizontal, ToggleRight } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Button, Card, Field, coin, fieldClass, textAreaClass, type SpotlightSettings } from './shared';

type Props = { settings: SpotlightSettings; canManage: boolean };
type DayKey = 'minimum_days' | 'maximum_days' | 'advance_days';

const packs = [['one_day', '1-day pack', 1], ['three_day', '3-day pack', 3], ['seven_day', '7-day pack', 7], ['custom_per_day', 'Custom, per day', 1]] as const;
const dayRules: [DayKey, string, string, number][] = [
    ['minimum_days', 'Minimum days', 'Shortest booking a member can make.', 30],
    ['maximum_days', 'Maximum days', 'Longest single booking (up to 30).', 30],
    ['advance_days', 'Book ahead (days)', 'How far ahead dates open (up to 365).', 365],
];

function Switch({ checked, onChange, disabled, label, description }: { checked: boolean; onChange: (value: boolean) => void; disabled: boolean; label: string; description: string }) {
    return <div className="flex items-start justify-between gap-4 rounded-xl border border-slate-100 bg-slate-50/50 p-4">
        <div className="min-w-0"><p className="text-sm font-semibold text-slate-800">{label}</p><p className="mt-0.5 text-xs leading-5 text-slate-500">{description}</p></div>
        <button type="button" role="switch" aria-checked={checked} aria-label={label} disabled={disabled} onClick={() => onChange(!checked)} className={`relative mt-0.5 h-6 w-11 shrink-0 rounded-full transition disabled:cursor-not-allowed disabled:opacity-50 ${checked ? 'bg-[#6c4dff]' : 'bg-slate-300'}`}>
            <span aria-hidden="true" className={`absolute top-0.5 size-5 rounded-full bg-white shadow transition-all ${checked ? 'left-[22px]' : 'left-0.5'}`} />
        </button>
    </div>;
}

export default function SettingsTab({ settings, canManage }: Props) {
    const form = useForm({ enabled: settings.enabled, visible: settings.visible, pricing: settings.pricing, minimum_days: settings.minimum_days, maximum_days: settings.maximum_days, advance_days: settings.advance_days, timezone: settings.timezone, cancellation_policy: settings.cancellation_policy, reason: '' });
    const [confirming, setConfirming] = useState(false);
    const errors = form.errors as Record<string, string | undefined>;
    const timezones = useMemo(() => { try { return (Intl as unknown as { supportedValuesOf?: (key: string) => string[] }).supportedValuesOf?.('timeZone') ?? []; } catch { return []; } }, []);
    const settingKeys = ['enabled', 'visible', 'pricing', 'minimum_days', 'maximum_days', 'advance_days', 'timezone', 'cancellation_policy'] as const;
    const changed = settingKeys.some((key) => JSON.stringify(form.data[key]) !== JSON.stringify(settings[key]));
    const oneDay = form.data.pricing.one_day ?? 0;
    const send = () => form.post('/admin/spotlight/settings', { preserveScroll: true, onSuccess: () => { setConfirming(false); form.setData('reason', ''); }, onError: () => setConfirming(false) });
    const reset = () => { form.setData({ enabled: settings.enabled, visible: settings.visible, pricing: settings.pricing, minimum_days: settings.minimum_days, maximum_days: settings.maximum_days, advance_days: settings.advance_days, timezone: settings.timezone, cancellation_policy: settings.cancellation_policy, reason: '' }); form.clearErrors(); };
    const knownErrors = ['enabled', 'visible', 'pricing.one_day', 'pricing.three_day', 'pricing.seven_day', 'pricing.custom_per_day', 'minimum_days', 'maximum_days', 'advance_days', 'timezone', 'cancellation_policy', 'reason'];

    return <form onSubmit={(event) => { event.preventDefault(); setConfirming(true); }} className="space-y-5">
        {!canManage && <p className="flex items-center gap-2 rounded-xl border border-violet-100 bg-violet-50/60 px-4 py-3 text-sm text-slate-700"><Info className="size-4 shrink-0 text-violet-600" />You can view these settings but not change them.</p>}

        <div className="grid gap-5 xl:grid-cols-2">
            <Card title="Availability" icon={ToggleRight} description="Control whether members can see and buy Spotlight.">
                <div className="space-y-3">
                    <Switch label="Accept new bookings" description="When off, members cannot buy new Spotlight days. Existing bookings stay." checked={form.data.enabled} disabled={!canManage} onChange={(value) => form.setData('enabled', value)} />
                    <Switch label="Show Spotlight promotion" description="Show the Spotlight promotion on the website and in the app." checked={form.data.visible} disabled={!canManage} onChange={(value) => form.setData('visible', value)} />
                </div>
            </Card>

            <Card title="Pricing" icon={Coins} description="Coins charged for each package. Applies to new bookings only.">
                <div className="grid gap-4 sm:grid-cols-2">
                    {packs.map(([key, label, days]) => {
                        const value = form.data.pricing[key] ?? 0;
                        const perDay = days > 1 && value > 0 ? Math.round(value / days) : null;
                        const saving = perDay !== null && oneDay > 0 ? Math.round((1 - value / (oneDay * days)) * 100) : null;
                        return <Field key={key} label={label} htmlFor={`price-${key}`} error={errors[`pricing.${key}`]} hint={perDay !== null ? <>≈ {coin(perDay)} coins/day{saving !== null && saving > 0 ? ` · ${saving}% less than 1-day` : ''}</> : key === 'custom_per_day' ? 'Charged for each day of a custom booking.' : 'Base price for a single day.'}>
                            <div className="relative"><input id={`price-${key}`} type="number" min={1} max={100000000} disabled={!canManage} value={value} onChange={(event) => form.setData('pricing', { ...form.data.pricing, [key]: Number(event.target.value) })} className={`${fieldClass} pr-14 tabular-nums`} /><span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs text-slate-400">coins</span></div>
                        </Field>;
                    })}
                </div>
            </Card>

            <Card title="Booking rules" icon={SlidersHorizontal} description="Limits on how members book their dates.">
                <div className="grid gap-4 sm:grid-cols-3">
                    {dayRules.map(([key, label, hint, max]) => <Field key={key} label={label} htmlFor={`rule-${key}`} hint={hint} error={errors[key]}>
                        <input id={`rule-${key}`} type="number" min={1} max={max} disabled={!canManage} value={form.data[key]} onChange={(event) => form.setData(key, Number(event.target.value))} className={`${fieldClass} tabular-nums`} />
                    </Field>)}
                </div>
                <Field className="mt-4" label="Timezone" htmlFor="spotlight-timezone" hint="Spotlight days start and end at midnight in this timezone." error={errors.timezone}>
                    <input id="spotlight-timezone" list="spotlight-timezones" disabled={!canManage} value={form.data.timezone} onChange={(event) => form.setData('timezone', event.target.value)} className={fieldClass} placeholder="Asia/Kolkata" />
                    <datalist id="spotlight-timezones">{timezones.map((zone) => <option key={zone} value={zone} />)}</datalist>
                </Field>
            </Card>

            <Card title="Cancellation policy" icon={FileText} description="Shown to members before they buy.">
                <Field label="Policy text" htmlFor="spotlight-policy" error={errors.cancellation_policy} hint={<span className={form.data.cancellation_policy.length < 10 ? 'text-amber-700' : ''}>{form.data.cancellation_policy.length}/500 characters (at least 10)</span>}>
                    <textarea id="spotlight-policy" rows={7} minLength={10} maxLength={500} disabled={!canManage} value={form.data.cancellation_policy} onChange={(event) => form.setData('cancellation_policy', event.target.value)} className={textAreaClass} />
                </Field>
            </Card>
        </div>

        {canManage && <section className="sticky bottom-3 z-10 rounded-2xl border border-[#e9e5f5] bg-white/95 p-4 shadow-[0_18px_50px_-24px_rgba(52,31,94,.45)] backdrop-blur sm:p-5" aria-label="Save changes">
            <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-end">
                <Field label="Reason for change (required)" htmlFor="spotlight-reason" error={errors.reason} hint="Saved to the audit log with the new values.">
                    <input id="spotlight-reason" maxLength={500} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} className={fieldClass} placeholder={changed ? 'Why are you changing these settings?' : 'Make a change above first'} />
                </Field>
                <div className="flex flex-wrap items-center gap-2 lg:pb-[22px]">
                    <span className={`mr-1 inline-flex items-center gap-1.5 text-xs font-medium ${changed ? 'text-amber-700' : 'text-slate-400'}`}><span aria-hidden="true" className={`size-2 rounded-full ${changed ? 'bg-amber-500' : 'bg-slate-300'}`} />{changed ? 'Unsaved changes' : 'No changes'}</span>
                    <Button tone="ghost" icon={RotateCcw} onClick={reset} disabled={!changed || form.processing}>Reset</Button>
                    <Button type="submit" icon={Save} disabled={!changed || form.data.reason.trim().length === 0 || form.processing}>Save settings</Button>
                </div>
            </div>
            {Object.entries(errors).filter(([key, error]) => error && !knownErrors.includes(key)).map(([key, error]) => <p key={key} role="alert" className="mt-2 text-sm text-rose-700">{error}</p>)}
        </section>}

        {confirming && <AdminConfirmDialog
            title="Save Spotlight settings?"
            description={<><p>The new pricing and rules apply to new bookings. Existing confirmed bookings remain unchanged.</p><ul className="mt-2 space-y-0.5 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><li><strong>New bookings:</strong> {form.data.enabled ? 'Accepted' : 'Not accepted'}</li><li><strong>Promotion on website:</strong> {form.data.visible ? 'Shown' : 'Hidden'}</li><li><strong>Pricing (coins):</strong> 1 day {coin(form.data.pricing.one_day ?? 0)}, 3 day {coin(form.data.pricing.three_day ?? 0)}, 7 day {coin(form.data.pricing.seven_day ?? 0)}, custom per day {coin(form.data.pricing.custom_per_day ?? 0)}</li><li><strong>Days:</strong> minimum {form.data.minimum_days}, maximum {form.data.maximum_days}, advance {form.data.advance_days}</li><li><strong>Timezone:</strong> {form.data.timezone}</li>{form.data.reason.trim() && <li><strong>Reason:</strong> {form.data.reason.trim()}</li>}</ul></>}
            confirmLabel="Save settings" tone="warning" processing={form.processing} onConfirm={send} onCancel={() => setConfirming(false)} />}
    </form>;
}
