import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { Ban, CalendarDays, CalendarRange, ChevronLeft, ChevronRight, Info, Lock, Plus, Search, Sparkles, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Button, Card, EmptyState, StatusBadge, coin, dayLabel, explicitParams, fieldClass, isoDay, parseDay, shiftDay, textAreaClass, todayIn, weekdayLabel, type GirlResult, type Slot, type SpotlightCan, type SpotlightFilters } from './shared';

type Props = { slots: Slot[]; filters: SpotlightFilters; timezone: string; advanceDays: number; can: SpotlightCan };

const weekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const monthStart = (iso: string) => `${iso.slice(0, 7)}-01`;
const monthEnd = (iso: string) => { const date = parseDay(monthStart(iso)); date.setMonth(date.getMonth() + 1, 0); return isoDay(date); };
const addMonths = (iso: string, months: number) => { const date = parseDay(monthStart(iso)); date.setMonth(date.getMonth() + months); return isoDay(date); };
const monthTitle = (iso: string) => parseDay(iso).toLocaleDateString(undefined, { month: 'long', year: 'numeric' });

const cellStyles: Record<string, { box: string; label: string }> = {
    available: { box: 'border-emerald-200 bg-white text-slate-700 hover:border-emerald-400 hover:bg-emerald-50', label: 'Open' },
    reserved: { box: 'border-sky-200 bg-sky-50 text-sky-900 hover:border-sky-400', label: 'Booked' },
    active: { box: 'border-emerald-300 bg-emerald-100 text-emerald-900 hover:border-emerald-500', label: 'Live' },
    completed: { box: 'border-slate-200 bg-slate-100 text-slate-500 hover:border-slate-300', label: 'Done' },
    blocked: { box: 'border-amber-300 bg-amber-50 text-amber-900 bg-[repeating-linear-gradient(135deg,transparent_0_6px,rgba(245,158,11,.12)_6px_12px)] hover:border-amber-500', label: 'Blocked' },
    past: { box: 'border-slate-100 bg-slate-50/70 text-slate-300', label: '' },
    outside: { box: 'border-dashed border-slate-100 bg-transparent text-slate-300', label: '' },
};
const legend = [['available', 'Open', 'bg-white ring-emerald-300'], ['reserved', 'Booked', 'bg-sky-100 ring-sky-300'], ['active', 'Live today', 'bg-emerald-200 ring-emerald-400'], ['blocked', 'Blocked', 'bg-amber-100 ring-amber-400'], ['completed', 'Completed', 'bg-slate-200 ring-slate-300']] as const;

export default function CalendarTab({ slots, filters, timezone, advanceDays, can }: Props) {
    const today = todayIn(timezone);
    const tomorrow = shiftDay(today, 1);
    const lastBookable = shiftDay(today, advanceDays);
    const url = explicitParams(usePage().url);
    const monthMode = url.has('from') && filters.from === monthStart(filters.from) && filters.to === monthEnd(filters.from);
    const anchor = monthMode ? filters.from : monthStart(today);
    const visitMonth = (first: string) => router.get('/admin/spotlight', { tab: 'calendar', from: monthStart(first), to: monthEnd(first) }, { preserveState: true, preserveScroll: true });

    const byDate = useMemo(() => new Map(slots.map((slot) => [slot.date, slot])), [slots]);
    const counts = useMemo(() => slots.reduce<Record<string, number>>((acc, slot) => {
        const key = slot.status === 'available' && slot.date < today ? 'past' : slot.status;
        acc[key] = (acc[key] ?? 0) + 1;
        return acc;
    }, {}), [slots, today]);
    const months = useMemo(() => {
        const list: string[] = [];
        for (let month = monthStart(filters.from); month <= filters.to; month = addMonths(month, 1)) list.push(month);
        return list;
    }, [filters.from, filters.to]);
    const taken = slots.filter((slot) => slot.status !== 'available');

    const blockForm = useForm({ date: '', gender: 'boy', reason: '' });
    const reasonField = useRef<HTMLInputElement>(null);
    const pickForBlock = (date: string) => { blockForm.setData('date', date); blockForm.clearErrors(); window.setTimeout(() => reasonField.current?.focus(), 0); };
    const [confirming, setConfirming] = useState<null | { kind: 'release'; slot: Slot } | { kind: 'block' } | { kind: 'feature' }>(null);
    const [confirmError, setConfirmError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const askToConfirm = (next: NonNullable<typeof confirming>) => { setConfirmError(undefined); setConfirming(next); };
    const sendRelease = (slot: Slot) => {
        setBusy(true);
        router.delete(`/admin/spotlight/calendar/blocks/${slot.date}/${slot.gender}`, {
            preserveScroll: true,
            onSuccess: () => setConfirming(null),
            onError: (errors) => setConfirmError(Object.values(errors)[0] ?? 'The date could not be released.'),
            onFinish: () => setBusy(false),
        });
    };
    const sendBlock = () => blockForm.post('/admin/spotlight/calendar/blocks', { preserveScroll: true, onSuccess: () => { setConfirming(null); blockForm.reset('date', 'reason'); }, onError: () => setConfirming(null) });

    const featureForm = useForm({ user_id: null as number | null, dates: [] as string[], reason: '' });
    const [girlSearch, setGirlSearch] = useState('');
    const [girlResults, setGirlResults] = useState<GirlResult[]>([]);
    const [girlSearching, setGirlSearching] = useState(false);
    const [pickedGirl, setPickedGirl] = useState<GirlResult | null>(null);
    const [pendingDate, setPendingDate] = useState('');
    // Debounced lookup of girls who would actually show in the members' Spotlight.
    useEffect(() => {
        const term = girlSearch.trim();
        if (!can.manageCalendar || term.length < 2) { setGirlResults([]); return; }
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            setGirlSearching(true);
            fetch(`/admin/spotlight/girls?${new URLSearchParams({ search: term }).toString()}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: controller.signal })
                .then((response) => response.ok ? response.json() : { data: [] })
                .then((body: { data: GirlResult[] }) => setGirlResults(body.data ?? []))
                .catch(() => undefined)
                .finally(() => setGirlSearching(false));
        }, 300);
        return () => { window.clearTimeout(timer); controller.abort(); };
    }, [girlSearch, can.manageCalendar]);
    const addFeatureDate = () => { if (pendingDate && !featureForm.data.dates.includes(pendingDate)) featureForm.setData('dates', [...featureForm.data.dates, pendingDate].sort()); setPendingDate(''); };
    const clearGirl = () => { setPickedGirl(null); featureForm.setData('user_id', null); setGirlSearch(''); setGirlResults([]); };
    const sendFeature = () => featureForm.post('/admin/spotlight/featured-girls', { preserveScroll: true, onSuccess: () => { setConfirming(null); featureForm.reset(); setPickedGirl(null); setGirlSearch(''); setGirlResults([]); }, onError: () => setConfirming(null) });
    const featureReady = Boolean(featureForm.data.user_id) && featureForm.data.dates.length > 0 && featureForm.data.reason.trim().length > 0;

    const renderDay = (date: string) => {
        const slot = byDate.get(date);
        const kind = !slot ? 'outside' : slot.status === 'available' && date < today ? 'past' : slot.status;
        const style = cellStyles[kind] ?? cellStyles.available;
        const selected = blockForm.data.date === date;
        const ring = `${date === today ? 'ring-2 ring-violet-500 ring-offset-1' : ''} ${selected ? 'ring-2 ring-amber-500 ring-offset-1' : ''}`;
        const box = `relative flex aspect-square min-h-11 flex-col justify-between rounded-lg border p-1 text-left transition sm:aspect-auto sm:min-h-[68px] sm:p-2 ${style.box} ${ring}`;
        const inner = <>
            <span className={`text-xs font-semibold tabular-nums sm:text-sm ${date === today ? 'text-violet-700' : ''}`}>{parseDay(date).getDate()}</span>
            {style.label && <span className="hidden truncate text-[10px] font-semibold uppercase tracking-wide sm:block">{style.label}</span>}
            {kind !== 'outside' && kind !== 'past' && <span aria-hidden="true" className={`absolute right-1.5 top-1.5 size-1.5 rounded-full sm:hidden ${kind === 'available' ? 'bg-emerald-500' : kind === 'blocked' ? 'bg-amber-500' : kind === 'reserved' ? 'bg-sky-500' : kind === 'active' ? 'bg-emerald-600' : 'bg-slate-400'}`} />}
        </>;
        const description = `${dayLabel(date)}${date === today ? ' (today)' : ''}: ${kind === 'outside' ? 'outside this view' : kind === 'past' ? 'past date' : style.label || kind}${slot?.reason ? ` — ${slot.reason}` : ''}`;
        if (slot?.bookingId) return <Link href={`/admin/spotlight/bookings/${slot.bookingId}`} className={box} title={`${description}. Open booking.`} aria-label={`${description}. Open booking.`}>{inner}</Link>;
        if (kind === 'blocked' && can.manageCalendar && slot) return <button type="button" onClick={() => askToConfirm({ kind: 'release', slot })} className={box} title={`${description}. Click to release.`} aria-label={`${description}. Release block.`}>{inner}</button>;
        if (kind === 'available' && date > today && can.manageCalendar) return <button type="button" aria-pressed={selected} onClick={() => pickForBlock(date)} className={box} title={`${description}. Click to block.`} aria-label={`${description}. Choose to block.`}>{inner}</button>;
        return <div role="img" className={box} title={description} aria-label={description}>{inner}</div>;
    };

    const monthGrid = (month: string) => {
        const first = parseDay(month);
        const leading = (first.getDay() + 6) % 7;
        const days: string[] = [];
        for (let day = month; day <= monthEnd(month); day = shiftDay(day, 1)) days.push(day);
        return <div key={month} className="min-w-0">
            {months.length > 1 && <h3 className="mb-2 text-sm font-semibold text-[#24134b]">{monthTitle(month)}</h3>}
            <div className="grid grid-cols-7 gap-1 sm:gap-1.5">
                {weekdays.map((day) => <div key={day} className="pb-1 text-center text-[10px] font-bold uppercase tracking-wider text-slate-400">{day}</div>)}
                {Array.from({ length: leading }, (_, index) => <div key={`blank-${index}`} aria-hidden="true" />)}
                {days.map((day) => <div key={day}>{renderDay(day)}</div>)}
            </div>
        </div>;
    };

    return <div className="grid gap-5 xl:grid-cols-[minmax(0,1fr)_360px]">
        <div className="min-w-0 space-y-5">
            <Card title="Boys Spotlight calendar" icon={CalendarDays} description={<>One boys slot per day. Days follow the {timezone || 'UTC'} timezone.{can.manageCalendar ? ' Click an open day to block it, or a blocked day to release it.' : ''}</>}
                action={<div className="flex items-center gap-1.5">
                    <Button tone="secondary" size="sm" icon={ChevronLeft} onClick={() => visitMonth(addMonths(anchor, -1))} aria-label="Previous month">Prev</Button>
                    <Button tone={monthMode && anchor === monthStart(today) ? 'primary' : 'secondary'} size="sm" onClick={() => visitMonth(today)}>This month</Button>
                    <Button tone="secondary" size="sm" onClick={() => visitMonth(addMonths(anchor, 1))} aria-label="Next month">Next<ChevronRight aria-hidden="true" className="ml-1 inline size-3.5" /></Button>
                </div>}>
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <p className="text-base font-semibold text-[#24134b]">{monthMode ? monthTitle(anchor) : <>{dayLabel(filters.from)} – {dayLabel(filters.to)}</>}</p>
                    <ul className="flex flex-wrap gap-x-4 gap-y-2 text-xs text-slate-600" aria-label="Legend">
                        {legend.map(([key, label, swatch]) => <li key={key} className="inline-flex items-center gap-1.5"><span aria-hidden="true" className={`size-3 rounded ring-1 ring-inset ${swatch}`} />{label}<span className="font-semibold tabular-nums text-slate-800">{coin(counts[key] ?? 0)}</span></li>)}
                    </ul>
                </div>
                <div className="space-y-6">{months.map(monthGrid)}</div>
            </Card>

            <Card title="Booked and blocked days" icon={CalendarRange} description="Every day in this view that is not open." bodyClassName="p-0">
                {taken.length === 0
                    ? <div className="p-5"><EmptyState icon={CalendarRange} title="Every day is open" detail="No booked or blocked days in this view." /></div>
                    : <ul className="max-h-96 divide-y divide-slate-100 overflow-y-auto">{taken.map((slot) => <li key={`${slot.date}-${slot.gender}`} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                        <span className="w-32 shrink-0 text-sm font-medium text-slate-700">{weekdayLabel(slot.date)}</span>
                        <StatusBadge status={slot.status} label={slot.status === 'active' ? 'Live today' : slot.status === 'reserved' ? 'Booked' : undefined} />
                        <span className="min-w-0 flex-1 truncate text-sm text-slate-500">{slot.bookingId ? <Link href={`/admin/spotlight/bookings/${slot.bookingId}`} className="font-medium text-violet-700 hover:underline">Booking #{slot.bookingId}</Link> : slot.reason ?? '—'}</span>
                        {slot.status === 'blocked' && can.manageCalendar && <Button tone="secondary" size="sm" onClick={() => askToConfirm({ kind: 'release', slot })}>Release</Button>}
                    </li>)}</ul>}
            </Card>
        </div>

        <aside className="min-w-0 space-y-5">
            {can.manageCalendar && <Card title="Feature a girl" icon={Sparkles} description="Girls cannot buy Spotlight. Choose who is featured and when. No coins are charged.">
                <form onSubmit={(event) => { event.preventDefault(); if (featureForm.data.user_id && featureForm.data.dates.length > 0) askToConfirm({ kind: 'feature' }); }} className="space-y-5">
                    <fieldset className="min-w-0 space-y-2">
                        <legend className="mb-2 flex items-center gap-2 text-xs font-semibold text-slate-600"><span className="grid size-5 place-items-center rounded-full bg-violet-100 text-[10px] font-bold text-violet-700">1</span>Choose a girl</legend>
                        {pickedGirl
                            ? <div className="flex items-center gap-3 rounded-xl border border-violet-200 bg-violet-50/60 p-2.5">
                                {pickedGirl.photoUrl ? <img src={pickedGirl.photoUrl} alt="" className="size-10 rounded-full object-cover" /> : <span className="grid size-10 place-items-center rounded-full bg-violet-100 text-sm font-semibold text-violet-800">{pickedGirl.name.slice(0, 1).toUpperCase()}</span>}
                                <span className="min-w-0 flex-1"><strong className="block truncate text-sm text-[#24134b]">{pickedGirl.name}</strong><span className="block truncate text-xs text-slate-500">{pickedGirl.phone ?? 'No phone'}{pickedGirl.city ? ` · ${pickedGirl.city}` : ''}</span></span>
                                <button type="button" onClick={clearGirl} aria-label="Choose a different girl" className="grid size-8 place-items-center rounded-lg text-slate-500 hover:bg-white hover:text-slate-800"><X className="size-4" /></button>
                            </div>
                            : <>
                                <div className="relative text-sm"><Search aria-hidden="true" className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-400" /><input aria-label="Search girls by name or phone" value={girlSearch} onChange={(event) => { setGirlSearch(event.target.value); setPickedGirl(null); featureForm.setData('user_id', null); }} className={`${fieldClass} pl-9`} placeholder="Name or phone (2+ characters)" autoComplete="off" /></div>
                                {girlSearch.trim().length >= 2 && <ul className="max-h-64 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-[#e5e0f2] text-sm" aria-live="polite">
                                    {girlResults.map((girl) => <li key={girl.id}><button type="button" className="flex w-full items-center gap-3 p-2.5 text-left hover:bg-violet-50" onClick={() => { setPickedGirl(girl); featureForm.setData('user_id', girl.id); }}>{girl.photoUrl ? <img src={girl.photoUrl} alt="" className="size-9 rounded-full object-cover" /> : <span className="grid size-9 place-items-center rounded-full bg-violet-100 text-xs font-semibold text-violet-800">{girl.name.slice(0, 1).toUpperCase()}</span>}<span className="min-w-0"><strong className="block truncate text-sm">{girl.name}</strong><span className="block truncate text-xs text-slate-500">{girl.phone ?? 'No phone'}{girl.city ? ` · ${girl.city}` : ''}</span></span></button></li>)}
                                    {!girlSearching && girlResults.length === 0 && <li className="p-3 text-xs text-slate-500">No eligible girls found.</li>}
                                    {girlSearching && <li className="p-3 text-xs text-slate-500">Searching…</li>}
                                </ul>}
                            </>}
                        {featureForm.errors.user_id && <p role="alert" className="text-xs text-rose-700">{featureForm.errors.user_id}</p>}
                    </fieldset>

                    <fieldset className="min-w-0 space-y-2">
                        <legend className="mb-2 flex items-center gap-2 text-xs font-semibold text-slate-600"><span className="grid size-5 place-items-center rounded-full bg-violet-100 text-[10px] font-bold text-violet-700">2</span>Pick dates</legend>
                        <div className="flex gap-2"><div className="min-w-0 flex-1 text-sm"><input id="feature-date" aria-label="Date to feature" type="date" min={today} max={lastBookable} value={pendingDate} onChange={(event) => setPendingDate(event.target.value)} className={fieldClass} /></div><Button tone="secondary" icon={Plus} onClick={addFeatureDate} disabled={!pendingDate || featureForm.data.dates.length >= 30}>Add</Button></div>
                        {featureForm.data.dates.length > 0
                            ? <ul className="flex flex-wrap gap-1.5">{featureForm.data.dates.map((date) => <li key={date} className="inline-flex items-center gap-1 rounded-full bg-violet-50 py-1 pl-3 pr-1 text-xs font-medium text-violet-900">{dayLabel(date)}<button type="button" aria-label={`Remove ${date}`} className="grid size-5 place-items-center rounded-full hover:bg-violet-200" onClick={() => featureForm.setData('dates', featureForm.data.dates.filter((item) => item !== date))}><X className="size-3" /></button></li>)}</ul>
                            : <p className="text-[11px] text-slate-400">Up to 30 dates, today to {dayLabel(lastBookable)}.</p>}
                        {featureForm.errors.dates && <p role="alert" className="text-xs text-rose-700">{featureForm.errors.dates}</p>}
                    </fieldset>

                    <fieldset className="min-w-0 space-y-2">
                        <legend className="mb-2 flex items-center gap-2 text-xs font-semibold text-slate-600"><span className="grid size-5 place-items-center rounded-full bg-violet-100 text-[10px] font-bold text-violet-700">3</span>Reason (required)</legend>
                        <div className="text-sm"><textarea aria-label="Reason for featuring" required maxLength={500} rows={3} value={featureForm.data.reason} onChange={(event) => featureForm.setData('reason', event.target.value)} className={textAreaClass} placeholder="For the audit log" /></div>
                        {featureForm.errors.reason && <p role="alert" className="text-xs text-rose-700">{featureForm.errors.reason}</p>}
                        {Object.entries(featureForm.errors).filter(([key]) => !['user_id', 'dates', 'reason'].includes(key)).map(([key, error]) => <p key={key} role="alert" className="text-xs text-rose-700">{error}</p>)}
                    </fieldset>

                    <Button type="submit" icon={Sparkles} className="w-full" disabled={!featureReady || featureForm.processing}>Feature this girl</Button>
                </form>
            </Card>}

            <Card title="Block a future date" icon={Ban} description="Stop members booking a boys slot, for example during maintenance.">
                <form onSubmit={(event) => { event.preventDefault(); askToConfirm({ kind: 'block' }); }} className="space-y-4">
                    <div className="grid min-w-0 gap-1.5"><label htmlFor="block-date" className="text-xs font-semibold text-slate-600">Date</label><div className="text-sm"><input id="block-date" required type="date" min={tomorrow} disabled={!can.manageCalendar} value={blockForm.data.date} onChange={(event) => blockForm.setData('date', event.target.value)} className={fieldClass} /></div>{blockForm.errors.date ? <p role="alert" className="text-xs text-rose-700">{blockForm.errors.date}</p> : <p className="text-[11px] text-slate-400">Future open days only. Tip: click a day in the calendar.</p>}</div>
                    <div className="grid min-w-0 gap-1.5"><label htmlFor="block-reason" className="text-xs font-semibold text-slate-600">Reason</label><div className="text-sm"><input id="block-reason" ref={reasonField} required maxLength={255} disabled={!can.manageCalendar} value={blockForm.data.reason} onChange={(event) => blockForm.setData('reason', event.target.value)} className={fieldClass} placeholder="Why is this day unavailable?" /></div>{blockForm.errors.reason && <p role="alert" className="text-xs text-rose-700">{blockForm.errors.reason}</p>}</div>
                    <Button type="submit" icon={Lock} className="w-full" disabled={!can.manageCalendar || blockForm.processing}>Block date</Button>
                    {!can.manageCalendar && <p className="flex gap-2 rounded-lg bg-slate-50 p-2.5 text-xs text-slate-500"><Info className="size-4 shrink-0" />You can view the calendar but not change it.</p>}
                </form>
            </Card>
        </aside>

        {confirming?.kind === 'feature' && <AdminConfirmDialog
            title={`Feature ${pickedGirl?.name ?? 'this girl'} in Spotlight?`}
            description={<><p>She will be shown to boys on {featureForm.data.dates.map(dayLabel).join(', ')}. No coins are charged and no wallet entry is created.</p><p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Reason:</strong> {featureForm.data.reason.trim()}</p></>}
            confirmLabel="Feature girl" tone="primary" processing={featureForm.processing} onConfirm={sendFeature} onCancel={() => setConfirming(null)} />}
        {confirming?.kind === 'release' && <AdminConfirmDialog
            title={`Release the block on ${dayLabel(confirming.slot.date)}?`}
            description={<><p>The date becomes available for members to book again.</p>{confirming.slot.reason && <p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Blocked because:</strong> {confirming.slot.reason}</p>}</>}
            confirmLabel="Release date" tone="danger" processing={busy} error={confirmError} onConfirm={() => sendRelease(confirming.slot)} onCancel={() => setConfirming(null)} />}
        {confirming?.kind === 'block' && <AdminConfirmDialog
            title={`Block ${blockForm.data.date ? dayLabel(blockForm.data.date) : 'this date'}?`}
            description={<><p>Members cannot book this date until you release the block.</p><p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Reason:</strong> {blockForm.data.reason.trim()}</p></>}
            confirmLabel="Block date" tone="primary" processing={blockForm.processing} onConfirm={sendBlock} onCancel={() => setConfirming(null)} />}
    </div>;
}
