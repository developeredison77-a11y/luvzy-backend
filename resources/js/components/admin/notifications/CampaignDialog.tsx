import { router, useForm } from '@inertiajs/react';
import { Search, Users, X } from 'lucide-react';
import { useEffect, useId, useMemo, useState, type FormEvent } from 'react';
import NotificationPreview from '@/components/admin/notifications/NotificationPreview';
import { api, Badge, Field, inputClass, Modal, number, primaryButton, ReasonDialog, secondaryButton, textareaClass, titleCase, type TemplateOptions, type TemplateRow } from '@/components/admin/notifications/shared';

type Props = {
    templates: TemplateRow[];
    options: TemplateOptions;
    initialTemplateId?: number | null;
    onClose: () => void;
};

type Recipient = { id: number; name: string; email: string | null; profile_type: string | null };
type PreviewData = { preview: { title: string; message: string }; imageUrl: string | null; deepLink: string | null };

const AUDIENCES = [['all', 'All members'], ['boys', 'Boys'], ['girls', 'Girls'], ['individual', 'Individual members']] as const;
const SCHEDULES = [['immediate', 'Send now'], ['once', 'Once, at a set time'], ['daily', 'Every day until cancelled'], ['daily_range', 'Every day between two dates']] as const;

/** Debounced JSON read that ignores a result once its inputs changed. */
function useDebouncedLoad<T>(key: string, enabled: boolean, load: (signal: AbortSignal) => Promise<T>, delay = 300) {
    const [state, setState] = useState<{ data: T | null; loading: boolean; failed: boolean }>({ data: null, loading: false, failed: false });
    useEffect(() => {
        if (!enabled) { setState({ data: null, loading: false, failed: false }); return; }
        const controller = new AbortController();
        setState((current) => ({ ...current, loading: true, failed: false }));
        const timer = window.setTimeout(() => {
            load(controller.signal).then((data) => setState({ data, loading: false, failed: false })).catch((error) => { if (!controller.signal.aborted) { void error; setState({ data: null, loading: false, failed: true }); } });
        }, delay);
        return () => { window.clearTimeout(timer); controller.abort(); };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key, enabled]);
    return state;
}

export default function CampaignDialog({ templates, options, initialTemplateId = null, onClose }: Props) {
    const id = useId();
    const form = useForm({
        template_id: initialTemplateId ? String(initialTemplateId) : '', purpose: '', title: '', message: '', deep_link: '',
        audience_type: 'all', verification: '', activity: '', target_user_ids: [] as number[],
        schedule_type: 'immediate', scheduled_at: '', starts_on: '', ends_on: '', daily_send_time: '09:00',
        expires_at: '', quiet_start: '', quiet_end: '', frequency_cap_per_day: '', dedupe_hours: '', reason: '',
    });
    const data = form.data;
    const errors = form.errors as Partial<Record<string, string>>;
    const [selected, setSelected] = useState<Recipient[]>([]);
    const [search, setSearch] = useState('');
    const [results, setResults] = useState<Recipient[]>([]);
    const [searchFailed, setSearchFailed] = useState(false);
    const [previewAs, setPreviewAs] = useState('default');
    const [customize, setCustomize] = useState(false);
    const [problems, setProblems] = useState<Record<string, string>>({});
    const [confirming, setConfirming] = useState(false);
    const template = templates.find((item) => String(item.id) === data.template_id) ?? null;
    const purpose = (data.purpose || template?.purpose || 'promotional') as 'promotional' | 'transactional';
    const individual = data.audience_type === 'individual';
    const maxIndividual = options.maxIndividualRecipients;

    useEffect(() => {
        if (!individual || search.trim().length < 2) { setResults([]); setSearchFailed(false); return; }
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            api<{ data: Recipient[] }>('get', '/admin/notification-campaigns/recipients', { params: { search: search.trim() }, signal: controller.signal })
                .then((payload) => { setResults(payload.data); setSearchFailed(false); })
                .catch(() => { if (!controller.signal.aborted) { setResults([]); setSearchFailed(true); } });
        }, 250);
        return () => { window.clearTimeout(timer); controller.abort(); };
    }, [search, individual]);

    const audienceParams = useMemo(() => ({
        audience_type: data.audience_type, purpose,
        ...(individual ? { target_user_ids: data.target_user_ids } : {}),
        ...(!individual && (data.verification || data.activity) ? { audience_filters: { ...(data.verification ? { verification: data.verification } : {}), ...(data.activity ? { activity: data.activity } : {}) } } : {}),
    }), [data.audience_type, data.verification, data.activity, data.target_user_ids, purpose, individual]);
    const count = useDebouncedLoad<{ count: number; targeted: number }>(JSON.stringify(audienceParams), !individual || data.target_user_ids.length > 0,
        (signal) => api('get', '/admin/notification-campaigns/recipient-count', { params: audienceParams, signal }));

    const previewParams = useMemo(() => ({
        template_id: data.template_id, purpose,
        ...(previewAs === 'boy' || previewAs === 'girl' ? { as: previewAs } : {}),
        ...(previewAs.startsWith('user:') ? { user_id: previewAs.slice(5) } : {}),
        ...(data.title.trim() ? { title: data.title.trim() } : {}), ...(data.message.trim() ? { message: data.message.trim() } : {}), ...(data.deep_link.trim() ? { deep_link: data.deep_link.trim() } : {}),
    }), [data.template_id, data.title, data.message, data.deep_link, previewAs, purpose]);
    const preview = useDebouncedLoad<PreviewData>(JSON.stringify(previewParams), Boolean(data.template_id),
        (signal) => api<{ data: PreviewData }>('get', '/admin/notification-campaigns/preview', { params: previewParams, signal }).then((response) => response.data));

    const addRecipient = (user: Recipient) => {
        if (selected.some((item) => item.id === user.id) || selected.length >= maxIndividual) return;
        setSelected([...selected, user]);
        form.setData('target_user_ids', [...data.target_user_ids, user.id]);
        setSearch(''); setResults([]);
    };
    const removeRecipient = (userId: number) => {
        setSelected(selected.filter((item) => item.id !== userId));
        form.setData('target_user_ids', data.target_user_ids.filter((item) => item !== userId));
        if (previewAs === `user:${userId}`) setPreviewAs('default');
    };

    const validate = () => {
        const found: Record<string, string> = {};
        if (!data.template_id) found.template_id = 'Choose a template.';
        if (individual && data.target_user_ids.length === 0) found.target_user_ids = 'Choose at least one member.';
        if (data.schedule_type === 'once' && !data.scheduled_at) found.scheduled_at = 'Choose when to send.';
        if (['daily', 'daily_range'].includes(data.schedule_type)) {
            if (!data.starts_on) found.starts_on = 'Choose the first day.';
            if (!data.daily_send_time) found.daily_send_time = 'Choose the send time.';
        }
        if (data.schedule_type === 'daily_range') {
            if (!data.ends_on) found.ends_on = 'Choose the last day.';
            else if (data.starts_on && data.ends_on < data.starts_on) found.ends_on = 'The last day cannot be before the first day.';
        }
        if ((data.quiet_start === '') !== (data.quiet_end === '')) found.quiet_start = 'Set both the start and the end of quiet hours, or neither.';
        if (data.frequency_cap_per_day !== '' && (Number(data.frequency_cap_per_day) < 1 || Number(data.frequency_cap_per_day) > 20)) found.frequency_cap_per_day = 'Use a number from 1 to 20.';
        if (data.dedupe_hours !== '' && (Number(data.dedupe_hours) < 0 || Number(data.dedupe_hours) > 720)) found.dedupe_hours = 'Use a number from 0 to 720.';
        return found;
    };

    const review = (event: FormEvent) => {
        event.preventDefault();
        const found = validate();
        setProblems(found);
        form.clearErrors();
        if (Object.keys(found).length === 0) setConfirming(true);
    };

    const send = (reason: string) => {
        form.transform((values) => {
            const payload: Record<string, unknown> = { template_id: Number(values.template_id), audience_type: values.audience_type, schedule_type: values.schedule_type, reason };
            if (values.purpose) payload.purpose = values.purpose;
            if (values.title.trim()) payload.title = values.title.trim();
            if (values.message.trim()) payload.message = values.message.trim();
            if (values.deep_link.trim()) payload.deep_link = values.deep_link.trim();
            if (values.audience_type === 'individual') payload.target_user_ids = values.target_user_ids;
            else if (values.verification || values.activity) payload.audience_filters = { ...(values.verification ? { verification: values.verification } : {}), ...(values.activity ? { activity: values.activity } : {}) };
            if (values.schedule_type === 'once') payload.scheduled_at = values.scheduled_at;
            if (values.schedule_type === 'daily' || values.schedule_type === 'daily_range') { payload.starts_on = values.starts_on; payload.daily_send_time = values.daily_send_time; }
            if (values.schedule_type === 'daily_range') payload.ends_on = values.ends_on;
            if (values.expires_at) payload.expires_at = values.expires_at;
            if (values.quiet_start && values.quiet_end) { payload.quiet_hours_start = values.quiet_start; payload.quiet_hours_end = values.quiet_end; }
            if (values.frequency_cap_per_day !== '') payload.frequency_cap_per_day = Number(values.frequency_cap_per_day);
            if (values.dedupe_hours !== '') payload.dedupe_hours = Number(values.dedupe_hours);
            return payload as typeof values;
        });
        // The server may first ask for a fresh authentication code (step-up); it then returns to this page.
        form.post('/admin/notification-campaigns', {
            preserveScroll: true,
            onSuccess: () => { setConfirming(false); onClose(); router.reload({ only: ['campaigns', 'analytics'] }); },
            onError: (serverErrors) => { if (!serverErrors.reason) setConfirming(false); },
        });
    };

    const audienceText = (() => {
        if (individual) return `${selected.length} chosen member${selected.length === 1 ? '' : 's'}`;
        const base = AUDIENCES.find(([value]) => value === data.audience_type)?.[1] ?? 'members';
        const extra = [data.verification && titleCase(data.verification), data.activity && titleCase(data.activity)].filter(Boolean).join(', ');
        return `${base}${extra ? ` (${extra.toLowerCase()})` : ''}`;
    })();
    const scheduleText = (() => {
        if (data.schedule_type === 'once') return `on ${data.scheduled_at.replace('T', ' ')} UTC`;
        if (data.schedule_type === 'daily') return `every day at ${data.daily_send_time} UTC from ${data.starts_on} until cancelled`;
        if (data.schedule_type === 'daily_range') return `every day at ${data.daily_send_time} UTC from ${data.starts_on} to ${data.ends_on}`;
        return 'right away';
    })();
    const sendsNow = data.schedule_type === 'immediate';
    const err = (field: string) => problems[field] ?? errors[field];
    const set = (key: Exclude<keyof typeof data, 'target_user_ids'>, value: string) => { form.setData((current) => ({ ...current, [key]: value })); if (problems[key]) setProblems((current) => { const rest = { ...current }; delete rest[key]; return rest; }); };

    return <Modal size="xwide" eyebrow="Campaign · in-app and push" title="Send a notification" onClose={onClose} locked={form.processing}
        overlay={confirming && <ReasonDialog title={sendsNow ? `Send “${template?.title ?? ''}” now?` : `Schedule “${template?.title ?? ''}”?`} confirmLabel={sendsNow ? 'Send campaign' : 'Schedule campaign'} tone={sendsNow ? 'danger' : 'primary'} processing={form.processing} error={errors.reason}
            description={<>To {audienceText}{count.data ? `, about ${number(count.data.count)} eligible` : ''}, {scheduleText}. {sendsNow ? 'A sent notification cannot be recalled. ' : ''}You may be asked for an authentication code first.</>}
            onConfirm={send} onCancel={() => setConfirming(false)} />}>
        <form noValidate onSubmit={review} className="mt-5 grid gap-6 lg:grid-cols-[minmax(0,1fr)_300px]">
            <div className="min-w-0 space-y-6">
                <section aria-labelledby={`${id}-content`} className="space-y-4"><h3 id={`${id}-content`} className="text-sm font-semibold text-[#24134b]">1. Content</h3>
                    <Field label="Template" error={err('template_id')}><select value={data.template_id} onChange={(event) => set('template_id', event.target.value)} aria-invalid={Boolean(err('template_id'))} className={inputClass}><option value="">Choose a template</option>{templates.map((item) => <option key={item.id} value={item.id}>{item.title} ({item.purpose})</option>)}</select></Field>
                    {templates.length === 0 && <p className="text-xs text-amber-700">No template is switched on. Enable or create a campaign template first.</p>}
                    <div className="flex flex-wrap items-center gap-3">
                        <Field label="Purpose" hint="Promotional respects the offers switch." className="min-w-48 flex-1"><select value={data.purpose} onChange={(event) => set('purpose', event.target.value)} className={inputClass}><option value="">Template default{template ? ` (${template.purpose})` : ''}</option>{options.purposes.map((item) => <option key={item} value={item}>{titleCase(item)}</option>)}</select></Field>
                        <button type="button" aria-expanded={customize} onClick={() => setCustomize(!customize)} className={`${secondaryButton} self-end`}>{customize ? 'Hide text changes' : 'Change text for this send'}</button>
                    </div>
                    {customize && <div className="space-y-3 rounded-xl border border-[#e9e5f5] bg-slate-50/60 p-3"><p className="text-xs text-slate-500">Optional. Empty fields keep the template text. Boys and girls versions of the template still apply.</p>
                        <Field label="Title" error={err('title')}><input maxLength={160} value={data.title} onChange={(event) => set('title', event.target.value)} className={inputClass} /></Field>
                        <Field label="Message" error={err('message')}><textarea rows={3} maxLength={1000} value={data.message} onChange={(event) => set('message', event.target.value)} className={textareaClass} /></Field>
                        <Field label="Opens screen" error={err('deep_link')}><select value={options.deepLinks.includes(data.deep_link) ? data.deep_link : ''} onChange={(event) => set('deep_link', event.target.value)} className={inputClass}><option value="">Template default</option>{options.deepLinks.map((link) => <option key={link} value={link}>{link}</option>)}</select></Field></div>}
                </section>

                <section aria-labelledby={`${id}-audience`} className="space-y-4"><h3 id={`${id}-audience`} className="text-sm font-semibold text-[#24134b]">2. Audience</h3>
                    <div className="grid gap-4 sm:grid-cols-3">
                        <Field label="Who" error={err('audience_type')}><select value={data.audience_type} onChange={(event) => set('audience_type', event.target.value)} className={inputClass}>{AUDIENCES.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></Field>
                        {!individual && <><Field label="Verification"><select value={data.verification} onChange={(event) => set('verification', event.target.value)} className={inputClass}><option value="">Any</option><option value="verified">Verified</option><option value="unverified">Unverified</option></select></Field>
                            <Field label="Activity" hint={`active = seen in ${options.defaults.activeDays} days`}><select value={data.activity} onChange={(event) => set('activity', event.target.value)} className={inputClass}><option value="">Any</option><option value="active">Active</option><option value="inactive">Inactive</option></select></Field></>}
                    </div>
                    {individual && <div className="space-y-2"><div className="relative"><label htmlFor={`${id}-search`} className="mb-1.5 block text-xs font-semibold text-slate-600">Find members ({selected.length}/{maxIndividual})</label><Search aria-hidden="true" className="pointer-events-none absolute left-3 top-[2.2rem] size-4 text-slate-400" /><input id={`${id}-search`} value={search} onChange={(event) => setSearch(event.target.value)} disabled={selected.length >= maxIndividual} placeholder="Name or email, at least 2 characters" className={`${inputClass} pl-9`} /></div>
                        {searchFailed && <p role="alert" className="text-xs text-rose-700">The search failed. Try again.</p>}
                        {results.length > 0 && <ul aria-label="Search results" className="max-h-44 overflow-y-auto rounded-lg border border-slate-200">{results.map((user) => <li key={user.id}><button type="button" disabled={selected.some((item) => item.id === user.id)} onClick={() => addRecipient(user)} className="block w-full border-b border-slate-100 px-3 py-2 text-left text-sm last:border-0 hover:bg-violet-50 disabled:opacity-50">{user.name} · #{user.id}<span className="block text-xs text-slate-500">{user.email ? `${user.email} · ` : ''}{user.profile_type ?? 'No profile type'}</span></button></li>)}</ul>}
                        {search.trim().length >= 2 && !searchFailed && results.length === 0 && <p className="text-xs text-slate-500">No active member with notifications on matches.</p>}
                        {selected.length > 0 && <ul aria-label="Chosen members" className="flex flex-wrap gap-2">{selected.map((user) => <li key={user.id} className="inline-flex items-center gap-1 rounded-full bg-violet-50 py-1 pl-3 pr-1 text-xs font-medium text-violet-900">{user.name} · #{user.id}<button type="button" aria-label={`Remove ${user.name}`} onClick={() => removeRecipient(user.id)} className="grid size-6 place-items-center rounded-full hover:bg-violet-100"><X aria-hidden="true" className="size-3" /></button></li>)}</ul>}
                        {err('target_user_ids') && <p role="alert" className="text-xs text-rose-700">{err('target_user_ids')}</p>}</div>}
                    <div aria-live="polite" className="flex flex-wrap items-center gap-2 rounded-lg bg-violet-50 px-3 py-2 text-sm text-violet-900"><Users aria-hidden="true" className="size-4" />
                        {individual && data.target_user_ids.length === 0 ? <span>Choose members to see the count.</span> : count.loading && !count.data ? <span>Counting…</span> : count.failed ? <span>The count could not be loaded.</span> : count.data ? <span><strong>{number(count.data.count)}</strong> eligible of {number(count.data.targeted)} active members{count.loading ? ' (updating…)' : ''}.</span> : <span>—</span>}
                        <span className="text-xs text-violet-800/70">Members with in-app notifications off{purpose === 'promotional' ? ' or offers off' : ''} are skipped.</span></div>
                    {count.data && count.data.count === 0 && !individual && <p role="alert" className="text-xs text-amber-700">Nobody is eligible for this audience, so the server will refuse to send.</p>}
                    {err('audience_type') && <p role="alert" className="text-xs text-rose-700">{err('audience_type')}</p>}
                </section>

                <section aria-labelledby={`${id}-when`} className="space-y-4"><h3 id={`${id}-when`} className="text-sm font-semibold text-[#24134b]">3. Schedule and limits</h3>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="When" error={err('schedule_type')}><select value={data.schedule_type} onChange={(event) => set('schedule_type', event.target.value)} className={inputClass}>{SCHEDULES.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></Field>
                        {data.schedule_type === 'once' && <Field label="Send at (UTC)" error={err('scheduled_at')}><input type="datetime-local" value={data.scheduled_at} onChange={(event) => set('scheduled_at', event.target.value)} className={inputClass} /></Field>}
                        {(data.schedule_type === 'daily' || data.schedule_type === 'daily_range') && <>
                            <Field label="First day (UTC)" error={err('starts_on')}><input type="date" value={data.starts_on} onChange={(event) => set('starts_on', event.target.value)} className={inputClass} /></Field>
                            {data.schedule_type === 'daily_range' && <Field label="Last day (UTC)" error={err('ends_on')}><input type="date" value={data.ends_on} min={data.starts_on || undefined} onChange={(event) => set('ends_on', event.target.value)} className={inputClass} /></Field>}
                            <Field label="Send time each day (UTC)" error={err('daily_send_time')}><input type="time" value={data.daily_send_time} onChange={(event) => set('daily_send_time', event.target.value)} className={inputClass} /></Field></>}
                        <Field label="Expires (UTC)" hint="optional · not sent after this" error={err('expires_at')}><input type="datetime-local" value={data.expires_at} onChange={(event) => set('expires_at', event.target.value)} className={inputClass} /></Field>
                    </div>
                    <fieldset className="grid gap-4 sm:grid-cols-2"><legend className="mb-1 text-xs font-semibold text-slate-600">Quiet hours <span className="font-normal text-slate-400">optional · {options.quietHoursTimezone} · push waits until the window ends</span></legend>
                        <Field label="From"><input type="time" value={data.quiet_start} onChange={(event) => set('quiet_start', event.target.value)} className={inputClass} /></Field>
                        <Field label="Until" error={err('quiet_start') ?? err('quiet_hours_start')}><input type="time" value={data.quiet_end} onChange={(event) => set('quiet_end', event.target.value)} className={inputClass} /></Field></fieldset>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Max promotional per member per day" hint={`default ${options.defaults.frequencyCapPerDay}`} error={err('frequency_cap_per_day')}><input type="number" min={1} max={20} inputMode="numeric" value={data.frequency_cap_per_day} onChange={(event) => set('frequency_cap_per_day', event.target.value)} placeholder={String(options.defaults.frequencyCapPerDay)} className={inputClass} /></Field>
                        <Field label="Do not repeat within (hours)" hint={`default ${options.defaults.dedupeHours}`} error={err('dedupe_hours')}><input type="number" min={0} max={720} inputMode="numeric" value={data.dedupe_hours} onChange={(event) => set('dedupe_hours', event.target.value)} placeholder={String(options.defaults.dedupeHours)} className={inputClass} /></Field>
                    </div>
                </section>
            </div>

            <aside aria-label="Preview" className="space-y-3 lg:sticky lg:top-0 lg:self-start">
                <Field label="Preview as"><select value={previewAs} onChange={(event) => setPreviewAs(event.target.value)} className={inputClass}><option value="default">Sample member</option><option value="boy">A boy</option><option value="girl">A girl</option>{selected.map((user) => <option key={user.id} value={`user:${user.id}`}>{user.name} (#{user.id})</option>)}</select></Field>
                {!data.template_id ? <p className="rounded-xl border border-dashed border-slate-300 p-4 text-center text-xs text-slate-500">Choose a template to preview it.</p> : preview.data ? <NotificationPreview title={preview.data.preview.title} message={preview.data.preview.message} imageUrl={preview.data.imageUrl} deepLink={preview.data.deepLink} caption={previewAs === 'default' ? 'Sample: Riya' : undefined} /> : preview.failed ? <p role="alert" className="text-xs text-rose-700">The preview could not be loaded.</p> : <p className="text-center text-xs text-slate-500">Loading preview…</p>}
                <div className="text-center"><Badge tone={purpose === 'promotional' ? 'amber' : 'green'}>{titleCase(purpose)}</Badge></div>
            </aside>

            {Object.keys(errors).length > 0 && !confirming && <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800 lg:col-span-2"><p className="font-semibold">The notification was not sent. Fix this and try again:</p><ul className="mt-1 list-disc pl-4">{[...new Set(Object.values(errors))].map((message) => <li key={message}>{message}</li>)}</ul></div>}
            <div className="admin-dialog__actions border-t border-slate-100 pt-4 lg:col-span-2"><button type="button" onClick={onClose} disabled={form.processing} className={secondaryButton}>Cancel</button><button type="submit" disabled={form.processing} className={primaryButton}>{sendsNow ? 'Review and send' : 'Review and schedule'}</button></div>
        </form>
    </Modal>;
}
