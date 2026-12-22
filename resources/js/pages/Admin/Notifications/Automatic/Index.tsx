import AdminLayout from '@/components/admin/AdminLayout';
import TemplateDialog from '@/components/admin/notifications/TemplateDialog';
import { api, ApiError, Badge, dateTime, FALLBACK_TEMPLATE_OPTIONS, inputClass, number, ReasonDialog, secondaryButton, StatGrid, titleCase, Toggle, type Stats, type TemplateRow } from '@/components/admin/notifications/shared';
import { Head, Link, router } from '@inertiajs/react';
import { Pencil, Power, Search, ShieldCheck, UserRound } from 'lucide-react';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';

type AutomaticType = {
    key: string; label: string; essential: boolean; seeded: boolean; templateId: number | null; enabled: boolean; boysEnabled: boolean; girlsEnabled: boolean;
    boysApplicable: boolean; girlsApplicable: boolean; effective: boolean; warning: string | null; content: TemplateRow | null; stats7d: Stats;
};
type Activity = { id: number; at: string | null; type: string; typeLabel: string; userId: number; userName: string | null; accountType: string | null; inApp: string | null; push: string | null; skipReason: string | null };
type UserType = { key: string; label: string; essential: boolean; allowed: boolean; reason: string | null; override: boolean | null };
type UserState = { id: number; name: string; status: string; profileType: string | null; notificationsEnabled: boolean; overrideCount: number; types: UserType[] };
type Found = { id: number; name: string; email: string | null; status: string; profile_type: string | null; notifications_enabled: boolean | null };

type Props = {
    master: { enabled: boolean; status: 'on' | 'off'; updatedAt: string | null; updatedBy: string | null };
    audiences: { boys: boolean; girls: boolean };
    summary: { total: number; enabled: number; disabled: number; last7Days: Stats };
    types: AutomaticType[];
    recentActivity: Activity[];
    selectedUser: UserState | null;
    canEditContent: boolean;
    options: { reasonMinLength: number; reasonMaxLength: number; keys: string[] };
};

type Pending = { title: string; description: ReactNode; confirmLabel: string; tone: 'danger' | 'primary'; run: (reason: string) => void };

const SETTINGS_URL = '/admin/notifications/automatic/settings';
const pushTone = (status: string | null) => status === 'accepted' ? 'green' : status === 'failed' ? 'red' : status === 'skipped' ? 'amber' : 'slate';
const inAppTone = (status: string | null) => status === 'stored' ? 'green' : status === 'skipped' ? 'amber' : 'slate';
const ESSENTIAL_NOTE = 'Incoming call alerts are always sent so calls can ring.';
const OVERRIDES = [['inherit', 'Inherit', null], ['on', 'Force on', true], ['off', 'Force off', false]] as const;

function SummaryCard({ label, value, hint, tone = 'default' }: { label: string; value: ReactNode; hint?: string; tone?: 'default' | 'ok' | 'off' }) {
    return <article className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">{label}</p><p className={`mt-2 text-2xl font-semibold ${tone === 'off' ? 'text-rose-700' : tone === 'ok' ? 'text-emerald-700' : 'text-[#24134b]'}`}>{value}</p>{hint && <p className="mt-1 text-[11px] text-slate-400">{hint}</p>}</article>;
}

function SwitchRow({ label, description, checked, onChange, disabled, switchLabel }: { label: string; description?: string; checked: boolean; onChange: (next: boolean) => void; disabled?: boolean; switchLabel: string }) {
    return <div className="flex items-center justify-between gap-3 py-2"><div className="min-w-0"><p className="text-sm font-medium text-slate-800">{label}</p>{description && <p className="text-[11px] text-slate-500">{description}</p>}</div><Toggle checked={checked} onChange={onChange} disabled={disabled} label={switchLabel} /></div>;
}

export default function AutomaticNotificationsPage({ master, audiences, summary, types, recentActivity, selectedUser, canEditContent, options }: Props) {
    const id = useId();
    const [pending, setPending] = useState<Pending | null>(null);
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState('');
    const [editing, setEditing] = useState<TemplateRow | null>(null);

    const [search, setSearch] = useState('');
    const [found, setFound] = useState<Found[]>([]);
    const [searchState, setSearchState] = useState<'idle' | 'loading' | 'failed'>('idle');
    const [user, setUser] = useState<UserState | null>(selectedUser);
    const [userError, setUserError] = useState('');
    // The member panel's id, read when a settings PATCH finishes (the panel's effective state depends on those settings).
    const shownUserId = useRef<number | null>(selectedUser?.id ?? null);
    shownUserId.current = user?.id ?? null;

    const ask = (next: Pending) => { setError(''); setPending(next); };
    const close = () => { if (!processing) { setPending(null); setError(''); } };

    /** One Inertia PATCH of the page's own settings. A step-up redirect to the code screen is followed by Inertia. */
    const patch = (url: string, payload: Record<string, boolean>) => (reason: string) => router.patch(url, { ...payload, reason }, {
        preserveScroll: true,
        onStart: () => { setProcessing(true); setError(''); },
        onSuccess: () => { setPending(null); if (shownUserId.current !== null) void loadUser(shownUserId.current); },
        onError: (errors) => setError(errors.reason ?? errors.message ?? Object.values(errors)[0] ?? 'The change could not be saved.'),
        onFinish: () => setProcessing(false),
    });

    const changeMaster = (next: boolean) => ask({
        title: next ? 'Switch automatic notifications back on?' : 'Switch all automatic notifications off?',
        description: next ? 'All automatic notifications work again, with the per-type and boys/girls settings exactly as they were before.' : 'The non-essential automatic notifications will not be sent or stored until you switch this back on. Incoming call alerts are essential and are still sent so calls can ring. Every per-type, boys and girls setting is kept, so switching on restores them.',
        confirmLabel: next ? 'Switch on' : 'Switch off', tone: next ? 'primary' : 'danger', run: patch(SETTINGS_URL, { master_enabled: next }),
    });
    const changeAudience = (field: 'boys_enabled' | 'girls_enabled', next: boolean) => {
        const who = field === 'boys_enabled' ? 'boys' : 'girls';
        ask({ title: `${next ? 'Allow' : 'Stop'} automatic notifications for ${who}?`, description: next ? `All automatic types that are on will reach ${who} again.` : `No automatic notification will reach ${who}, whatever the per-type switches say. The per-type settings are kept.`, confirmLabel: next ? 'Allow' : 'Stop', tone: next ? 'primary' : 'danger', run: patch(SETTINGS_URL, { [field]: next }) });
    };
    const changeType = (type: AutomaticType, field: 'enabled' | 'boys_enabled' | 'girls_enabled', next: boolean) => {
        const what = field === 'enabled' ? '' : field === 'boys_enabled' ? ' for boys' : ' for girls';
        ask({ title: `${next ? 'Switch on' : 'Switch off'} “${type.label}”${what}?`, description: next ? 'It is sent again when the event happens, if the master and audience switches allow it.' : `It will not be sent${what || ' to anyone'} when the event happens.`, confirmLabel: next ? 'Switch on' : 'Switch off', tone: next ? 'primary' : 'danger', run: patch(`/admin/notifications/automatic/types/${type.key}`, { [field]: next }) });
    };

    useEffect(() => {
        if (search.trim().length < 1) { setFound([]); setSearchState('idle'); return; }
        const controller = new AbortController();
        setSearchState('loading');
        const timer = window.setTimeout(() => {
            api<{ data: Found[] }>('get', '/admin/notifications/automatic/users', { params: { search: search.trim() }, signal: controller.signal })
                .then((payload) => { setFound(payload.data); setSearchState('idle'); })
                .catch(() => { if (!controller.signal.aborted) { setFound([]); setSearchState('failed'); } });
        }, 300);
        return () => { window.clearTimeout(timer); controller.abort(); };
    }, [search]);

    const loadUser = async (userId: number) => {
        setUserError('');
        try { setUser((await api<{ data: UserState }>('get', `/admin/notifications/automatic/users/${userId}`)).data); setFound([]); setSearch(''); }
        catch (failure) { setUserError(failure instanceof ApiError ? failure.message : 'The member could not be loaded.'); }
    };

    /** Override and reset are JSON calls, so the answer is the member's new effective state. */
    const userWrite = (call: (reason: string) => Promise<{ data: UserState }>) => async (reason: string) => {
        setProcessing(true); setError('');
        try { setUser((await call(reason)).data); setPending(null); }
        catch (failure) { setError(failure instanceof ApiError ? failure.for('reason') : 'The change could not be saved.'); }
        finally { setProcessing(false); }
    };
    const changeOverride = (target: UserState, type: UserType, value: boolean | null) => {
        if (type.override === value) return;
        const text = value === null ? 'inherit the default settings' : value ? 'always receive it (unless the master switch is off)' : 'never receive it';
        ask({ title: `${target.name}: ${type.label}`, description: `This member will ${text}. The master switch still wins over any override.`, confirmLabel: 'Save override', tone: 'primary',
            run: userWrite((reason) => api('put', `/admin/notifications/automatic/users/${target.id}/overrides`, { data: { template_key: type.key, enabled: value, reason } })) });
    };
    const resetUser = (target: UserState) => ask({ title: `Reset ${target.name} to the defaults?`, description: `All ${target.overrideCount} override${target.overrideCount === 1 ? '' : 's'} of this member are removed. Every type is inherited again.`, confirmLabel: 'Reset member', tone: 'danger',
        run: userWrite((reason) => api('delete', `/admin/notifications/automatic/users/${target.id}/overrides`, { data: { reason } })) });

    const week = summary.last7Days;
    return <AdminLayout><Head title="Automatic notifications" /><div className="min-w-0 space-y-6">
        <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
            <div><p className="text-sm font-medium text-[#705caa]">Customer communications</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Automatic notifications</h1><p className="mt-2 max-w-2xl text-sm text-slate-500">Six system notifications are sent by real events: a new message, an incoming or missed call, a verified purchase, a withdrawal update and a verification change. The switches here take effect immediately.</p></div>
            <Link href="/admin/notification-templates" className={secondaryButton}>Campaigns &amp; templates</Link>
        </div>

        {!master.enabled && <p role="status" className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><strong>Automatic notifications are off.</strong> Incoming-call alerts are essential and still ring. The other automatic notifications are not sent. The settings below are kept and apply again when the master switch is on.</p>}

        <section aria-label="Summary" className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <SummaryCard label="Automatic notifications" value={number(summary.total)} />
            <SummaryCard label="Switched on" value={number(summary.enabled)} tone="ok" hint="Type switch, before master and audience" />
            <SummaryCard label="Switched off" value={number(summary.disabled)} tone={summary.disabled ? 'off' : 'default'} />
            <SummaryCard label="Global status" value={master.status === 'on' ? 'On' : 'Off'} tone={master.enabled ? 'ok' : 'off'} hint={master.updatedAt ? `Changed ${dateTime(master.updatedAt)}${master.updatedBy ? ` by ${master.updatedBy}` : ''}` : undefined} />
        </section>

        <section aria-labelledby={`${id}-week`} className="space-y-3"><div><h2 id={`${id}-week`} className="text-base font-semibold text-[#24134b]">Last 7 days, all six types</h2><p className="text-xs text-slate-500">“Accepted” means FCM accepted the push for sending. It does not confirm the phone received it.</p></div><StatGrid stats={week} /></section>

        <section aria-labelledby={`${id}-master`} className="grid gap-4 lg:grid-cols-[2fr_1fr]">
            <div className={`rounded-2xl border p-5 shadow-sm ${master.enabled ? 'border-emerald-200 bg-emerald-50/40' : 'border-rose-200 bg-rose-50/40'}`}>
                <div className="flex items-start justify-between gap-4"><div className="flex min-w-0 gap-3"><span className="grid size-10 shrink-0 place-items-center rounded-xl bg-white text-violet-700"><Power aria-hidden="true" className="size-5" /></span><div><h2 id={`${id}-master`} className="text-base font-semibold text-[#24134b]">Master switch: all automatic notifications</h2><p className="mt-1 text-xs leading-5 text-slate-600">Turning this off stops the non-essential ones at once; incoming call alerts are essential and keep ringing. Turning it back on restores every per-type, boys and girls setting exactly as it was. It always wins over per-type switches and member overrides.</p></div></div>
                    <Toggle checked={master.enabled} onChange={changeMaster} disabled={processing} label={master.enabled ? 'Switch off all automatic notifications' : 'Switch on all automatic notifications'} /></div>
            </div>
            <div className="rounded-2xl border border-[#e9e5f5] bg-white p-5 shadow-sm"><h2 className="text-sm font-semibold text-[#24134b]">Who receives them</h2><p className="text-[11px] text-slate-500">Applies to all six types.</p>
                <SwitchRow label="Boys" checked={audiences.boys} onChange={(next) => changeAudience('boys_enabled', next)} disabled={processing} switchLabel={`${audiences.boys ? 'Stop' : 'Allow'} automatic notifications for boys`} />
                <SwitchRow label="Girls" checked={audiences.girls} onChange={(next) => changeAudience('girls_enabled', next)} disabled={processing} switchLabel={`${audiences.girls ? 'Stop' : 'Allow'} automatic notifications for girls`} /></div>
        </section>

        <section aria-labelledby={`${id}-types`} className="space-y-3"><h2 id={`${id}-types`} className="text-base font-semibold text-[#24134b]">The six notifications</h2>
            <div className="grid gap-4 xl:grid-cols-2">{types.map((type) => {
                const off = !type.enabled;
                return <article key={type.key} aria-label={type.label} className="rounded-2xl border border-[#e9e5f5] bg-white p-5 shadow-sm">
                    <div className="flex items-start justify-between gap-3"><div className="min-w-0"><h3 className="flex flex-wrap items-center gap-2 text-sm font-semibold text-[#24134b]">{type.label}{type.essential && <Badge tone="violet">Essential</Badge>}</h3><p className="mt-0.5 font-mono text-[11px] text-slate-400">{type.key}</p></div>
                        <Badge tone={type.effective ? 'green' : 'red'}>{type.effective ? (type.essential ? 'Sending (essential)' : 'Sending') : !master.enabled && type.enabled ? 'Off (master)' : 'Off'}</Badge></div>
                    {!type.seeded && <p role="alert" className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">Not seeded: this notification is on by default. Changing a switch creates its settings row.</p>}
                    {type.warning && <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">{type.warning}</p>}
                    <div className="mt-2 divide-y divide-slate-100">
                        {type.essential ? <div className="flex items-center justify-between gap-3 py-2"><p className="text-sm font-medium text-slate-800">Always on</p><span className="text-xs text-slate-500">{ESSENTIAL_NOTE}</span></div> : <>
                        <SwitchRow label="Enabled" description={off ? 'Switched off for everyone.' : 'Sent when the event happens.'} checked={type.enabled} disabled={processing} onChange={(next) => changeType(type, 'enabled', next)} switchLabel={`${type.enabled ? 'Switch off' : 'Switch on'} ${type.label}`} />
                        {type.boysApplicable ? <SwitchRow label="Boys" checked={type.boysEnabled} disabled={processing} onChange={(next) => changeType(type, 'boys_enabled', next)} switchLabel={`${type.boysEnabled ? 'Stop' : 'Allow'} ${type.label} for boys`} /> : <div className="flex items-center justify-between py-2"><p className="text-sm font-medium text-slate-800">Boys</p><span className="text-xs text-slate-500">Not applicable: calls go to girls</span></div>}
                        {type.girlsApplicable ? <SwitchRow label="Girls" checked={type.girlsEnabled} disabled={processing} onChange={(next) => changeType(type, 'girls_enabled', next)} switchLabel={`${type.girlsEnabled ? 'Stop' : 'Allow'} ${type.label} for girls`} /> : null}
                        </>}
                    </div>
                    <dl className="mt-3 grid grid-cols-3 gap-2 text-center text-[11px] text-slate-500 sm:grid-cols-6">{([['stored', 'Stored'], ['accepted', 'Accepted'], ['failed', 'Failed'], ['skipped', 'Skipped'], ['opened', 'Opened'], ['clicked', 'Clicked']] as const).map(([key, label]) => <div key={key} className="rounded-lg bg-slate-50 px-1 py-1.5"><dt>{label}</dt><dd className="text-sm font-semibold text-slate-800">{number(type.stats7d[key])}</dd></div>)}</dl>
                    <p className="mt-1 text-[10px] text-slate-400">Last 7 days</p>
                    {canEditContent && type.content && <button type="button" onClick={() => setEditing(type.content)} className={`${secondaryButton} mt-3 w-full sm:w-auto`}><Pencil aria-hidden="true" className="size-4" />Edit title and message<span className="sr-only"> of {type.label}</span></button>}
                </article>;
            })}</div></section>

        <section aria-labelledby={`${id}-member`} className="rounded-2xl border border-[#e9e5f5] bg-white p-5 shadow-sm">
            <div className="flex items-start gap-3"><span className="grid size-10 shrink-0 place-items-center rounded-xl bg-violet-50 text-violet-700"><UserRound aria-hidden="true" className="size-5" /></span><div><h2 id={`${id}-member`} className="text-base font-semibold text-[#24134b]">Individual member settings</h2><p className="text-xs text-slate-500">See what one member receives and force a type on or off for them. The master switch always wins.</p></div></div>
            <div className="relative mt-4 max-w-md"><label htmlFor={`${id}-search`} className="mb-1.5 block text-xs font-semibold text-slate-600">Find a member</label><Search aria-hidden="true" className="pointer-events-none absolute left-3 top-[2.2rem] size-4 text-slate-400" /><input id={`${id}-search`} value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Name or member number" className={`${inputClass} pl-9`} />
                {(found.length > 0 || searchState !== 'idle' || (search.trim() && !found.length)) && <ul aria-label="Matching members" className="absolute z-10 mt-1 max-h-60 w-full overflow-y-auto rounded-lg border border-slate-200 bg-white shadow-lg">
                    {searchState === 'loading' && <li className="px-3 py-2 text-xs text-slate-500">Searching…</li>}
                    {searchState === 'failed' && <li role="alert" className="px-3 py-2 text-xs text-rose-700">The search failed. Try again.</li>}
                    {searchState === 'idle' && found.length === 0 && <li className="px-3 py-2 text-xs text-slate-500">No member found.</li>}
                    {found.map((item) => <li key={item.id}><button type="button" onClick={() => void loadUser(item.id)} className="block w-full border-b border-slate-100 px-3 py-2 text-left text-sm last:border-0 hover:bg-violet-50">{item.name} · #{item.id}<span className="block text-xs text-slate-500">{item.email ? `${item.email} · ` : ''}{titleCase(item.profile_type) || 'No profile'} · {titleCase(item.status)}</span></button></li>)}
                </ul>}</div>
            {userError && <p role="alert" className="mt-2 text-xs text-rose-700">{userError}</p>}
            {user && <div className="mt-5 space-y-3">
                <div className="flex flex-wrap items-center gap-2"><h3 className="text-sm font-semibold text-slate-900">{user.name} <span className="font-normal text-slate-400">#{user.id}</span></h3><Badge tone="violet">{titleCase(user.profileType) || 'No profile'}</Badge><Badge tone={user.status === 'active' ? 'green' : 'amber'}>{titleCase(user.status)}</Badge>{!user.notificationsEnabled && <Badge tone="amber">Notifications off in app</Badge>}
                    <button type="button" disabled={user.overrideCount === 0 || processing} onClick={() => resetUser(user)} className={`${secondaryButton} ml-auto !h-9`}>Reset to defaults{user.overrideCount > 0 ? ` (${user.overrideCount})` : ''}</button></div>
                <div className="admin-table-scroll overflow-x-auto rounded-xl border border-[#e9e5f5]"><table className="w-full min-w-[640px] text-left"><caption className="sr-only">Effective automatic notification settings of {user.name}</caption><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th scope="col" className="px-4 py-3">Notification</th><th scope="col" className="px-4 py-3">Receives it</th><th scope="col" className="px-4 py-3">Why</th><th scope="col" className="px-4 py-3">Override</th></tr></thead>
                    <tbody className="divide-y divide-slate-100">{user.types.map((type) => <tr key={type.key}><th scope="row" className="px-4 py-3 text-left text-sm font-medium text-slate-800">{type.label}</th><td className="px-4 py-3"><Badge tone={type.allowed ? 'green' : 'red'}>{type.allowed ? 'Yes' : 'No'}</Badge></td><td className="px-4 py-3 text-xs text-slate-600">{type.essential ? ESSENTIAL_NOTE : type.reason ? titleCase(type.reason) : '—'}</td>
                        {type.essential ? <td className="px-4 py-3 text-xs font-semibold text-slate-600">Always on (essential)</td> : <td className="px-4 py-2"><div role="radiogroup" aria-label={`Override for ${type.label}`} className="inline-flex rounded-lg bg-slate-100 p-0.5">{OVERRIDES.map(([value, label, setting]) => <button key={value} type="button" role="radio" aria-checked={type.override === setting} disabled={processing} onClick={() => changeOverride(user, type, setting)} className={`h-8 rounded-md px-3 text-xs font-semibold disabled:opacity-60 ${type.override === setting ? (setting === false ? 'bg-rose-600 text-white' : setting === true ? 'bg-emerald-600 text-white' : 'bg-white text-violet-800 shadow-sm') : 'text-slate-500 hover:text-slate-800'}`}>{label}</button>)}</div></td>}</tr>)}</tbody></table></div>
                <p className="flex items-center gap-1.5 text-[11px] text-slate-400"><ShieldCheck aria-hidden="true" className="size-3.5" />Order of rules: master switch, then the type switch, then boys or girls, then this member's override.</p>
            </div>}
        </section>

        <section aria-labelledby={`${id}-activity`} className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm"><div className="border-b border-slate-100 px-5 py-4"><h2 id={`${id}-activity`} className="text-base font-semibold text-[#24134b]">Recent automatic activity</h2><p className="mt-1 text-xs text-slate-500">The last 50 automatic notifications. Message text is never shown here.</p></div>
            <div role="region" aria-label="Recent automatic activity. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[820px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th scope="col" className="px-5 py-3">Time</th><th scope="col" className="px-4 py-3">Notification</th><th scope="col" className="px-4 py-3">Member</th><th scope="col" className="px-4 py-3">Account</th><th scope="col" className="px-4 py-3">In app</th><th scope="col" className="px-4 py-3">Push</th><th scope="col" className="px-4 py-3">Skip reason</th></tr></thead>
                <tbody className="divide-y divide-slate-100">{recentActivity.map((row) => <tr key={row.id}><td className="whitespace-nowrap px-5 py-3 text-xs text-slate-500">{dateTime(row.at)}</td><td className="px-4 py-3 text-sm font-medium text-slate-800">{row.typeLabel}</td><td className="px-4 py-3 text-sm text-slate-600">{row.userName ?? 'Unknown'} <span className="text-slate-400">#{row.userId}</span></td><td className="px-4 py-3 text-xs text-slate-600">{titleCase(row.accountType) || '—'}</td><td className="px-4 py-3">{row.inApp ? <Badge tone={inAppTone(row.inApp)}>{titleCase(row.inApp)}</Badge> : '—'}</td><td className="px-4 py-3">{row.push ? <Badge tone={pushTone(row.push)}>{row.push === 'accepted' ? 'Accepted by FCM' : titleCase(row.push)}</Badge> : '—'}</td><td className="px-4 py-3 text-xs text-slate-600">{row.skipReason ? titleCase(row.skipReason) : '—'}</td></tr>)}
                    {recentActivity.length === 0 && <tr><td colSpan={7} className="px-5 py-10 text-center text-sm text-slate-400">No automatic notification has been recorded yet.</td></tr>}</tbody></table></div></section>
    </div>

    {pending && <ReasonDialog title={pending.title} description={pending.description} confirmLabel={pending.confirmLabel} tone={pending.tone} minLength={options.reasonMinLength} maxLength={options.reasonMaxLength} processing={processing} error={error} onConfirm={pending.run} onCancel={close} />}
    {editing && <TemplateDialog template={editing} mode="automatic" options={FALLBACK_TEMPLATE_OPTIONS} onClose={() => setEditing(null)} />}
    </AdminLayout>;
}
