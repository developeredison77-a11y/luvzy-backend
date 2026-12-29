import AdminLayout from '@/components/admin/AdminLayout';
import { Head, useForm } from '@inertiajs/react';
import { Save } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';

type Settings = {
    android_latest_version: string | null;
    android_min_version: string | null;
    android_update_url: string | null;
    android_update_message: string | null;
    android_update_mode: 'optional' | 'mandatory';
    android_update_enabled: boolean;
    migration_enabled: boolean;
    migration_app_name: string | null;
    migration_package_id: string | null;
    migration_store_url: string | null;
    migration_title: string | null;
    migration_description: string | null;
    android_maintenance_enabled: boolean;
    website_maintenance_enabled: boolean;
    maintenance_title: string | null;
    maintenance_description: string | null;
    maintenance_restore_message: string | null;
    website_banner_enabled: boolean;
    website_banner_text: string | null;
    website_banner_url: string | null;
    website_banner_button_text: string | null;
};

type Props = { settings: Settings; suggestedLatestVersion: string | null; suggestedLatestVersionMembers: number; updatedAt: string | null; can: { manage: boolean } };

const input = 'h-11 w-full rounded-xl border border-[#e9e5f5] px-3 text-sm font-medium focus-visible:outline-violet-300 disabled:bg-slate-50';
const textarea = 'w-full resize-y rounded-xl border border-[#e9e5f5] px-3 py-2.5 text-sm font-medium focus-visible:outline-violet-300 disabled:bg-slate-50';

const pick = <K extends keyof Settings>(settings: Settings, keys: readonly K[]) => Object.fromEntries(keys.map((key) => [key, settings[key] ?? (typeof settings[key] === 'boolean' ? false : '')])) as { [P in K]: Exclude<Settings[P], null> };

function Field({ label, hint, warning, error, children }: { label: string; hint?: string; warning?: string; error?: string; children: ReactNode }) {
    return <label className="grid min-w-0 content-start gap-1.5 text-sm font-semibold text-slate-700">{label}{children}{hint && <small className="font-normal text-slate-500">{hint}</small>}{warning && <small className="font-normal text-amber-700">{warning}</small>}{error && <small role="alert" className="text-rose-600">{error}</small>}</label>;
}

function Toggle({ label, hint, checked, disabled, onChange }: { label: string; hint: string; checked: boolean; disabled: boolean; onChange: (value: boolean) => void }) {
    return <label className="flex items-start justify-between gap-4 rounded-xl border border-slate-100 p-4"><span><strong className="block text-sm text-slate-800">{label}</strong><small className="mt-1 block text-xs text-slate-500">{hint}</small></span><input type="checkbox" disabled={disabled} checked={checked} onChange={(event) => onChange(event.target.checked)} className="mt-1 size-5 shrink-0 accent-violet-700" /></label>;
}

/** What members see with the current (unsaved) App version values. The update version is the latest one, else the minimum one. */
function UpdateSummary({ enabled, mode, target }: { enabled: boolean; mode: string; target: string }) {
    const [tone, text] = !enabled
        ? ['border-slate-200 bg-slate-50 text-slate-600', 'Updates off: no update screen or prompt is shown to anyone.']
        : target === ''
          ? ['border-slate-200 bg-slate-50 text-slate-600', 'No version set: nobody is prompted or blocked.']
          : mode === 'mandatory'
            ? ['border-rose-200 bg-rose-50 text-rose-800', `Mandatory: apps below ${target} are blocked until they update.`]
            : ['border-violet-200 bg-violet-50 text-violet-800', `Optional: apps below ${target} are offered the update and can choose Later.`];

    return <p role="status" className={`rounded-xl border px-4 py-3 text-sm font-medium ${tone}`}>{text}</p>;
}

/** One card, one form, one required reason, one Save. */
type Values = Record<string, string | boolean>;

function Section<T extends Values>({ title, description, path, initial, canManage, children }: {
    title: string;
    description: string;
    path: string;
    initial: T;
    canManage: boolean;
    children: (form: { data: T & { reason: string }; setData: (key: keyof T & string, value: string | boolean) => void; errors: Partial<Record<string, string>>; disabled: boolean }) => ReactNode;
}) {
    const form = useForm<Values>({ ...initial, reason: '' });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(path, { preserveScroll: true, onSuccess: () => form.setData('reason', '') });
    };

    return <form onSubmit={submit} className="space-y-5 rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm sm:p-6">
        <div><h2 className="text-lg font-semibold text-[#24134b]">{title}</h2><p className="mt-1 text-sm text-slate-500">{description}</p></div>
        {children({ data: form.data as T & { reason: string }, setData: (key, value) => form.setData((data) => ({ ...data, [key]: value })), errors: form.errors as Partial<Record<string, string>>, disabled: !canManage || form.processing })}
        {canManage && <footer className="grid gap-3 border-t border-slate-100 pt-5 sm:grid-cols-[1fr_auto] sm:items-end">
            <Field label="Reason (required)" hint="Recorded in the audit log." error={form.errors.reason}><textarea rows={2} maxLength={500} value={String(form.data.reason)} onChange={(event) => form.setData('reason', event.target.value)} className={textarea} placeholder="Why is this being changed?" /></Field>
            <button disabled={form.processing || String(form.data.reason).trim() === ''} className="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-violet-700 px-5 text-sm font-semibold text-white hover:bg-violet-800 disabled:opacity-60 sm:w-auto"><Save className="size-4" />{form.processing ? 'Saving…' : 'Save'}</button>
        </footer>}
    </form>;
}

export default function AppSettingsPage({ settings, suggestedLatestVersion, suggestedLatestVersionMembers, updatedAt, can }: Props) {
    return <AdminLayout><Head title="App settings" /><div className="w-full min-w-0 space-y-6">
        <div><p className="text-sm font-medium text-[#705caa]">Administration</p><h1 className="mt-1 text-2xl font-semibold sm:text-3xl tracking-[-.035em] text-[#24134b]">App settings</h1><p className="mt-2 text-sm text-slate-500">Control the Android app version gate, the move to a new Play Store app, maintenance mode and the website Play Store banner. Changes reach open apps and the website within seconds.{updatedAt && <> Last changed {new Date(updatedAt).toLocaleString()}.</>}</p></div>
        <div className="grid gap-6 xl:grid-cols-2">
            <Section title="App version" description="Versions are the app's versionName (x.y.z). The update type decides whether older apps are only prompted or blocked. A missing version header is never blocked." path="/admin/app-settings/version" canManage={can.manage}
                initial={{ ...pick(settings, ['android_latest_version', 'android_min_version', 'android_update_url', 'android_update_message', 'android_update_mode', 'android_update_enabled'] as const), android_latest_version: settings.android_latest_version ?? suggestedLatestVersion ?? '' }}>
                {({ data, setData, errors, disabled }) => { const off = disabled || !data.android_update_enabled;
                    // Greyed out while updates are off, but a field with an error stays editable so the save can be fixed.
                    const locked = (field: string) => disabled || (off && !errors[field]); return <>
                    <Toggle label="App update checks" hint="On: the update type below applies. Off: no update screen and no update prompt for anyone, whatever the type. The values below are kept." checked={data.android_update_enabled} disabled={disabled} onChange={(value) => setData('android_update_enabled', value)} />
                    <UpdateSummary enabled={data.android_update_enabled} mode={data.android_update_mode} target={data.android_latest_version.trim() || data.android_min_version.trim()} />
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Latest version" hint={suggestedLatestVersion ? `Newest installed version: ${suggestedLatestVersion}` : undefined} warning={!settings.android_latest_version && suggestedLatestVersion && data.android_latest_version === suggestedLatestVersion ? `Suggested from installed apps (${suggestedLatestVersionMembers} members) — not saved yet. Check it before saving.` : undefined} error={errors.android_latest_version}><input disabled={locked('android_latest_version')} value={data.android_latest_version} onChange={(event) => setData('android_latest_version', event.target.value)} placeholder="1.2.0" className={input} /></Field>
                        <Field label="Minimum supported version" hint="Used as the update version when Latest version is empty." error={errors.android_min_version}><input disabled={locked('android_min_version')} value={data.android_min_version} onChange={(event) => setData('android_min_version', event.target.value)} placeholder="1.0.0" className={input} /></Field>
                    </div>
                    <Field label="Update type" hint={data.android_update_mode === 'mandatory' ? 'Apps below the update version are blocked by an update screen until they update. It cannot be skipped.' : 'Apps below the update version see Update now / Later and can keep using the app. Nobody is blocked.'} error={errors.android_update_mode}><select disabled={locked('android_update_mode')} value={data.android_update_mode} onChange={(event) => setData('android_update_mode', event.target.value)} className={input}><option value="optional">Optional</option><option value="mandatory">Mandatory</option></select></Field>
                    <Field label="Play Store link" hint="https://play.google.com/store/apps/details?id=your.package.id" error={errors.android_update_url}><input disabled={locked('android_update_url')} value={data.android_update_url} onChange={(event) => setData('android_update_url', event.target.value)} className={input} /></Field>
                    <Field label="Update message" error={errors.android_update_message}><textarea disabled={locked('android_update_message')} rows={3} maxLength={500} value={data.android_update_message} onChange={(event) => setData('android_update_message', event.target.value)} className={textarea} /></Field>
                </>; }}
            </Section>
            <Section title="App migration" description="Tell app users to move to a new Play Store app. Clients show the screen; the server does not block anything for this." path="/admin/app-settings/migration" canManage={can.manage}
                initial={pick(settings, ['migration_enabled', 'migration_app_name', 'migration_package_id', 'migration_store_url', 'migration_title', 'migration_description'] as const)}>
                {({ data, setData, errors, disabled }) => <>
                    <Toggle label="Show migration screen" hint="Needs every field below." checked={data.migration_enabled} disabled={disabled} onChange={(value) => setData('migration_enabled', value)} />
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="New app name" error={errors.migration_app_name}><input disabled={disabled} maxLength={60} value={data.migration_app_name} onChange={(event) => setData('migration_app_name', event.target.value)} className={input} /></Field>
                        <Field label="New package id" error={errors.migration_package_id}><input disabled={disabled} value={data.migration_package_id} onChange={(event) => setData('migration_package_id', event.target.value)} placeholder="in.luvzy.app" className={input} /></Field>
                    </div>
                    <Field label="New app Play Store link" hint="Its id must equal the package id above." error={errors.migration_store_url}><input disabled={disabled} value={data.migration_store_url} onChange={(event) => setData('migration_store_url', event.target.value)} className={input} /></Field>
                    <Field label="Title" error={errors.migration_title}><input disabled={disabled} maxLength={120} value={data.migration_title} onChange={(event) => setData('migration_title', event.target.value)} className={input} /></Field>
                    <Field label="Description" error={errors.migration_description}><textarea disabled={disabled} rows={3} maxLength={1000} value={data.migration_description} onChange={(event) => setData('migration_description', event.target.value)} className={textarea} /></Field>
                </>}
            </Section>
            <Section title="Maintenance" description="Blocks members on the chosen surface, except sign-out, legal documents and calls already in progress. The website also keeps account deletion. One message is shared by the app and the website." path="/admin/app-settings/maintenance" canManage={can.manage}
                initial={pick(settings, ['android_maintenance_enabled', 'website_maintenance_enabled', 'maintenance_title', 'maintenance_description', 'maintenance_restore_message'] as const)}>
                {({ data, setData, errors, disabled }) => <>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Toggle label="Android app maintenance" hint="New and accepted calls are refused too." checked={data.android_maintenance_enabled} disabled={disabled} onChange={(value) => setData('android_maintenance_enabled', value)} />
                        <Toggle label="Website maintenance" hint="Includes sign-in and registration." checked={data.website_maintenance_enabled} disabled={disabled} onChange={(value) => setData('website_maintenance_enabled', value)} />
                    </div>
                    <Field label="Title" error={errors.maintenance_title}><input disabled={disabled} maxLength={120} value={data.maintenance_title} onChange={(event) => setData('maintenance_title', event.target.value)} className={input} /></Field>
                    <Field label="Description" error={errors.maintenance_description}><textarea disabled={disabled} rows={3} maxLength={1000} value={data.maintenance_description} onChange={(event) => setData('maintenance_description', event.target.value)} className={textarea} /></Field>
                    <Field label="Restore message" hint="For example: We will be back shortly." error={errors.maintenance_restore_message}><input disabled={disabled} maxLength={255} value={data.maintenance_restore_message} onChange={(event) => setData('maintenance_restore_message', event.target.value)} className={input} /></Field>
                </>}
            </Section>
            <Section title="Website Play Store banner" description="A banner on the website that sends visitors to the Play Store." path="/admin/app-settings/banner" canManage={can.manage}
                initial={pick(settings, ['website_banner_enabled', 'website_banner_text', 'website_banner_url', 'website_banner_button_text'] as const)}>
                {({ data, setData, errors, disabled }) => <>
                    <Toggle label="Show banner" hint="Needs every field below." checked={data.website_banner_enabled} disabled={disabled} onChange={(value) => setData('website_banner_enabled', value)} />
                    <Field label="Banner text" error={errors.website_banner_text}><input disabled={disabled} maxLength={160} value={data.website_banner_text} onChange={(event) => setData('website_banner_text', event.target.value)} className={input} /></Field>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Button text" error={errors.website_banner_button_text}><input disabled={disabled} maxLength={40} value={data.website_banner_button_text} onChange={(event) => setData('website_banner_button_text', event.target.value)} className={input} /></Field>
                        <Field label="Play Store link" error={errors.website_banner_url}><input disabled={disabled} value={data.website_banner_url} onChange={(event) => setData('website_banner_url', event.target.value)} className={input} /></Field>
                    </div>
                </>}
            </Section>
        </div>
    </div></AdminLayout>;
}
