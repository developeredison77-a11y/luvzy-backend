import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { ArrowDown, ArrowUp, ArrowUpDown, Coins, Eye, GripVertical, Pencil, Plus, ShoppingBag, X } from 'lucide-react';
import { useRef, useState, type DragEvent, type FormEvent, type SyntheticEvent } from 'react';

type Package = { id: number; code: string; name: string; coinAmount: number; bonusCoins: number; priceMinor: number; currencyCode: string; isActive: boolean; availabilityStatus: 'available' | 'scheduled' | 'expired' | 'disabled'; availableFrom: string | null; availableUntil: string | null; displayOrder: number; promotionalLabel: string | null };
type Props = { packages: { data: Package[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number }; filters: Record<string, string>; nextDisplayOrder: number; analytics: { summary: { total: number; available: number; scheduled: number; expired: number; disabled: number }; availability: { status: string; count: number }[]; trend: { date: string; packages: number }[]; range: { from: string; to: string }; defaultRange: { from: string; to: string }; timezone: string; purchaseMetricsAvailable: boolean } };

const count = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const price = (minor: number, currency: string) => new Intl.NumberFormat('en-IN', { style: 'currency', currency, minimumFractionDigits: 2 }).format(minor / 100);
const localDate = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone: 'UTC' }).format(new Date(`${value.slice(0, 10)}T00:00:00Z`)) : 'No schedule';
const toDateInput = (value: string | null) => value?.slice(0, 10) ?? '';

const blank = { code: '', name: '', coin_amount: 100, bonus_coins: 0, price_minor: 2000, is_active: true, available_from: '', available_until: '', display_order: 0, promotional_label: '', reason: '' };

export default function CoinPackages({ packages, filters, nextDisplayOrder, analytics }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const [search, setSearch] = useState(filters.search ?? '');
    const [status, setStatus] = useState(filters.status ?? '');
    const [from, setFrom] = useState(filters.from ?? analytics.range.from);
    const [to, setTo] = useState(filters.to ?? analytics.range.to);
    const [editing, setEditing] = useState<number | null>(null);
    const [draggedId, setDraggedId] = useState<number | null>(null);
    const [dragOverId, setDragOverId] = useState<number | null>(null);
    const [reordering, setReordering] = useState(false);
    const [orderError, setOrderError] = useState('');
    const form = useForm({ ...blank });
    const [confirming, setConfirming] = useState(false);
    // Escape inside the confirmation must not also close the package dialog underneath it.
    const confirmGuard = useRef(false);
    const openConfirm = () => { confirmGuard.current = true; setConfirming(true); };
    const closeConfirm = () => { setConfirming(false); window.setTimeout(() => { confirmGuard.current = false; }, 0); };
    const keepOpenWhileConfirming = (event: SyntheticEvent) => { if (confirmGuard.current) event.preventDefault(); };
    const activeSort = filters.sort ?? 'display_order';
    const activeDirection = filters.direction ?? 'asc';
    const submitFilters = (event?: FormEvent) => { event?.preventDefault(); router.get('/admin/coin-packages', { search: search.trim(), status, from, to, sort: filters.sort, direction: filters.direction, per_page: filters.per_page ?? '10' }, { preserveState: true, preserveScroll: true, replace: true }); };
    const clearFilters = () => {
        setSearch('');
        setStatus('');
        setFrom(analytics.defaultRange.from);
        setTo(analytics.defaultRange.to);
        const query = new URLSearchParams({ from: analytics.defaultRange.from, to: analytics.defaultRange.to });
        router.get(`/admin/coin-packages?${query.toString()}`, {}, { preserveScroll: true, preserveState: true, replace: true });
    };
    const sortBy = (sort: 'name' | 'coin_amount' | 'price_minor' | 'display_order') => {
        const direction = activeSort === sort && activeDirection === 'asc' ? 'desc' : 'asc';
        router.get('/admin/coin-packages', { ...filters, page: 1, sort, direction }, { preserveScroll: true, replace: true });
    };
    const reorder = (packageId: number, targetId: number, placement: 'before' | 'after') => {
        if (packageId === targetId || reordering) return;
        setReordering(true);
        setOrderError('');
        setDraggedId(null);
        setDragOverId(null);
        const query = new URLSearchParams();
        for (const key of ['search', 'status', 'from', 'to', 'per_page']) {
            if (filters[key]) query.set(key, filters[key]);
        }
        router.patch(`/admin/coin-packages/order${query.size ? `?${query.toString()}` : ''}`, { package_id: packageId, target_id: targetId, placement }, {
            preserveScroll: true,
            onError: (errors) => setOrderError(errors.package_id ?? errors.target_id ?? 'Could not update the package order. Refresh and try again.'),
            onFinish: () => setReordering(false),
        });
    };
    const handleDrop = (event: DragEvent<HTMLTableRowElement>, targetId: number) => {
        event.preventDefault();
        if (draggedId === null || draggedId === targetId) return;
        const bounds = event.currentTarget.getBoundingClientRect();
        reorder(draggedId, targetId, event.clientY < bounds.top + bounds.height / 2 ? 'before' : 'after');
    };
    const sortHeading = (label: string, sort: 'name' | 'coin_amount' | 'price_minor' | 'display_order') => {
        const selected = activeSort === sort;
        const Icon = !selected ? ArrowUpDown : activeDirection === 'asc' ? ArrowUp : ArrowDown;

        return <button type="button" onClick={() => sortBy(sort)} aria-label={`Sort by ${label}${selected ? `, currently ${activeDirection === 'asc' ? 'ascending' : 'descending'}` : ''}`} className="inline-flex min-h-9 items-center gap-1.5 rounded-md text-left transition hover:text-violet-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-violet-500">
            {label}<Icon aria-hidden="true" className={`size-3.5 ${selected ? 'text-violet-600' : 'text-slate-300'}`} />
        </button>;
    };
    const openCreate = () => { setEditing(null); form.setData({ ...blank, display_order: nextDisplayOrder }); form.clearErrors(); dialog.current?.showModal(); };
    const openEdit = (item: Package) => {
        setEditing(item.id);
        form.setData({ code: item.code, name: item.name, coin_amount: item.coinAmount, bonus_coins: item.bonusCoins, price_minor: item.priceMinor, is_active: item.isActive, available_from: toDateInput(item.availableFrom), available_until: toDateInput(item.availableUntil), display_order: item.displayOrder, promotional_label: item.promotionalLabel ?? '', reason: '' });
        form.clearErrors();
        dialog.current?.showModal();
    };
    const save = (event: FormEvent<HTMLFormElement>) => { event.preventDefault(); openConfirm(); };
    const confirmSave = () => { const done = { preserveScroll: true, onSuccess: () => { closeConfirm(); dialog.current?.close(); form.reset(); }, onError: () => closeConfirm() }; editing ? form.patch(`/admin/coin-packages/${editing}`, done) : form.post('/admin/coin-packages', done); };
    const editingPackage = editing === null ? undefined : packages.data.find((item) => item.id === editing);
    const packageLabel = editingPackage?.name ?? form.data.code.trim();
    const packageCurrency = editingPackage?.currencyCode ?? 'INR';
    const packageWindow = form.data.available_from || form.data.available_until ? `${form.data.available_from ? `from ${form.data.available_from}` : 'from now'}${form.data.available_until ? ` until ${form.data.available_until}` : ' with no end date'}` : 'with no schedule';
    const packageReason = form.data.reason.trim();
    const hasTrend = analytics.trend.some((item) => item.packages > 0);

    return <AdminLayout><Head title="Coin packages" /><div className="space-y-6">
        <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end"><div><p className="text-sm font-medium text-[#705caa]">Finance configuration</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Coin packages</h1><p className="mt-2 text-sm text-slate-500">Manage package terms for future purchases. Existing purchase snapshots are immutable.</p></div><button type="button" onClick={openCreate} className="inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white hover:bg-[#5438e5]"><Plus className="size-4" />New package</button></div>
        <section aria-label="Package availability analytics" className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">{([
            ['Packages in date range', analytics.summary.total], ['Available now', analytics.summary.available], ['Scheduled', analytics.summary.scheduled], ['Expired schedule', analytics.summary.expired], ['Disabled', analytics.summary.disabled],
        ] as const).map(([label, value]) => <article key={label} className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">{label}</p><p className="mt-3 text-2xl font-semibold text-[#24134b]">{count(value)}</p></article>)}</section>
        <section aria-label="Package creation trend" className="rounded-2xl border border-[#e9e5f5] bg-white p-5 shadow-sm sm:p-6"><div className="flex flex-col justify-between gap-2 sm:flex-row sm:items-end"><div><h2 className="text-base font-semibold text-[#24134b]">Package catalog activity</h2><p className="mt-1 text-xs text-slate-500">New package records by creation date · {analytics.timezone}</p></div><span className="text-xs text-slate-400">{analytics.range.from} – {analytics.range.to}</span></div>{hasTrend ? <div className="mt-4 h-64 w-full overflow-hidden" role="img" aria-label="Daily new package records in selected date range"><ResponsiveContainer width="100%" height="100%"><AreaChart data={analytics.trend} margin={{ top: 8, right: 10, left: -20, bottom: 0 }}><defs><linearGradient id="packageTrendFill" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stopColor="#6c4dff" stopOpacity={0.2} /><stop offset="95%" stopColor="#6c4dff" stopOpacity={0.01} /></linearGradient></defs><CartesianGrid stroke="#f1eef8" strokeDasharray="3 3" vertical={false} /><XAxis dataKey="date" tickFormatter={(value: string) => value.slice(5)} tick={{ fill: '#94a3b8', fontSize: 10 }} axisLine={false} tickLine={false} minTickGap={20} /><YAxis allowDecimals={false} tick={{ fill: '#94a3b8', fontSize: 10 }} axisLine={false} tickLine={false} /><Tooltip labelFormatter={(value) => `${value} · ${analytics.timezone}`} /><Area type="monotone" dataKey="packages" name="New packages" stroke="#6c4dff" strokeWidth={2} fill="url(#packageTrendFill)" dot={false} activeDot={{ r: 4 }} /></AreaChart></ResponsiveContainer></div> : <p className="mt-5 rounded-xl bg-slate-50 px-4 py-8 text-center text-sm text-slate-500">No package records were created in this date range.</p>}</section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel">
            <div className="flex flex-col justify-between gap-3 border-b border-slate-100 p-4 sm:flex-row sm:items-end"><form noValidate onSubmit={submitFilters} className="admin-table-toolbar flex flex-wrap items-end gap-2"><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>Search</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search" className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300" /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">From<AdminDatePicker ariaLabel="From date" value={from} max={to || undefined} onChange={setFrom} /></label><label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Created to · {analytics.timezone}<AdminDatePicker ariaLabel={`Packages created to · ${analytics.timezone}`} value={to} min={from || undefined} max={new Date().toISOString().slice(0, 10)} onChange={setTo} /></label><div className="admin-table-toolbar-actions"><button className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white">Apply</button><button type="button" onClick={clearFilters} className="h-10 rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600">Clear</button></div></form><div className="flex items-center gap-2 text-xs text-slate-400"><ShoppingBag className="size-4" />Purchase performance unavailable until verified order records exist.</div></div>
            <p className="px-4 pt-3 text-xs text-slate-500">Drag a package handle to reorder, or use the arrow controls. Changes save automatically.</p>{orderError && <p role="alert" className="mx-4 mt-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{orderError}</p>}
            <div role="region" aria-label="Coin packages table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[920px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th aria-sort={activeSort === 'name' ? activeDirection === 'asc' ? 'ascending' : 'descending' : 'none'} className="px-5 py-3">{sortHeading('Package', 'name')}</th><th aria-sort={activeSort === 'coin_amount' ? activeDirection === 'asc' ? 'ascending' : 'descending' : 'none'} className="px-4 py-3">{sortHeading('Coin offer', 'coin_amount')}</th><th aria-sort={activeSort === 'price_minor' ? activeDirection === 'asc' ? 'ascending' : 'descending' : 'none'} className="px-4 py-3">{sortHeading('Price', 'price_minor')}</th><th className="px-4 py-3">Availability</th><th aria-sort={activeSort === 'display_order' ? activeDirection === 'asc' ? 'ascending' : 'descending' : 'none'} className="px-4 py-3">{sortHeading('Display order', 'display_order')}</th><th className="px-5 py-3 text-right">Actions</th></tr></thead><tbody className="divide-y divide-slate-100">{packages.data.map((item, index) => <tr key={item.id} onDragOver={(event) => { event.preventDefault(); setDragOverId(item.id); }} onDragLeave={() => setDragOverId(null)} onDrop={(event) => handleDrop(event, item.id)} className={`transition-colors hover:bg-violet-50/35 ${dragOverId === item.id && draggedId !== item.id ? 'bg-violet-50 ring-1 ring-inset ring-violet-300' : ''} ${draggedId === item.id ? 'opacity-45' : ''}`}><td className="px-5 py-4"><p className="text-sm font-semibold text-slate-800">{item.name}</p><p className="mt-1 text-[11px] text-slate-400">{item.code}{item.promotionalLabel ? ` · ${item.promotionalLabel}` : ''}</p></td><td className="px-4 py-4"><p className="text-sm font-semibold text-slate-700">{count(item.coinAmount)} coins</p><p className="mt-1 text-xs text-slate-400">{item.bonusCoins ? `+${count(item.bonusCoins)} bonus` : 'No bonus'}</p></td><td className="px-4 py-4 text-sm font-semibold text-slate-700">{price(item.priceMinor, item.currencyCode)}</td><td className="px-4 py-4"><AdminTableStatus status={item.availabilityStatus} /><p className="mt-1.5 text-[10px] text-slate-400">{localDate(item.availableFrom)}{item.availableUntil ? ` · until ${localDate(item.availableUntil)}` : ''}</p></td><td className="px-4 py-4"><div className="flex items-center gap-1"><button type="button" draggable={!reordering} onDragStart={(event) => { event.dataTransfer.effectAllowed = 'move'; setDraggedId(item.id); }} onDragEnd={() => { setDraggedId(null); setDragOverId(null); }} aria-label={`Drag to reorder ${item.name}`} title="Drag to reorder" className="grid size-8 shrink-0 cursor-grab place-items-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-violet-700 active:cursor-grabbing"><GripVertical aria-hidden="true" className="size-4" /></button><button type="button" disabled={!packages.data[index - 1]} onClick={() => packages.data[index - 1] && reorder(item.id, packages.data[index - 1].id, 'before')} aria-label={`Move ${item.name} up`} title="Move up" className="admin-table-action disabled:cursor-not-allowed disabled:opacity-30"><ArrowUp aria-hidden="true" className="size-4" /></button><button type="button" disabled={!packages.data[index + 1]} onClick={() => packages.data[index + 1] && reorder(item.id, packages.data[index + 1].id, 'after')} aria-label={`Move ${item.name} down`} title="Move down" className="admin-table-action disabled:cursor-not-allowed disabled:opacity-30"><ArrowDown aria-hidden="true" className="size-4" /></button><span className="ml-1 text-sm font-medium tabular-nums text-slate-600">{item.displayOrder}</span></div></td><td className="px-5 py-4 text-right"><div className="inline-flex items-center gap-1"><Link href={`/admin/coin-packages/${item.id}`} aria-label={`View ${item.name}`} title="View package" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link><button type="button" onClick={() => openEdit(item)} aria-label={`Edit ${item.name}`} title="Edit package" className="admin-table-action"><Pencil aria-hidden="true" className="size-4" /></button></div></td></tr>)}{!packages.data.length && <tr><td colSpan={6} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Coins className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No coin packages configured</p><p className="mt-1 text-xs text-slate-400">Demo packages are not seeded as real commercial terms. Add approved package terms when available.</p></td></tr>}</tbody></table></div>
            <AdminTablePagination pagination={packages} />
        </section>
        <p className="rounded-xl border border-violet-100 bg-violet-50/60 px-4 py-3 text-xs leading-5 text-violet-900/70">Prices are stored as integer paise. Package edits apply prospectively. Payment-provider integration and historical purchase price snapshots are not present yet.</p>
    </div>

    <dialog ref={dialog} aria-labelledby="package-dialog-title" onCancel={keepOpenWhileConfirming} onClose={() => form.clearErrors()} className="admin-dialog admin-dialog--wide"><form noValidate onSubmit={save} className="admin-dialog__content"><div className="flex items-start justify-between"><div><p className="text-xs font-bold uppercase tracking-wider text-violet-700">Package configuration</p><h2 id="package-dialog-title" className="mt-1 text-xl font-semibold text-[#24134b]">{editing ? 'Edit package' : 'Create package'}</h2></div><button type="button" aria-label="Close" onClick={() => dialog.current?.close()} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X className="size-4" /></button></div>
        <div className="mt-5 grid gap-4 sm:grid-cols-2"><label className="grid gap-1.5 text-xs font-semibold text-slate-600">Package code<input maxLength={64} aria-invalid={Boolean(form.errors.code)} value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} className="h-10 rounded-lg border border-slate-200 px-3 text-sm font-normal" />{form.errors.code && <small className="text-rose-700">{form.errors.code}</small>}</label><label className="grid gap-1.5 text-xs font-semibold text-slate-600">Available from<AdminDatePicker ariaLabel="Available from" invalid={Boolean(form.errors.available_from)} value={form.data.available_from} onChange={(value) => form.setData('available_from', value)} />{form.errors.available_from && <small className="text-rose-700">{form.errors.available_from}</small>}</label><label className="grid gap-1.5 text-xs font-semibold text-slate-600">Available until<AdminDatePicker ariaLabel="Available until" invalid={Boolean(form.errors.available_until)} value={form.data.available_until} onChange={(value) => form.setData('available_until', value)} />{form.errors.available_until && <small className="text-rose-700">{form.errors.available_until}</small>}</label><label className="grid gap-1.5 text-xs font-semibold text-slate-600">Display order<input type="number" min={0} max={65535} aria-invalid={Boolean(form.errors.display_order)} aria-describedby={form.errors.display_order ? 'coin-package-display-order-error' : undefined} value={form.data.display_order} onChange={(event) => form.setData('display_order', Number(event.target.value))} className="h-10 rounded-lg border border-slate-200 px-3 text-sm font-normal" />{form.errors.display_order && <small id="coin-package-display-order-error" role="alert" className="text-rose-700">{form.errors.display_order}</small>}</label><label className="flex items-center gap-2 self-end pb-2 text-sm text-slate-700"><input type="checkbox" checked={form.data.is_active} onChange={(event) => form.setData('is_active', event.target.checked)} className="size-4 accent-violet-600" />Available for future purchase</label></div>
        <label className="mt-4 grid gap-1.5 text-xs font-semibold text-slate-600">Change reason <span className="font-normal text-rose-600">Required · 10–1000 characters</span><textarea minLength={10} maxLength={1000} rows={3} aria-invalid={Boolean(form.errors.reason)} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} className="resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal" placeholder="Explain why this package is being created or changed." />{form.errors.reason && <small className="text-rose-700">{form.errors.reason}</small>}</label>
        <div className="admin-dialog__actions mt-5 border-t border-slate-100 pt-4"><button type="button" onClick={() => dialog.current?.close()} className="h-10 rounded-lg border border-slate-200 px-4 text-sm font-semibold text-slate-600">Cancel</button><button disabled={form.processing} className="h-10 rounded-lg bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:opacity-60">{form.processing ? 'Saving…' : 'Save package'}</button></div>
    </form>
    {confirming && <AdminConfirmDialog title={editing === null ? `Create package “${packageLabel}”?` : `Update package “${packageLabel}”?`} description={`${count(form.data.coin_amount)} coins${form.data.bonus_coins ? ` + ${count(form.data.bonus_coins)} bonus` : ''} for ${price(form.data.price_minor, packageCurrency)}, display order ${form.data.display_order}. ${form.data.is_active ? 'Available for future purchase' : 'Not available for purchase'}, ${packageWindow}.${packageReason ? ` Reason: “${packageReason}”` : ''}`} confirmLabel={editing === null ? 'Create package' : 'Update package'} tone="primary" processing={form.processing} onConfirm={confirmSave} onCancel={closeConfirm} />}
    </dialog>
    </AdminLayout>;
}
