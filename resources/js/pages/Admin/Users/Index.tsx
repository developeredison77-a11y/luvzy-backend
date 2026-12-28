import AdminLayout from '@/components/admin/AdminLayout';
import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import UserProfileAvatar from '@/components/admin/UserProfileAvatar';
import { useAdminUserUpdates, useThrottledRun } from '@/components/admin/useAdminUserUpdates';
import { shouldReloadList } from '@/components/admin/userUpdates';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Bell, BellOff, Download, Eye, GripVertical, Pencil, UserRound, Users, X } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent, type ComponentType } from 'react';
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

type UserRow = { id: number; name: string; accountType: string | null; profileImageUrl: string | null; status: 'active' | 'suspended' | 'deleted'; presenceStatus: 'online' | 'offline' | 'unknown'; isVerified: boolean; orderNumber: number; offlineAlertsEnabled?: boolean; rating: { average: number | null; count: number } | null };
type ToggleTarget = { kind: 'account' | 'presence' | 'verification'; user: UserRow; next: string };
type NotifyTarget = { kind: 'online' | 'offline'; user: UserRow };
type Props = {
    users: { data: UserRow[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number; per_page: number };
    ordering: { previousUserId: number | null; nextUserId: number | null };
    filters: Record<string, string>;
    sorting: { sort: string; direction: 'asc' | 'desc' };
    analytics: {
        summary: { matchingUsers: number; newUsers: number; suspendedUsers: number; deletedUsers: number; profilesMissing: number };
        trend: { date: string; registrations: number }[];
        accountTypes: { segment: string; count: number }[];
        range: { from: string; to: string };
    };
    can: { suspend: boolean; managePresence: boolean; notifyBoys?: boolean; remindOffline?: boolean; manageVerification: boolean; reorderUsers: boolean; viewRatings?: boolean; viewProfileImages: boolean; edit: boolean; export: boolean };
    mode?: 'users' | 'hosts';
};

const number = (value: number) => new Intl.NumberFormat('en-IN').format(value);
export default function UserIndex({ users, ordering, filters, sorting, analytics, can, mode }: Props) {
    const hosts = mode === 'hosts';
    const baseUrl = hosts ? '/admin/hosts' : '/admin/users';
    const [exportOpen, setExportOpen] = useState(false);
    const exportDialog = useRef<HTMLDialogElement>(null);
    const [exportReason, setExportReason] = useState('');
    const [exportReasonError, setExportReasonError] = useState('');
    const [toggleTarget, setToggleTarget] = useState<ToggleTarget | null>(null);
    const toggleDialog = useRef<HTMLDialogElement>(null);
    const statusForm = useForm({ status: 'suspended' as 'active' | 'suspended', reason: '' });
    const presenceForm = useForm({ presence: 'online' as 'online' | 'offline', reason: '' });
    const verificationForm = useForm({ is_verified: true, reason: '' });
    const [notifyTarget, setNotifyTarget] = useState<NotifyTarget | null>(null);
    const [notifyProcessing, setNotifyProcessing] = useState(false);
    const [search, setSearch] = useState(filters.search ?? '');
    const [status] = useState(filters.status ?? '');
    const [presence, setPresence] = useState(filters.presence ?? '');
    const [accountType] = useState(filters.account_type ?? '');
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const [draggedUserId, setDraggedUserId] = useState<number | null>(null);
    const [dropTarget, setDropTarget] = useState<{ id: number; placement: 'before' | 'after' } | null>(null);
    const [reordering, setReordering] = useState(false);
    const toggleReasonError = toggleTarget?.kind === 'account' ? statusForm.errors.reason : toggleTarget?.kind === 'presence' ? presenceForm.errors.reason : toggleTarget?.kind === 'verification' ? verificationForm.errors.reason : undefined;
    const toggleDecisionError = toggleTarget?.kind === 'account' ? statusForm.errors.status : toggleTarget?.kind === 'presence' ? presenceForm.errors.presence : toggleTarget?.kind === 'verification' ? verificationForm.errors.is_verified : undefined;
    // Live updates: reload only the list data, never while a drag, reorder or confirm dialog is in progress.
    const requestReload = useThrottledRun(() => router.reload({ only: ['users', 'analytics', 'ordering'] }), draggedUserId !== null || reordering || toggleTarget !== null || notifyTarget !== null);
    useAdminUserUpdates((event) => { if (shouldReloadList(event, users.data.map((row) => row.id))) requestReload(); });
    useEffect(() => {
        if (toggleTarget && !toggleDialog.current?.open) toggleDialog.current?.showModal();
    }, [toggleTarget]);
    useEffect(() => {
        if (exportOpen && !exportDialog.current?.open) exportDialog.current?.showModal();
    }, [exportOpen]);
    const requestToggle = (user: UserRow, kind: ToggleTarget['kind'], next: string) => {
        setToggleTarget({ user, kind, next });
        if (kind === 'account') statusForm.setData({ status: next as 'active' | 'suspended', reason: '' });
        else if (kind === 'presence') presenceForm.setData({ presence: next as 'online' | 'offline', reason: '' });
        else verificationForm.setData({ is_verified: next === 'true', reason: '' });
    };
    const submitToggle = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!toggleTarget) return;
        const onSuccess = () => toggleDialog.current?.close();
        if (toggleTarget.kind === 'account') {
            statusForm.patch(`/admin/users/${toggleTarget.user.id}/status`, { preserveScroll: true, onSuccess });
        } else if (toggleTarget.kind === 'presence') {
            presenceForm.patch(`/admin/users/${toggleTarget.user.id}/presence`, { preserveScroll: true, onSuccess });
        } else {
            verificationForm.patch(`/admin/users/${toggleTarget.user.id}/verification`, { preserveScroll: true, onSuccess });
        }
    };
    const submitNotify = () => {
        if (!notifyTarget) return;
        // The server answers with a success or error flash (shown as a toast); the dialog closes either way.
        router.post(`/admin/users/${notifyTarget.user.id}/${notifyTarget.kind === 'online' ? 'notify-online' : 'notify-offline'}`, {}, {
            preserveScroll: true,
            onStart: () => setNotifyProcessing(true),
            onFinish: () => { setNotifyProcessing(false); setNotifyTarget(null); },
        });
    };
    const submitExport = (event: FormEvent<HTMLFormElement>) => {
        if (exportReason.trim().length === 0) {
            event.preventDefault();
            setExportReasonError('Enter a reason.');
            return;
        }
        setExportReasonError('');
        exportDialog.current?.close();
    };
    const apply = (event?: FormEvent) => {
        event?.preventDefault();
        router.get(baseUrl, { search: search.trim(), status, account_type: accountType, from, to, per_page: filters.per_page ?? '10', sort: filters.sort, direction: filters.direction, ...(hosts ? { presence } : {}) }, { preserveState: true, preserveScroll: true, replace: true });
    };
    const clear = () => router.get(baseUrl, {}, { replace: true });
    // First click sorts in firstDirection; clicking the active column flips it.
    const sortHref = (column: string, firstDirection: 'asc' | 'desc' = 'asc') => {
        const direction = sorting.sort === column ? (sorting.direction === 'asc' ? 'desc' : 'asc') : firstDirection;
        const params = new URLSearchParams(Object.entries({ ...filters, sort: column, direction }));
        return `${baseUrl}?${params.toString()}`;
    };
    const detailHref = (id: number) => {
        const params = new URLSearchParams(filters);
        const query = params.toString();
        return `/admin/users/${id}${query ? `?${query}` : ''}`;
    };
    const editHref = (id: number) => {
        const params = new URLSearchParams(filters).toString();
        return `/admin/users/${id}/edit${params ? `?${params}` : ''}`;
    };
    const hasTrend = analytics.trend.some((item) => item.registrations > 0);
    const sortIcon = (column: string) => sorting.sort === column ? (sorting.direction === 'asc' ? <ArrowUp className="size-3.5" /> : <ArrowDown className="size-3.5" />) : null;
    const showMoveColumn = can.reorderUsers && users.total > 1;
    // The page scope is not a filter: Hosts is always girls, and Users drops a girl value server-side.
    const isUserAccountTypeFilter = (value: string | null | undefined) => !hosts && Boolean(value?.trim()) && value?.trim() !== 'girl';
    const activeParams = typeof window === 'undefined' ? null : new URLSearchParams(window.location.search);
    const hasActiveListFilters = activeParams
        ? ['search', 'status', 'account_type', 'from', 'to', 'presence'].some((key) => key === 'account_type' ? isUserAccountTypeFilter(activeParams.get(key)) : Boolean(activeParams.get(key)?.trim()))
        : Boolean(filters.search || filters.status || filters.from || filters.to || filters.presence || isUserAccountTypeFilter(filters.account_type));
    // The list opens in the website listing order (the server's default sort); rows can only be moved in that view, ascending.
    const displayOrderView = sorting.sort === 'order_number' && sorting.direction === 'asc';
    const canReorder = showMoveColumn && !hasActiveListFilters && displayOrderView;
    const displayOrderHref = `${baseUrl}?${new URLSearchParams({ sort: 'order_number', direction: 'asc', per_page: filters.per_page ?? '10' }).toString()}`;
    const moveHint = displayOrderView ? `Clear filters to move ${hosts ? 'hosts' : 'users'}.` : `Sort by listing position (ascending) to move ${hosts ? 'hosts' : 'users'}.`;
    const persistMove = (userId: number, targetId: number, placement: 'before' | 'after') => {
        if (!canReorder || reordering || userId === targetId) return;
        setReordering(true);
        router.patch('/admin/users/order', { user_id: userId, target_id: targetId, placement, scope: hosts ? 'hosts' : 'users' }, {
            preserveScroll: true,
            onFinish: () => setReordering(false),
        });
    };


    return <AdminLayout><Head title={hosts ? 'Hosts' : 'Users'} /><div className="admin-users-page space-y-5">
        <div className="users-page-heading flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
            <div className="min-w-0">
                <p className="text-xs font-semibold text-[#705caa]">Community</p>
                <h1 className="mt-1 text-2xl font-semibold tracking-[-.025em] text-[#24134b]">{hosts ? 'Hosts' : 'Users'}</h1>
                <p className="mt-1.5 text-[13px] text-slate-500">{hosts ? 'All girl (host) accounts with live presence and account status.' : 'Review account status and basic profile metadata.'}</p>
            </div>
            <div className="flex w-full min-w-0 flex-col items-stretch gap-2 sm:w-auto sm:flex-row sm:items-center sm:gap-3">
                {can.export && <button type="button" onClick={() => setExportOpen(true)} className="inline-flex h-10 w-full items-center justify-center gap-2 rounded-xl border border-violet-200 bg-white px-4 text-[13px] font-semibold text-violet-800 hover:bg-violet-50 sm:w-auto sm:flex-none sm:whitespace-nowrap"><Download className="size-4 shrink-0" />Export CSV</button>}
                <span className="text-xs leading-5 text-slate-400 sm:whitespace-nowrap">Records are drawn from the connected database.</span>
            </div>
        </div>

        <section aria-label="User analytics" className="users-summary grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
            {([
                ['Matching users', analytics.summary.matchingUsers, Users],
                ['New in range', analytics.summary.newUsers, UserRound],
                ['Suspended', analytics.summary.suspendedUsers, UserRound],
                ['Deleted', analytics.summary.deletedUsers, UserRound],
                ['No profile record', analytics.summary.profilesMissing, UserRound],
            ] as [string, number, ComponentType<{ className?: string }>][]) .map(([label, value, Icon]) => <article key={label} className="rounded-xl border border-[#e9e5f5] bg-white p-3.5 shadow-sm shadow-violet-950/[.02] sm:p-4"><div className="flex items-center justify-between gap-2"><span className="text-xs font-medium text-slate-500">{label}</span><span className="grid size-8 shrink-0 place-items-center rounded-lg bg-violet-50 text-violet-700"><Icon className="size-4" /></span></div><p className="mt-2.5 text-xl font-semibold tracking-tight text-[#24134b]">{number(value)}</p></article>)}
        </section>

        <section className="users-chart-panel overflow-hidden rounded-xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02]">
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4"><div><h2 className="text-sm font-semibold text-[#24134b]">Registration trend</h2><p className="mt-1 text-xs text-slate-400">{analytics.range.from} – {analytics.range.to}</p></div><div className="flex items-center gap-2 text-xs text-slate-500"><span className="size-2 rounded-full bg-violet-500" />New registrations</div></div>
            <div className="h-48 px-2 py-3 sm:px-5">{hasTrend ? <ResponsiveContainer width="100%" height="100%"><AreaChart data={analytics.trend} margin={{ top: 8, right: 10, left: -20, bottom: 0 }}><defs><linearGradient id="usersGradient" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stopColor="#7658f5" stopOpacity={0.2} /><stop offset="100%" stopColor="#7658f5" stopOpacity={0} /></linearGradient></defs><CartesianGrid stroke="#f0edf7" strokeDasharray="3 5" vertical={false} /><XAxis dataKey="date" tickFormatter={(value: string) => new Date(`${value}T00:00:00`).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })} tickLine={false} axisLine={false} tick={{ fill: '#9892a6', fontSize: 10 }} minTickGap={22} /><YAxis allowDecimals={false} tickLine={false} axisLine={false} tick={{ fill: '#9892a6', fontSize: 10 }} /><Tooltip contentStyle={{ border: '1px solid #e9e5f5', borderRadius: 10, fontSize: 11 }} /><Area type="monotone" dataKey="registrations" name="Registrations" stroke="#7658f5" strokeWidth={2} fill="url(#usersGradient)" /></AreaChart></ResponsiveContainer> : <div className="grid h-full place-items-center text-sm text-slate-400">No registrations in this period</div>}</div>
            <div className="flex flex-wrap gap-x-6 gap-y-2 border-t border-slate-100 px-5 py-3 text-xs text-slate-500"><span className="font-semibold text-slate-600">Account types</span>{analytics.accountTypes.length ? analytics.accountTypes.map((item) => <span key={item.segment} className="capitalize">{item.segment.replace('_', ' ')} <strong className="ml-1 font-semibold text-slate-700">{number(item.count)}</strong></span>) : <span>No accounts stored</span>}</div>
        </section>

        <section className="overflow-hidden rounded-xl border border-[#e9e5f5] bg-white shadow-sm shadow-violet-950/[.02] admin-table-panel">
            <form noValidate onSubmit={apply} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4">
                <label className="grid gap-1.5 text-xs font-semibold text-slate-500"><span>Search</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search" className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300" /></label><label className="grid gap-1.5 text-xs font-semibold text-slate-500">From<AdminDatePicker ariaLabel="From date" value={from} max={to || undefined} onChange={setFrom} /></label>
                <label className="grid gap-1.5 text-xs font-semibold text-slate-500">Joined to<AdminDatePicker ariaLabel="Joined to" value={to} min={from || undefined} max={new Date().toISOString().slice(0, 10)} onChange={setTo} /></label>
                {hosts && <label className="grid gap-1.5 text-xs font-semibold text-slate-500"><span>Presence</span><select aria-label="Presence" value={presence} onChange={(event) => setPresence(event.target.value)} className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm focus-visible:outline-violet-300"><option value="">All</option><option value="online">Online</option><option value="offline">Offline</option></select></label>}
                
                <div className="admin-table-toolbar-actions"><button type="submit" className="h-10 rounded-xl bg-[#6c4dff] px-4 text-[13px] font-semibold text-white hover:bg-[#5438e5]">Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-4 text-[13px] font-semibold text-slate-600 hover:bg-slate-50">Clear</button></div>
            </form>
            <div role="region" aria-label="Users table. Scroll horizontally to view all columns." aria-busy={reordering} tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[980px] border-collapse text-left">
                <thead className="bg-slate-50/70"><tr className="text-[10px] font-bold uppercase tracking-[.12em] text-slate-400">{showMoveColumn && <th scope="col" title={canReorder ? 'Drag rows or use the arrow buttons to change the website display order.' : moveHint} className="w-24 px-3 py-3 text-center">{displayOrderView ? 'Move' : <Link href={displayOrderHref} preserveScroll className="inline-flex min-h-9 items-center gap-1 rounded-md hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">Move</Link>}</th>}<th scope="col" title="Website listing position: lower numbers are shown first on Explore, Home and Online." className="px-4 py-3"><Link href={sortHref('order_number')} preserveScroll className="inline-flex min-h-9 items-center gap-1 whitespace-nowrap rounded-md hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">Listing position {sortIcon('order_number')}</Link></th><th className="px-5 py-3"><Link href={sortHref('created_at', 'desc')} preserveScroll title="Sort by join date" className="inline-flex min-h-9 items-center gap-1 rounded-md hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">User {sortIcon('created_at')}</Link></th><th className="px-4 py-3">Type</th>{can.viewRatings && <th scope="col" title="Average of the star ratings callers gave this host (skipped prompts are not counted)." className="px-4 py-3"><Link href={sortHref('rating', 'desc')} preserveScroll className="inline-flex min-h-9 items-center gap-1 whitespace-nowrap rounded-md hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">Average rating {sortIcon('rating')}</Link></th>}<th className="px-4 py-3"><Link href={sortHref('status')} preserveScroll className="inline-flex min-h-9 items-center gap-1 rounded-md hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500">Account status {sortIcon('status')}</Link></th><th title="Admin-managed status; it does not represent live app connectivity." className="px-4 py-3">Presence <span className="font-normal normal-case tracking-normal text-slate-400">(manual)</span></th><th className="px-4 py-3">Is verified</th><th className="px-5 py-3 text-right">Actions</th></tr></thead>
                <tbody className="divide-y divide-slate-100">{users.data.map((user, index) => {
                    const active = user.status === 'active';
                    // A deleted account is read-only: nothing about it can be changed.
                    const deleted = user.status === 'deleted';
                    const isBoy = user.accountType?.trim().toLowerCase() === 'boy';
                    const nextPresence = user.presenceStatus === 'online' ? 'offline' : 'online';
                    const notifyOnlineOk = Boolean(can.notifyBoys) && user.presenceStatus === 'online' && active && user.isVerified;
                    const notifyOnlineHint = !can.notifyBoys ? 'You do not have permission to notify boys' : notifyOnlineOk ? 'Notify all boys that this host is online' : 'Available only while the host is online, active and verified';
                    const remindOfflineOk = Boolean(can.remindOffline) && user.presenceStatus === 'offline' && active && user.offlineAlertsEnabled !== false;
                    const remindOfflineHint = !can.remindOffline ? 'You do not have permission to remind hosts' : user.offlineAlertsEnabled === false ? 'This host turned off offline alerts' : remindOfflineOk ? 'Send the host an offline reminder' : 'Available only while the host is offline';
                    const previousUserId = users.data[index - 1]?.id ?? ordering.previousUserId;
                    const nextUserId = users.data[index + 1]?.id ?? ordering.nextUserId;

                    return <tr
                        key={user.id}
                        onDragOver={(event) => {
                            if (!canReorder || reordering || draggedUserId === null || draggedUserId === user.id) return;
                            event.preventDefault();
                            const placement = event.clientY < event.currentTarget.getBoundingClientRect().top + event.currentTarget.offsetHeight / 2 ? 'before' : 'after';
                            setDropTarget({ id: user.id, placement });
                        }}
                        onDrop={(event) => {
                            event.preventDefault();
                            const draggedId = Number(event.dataTransfer.getData('text/plain')) || draggedUserId;
                            const placement = event.clientY < event.currentTarget.getBoundingClientRect().top + event.currentTarget.offsetHeight / 2 ? 'before' : 'after';
                            if (draggedId !== null) persistMove(draggedId, user.id, placement);
                            setDraggedUserId(null);
                            setDropTarget(null);
                        }}
                        className={`transition hover:bg-violet-50/35 ${draggedUserId === user.id ? 'opacity-45' : ''} ${dropTarget?.id === user.id ? dropTarget.placement === 'before' ? 'border-t-2 border-violet-500' : 'border-b-2 border-violet-500' : ''}`}
                    >
                        {showMoveColumn && <td className="px-3 py-3.5"><div className="flex items-center justify-center gap-1">
                            {/* A span, not a button: Firefox never starts a drag from a <button>. Keyboard users move rows with the arrow buttons. */}
                            <span role="img" draggable={canReorder && !reordering} aria-disabled={!canReorder || reordering} aria-label={`Drag ${user.name} to reorder`} title={canReorder ? 'Drag to reorder' : moveHint} onDragStart={(event) => { event.dataTransfer.effectAllowed = 'move'; event.dataTransfer.setData('text/plain', String(user.id)); setDraggedUserId(user.id); }} onDragEnd={() => { setDraggedUserId(null); setDropTarget(null); }} className={`grid size-9 select-none place-items-center rounded-lg text-slate-400 ${canReorder && !reordering ? 'cursor-grab hover:bg-violet-100 hover:text-violet-700 active:cursor-grabbing' : 'cursor-not-allowed opacity-30'}`}><GripVertical aria-hidden="true" className="size-4" /></span>
                            <span className="flex items-center gap-1">
                                <button type="button" aria-label={`Move ${user.name} up`} title={canReorder ? 'Move up' : moveHint} disabled={!canReorder || reordering || previousUserId === null} onClick={() => previousUserId !== null && persistMove(user.id, previousUserId, 'before')} className="grid size-9 place-items-center rounded-lg text-slate-400 hover:bg-violet-100 hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500 disabled:cursor-not-allowed disabled:opacity-30"><ArrowUp aria-hidden="true" className="size-4" /></button>
                                <button type="button" aria-label={`Move ${user.name} down`} title={canReorder ? 'Move down' : moveHint} disabled={!canReorder || reordering || nextUserId === null} onClick={() => nextUserId !== null && persistMove(user.id, nextUserId, 'after')} className="grid size-9 place-items-center rounded-lg text-slate-400 hover:bg-violet-100 hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500 disabled:cursor-not-allowed disabled:opacity-30"><ArrowDown aria-hidden="true" className="size-4" /></button>
                            </span>
                        </div></td>}
                        <td className="px-4 py-3.5 text-sm font-semibold tabular-nums text-slate-700">#{number(user.orderNumber)}</td>
                        <td className="px-5 py-3.5"><Link href={detailHref(user.id)} className="flex items-center gap-3"><UserProfileAvatar src={can.viewProfileImages ? user.profileImageUrl : null} name={user.name} className="size-9 rounded-full" /><span><span className="block text-sm font-semibold text-slate-800">{user.name}</span><span className="mt-0.5 block text-[11px] text-slate-400">User #{user.id}</span></span></Link></td>
                        <td className="px-4 py-3.5 text-sm capitalize text-slate-600">{user.accountType ?? <span className="text-slate-400">Not set</span>}</td>
                        {can.viewRatings && <td className="px-4 py-3.5 text-sm">{user.rating?.average != null ? <span className="inline-flex items-center gap-1.5 whitespace-nowrap" title={`${user.rating.average.toFixed(2)} out of 5 from ${number(user.rating.count)} rating${user.rating.count === 1 ? '' : 's'}`}><span aria-hidden="true" className="text-amber-500">★</span><span className="font-semibold tabular-nums text-slate-800">{user.rating.average.toFixed(1)}</span><span className="text-xs text-slate-400">({number(user.rating.count)})</span></span> : <span className="text-xs text-slate-400">No ratings</span>}</td>}
                        <td className="px-4 py-3.5">{deleted ? <span className="inline-flex rounded-full bg-rose-50 px-2.5 py-1 text-xs font-semibold text-rose-700">Deleted</span> : <button type="button" role="switch" aria-checked={active} aria-label={can.suspend ? `${active ? 'Deactivate' : 'Activate'} ${user.name}` : `${user.name} account ${active ? 'active' : 'suspended'}`} title={can.suspend ? `${active ? 'Deactivate' : 'Activate'} account` : `Account ${active ? 'active' : 'suspended'}`} disabled={!can.suspend} onClick={() => requestToggle(user, 'account', active ? 'suspended' : 'active')} className={`inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-violet-500 disabled:cursor-not-allowed disabled:opacity-60 ${can.suspend ? 'cursor-pointer' : 'cursor-not-allowed'}`}><span aria-hidden="true" className={`relative block h-6 w-10 rounded-full transition-colors ${active ? 'bg-emerald-500' : 'bg-slate-300'}`}><span className={`absolute left-0.5 top-1 size-4 rounded-full bg-white shadow-sm transition-transform ${active ? 'translate-x-[22px]' : ''}`} /></span></button>}</td>
                        <td className="px-4 py-3.5">
                            {deleted ? <span className="text-xs text-slate-400">—</span> : isBoy ? <span className="inline-flex rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700">Always online</span> : <div className="flex min-w-[120px] flex-col items-start gap-1" title="Presence is manually managed by an admin; live app activity is not tracked by this backend.">
                                <span className="whitespace-nowrap text-xs font-medium text-slate-400">Activity not tracked</span>
                                <button type="button" aria-label={`Set ${user.name} ${nextPresence}`} title={`Set manual presence to ${nextPresence}`} disabled={!can.managePresence} onClick={() => requestToggle(user, 'presence', nextPresence)} className={`inline-flex h-9 min-w-[104px] items-center justify-center rounded-lg border px-3 text-xs font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-500 disabled:cursor-not-allowed disabled:opacity-60 ${nextPresence === 'online' ? 'border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100' : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'} ${can.managePresence ? 'cursor-pointer' : 'cursor-not-allowed'}`}>
                                    {nextPresence === 'online' ? 'Make Online' : 'Make Offline'}
                                </button>
                            </div>}
                        </td>
                        <td className="px-4 py-3.5">{deleted ? <span className="text-xs text-slate-400">—</span> : <button type="button" role="switch" aria-checked={user.isVerified} aria-label={`${user.isVerified ? 'Unverify' : 'Verify'} ${user.name}`} title={can.manageVerification ? `${user.isVerified ? 'Unverify' : 'Verify'} user` : 'You do not have permission to change verification'} disabled={!can.manageVerification} onClick={() => requestToggle(user, 'verification', String(!user.isVerified))} className="inline-flex min-h-9 items-center gap-2 rounded-lg px-2 text-xs font-semibold text-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500 disabled:cursor-not-allowed disabled:opacity-60"><span aria-hidden="true" className={`relative block h-5 w-9 rounded-full transition-colors ${user.isVerified ? 'bg-emerald-500' : 'bg-slate-300'}`}><span className={`absolute left-0.5 top-0.5 size-4 rounded-full bg-white shadow-sm transition-transform ${user.isVerified ? 'translate-x-4' : ''}`} /></span>{user.isVerified ? 'Verified' : 'Not verified'}</button>}</td>
                        <td className="px-5 py-3.5 text-right"><div className="inline-flex items-center gap-1">{hosts && !isBoy && !deleted && <>
                            <button type="button" aria-label={`Notify boys that ${user.name} is online`} title={notifyOnlineHint} disabled={!notifyOnlineOk} onClick={() => setNotifyTarget({ kind: 'online', user })} className="admin-table-action disabled:cursor-not-allowed disabled:opacity-40"><Bell aria-hidden="true" className="size-4" /></button>
                            <button type="button" aria-label={`Remind ${user.name} she is offline`} title={remindOfflineHint} disabled={!remindOfflineOk} onClick={() => setNotifyTarget({ kind: 'offline', user })} className="admin-table-action disabled:cursor-not-allowed disabled:opacity-40"><BellOff aria-hidden="true" className="size-4" /></button>
                        </>}<Link href={detailHref(user.id)} aria-label={`View ${user.name}`} title="View details" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link>{can.edit && !deleted && <Link href={editHref(user.id)} aria-label={`Edit ${user.name}`} title="Edit user" className="admin-table-action"><Pencil aria-hidden="true" className="size-4" /></Link>}</div></td>
                    </tr>;
                })}
                {!users.data.length && <tr><td colSpan={(showMoveColumn ? 8 : 7) + (can.viewRatings ? 1 : 0)} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Users className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No users found</p><p className="mt-1 text-xs text-slate-400">Try a different search or clear the selected filters.</p></td></tr>}</tbody>
            </table></div>
            <AdminTablePagination pagination={users} />
        </section>
        <dialog ref={toggleDialog} aria-labelledby="user-change-title" onClose={() => { setToggleTarget(null); statusForm.clearErrors(); presenceForm.clearErrors(); verificationForm.clearErrors(); }} className="admin-dialog">
            <form noValidate onSubmit={submitToggle} className="admin-dialog__content">
                <p className="text-xs font-bold uppercase tracking-wider text-violet-700">Confirm user change</p>
                <h2 id="user-change-title" aria-describedby={toggleDecisionError ? 'user-change-status-error' : undefined} className="mt-2 text-xl font-semibold text-[#24134b]">{toggleTarget?.kind === 'account' ? (toggleTarget.next === 'suspended' ? 'Deactivate this account?' : 'Activate this account?') : toggleTarget?.kind === 'presence' ? (toggleTarget.next === 'online' ? 'Set user online?' : 'Set user offline?') : (toggleTarget?.next === 'true' ? 'Verify this user?' : 'Remove user verification?')}</h2>
                {toggleDecisionError && <p id="user-change-status-error" role="alert" className="text-xs text-rose-700">{toggleDecisionError}</p>}
                <p className="mt-2 text-sm leading-6 text-slate-500">{toggleTarget?.kind === 'presence' ? 'This is a manual admin-set status. It does not detect whether the user is currently connected to the app.' : toggleTarget?.kind === 'verification' ? 'The verification change will be recorded in the admin audit log.' : 'The account status change will be added to the user status history.'}</p>
                <label htmlFor="user-change-reason" className="mb-2 mt-5 block text-sm font-semibold text-slate-700">Reason <span className="text-rose-600">*</span></label>
                <textarea id="user-change-reason" aria-invalid={Boolean(toggleReasonError)} maxLength={1000} rows={4} value={toggleTarget?.kind === 'account' ? statusForm.data.reason : toggleTarget?.kind === 'presence' ? presenceForm.data.reason : verificationForm.data.reason} onChange={(event) => toggleTarget?.kind === 'account' ? statusForm.setData('reason', event.target.value) : toggleTarget?.kind === 'presence' ? presenceForm.setData('reason', event.target.value) : verificationForm.setData('reason', event.target.value)} className="w-full resize-y rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" placeholder="Describe the operational reason (10–1000 characters)." />
                {toggleReasonError && <p role="alert" className="text-xs text-rose-700">{toggleReasonError}</p>}
                <div className="admin-dialog__actions mt-5 border-t border-slate-100 pt-4"><button type="button" onClick={() => toggleDialog.current?.close()} className="h-10 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-600">Cancel</button><button type="submit" disabled={statusForm.processing || presenceForm.processing || verificationForm.processing} className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60">{statusForm.processing || presenceForm.processing || verificationForm.processing ? 'Saving…' : 'Confirm change'}</button></div>
            </form>
        </dialog>
        {notifyTarget && <AdminConfirmDialog
            tone="primary"
            title={notifyTarget.kind === 'online' ? 'Notify all boys?' : 'Remind this host?'}
            description={notifyTarget.kind === 'online' ? <>Every active boy who allows offer notifications will get a push that <strong>{notifyTarget.user.name}</strong> is online. You can do this once every 30 minutes per host. This is recorded in the audit log.</> : <>{notifyTarget.user.name} will get a push saying she is offline. A reminder can be sent once every 10 minutes. This is recorded in the audit log.</>}
            confirmLabel={notifyTarget.kind === 'online' ? 'Notify boys' : 'Send reminder'}
            processing={notifyProcessing}
            onConfirm={submitNotify}
            onCancel={() => setNotifyTarget(null)}
        />}
        <dialog ref={exportDialog} aria-labelledby="export-title" className="admin-dialog admin-dialog--medium" onClose={() => setExportOpen(false)} onClick={(event) => { if (event.target === event.currentTarget) exportDialog.current?.close(); }}>
            <div className="admin-dialog__content"><div className="flex items-start justify-between gap-4"><div className="min-w-0"><h2 id="export-title" className="text-lg font-semibold text-[#24134b]">Export user list</h2><p className="mt-1 text-sm text-slate-500">Exports at most 5,000 matching rows. Contact details are excluded. This access is recorded.</p></div><button type="button" aria-label="Close export dialog" onClick={() => exportDialog.current?.close()} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X className="size-4" /></button></div><form noValidate method="post" action="/admin/users/export" target="_blank" onSubmit={submitExport} className="mt-5 space-y-4"><input type="hidden" name="_token" value={document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''} />{Object.entries({ search: search.trim(), status, account_type: accountType, scope: hosts ? 'hosts' : 'users', from, to, sort: sorting.sort === 'rating' ? 'order_number' : sorting.sort, direction: sorting.sort === 'rating' ? 'asc' : sorting.direction, presence }).filter(([, value]) => value).map(([key, value]) => <input key={key} type="hidden" name={key} value={value} />)}<label className="grid gap-1.5 text-sm font-medium text-slate-700">Reason for export <span className="text-xs font-normal text-slate-500">Required for the audit record; do not include sensitive user information.</span><textarea name="reason" aria-invalid={Boolean(exportReasonError)} maxLength={1000} value={exportReason} onChange={(event) => { setExportReason(event.target.value); setExportReasonError(''); }} className="min-h-24 rounded-xl border border-slate-200 p-3 text-sm font-normal outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" placeholder="Describe the operational purpose" />{exportReasonError && <p role="alert" className="text-xs text-rose-700">{exportReasonError}</p>}</label><div className="admin-dialog__actions"><button type="button" onClick={() => exportDialog.current?.close()} className="h-10 rounded-xl px-4 text-sm font-semibold text-slate-600 hover:bg-slate-50">Cancel</button><button type="submit"  className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">Download CSV</button></div></form></div>
        </dialog>
    </div></AdminLayout>;
}
