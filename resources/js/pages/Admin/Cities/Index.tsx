import AdminLayout from '@/components/admin/AdminLayout';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import { Head, router, useForm } from '@inertiajs/react';
import { Check, GripVertical, MapPin, Pencil, Plus, Search, Trash2, X } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';

type City = { id: number; name: string; state: string; stateCode: string; isActive: boolean; isDefault: boolean };
type StateOption = { name: string; code: string };
type Props = { cities: { data: City[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number }; filters: { search: string }; states: StateOption[] };
const blank = { name: '', state: '', state_code: '', is_active: true };

export default function CitiesIndex({ cities, filters, states }: Props) {
    const [search, setSearch] = useState(filters.search);
    const [editing, setEditing] = useState<number | null>(null);
    const [draggedCityId, setDraggedCityId] = useState<number | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<City | null>(null);
    const [deleting, setDeleting] = useState(false);
    const deleteDialog = useRef<HTMLDialogElement>(null);
    const form = useForm({ ...blank });
    const submitSearch = (event: FormEvent) => {
        event.preventDefault();
        router.get('/admin/cities', { search: search.trim() }, { preserveState: true, preserveScroll: true, replace: true });
    };
    const startCreate = () => { setEditing(null); form.reset(); form.setData({ ...blank }); };
    const startEdit = (city: City) => {
        setEditing(city.id);
        form.setData({ name: city.name, state: city.state, state_code: city.stateCode, is_active: city.isActive });
        document.getElementById('city-editor')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };
    const save = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { setEditing(null); form.reset(); } };
        if (editing) form.patch(`/admin/cities/${editing}`, options);
        else form.post('/admin/cities', options);
    };
    const reorder = (cityId: number, target: City, placement: 'before' | 'after') => {
        if (cityId === target.id || target.isDefault) return;
        router.patch('/admin/cities/order', { city_id: cityId, target_id: target.id, placement }, {
            preserveScroll: true,
            onFinish: () => setDraggedCityId(null),
        });
    };
    const confirmDelete = () => {
        if (!deleteTarget) return;
        setDeleting(true);
        router.delete(`/admin/cities/${deleteTarget.id}`, {
            preserveScroll: true,
            onSuccess: () => deleteDialog.current?.close(),
            onFinish: () => setDeleting(false),
        });
    };

    return <AdminLayout><Head title="Cities" /><div className="space-y-6">
        <header className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end"><div><p className="text-sm font-medium text-[#705caa]">Registration configuration</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Cities</h1><p className="mt-2 max-w-2xl text-sm text-slate-500">Manage the cities shown during sign-up. Inactive cities remain attached to existing profiles but are hidden from new registrations.</p></div><div className="rounded-2xl border border-violet-100 bg-violet-50 px-4 py-3 text-sm text-violet-900"><strong>{cities.total}</strong> configured cities · Kochi is the default</div></header>

        <section id="city-editor" className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><div className="mb-4 flex items-center justify-between gap-3"><div><h2 className="text-base font-semibold text-slate-900">{editing ? 'Edit city' : 'Add a city'}</h2><p className="mt-1 text-xs text-slate-500">Kochi remains active as the default. Changes are recorded automatically.</p></div>{editing && <button type="button" onClick={startCreate} aria-label="Cancel city edit" className="rounded-lg p-2 text-slate-500 hover:bg-slate-100"><X className="size-4" /></button>}</div>
            <form onSubmit={save} noValidate className="grid gap-4 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto_auto]">
                <label className="grid gap-1.5 text-xs font-semibold text-slate-600">City name<input maxLength={120} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} aria-invalid={Boolean(form.errors.name)} className="h-10 w-full min-w-0 rounded-lg border border-slate-200 px-3 text-sm font-normal" />{form.errors.name && <small role="alert" className="text-rose-700">{form.errors.name}</small>}</label>
                <label className="grid gap-1.5 text-xs font-semibold text-slate-600">State / UT<select value={form.data.state_code} onChange={(event) => { const selected = states.find((state) => state.code === event.target.value); form.setData('state_code', event.target.value); form.setData('state', selected?.name ?? ''); }} aria-invalid={Boolean(form.errors.state || form.errors.state_code)} className="h-10 w-full min-w-0 rounded-lg border border-slate-200 bg-white px-3 text-sm font-normal"><option value="">Select a state or UT</option>{states.map((state) => <option key={state.code} value={state.code}>{state.name}</option>)}</select>{(form.errors.state || form.errors.state_code) && <small role="alert" className="text-rose-700">{form.errors.state || form.errors.state_code}</small>}</label>
                <label className="flex items-center gap-2 self-center pt-4 text-sm text-slate-700"><input type="checkbox" checked={form.data.is_active} onChange={(event) => form.setData('is_active', event.target.checked)} className="size-4 accent-violet-600" />Active</label>
                {form.errors.is_active && <small role="alert" className="self-center text-rose-700">{form.errors.is_active}</small>}
                <div className="flex items-end"><button disabled={form.processing} className="inline-flex h-10 items-center gap-2 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:opacity-60">{editing ? <Pencil className="size-4" /> : <Plus className="size-4" />}{form.processing ? 'Saving…' : editing ? 'Save city' : 'Add city'}</button></div>
            </form>
        </section>

        <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><div className="flex flex-col justify-between gap-3 border-b border-slate-100 p-4 sm:flex-row sm:items-center"><div><h2 className="font-semibold text-slate-900">Registration locations</h2><p className="mt-1 text-xs text-slate-500">New cities appear first. Drag the grip to change their order; Kochi stays first as the default.</p></div><form onSubmit={submitSearch} className="flex gap-2"><label className="relative"><span className="sr-only">Search cities</span><Search aria-hidden="true" className="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-400" /><input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="City or state" className="h-10 w-52 rounded-lg border border-slate-200 pl-9 pr-3 text-sm" /></label><button className="h-10 rounded-lg border border-slate-200 px-3 text-sm font-semibold text-slate-700">Search</button></form></div>
            <div role="region" aria-label="Cities table" tabIndex={0} className="overflow-x-auto"><table className="w-full min-w-[720px] text-left"><thead className="bg-slate-50 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-3 py-3"><span className="sr-only">Reorder</span></th><th className="px-5 py-3">City</th><th className="px-4 py-3">State</th><th className="px-4 py-3">Code</th><th className="px-4 py-3">Status</th><th className="px-5 py-3 text-right">Action</th></tr></thead><tbody className="divide-y divide-slate-100">{cities.data.map((city) => <tr key={city.id} onDragOver={(event) => { event.preventDefault(); event.dataTransfer.dropEffect = 'move'; }} onDrop={(event) => { event.preventDefault(); const cityId = Number(event.dataTransfer.getData('text/plain')); if (!Number.isInteger(cityId) || cityId <= 0) return; const bounds = event.currentTarget.getBoundingClientRect(); reorder(cityId, city, event.clientY < bounds.top + bounds.height / 2 ? 'before' : 'after'); }} className={`${draggedCityId !== null && !city.isDefault ? 'cursor-move' : ''} hover:bg-violet-50/35`}><td className="px-3 py-4"><button type="button" draggable={!city.isDefault} disabled={city.isDefault} onDragStart={(event) => { event.dataTransfer.effectAllowed = 'move'; event.dataTransfer.setData('text/plain', String(city.id)); setDraggedCityId(city.id); }} onDragEnd={() => setDraggedCityId(null)} aria-label={city.isDefault ? 'Kochi is fixed as the default city' : `Drag to reorder ${city.name}`} title={city.isDefault ? 'Default city stays first' : 'Drag to reorder'} className={`rounded p-1 text-slate-400 ${city.isDefault ? 'cursor-not-allowed opacity-40' : 'cursor-grab hover:bg-violet-100 hover:text-violet-700 active:cursor-grabbing'}`}><GripVertical aria-hidden="true" className="size-4" /></button></td><td className="px-5 py-4"><div className="flex items-center gap-2 text-sm font-semibold text-slate-800"><MapPin aria-hidden="true" className="size-4 text-violet-600" />{city.name}{city.isDefault && <span className="rounded-full bg-violet-100 px-2 py-0.5 text-[10px] font-bold text-violet-700">Default</span>}</div></td><td className="px-4 py-4 text-sm text-slate-600">{city.state}</td><td className="px-4 py-4 text-xs font-semibold text-slate-500">{city.stateCode}</td><td className="px-4 py-4"><span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ${city.isActive ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>{city.isActive ? <Check className="size-3" /> : null}{city.isActive ? 'Active' : 'Inactive'}</span></td><td className="px-5 py-4 text-right"><div className="inline-flex items-center justify-end gap-1"><button type="button" onClick={() => startEdit(city)} aria-label={`Edit ${city.name}`} title="Edit city" className="admin-table-action"><Pencil aria-hidden="true" className="size-4" /></button><button type="button" onClick={() => { if (city.isDefault) return; setDeleteTarget(city); deleteDialog.current?.showModal(); }} disabled={city.isDefault} aria-label={city.isDefault ? 'Kochi cannot be deleted' : `Delete ${city.name}`} title={city.isDefault ? 'Default city cannot be deleted' : 'Delete city'} className="admin-table-action disabled:cursor-not-allowed disabled:opacity-40"><Trash2 aria-hidden="true" className="size-4" /></button></div></td></tr>)}{cities.data.length === 0 && <tr><td colSpan={6} className="px-6 py-14 text-center"><p className="text-sm font-semibold text-slate-700">No cities found</p><p className="mt-1 text-xs text-slate-400">Try another search or add a city above.</p></td></tr>}</tbody></table></div>
            <div className="border-t border-slate-100 px-4 py-3"><AdminTablePagination pagination={cities} /></div>
        </section>
        <dialog ref={deleteDialog} aria-labelledby="delete-city-title" className="admin-dialog" onClose={() => setDeleteTarget(null)} onClick={(event) => { if (event.target === event.currentTarget && !deleting) deleteDialog.current?.close(); }}>
            <div className="admin-dialog__content"><div className="flex items-start justify-between gap-3"><div><p className="text-xs font-bold uppercase tracking-wider text-rose-700">Remove registration city</p><h2 id="delete-city-title" className="mt-1 text-xl font-semibold text-[#24134b]">Delete {deleteTarget?.name}?</h2></div><button type="button" onClick={() => deleteDialog.current?.close()} disabled={deleting} aria-label="Close" className="rounded-lg p-2 text-slate-400 hover:bg-slate-100 disabled:opacity-50"><X className="size-4" /></button></div><p className="mt-3 text-sm leading-6 text-slate-600">This city will be removed from new registrations. Existing profiles and their city history remain unchanged.</p><div className="admin-dialog__actions mt-5 border-t border-slate-100 pt-4"><button type="button" onClick={() => deleteDialog.current?.close()} disabled={deleting} className="h-10 rounded-lg border border-slate-200 px-4 text-sm font-semibold text-slate-600">Cancel</button><button type="button" onClick={confirmDelete} disabled={deleting} className="inline-flex h-10 items-center gap-2 rounded-lg bg-rose-600 px-4 text-sm font-semibold text-white disabled:opacity-60"><Trash2 className="size-4" />{deleting ? 'Removing…' : 'Delete city'}</button></div></div>
        </dialog>
    </div></AdminLayout>;
}
