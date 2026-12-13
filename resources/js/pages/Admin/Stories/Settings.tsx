import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminLayout from '@/components/admin/AdminLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import { Save } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type Settings = {
    enabled: boolean;
    media_review_required: boolean;
    expiration_days: number;
    max_image_size_kb: number;
    max_video_size_kb: number;
    max_video_duration_seconds: number;
    daily_submission_limit: number;
    comments_enabled: boolean;
    reactions_enabled: boolean;
};

const fields: { key: Exclude<keyof Settings, 'enabled' | 'media_review_required' | 'comments_enabled' | 'reactions_enabled'>; label: string; unit: string; min: number; max: number }[] = [
    { key: 'expiration_days', label: 'Story expiration', unit: 'days', min: 1, max: 7 },
    { key: 'max_image_size_kb', label: 'Maximum image size', unit: 'KB', min: 256, max: 20480 },
    { key: 'max_video_size_kb', label: 'Maximum video size', unit: 'KB', min: 1024, max: 204800 },
    { key: 'max_video_duration_seconds', label: 'Maximum video duration', unit: 'seconds', min: 5, max: 180 },
    { key: 'daily_submission_limit', label: 'Daily submissions per member', unit: 'stories', min: 1, max: 20 },
];

export default function StorySettingsPage({ settings }: { settings: Settings }) {
    const form = useForm<Settings>(settings);
    const [confirming, setConfirming] = useState(false);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        setConfirming(true);
    };
    const sendSettings = () => form.put('/admin/stories/settings', { onSuccess: () => setConfirming(false), onError: () => setConfirming(false) });
    const onOff = (value: boolean) => value ? 'On' : 'Off';

    return <AdminLayout><Head title="Story settings" /><div className="w-full min-w-0 space-y-6">
        <div><p className="text-sm font-medium text-[#705caa]">Trust & safety</p><h1 className="mt-1 text-2xl font-semibold sm:text-3xl tracking-[-.035em] text-[#24134b]">Story settings</h1><p className="mt-2 text-sm text-slate-500">Configure upload limits, retention, profile photo review, and member interactions.</p></div>
        <nav aria-label="Stories moderation" className="flex flex-wrap gap-2"><Link href="/admin/stories" className="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">Stories</Link><Link href="/admin/story-reports" className="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">Reported stories</Link><span aria-current="page" className="rounded-xl bg-violet-700 px-4 py-2 text-sm font-semibold text-white">Settings</span></nav>
        <form onSubmit={submit} className="space-y-5 rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm sm:p-6 lg:p-7">
            <div className="grid gap-4 xl:grid-cols-2">
            <label className="flex h-full items-start justify-between gap-4 rounded-xl border border-slate-100 p-4"><span><strong className="block text-sm text-slate-800">Enable Stories</strong><small className="mt-1 block text-xs text-slate-500">When disabled, member feeds and new submissions are unavailable.</small></span><input type="checkbox" checked={form.data.enabled} onChange={(event) => form.setData('enabled', event.target.checked)} className="mt-1 size-5 shrink-0 accent-violet-700" /></label>
            <label className="flex h-full items-start justify-between gap-4 rounded-xl border border-amber-200 bg-amber-50 p-4"><span><strong className="block text-sm text-slate-800">Require manual profile photo review</strong><small className="mt-1 block text-xs text-slate-600">When enabled, new member profile photos stay private until an admin approves them. Stories are not affected: every new story always waits for admin approval on the Stories page, and its expiration countdown starts when it is approved. Existing pending submissions are unchanged.</small></span><input type="checkbox" checked={form.data.media_review_required} onChange={(event) => form.setData('media_review_required', event.target.checked)} className="mt-1 size-5 shrink-0 accent-violet-700" /></label>
            </div>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-5">{fields.map((field) => <label key={field.key} className="grid min-w-0 content-start gap-1.5 text-sm font-semibold text-slate-700">{field.label}<span className="relative"><input type="number" min={field.min} max={field.max} value={form.data[field.key]} onChange={(event) => form.setData(field.key, Number(event.target.value))} className="h-11 w-full rounded-xl border border-[#e9e5f5] px-3 pr-16 text-sm font-medium focus-visible:outline-violet-300" /><span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs font-normal text-slate-400">{field.unit}</span></span>{form.errors[field.key] && <small className="text-rose-600">{form.errors[field.key]}</small>}</label>)}</div>
            <div className="grid gap-3 sm:grid-cols-2">{([['comments_enabled', 'Allow story comments'], ['reactions_enabled', 'Allow story reactions']] as const).map(([key, label]) => <label key={key} className="flex items-center gap-3 rounded-xl border border-slate-100 p-4 text-sm font-semibold text-slate-700"><input type="checkbox" checked={form.data[key]} onChange={(event) => form.setData(key, event.target.checked)} className="size-5 shrink-0 accent-violet-700" />{label}</label>)}</div>
            {form.errors.enabled && <p role="alert" className="text-sm text-rose-600">{form.errors.enabled}</p>}
            <footer className="flex flex-col justify-between gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center"><p className="text-xs text-slate-400">Changing expiration only affects stories approved from now on.</p><button disabled={form.processing} className="inline-flex h-11 w-full shrink-0 items-center justify-center gap-2 rounded-xl bg-violet-700 px-5 sm:w-auto text-sm font-semibold text-white hover:bg-violet-800 disabled:opacity-60"><Save className="size-4" />{form.processing ? 'Saving…' : 'Save settings'}</button></footer>
        </form>
        {confirming && <AdminConfirmDialog
            title="Save story settings?"
            description={<><p>These limits apply to members right away. Existing published stories keep their expiration time.</p><ul className="mt-2 space-y-0.5 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><li><strong>Stories:</strong> {form.data.enabled ? 'Enabled' : 'Disabled (member feeds and new submissions are unavailable)'}</li><li><strong>Manual profile photo review:</strong> {onOff(form.data.media_review_required)}</li>{fields.map((field) => <li key={field.key}><strong>{field.label}:</strong> {form.data[field.key]} {field.unit}</li>)}<li><strong>Comments:</strong> {onOff(form.data.comments_enabled)}</li><li><strong>Reactions:</strong> {onOff(form.data.reactions_enabled)}</li></ul></>}
            confirmLabel="Save settings" tone="warning" processing={form.processing} onConfirm={sendSettings} onCancel={() => setConfirming(false)} />}
    </div></AdminLayout>;
}
