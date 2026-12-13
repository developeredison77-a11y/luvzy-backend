import { useForm } from '@inertiajs/react';
import { ImagePlus, Trash2 } from 'lucide-react';
import { useId, useRef, useState, type ChangeEvent, type FormEvent } from 'react';
import NotificationPreview from '@/components/admin/notifications/NotificationPreview';
import { api, ApiError, DEEP_LINK_PATTERN, Field, inputClass, Modal, primaryButton, secondaryButton, textareaClass, titleCase, type TemplateOptions, type TemplateRow } from '@/components/admin/notifications/shared';

type Props = {
    /** The template being edited, or null to create a campaign template. */
    template: TemplateRow | null;
    /** `automatic`: the six automatic types. Only the content can change; key, purpose and the switches stay as they are. */
    mode: 'campaign' | 'automatic';
    options: Pick<TemplateOptions, 'deepLinks' | 'image'> & Partial<Pick<TemplateOptions, 'categories' | 'purposes' | 'placeholders'>>;
    onClose: () => void;
};

type TextField = 'title' | 'message' | 'title_boys' | 'message_boys' | 'title_girls' | 'message_girls';
type Tab = 'base' | 'boys' | 'girls';

const SAMPLE_NAME = 'Riya';
const TABS: { id: Tab; label: string; title: TextField; message: TextField; help: string }[] = [
    { id: 'base', label: 'Base', title: 'title', message: 'message', help: 'Sent to everyone unless a boys or girls version below is filled in.' },
    { id: 'boys', label: 'Boys', title: 'title_boys', message: 'message_boys', help: 'Optional. Leave empty to use the base text for boys.' },
    { id: 'girls', label: 'Girls', title: 'title_girls', message: 'message_girls', help: 'Optional. Leave empty to use the base text for girls.' },
];

export default function TemplateDialog({ template, mode, options, onClose }: Props) {
    const id = useId();
    const editing = template !== null;
    const automatic = mode === 'automatic';
    const initialLink = template?.deepLink ?? '';
    const form = useForm({
        title: template?.title ?? '', message: template?.message ?? '',
        title_boys: template?.titleBoys ?? '', message_boys: template?.messageBoys ?? '',
        title_girls: template?.titleGirls ?? '', message_girls: template?.messageGirls ?? '',
        category: template?.category ?? 'custom', purpose: template?.purpose ?? 'promotional', enabled: template?.enabled ?? true,
        deep_link: initialLink, image_path: template?.imagePath ?? '', reason: '',
    });
    const [tab, setTab] = useState<Tab>('base');
    const [previewAs, setPreviewAs] = useState<'default' | 'boy' | 'girl'>('default');
    const [imageUrl, setImageUrl] = useState<string | null>(template?.imageUrl ?? null);
    const [uploading, setUploading] = useState(false);
    const [imageError, setImageError] = useState('');
    const [customLink, setCustomLink] = useState(Boolean(initialLink) && !options.deepLinks.includes(initialLink));
    const [lastField, setLastField] = useState<TextField>('message');
    const fileInput = useRef<HTMLInputElement>(null);
    const placeholders = (automatic ? template?.placeholders : options.placeholders) ?? [];
    const errors = form.errors as Partial<Record<string, string>>;
    const linkValue = customLink ? '__custom' : form.data.deep_link;
    const linkInvalid = customLink && form.data.deep_link !== '' && !DEEP_LINK_PATTERN.test(form.data.deep_link);

    const insertPlaceholder = (token: string) => {
        const element = document.getElementById(`${id}-${lastField}`) as HTMLInputElement | HTMLTextAreaElement | null;
        const text = `{${token}}`;
        const current = form.data[lastField];
        const start = element?.selectionStart ?? current.length;
        const end = element?.selectionEnd ?? current.length;
        form.setData(lastField, current.slice(0, start) + text + current.slice(end));
        window.requestAnimationFrame(() => { element?.focus(); element?.setSelectionRange(start + text.length, start + text.length); });
    };

    const upload = async (event: ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file) return;
        setImageError('');
        if (file.size > options.image.maxKb * 1024) { setImageError(`The image is larger than ${options.image.maxKb} KB.`); return; }
        setUploading(true);
        try {
            const body = new FormData();
            body.append('image', file);
            const result = await api<{ data: { path: string; url: string | null } }>('post', '/admin/notification-images', { data: body });
            form.setData('image_path', result.data.path);
            setImageUrl(result.data.url);
        } catch (error) {
            setImageError(error instanceof ApiError ? error.for('image') : 'The image could not be uploaded.');
        } finally { setUploading(false); }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const problems: Record<string, string> = {};
        if (form.data.title.trim().length < 2) problems.title = 'Enter a title of at least 2 characters.';
        if (form.data.message.trim().length < 2) problems.message = 'Enter a message of at least 2 characters.';
        for (const field of ['title_boys', 'message_boys', 'title_girls', 'message_girls'] as const) {
            const value = form.data[field].trim();
            if (value !== '' && value.length < 2) problems[field] = 'Use at least 2 characters or leave it empty.';
        }
        if (linkInvalid) problems.deep_link = 'Use one of the app screens, /chats/{id} or /profile/{id}.';
        if (form.data.reason.trim().length < 10) problems.reason = 'Enter a reason of at least 10 characters.';
        if (Object.keys(problems).length) { form.clearErrors(); form.setError(problems as never); return; }
        form.transform((data) => {
            const clean = (value: string) => value.trim() === '' ? null : value.trim();
            const payload: Record<string, unknown> = {
                title: data.title.trim(), message: data.message.trim(),
                title_boys: clean(data.title_boys), message_boys: clean(data.message_boys), title_girls: clean(data.title_girls), message_girls: clean(data.message_girls),
                reason: data.reason.trim(),
            };
            // An unchanged link or image is left out so the stored value is kept as it is.
            if (!editing || data.deep_link !== initialLink) payload.deep_link = clean(data.deep_link);
            if (!editing || data.image_path !== (template?.imagePath ?? '')) payload.image_path = clean(data.image_path);
            if (!automatic) { payload.category = data.category; payload.purpose = data.purpose; if (!editing) payload.enabled = data.enabled; }
            return payload as typeof data;
        });
        const visit = { preserveScroll: true, onSuccess: onClose };
        if (editing) form.patch(`/admin/notification-templates/${template.id}`, visit);
        else form.post('/admin/notification-templates', visit);
    };

    const previewText = (() => {
        const d = form.data;
        const pick = (base: string, boys: string, girls: string) => (previewAs === 'boy' ? boys.trim() : previewAs === 'girl' ? girls.trim() : '') || base;
        const fill = (text: string) => text.replace(/\{name\}/g, SAMPLE_NAME);
        return { title: fill(pick(d.title, d.title_boys, d.title_girls)), message: fill(pick(d.message, d.message_boys, d.message_girls)) };
    })();
    const activeTab = TABS.find((item) => item.id === tab) ?? TABS[0];

    return <Modal size="xwide" eyebrow={automatic ? 'Automatic notification · content only' : 'In-app and push · template'} title={editing ? (automatic ? `Edit “${template.title}”` : 'Edit template') : 'Create template'} onClose={onClose} locked={form.processing}>
        <form noValidate onSubmit={submit} className="mt-5 grid gap-6 lg:grid-cols-[minmax(0,1fr)_300px]">
            <div className="min-w-0 space-y-4">
                {automatic && <p className="rounded-lg bg-violet-50 px-3 py-2 text-xs text-violet-900">This text is shown in the member's in-app notification centre whenever the event happens. For privacy, the phone push for automatic notifications always shows fixed generic text. Its key, purpose and on/off switches are not changed here; use the switches on the Automatic notifications page.</p>}
                <div role="tablist" aria-label="Content version" className="flex gap-1 rounded-xl bg-slate-100 p-1">
                    {TABS.map((item) => <button key={item.id} type="button" role="tab" id={`${id}-tab-${item.id}`} aria-selected={tab === item.id} aria-controls={`${id}-panel`} onClick={() => { setTab(item.id); setLastField(item.message); if (item.id !== 'base') setPreviewAs(item.id === 'boys' ? 'boy' : 'girl'); else setPreviewAs('default'); }} className={`h-9 flex-1 rounded-lg text-sm font-semibold ${tab === item.id ? 'bg-white text-violet-800 shadow-sm' : 'text-slate-500 hover:text-slate-800'}`}>{item.label}{item.id !== 'base' && (form.data[item.title].trim() || form.data[item.message].trim()) ? ' •' : ''}</button>)}
                </div>
                <div id={`${id}-panel`} role="tabpanel" aria-labelledby={`${id}-tab-${tab}`} className="space-y-4">
                    <p className="text-xs text-slate-500">{activeTab.help}</p>
                    <Field label={`Title${tab === 'base' ? '' : ' (optional)'}`} error={errors[activeTab.title]}><input id={`${id}-${activeTab.title}`} maxLength={160} value={form.data[activeTab.title]} onFocus={() => setLastField(activeTab.title)} onChange={(event) => form.setData(activeTab.title, event.target.value)} aria-invalid={Boolean(errors[activeTab.title])} className={inputClass} /></Field>
                    <Field label={`Message${tab === 'base' ? '' : ' (optional)'}`} error={errors[activeTab.message]}><textarea id={`${id}-${activeTab.message}`} rows={4} maxLength={1000} value={form.data[activeTab.message]} onFocus={() => setLastField(activeTab.message)} onChange={(event) => form.setData(activeTab.message, event.target.value)} aria-invalid={Boolean(errors[activeTab.message])} className={textareaClass} /></Field>
                    {placeholders.length > 0 && <div className="flex flex-wrap items-center gap-2 text-xs text-slate-500"><span>Insert placeholder:</span>{placeholders.map((token) => <button key={token} type="button" onClick={() => insertPlaceholder(token)} className="rounded-full border border-violet-200 bg-violet-50 px-2.5 py-1 font-mono text-[11px] font-semibold text-violet-800 hover:bg-violet-100">{`{${token}}`}</button>)}<span className="text-slate-400">{'{name}'} becomes the member's first name.</span></div>}
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    {!automatic && <Field label="Category" error={errors.category}><select value={form.data.category} onChange={(event) => form.setData('category', event.target.value)} className={inputClass}>{(options.categories ?? []).map((item) => <option key={item} value={item}>{titleCase(item)}</option>)}</select></Field>}
                    {!automatic && <Field label="Purpose" error={errors.purpose} hint="Promotional follows the member's offers switch."><select value={form.data.purpose} onChange={(event) => form.setData('purpose', event.target.value as 'promotional' | 'transactional')} className={inputClass}>{(options.purposes ?? []).map((item) => <option key={item} value={item}>{titleCase(item)}</option>)}</select></Field>}
                    <Field label="Opens screen (deep link)" error={errors.deep_link ?? (linkInvalid ? 'Use one of the app screens, /chats/{id} or /profile/{id}.' : undefined)} className={automatic ? 'sm:col-span-2' : ''}>
                        <select value={linkValue} onChange={(event) => { if (event.target.value === '__custom') { setCustomLink(true); form.setData('deep_link', ''); } else { setCustomLink(false); form.setData('deep_link', event.target.value); } }} className={inputClass}>
                            <option value="">None (opens the app)</option>{options.deepLinks.map((link) => <option key={link} value={link}>{link}</option>)}<option value="__custom">Custom: chat or profile…</option>
                        </select>
                        {customLink && <input aria-label="Custom deep link" placeholder="/chats/123 or /profile/123" maxLength={160} value={form.data.deep_link} onChange={(event) => form.setData('deep_link', event.target.value.trim())} className={`${inputClass} mt-2`} />}
                    </Field>
                </div>

                <div className="space-y-2"><p className="text-xs font-semibold text-slate-600">Image <span className="font-normal text-slate-400">optional · {options.image.types.join(', ')} · up to {options.image.maxKb} KB and {options.image.maxPixels}px</span></p>
                    <input ref={fileInput} type="file" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" onChange={upload} aria-label="Upload notification image" className="sr-only" />
                    <div className="flex flex-wrap items-center gap-3">
                        {imageUrl ? <img src={imageUrl} alt="Selected notification" className="h-20 w-32 rounded-lg border border-slate-200 object-cover" /> : <span className="grid h-20 w-32 place-items-center rounded-lg border border-dashed border-slate-300 text-slate-400"><ImagePlus aria-hidden="true" className="size-6" /></span>}
                        <div className="flex flex-wrap gap-2"><button type="button" disabled={uploading} onClick={() => fileInput.current?.click()} className={secondaryButton}>{uploading ? 'Uploading…' : imageUrl ? 'Replace image' : 'Upload image'}</button>{imageUrl && <button type="button" onClick={() => { form.setData('image_path', ''); setImageUrl(null); }} className={`${secondaryButton} text-rose-700`}><Trash2 aria-hidden="true" className="size-4" />Remove</button>}</div>
                    </div>
                    {(imageError || errors.image_path) && <p role="alert" className="text-xs text-rose-700">{imageError || errors.image_path}</p>}
                </div>

                {!editing && <label className="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" checked={form.data.enabled} onChange={(event) => form.setData('enabled', event.target.checked)} className="size-4 accent-violet-600" />Available for campaigns right away</label>}
                <Field label="Reason for this change" hint="Required, 10–1000 characters." error={errors.reason}><textarea rows={2} maxLength={1000} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} aria-invalid={Boolean(errors.reason)} placeholder="Why is this template being added or changed?" className={textareaClass} /></Field>
                {errors.template && <p role="alert" className="text-xs text-rose-700">{errors.template}</p>}
            </div>

            <aside aria-label="Preview" className="space-y-3 lg:sticky lg:top-0 lg:self-start">
                <div role="group" aria-label="Preview as" className="flex gap-1 rounded-xl bg-slate-100 p-1">{([['default', 'Base'], ['boy', 'As boy'], ['girl', 'As girl']] as const).map(([value, label]) => <button key={value} type="button" aria-pressed={previewAs === value} onClick={() => setPreviewAs(value)} className={`h-8 flex-1 rounded-lg text-xs font-semibold ${previewAs === value ? 'bg-white text-violet-800 shadow-sm' : 'text-slate-500'}`}>{label}</button>)}</div>
                <NotificationPreview title={previewText.title} message={previewText.message} imageUrl={imageUrl} deepLink={customLink && linkInvalid ? null : form.data.deep_link || null} caption={automatic ? 'In-app notification (push stays generic)' : undefined} />
                <p className="text-center text-[11px] text-slate-400">Saving stores the text only. Nothing is sent.</p>
            </aside>

            <div className="admin-dialog__actions border-t border-slate-100 pt-4 lg:col-span-2"><button type="button" onClick={onClose} disabled={form.processing} className={secondaryButton}>Cancel</button><button type="submit" disabled={form.processing || uploading} className={primaryButton}>{form.processing ? 'Saving…' : editing ? 'Save changes' : 'Create template'}</button></div>
        </form>
    </Modal>;
}
