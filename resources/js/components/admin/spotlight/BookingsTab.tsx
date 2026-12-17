import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminReasonDialog from '@/components/admin/AdminReasonDialog';
import { Link, router, usePage } from '@inertiajs/react';
import { ArrowDown, ArrowUp, ChevronLeft, ChevronRight, ChevronsUpDown, Eye, Gift, Search, SearchX, X } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Button, CategoryBadge, StatusBadge, MAX_WINDOW_DAYS, cardClass, coin, daysBetween, explicitParams, fieldClass, shiftDay, shortDay, todayIn, type Booking, type BookingPage, type SpotlightCan, type SpotlightFilters } from './shared';

type Props = { bookings: BookingPage; filters: SpotlightFilters; timezone: string; can: SpotlightCan };

const statusChips = [['', 'All'], ['active', 'Live today'], ['upcoming', 'Upcoming'], ['completed', 'Completed'], ['cancelled', 'Cancelled']] as const;
const packageLabels: Record<string, string> = { one_day: '1-day pack', three_day: '3-day pack', seven_day: '7-day pack', custom: 'Custom days', admin: 'Chosen by admin' };
const columns = [['Booking', 'reference'], ['Member', 'user_name_snapshot'], ['Category', 'gender_category'], ['Spotlight dates', ''], ['Package', 'day_count'], ['Coins', 'coins_charged'], ['Status', 'status'], ['Created', 'created_at']] as const;

export default function BookingsTab({ bookings, filters, timezone, can }: Props) {
    const url = explicitParams(usePage().url);
    // Created-date filters apply only when set in the address bar; the server echoes a default window otherwise.
    const createdFrom = url.get('from') ?? '';
    const createdTo = url.get('to') ?? '';
    const perPage = String(bookings.per_page ?? url.get('per_page') ?? 20);
    const [query, setQuery] = useState(filters.search);
    const [from, setFrom] = useState(createdFrom);
    const [to, setTo] = useState(createdTo);
    const base = { tab: 'bookings', search: filters.search, status: filters.status, gender: filters.gender, sort: filters.sort, direction: filters.direction, ...(createdFrom ? { from: createdFrom } : {}), ...(createdTo ? { to: createdTo } : {}), ...(perPage !== '20' ? { per_page: perPage } : {}) };
    const visit = (changes: Record<string, string>) => {
        const params: Record<string, string> = { ...base, ...changes };
        Object.keys(params).forEach((key) => { if (params[key] === '' && key !== 'tab') delete params[key]; });
        router.get('/admin/spotlight', params, { preserveState: true, preserveScroll: true });
    };
    // The server fills a missing bound with its default window and rejects inverted or over-long ranges, so complete one-sided ranges here.
    const today = todayIn(timezone);
    const rangeError = from && to && from > to ? '"Created from" must be on or before "Created to".' : from && to && daysBetween(from, to) > MAX_WINDOW_DAYS ? `Pick a range of ${MAX_WINDOW_DAYS} days or less.` : '';
    const applySearch = (event: FormEvent) => {
        event.preventDefault();
        if (rangeError) return;
        let start = from;
        let end = to;
        if (start && !end) end = start >= today ? start : (daysBetween(start, today) > MAX_WINDOW_DAYS ? shiftDay(start, MAX_WINDOW_DAYS) : today);
        if (end && !start) start = shiftDay(end, -(MAX_WINDOW_DAYS - 1));
        setFrom(start);
        setTo(end);
        visit({ search: query.trim(), from: start, to: end });
    };
    const hasFilters = Boolean(filters.search || filters.status || filters.gender || createdFrom || createdTo);
    const sortBy = (key: string) => visit({ sort: key, direction: filters.sort === key && filters.direction === 'asc' ? 'desc' : 'asc' });

    const [reasonFor, setReasonFor] = useState<Booking | null>(null);
    const [confirming, setConfirming] = useState<{ booking: Booking; reason: string } | null>(null);
    const [confirmError, setConfirmError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const sendCancel = (booking: Booking, reason: string) => {
        setBusy(true);
        router.patch(`/admin/spotlight/bookings/${booking.id}/cancel`, { reason }, {
            preserveScroll: true,
            onSuccess: () => setConfirming(null),
            onError: (errors) => setConfirmError(Object.values(errors)[0] ?? 'The booking could not be cancelled.'),
            onFinish: () => setBusy(false),
        });
    };

    return <section className={`${cardClass} overflow-hidden`}>
        <div className="space-y-4 border-b border-slate-100 p-4 sm:p-5">
            <nav aria-label="Booking status" className="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1">
                {statusChips.map(([key, label]) => {
                    const active = filters.status === key;
                    return <button key={key || 'all'} type="button" aria-pressed={active} onClick={() => visit({ status: key, page: '' })} className={`h-9 shrink-0 rounded-full px-4 transition ${active ? 'bg-[#24134b] text-white' : 'bg-slate-100 text-slate-600 hover:bg-violet-50 hover:text-violet-800'}`}><span className="text-xs font-semibold">{label}</span></button>;
                })}
            </nav>
            <form onSubmit={applySearch} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(220px,1.6fr)_minmax(140px,.8fr)_minmax(140px,.8fr)_minmax(140px,.8fr)_auto]">
                <label className="grid gap-1"><span className="text-[11px] font-semibold text-slate-500">Search</span><span className="relative text-sm"><Search aria-hidden="true" className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-400" /><input value={query} onChange={(event) => setQuery(event.target.value)} maxLength={100} className={`${fieldClass} pl-9`} placeholder="Reference or member name" /></span></label>
                <label className="grid gap-1"><span className="text-[11px] font-semibold text-slate-500">Category</span><span className="text-sm"><select value={filters.gender} onChange={(event) => visit({ gender: event.target.value, page: '' })} className={fieldClass}><option value="">Boys and girls</option><option value="boy">Boys</option><option value="girl">Girls</option></select></span></label>
                <label className="grid gap-1"><span className="text-[11px] font-semibold text-slate-500">Created from</span><span className="text-sm"><input type="date" value={from} max={to || undefined} onChange={(event) => setFrom(event.target.value)} className={fieldClass} /></span></label>
                <label className="grid gap-1"><span className="text-[11px] font-semibold text-slate-500">Created to</span><span className="text-sm"><input type="date" value={to} min={from || undefined} onChange={(event) => setTo(event.target.value)} className={fieldClass} /></span></label>
                <div className="flex items-end gap-2 sm:col-span-2 lg:col-span-1">
                    <Button type="submit" icon={Search} disabled={Boolean(rangeError)}>Search</Button>
                    {hasFilters && <Button tone="ghost" icon={X} onClick={() => { setQuery(''); setFrom(''); setTo(''); router.get('/admin/spotlight', { tab: 'bookings' }, { preserveScroll: true }); }}>Clear</Button>}
                </div>
                {rangeError && <p role="alert" className="text-xs text-rose-700 sm:col-span-2 lg:col-span-5">{rangeError}</p>}
            </form>
        </div>

        <div role="region" aria-label="Spotlight bookings. Scroll horizontally to view all columns." tabIndex={0} className="overflow-x-auto">
            <table className="w-full min-w-[1040px] text-left text-sm">
                <thead className="bg-slate-50/80"><tr>
                    {columns.map(([label, key]) => <th key={label} scope="col" aria-sort={key && filters.sort === key ? (filters.direction === 'asc' ? 'ascending' : 'descending') : undefined} className="px-4 py-3">
                        {key ? <button type="button" onClick={() => sortBy(key)} className={`inline-flex items-center gap-1 hover:text-violet-700 ${filters.sort === key ? 'text-violet-700' : ''}`}><span>{label}</span>{filters.sort === key ? (filters.direction === 'asc' ? <ArrowUp className="size-3" /> : <ArrowDown className="size-3" />) : <ChevronsUpDown className="size-3 opacity-50" />}</button> : label}
                    </th>)}
                    <th scope="col" className="px-4 py-3 text-right">Actions</th>
                </tr></thead>
                <tbody className="divide-y divide-slate-100">
                    {bookings.data.map((row) => <tr key={row.id} className="align-top transition hover:bg-violet-50/30">
                        <td className="px-4 py-3.5"><Link href={`/admin/spotlight/bookings/${row.id}`} className="font-mono text-[13px] font-semibold text-violet-800 hover:underline">{row.reference}</Link></td>
                        <td className="px-4 py-3.5"><p className="max-w-[180px] truncate font-medium text-slate-800" title={row.user}>{row.user}</p>{row.userId && can.viewUsers && <Link className="text-xs text-violet-700 hover:underline" href={`/admin/users/${row.userId}`}>View profile</Link>}</td>
                        <td className="px-4 py-3.5"><CategoryBadge gender={row.gender} /></td>
                        <td className="px-4 py-3.5"><ul className="flex max-w-[240px] flex-wrap gap-1" title={row.dates.join(', ')}>
                            {row.dateStatuses.slice(0, 3).map((item) => <li key={item.date}><StatusBadge status={item.status} label={shortDay(item.date)} /></li>)}
                            {row.dateStatuses.length > 3 && <li className="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-500">+{row.dateStatuses.length - 3} more</li>}
                        </ul></td>
                        <td className="px-4 py-3.5"><p className="font-medium text-slate-700">{row.days} {row.days === 1 ? 'day' : 'days'}</p><p className="text-xs text-slate-400">{packageLabels[row.package] ?? row.package.replace(/_/g, ' ')}</p></td>
                        <td className="px-4 py-3.5">{row.complimentary ? <span className="inline-flex items-center gap-1 text-xs font-semibold text-fuchsia-700"><Gift className="size-3.5" />Free · 0 coins</span> : <span className="font-semibold tabular-nums text-slate-800">{coin(row.coins)}</span>}</td>
                        <td className="px-4 py-3.5"><div className="grid justify-items-start gap-1"><StatusBadge status={row.placementStatus} label={row.placementStatus === 'active' ? 'Live today' : undefined} /><span className="pl-1 text-[11px] capitalize text-slate-400">{row.complimentary ? 'Complimentary' : row.paymentStatus}</span></div></td>
                        <td className="whitespace-nowrap px-4 py-3.5 text-slate-500">{row.createdAt ? new Date(row.createdAt).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '—'}</td>
                        <td className="px-4 py-3.5"><div className="flex justify-end gap-1.5">
                            <Link href={`/admin/spotlight/bookings/${row.id}`} aria-label={`View booking ${row.reference}`} title="View details" className="grid size-8 place-items-center rounded-lg border border-[#e5e0f2] text-slate-500 hover:bg-violet-50 hover:text-violet-700"><Eye className="size-4" /></Link>
                            {row.status === 'confirmed' && can.cancel && can.refund && <Button tone="danger" size="sm" onClick={() => { setConfirmError(undefined); setReasonFor(row); }}>{row.complimentary ? 'Cancel' : 'Cancel & refund'}</Button>}
                        </div></td>
                    </tr>)}
                    {bookings.data.length === 0 && <tr><td colSpan={columns.length + 1} className="px-4 text-center"><div className="py-10">
                        <span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><SearchX className="size-5" /></span>
                        <p className="mt-3 text-sm font-semibold text-slate-700">No bookings match these filters</p>
                        <p className="mt-1 text-xs text-slate-500">{hasFilters ? 'Try another status, category or date range.' : 'Bookings appear here once members buy Spotlight.'}</p>
                    </div></td></tr>}
                </tbody>
            </table>
        </div>

        <footer className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-4 py-3 text-sm text-slate-500 sm:px-5">
            <p>Showing <span className="font-semibold tabular-nums text-slate-700">{bookings.from ?? 0}–{bookings.to ?? 0}</span> of <span className="font-semibold tabular-nums text-slate-700">{coin(bookings.total)}</span></p>
            <div className="flex flex-wrap items-center gap-3">
                <label className="flex items-center gap-2 whitespace-nowrap">Rows<span className="text-sm"><select aria-label="Rows per page" value={perPage} onChange={(event) => visit({ per_page: event.target.value === '20' ? '' : event.target.value, page: '' })} className="h-9 rounded-lg border border-[#e5e0f2] bg-white px-2 text-slate-700">{['10', '20', '50'].map((size) => <option key={size} value={size}>{size}</option>)}</select></span></label>
                {bookings.links.length > 3 && <nav aria-label="Booking pages" className="flex flex-wrap items-center gap-1">{bookings.links.map((link, index) => {
                    const previous = index === 0;
                    const next = index === bookings.links.length - 1;
                    const content = previous ? <ChevronLeft className="size-4" /> : next ? <ChevronRight className="size-4" /> : link.label;
                    const classes = `grid h-9 min-w-9 place-items-center rounded-lg px-2 text-xs font-semibold tabular-nums ${link.active ? 'bg-violet-700 text-white' : 'text-slate-600 hover:bg-violet-50'} ${!link.url ? 'pointer-events-none opacity-40' : ''}`;
                    return link.url ? <Link key={index} href={link.url} preserveScroll aria-label={previous ? 'Previous page' : next ? 'Next page' : `Page ${link.label}`} aria-current={link.active ? 'page' : undefined} className={classes}>{content}</Link> : <span key={index} aria-hidden="true" className={classes}>{content}</span>;
                })}</nav>}
            </div>
        </footer>

        {reasonFor && <AdminReasonDialog
            title={`Cancel booking ${reasonFor.reference}?`}
            description={reasonFor.complimentary ? 'This booking was chosen by admin and charged no coins. Its dates will be freed.' : `The member will get ${coin(reasonFor.coins)} coins back and the dates will be freed.`}
            confirmLabel="Continue"
            onConfirm={(reason) => { setConfirming({ booking: reasonFor, reason }); setReasonFor(null); }}
            onCancel={() => setReasonFor(null)} />}
        {confirming && <AdminConfirmDialog
            title={`Cancel Spotlight booking ${confirming.booking.reference}?`}
            description={<><p>{confirming.booking.complimentary ? 'This booking was chosen by admin and charged no coins, so nothing is refunded. The' : `The member is refunded ${coin(confirming.booking.coins)} coins and the`} dates ({confirming.booking.dates.join(', ')}) are freed. This cannot be undone.</p><p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Reason:</strong> {confirming.reason.trim()}</p></>}
            confirmLabel={confirming.booking.complimentary ? 'Cancel' : 'Cancel & refund'} tone="danger" processing={busy} error={confirmError} onConfirm={() => sendCancel(confirming.booking, confirming.reason)} onCancel={() => setConfirming(null)} />}
    </section>;
}
