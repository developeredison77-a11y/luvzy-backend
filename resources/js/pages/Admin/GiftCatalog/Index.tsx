import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminLayout from '@/components/admin/AdminLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Gift, GripVertical, Pencil, Plus, Trash2, X } from 'lucide-react';
import { useEffect, useRef, useState, type DragEvent, type FormEvent, type SyntheticEvent } from 'react';

type CatalogGift = { id: number; code: string; name: string; coinPrice: number; isActive: boolean; displayOrder: number; imageUrl: string | null; timesUsed: number; inHistory: boolean };
type Props = { gifts: CatalogGift[]; nextDisplayOrder: number; can: { manage: boolean } };

const count = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const blank = { code: '', name: '', coin_price: 10, is_active: true, image: null as File | null, remove_image: false, reason: '' };
const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];
const IMAGE_MAX_BYTES = 1024 * 1024;
const inputClass = 'h-10 rounded-lg border border-slate-200 px-3 text-sm font-normal';

export default function GiftCatalog({ gifts, can }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const removeDialog = useRef<HTMLDialogElement>(null);
    const [editing, setEditing] = useState<number | null>(null);
    const [removing, setRemoving] = useState<CatalogGift | null>(null);
    const [draggedId, setDraggedId] = useState<number | null>(null);
    const [dragOverId, setDragOverId] = useState<number | null>(null);
    const [reordering, setReordering] = useState(false);
    const [orderError, setOrderError] = useState('');
    const form = useForm({ ...blank });
    const removeForm = useForm({ reason: '' });
    const [imageKey, setImageKey] = useState(0);
    const [imageNote, setImageNote] = useState('');
    const [newImageUrl, setNewImageUrl] = useState<string | null>(null);
    useEffect(() => {
        if (!form.data.image) { setNewImageUrl(null); return; }
        const url = URL.createObjectURL(form.data.image);
        setNewImageUrl(url);
        return () => URL.revokeObjectURL(url);
    }, [form.data.image]);
    const chooseImage = (file: File | null) => {
        setImageNote('');
        if (file && (!IMAGE_TYPES.includes(file.type) || file.size > IMAGE_MAX_BYTES)) {
            setImageNote('Use a PNG, JPG or WebP file up to 1 MB.');
            setImageKey((key) => key + 1);
            form.setData((data) => ({ ...data, image: null }));
            return;
        }
        form.setData((data) => ({ ...data, image: file, remove_image: file ? false : data.remove_image }));
    };
    const [confirming, setConfirming] = useState<'save' | 'remove' | null>(null);
    // Escape inside a confirmation must not also close the dialog underneath it.
    const confirmGuard = useRef(false);
    const openConfirm = (kind: 'save' | 'remove') => { confirmGuard.current = true; setConfirming(kind); };
    const closeConfirm = () => { setConfirming(null); window.setTimeout(() => { confirmGuard.current = false; }, 0); };
    const keepOpenWhileConfirming = (event: SyntheticEvent) => { if (confirmGuard.current) event.preventDefault(); };

    const openCreate = () => { setEditing(null); form.setData({ ...blank }); form.clearErrors(); setImageKey((key) => key + 1); setImageNote(''); dialog.current?.showModal(); };
    const openEdit = (item: CatalogGift) => {
        setEditing(item.id);
        form.setData({ code: item.code, name: item.name, coin_price: item.coinPrice, is_active: item.isActive, image: null, remove_image: false, reason: '' });
        form.clearErrors();
        setImageKey((key) => key + 1);
        setImageNote('');
        dialog.current?.showModal();
    };
    const save = (event: FormEvent<HTMLFormElement>) => { event.preventDefault(); openConfirm('save'); };
    // A file cannot travel in a PATCH body: the form always posts multipart, and an edit spoofs PATCH with `_method`. The code is create-only, so an edit never sends it.
    const confirmSave = () => {
        const done = { preserveScroll: true, forceFormData: true, onSuccess: () => { closeConfirm(); dialog.current?.close(); form.reset(); setImageKey((key) => key + 1); }, onError: () => closeConfirm() };
        form.transform((data) => { if (!editing) return data; const { code: _code, ...rest } = data; return { ...rest, _method: 'patch' }; });
        form.post(editing ? `/admin/gift-catalog/${editing}` : '/admin/gift-catalog', done);
    };
    const openRemove = (item: CatalogGift) => { setRemoving(item); removeForm.reset(); removeForm.clearErrors(); removeDialog.current?.showModal(); };
    const confirmRemove = () => {
        if (!removing) return;
        removeForm.delete(`/admin/gift-catalog/${removing.id}`, { preserveScroll: true, onSuccess: () => { closeConfirm(); removeDialog.current?.close(); setRemoving(null); }, onError: () => closeConfirm() });
    };

    const reorder = (giftId: number, targetId: number, placement: 'before' | 'after') => {
        if (giftId === targetId || reordering) return;
        setReordering(true);
        setOrderError('');
        setDraggedId(null);
        setDragOverId(null);
        router.patch('/admin/gift-catalog/order', { gift_id: giftId, target_id: targetId, placement }, {
            preserveScroll: true,
            onError: (errors) => setOrderError(errors.gift_id ?? errors.target_id ?? 'Could not update the gift order. Refresh and try again.'),
            onFinish: () => setReordering(false),
        });
    };
    const handleDrop = (event: DragEvent<HTMLTableRowElement>, targetId: number) => {
        event.preventDefault();
        if (draggedId === null || draggedId === targetId) return;
        const bounds = event.currentTarget.getBoundingClientRect();
        reorder(draggedId, targetId, event.clientY < bounds.top + bounds.height / 2 ? 'before' : 'after');
    };

    const editingGift = editing === null ? undefined : gifts.find((item) => item.id === editing);
    const currentImageUrl = editingGift?.imageUrl ?? null;
    const previewImageUrl = newImageUrl ?? (form.data.remove_image ? null : currentImageUrl);
    const giftReason = form.data.reason.trim();
    const giftLabel = editingGift?.name ?? form.data.name.trim();

    return <AdminLayout><Head title="Gift management" /><div className="space-y-6">
        <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end"><div><p className="text-sm font-medium text-[#705caa]">Finance configuration</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Gift management</h1><p className="mt-2 text-sm text-slate-500">The gifts members can send during a call, priced in coins. Edits apply to future gifts; gifts already sent keep their name and price.</p></div>{can.manage && <button type="button" onClick={openCreate} className="inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white hover:bg-[#5438e5]"><Plus className="size-4" />New gift</button>}</div>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel">
            {can.manage && <p className="px-4 pt-3 text-xs text-slate-500">Drag a gift handle to reorder, or use the arrow controls. Changes save automatically and set the order members see.</p>}
            {orderError && <p role="alert" className="mx-4 mt-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{orderError}</p>}
            <div role="region" aria-label="Gift catalog table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[820px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">Gift</th><th className="px-4 py-3">Coin price</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Times used</th><th className="px-4 py-3">Listing position</th>{can.manage && <th className="px-5 py-3 text-right">Actions</th>}</tr></thead><tbody className="divide-y divide-slate-100">{gifts.map((item, index) => <tr key={item.id} onDragOver={(event) => { if (!can.manage) return; event.preventDefault(); setDragOverId(item.id); }} onDragLeave={() => setDragOverId(null)} onDrop={(event) => can.manage && handleDrop(event, item.id)} className={`transition-colors hover:bg-violet-50/35 ${dragOverId === item.id && draggedId !== item.id ? 'bg-violet-50 ring-1 ring-inset ring-violet-300' : ''} ${draggedId === item.id ? 'opacity-45' : ''}`}>
                <td className="px-5 py-4"><div className="flex items-center gap-3">{item.imageUrl ? <img src={item.imageUrl} alt="" loading="lazy" className="size-10 shrink-0 rounded-lg border border-[#e9e5f5] bg-white object-contain" /> : <span aria-hidden="true" className="grid size-10 shrink-0 place-items-center rounded-lg bg-violet-50 text-violet-400"><Gift className="size-4" /></span>}<div className="min-w-0"><p className="text-sm font-semibold text-slate-800">{item.name}</p><p className="mt-1 text-[11px] text-slate-400">{item.code}</p></div></div></td>
                <td className="px-4 py-4 text-sm font-semibold text-slate-700">{count(item.coinPrice)} coins</td>
                <td className="px-4 py-4"><span className={`inline-flex rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${item.isActive ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-600'}`}>{item.isActive ? 'Active' : 'Inactive'}</span></td>
                <td className="px-4 py-4 text-sm tabular-nums text-slate-600">{count(item.timesUsed)}</td>
                <td className="px-4 py-4"><div className="flex items-center gap-1">{can.manage && <><button type="button" draggable={!reordering} onDragStart={(event) => { event.dataTransfer.effectAllowed = 'move'; setDraggedId(item.id); }} onDragEnd={() => { setDraggedId(null); setDragOverId(null); }} aria-label={`Drag to reorder ${item.name}`} title="Drag to reorder" className="grid size-8 shrink-0 cursor-grab place-items-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-violet-700 active:cursor-grabbing"><GripVertical aria-hidden="true" className="size-4" /></button><button type="button" disabled={!gifts[index - 1]} onClick={() => gifts[index - 1] && reorder(item.id, gifts[index - 1].id, 'before')} aria-label={`Move ${item.name} up`} title="Move up" className="admin-table-action disabled:cursor-not-allowed disabled:opacity-30"><ArrowUp aria-hidden="true" className="size-4" /></button><button type="button" disabled={!gifts[index + 1]} onClick={() => gifts[index + 1] && reorder(item.id, gifts[index + 1].id, 'after')} aria-label={`Move ${item.name} down`} title="Move down" className="admin-table-action disabled:cursor-not-allowed disabled:opacity-30"><ArrowDown aria-hidden="true" className="size-4" /></button></>}<span className="ml-1 text-sm font-medium tabular-nums text-slate-600">{index + 1}</span></div></td>
                {can.manage && <td className="px-5 py-4 text-right"><div className="inline-flex items-center gap-1"><button type="button" onClick={() => openEdit(item)} aria-label={`Edit ${item.name}`} title="Edit gift" className="admin-table-action"><Pencil aria-hidden="true" className="size-4" /></button><button type="button" onClick={() => openRemove(item)} aria-label={`Remove ${item.name}`} title="Remove gift" className="admin-table-action"><Trash2 aria-hidden="true" className="size-4" /></button></div></td>}
            </tr>)}{!gifts.length && <tr><td colSpan={can.manage ? 6 : 5} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Gift className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No gifts yet</p><p className="mt-1 text-xs text-slate-400">With an empty catalog nobody can send or ask for a gift during a call.</p></td></tr>}</tbody></table></div>
        </section>
        <p className="rounded-xl border border-violet-100 bg-violet-50/60 px-4 py-3 text-xs leading-5 text-violet-900/70">A gift that has been sent or asked for stays in call history: removing it deactivates it instead. The gifts-per-call limit is on the Gift Transactions page.</p>
    </div>

    <dialog ref={dialog} aria-labelledby="gift-dialog-title" onCancel={keepOpenWhileConfirming} onClose={() => form.clearErrors()} className="admin-dialog admin-dialog--wide"><form noValidate onSubmit={save} className="admin-dialog__content"><div className="flex items-start justify-between"><div><p className="text-xs font-bold uppercase tracking-wider text-violet-700">Gift configuration</p><h2 id="gift-dialog-title" className="mt-1 text-xl font-semibold text-[#24134b]">{editing ? 'Edit gift' : 'Create gift'}</h2></div><button type="button" aria-label="Close" onClick={() => dialog.current?.close()} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X className="size-4" /></button></div>
        <div className="mt-5 grid gap-4 sm:grid-cols-2">
            <label className="grid gap-1.5 text-xs font-semibold text-slate-600">Name<input maxLength={80} aria-invalid={Boolean(form.errors.name)} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} className={inputClass} />{form.errors.name && <small className="text-rose-700">{form.errors.name}</small>}</label>
            <label className="grid gap-1.5 text-xs font-semibold text-slate-600">Code{editing ? ' (cannot be changed)' : ''}<input maxLength={80} disabled={editing !== null} aria-invalid={Boolean(form.errors.code)} value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} placeholder="rose" className={`${inputClass} disabled:bg-slate-50 disabled:text-slate-500`} />{!editing && <small className="font-normal text-slate-400">Lowercase letters, digits and dashes.</small>}{form.errors.code && <small className="text-rose-700">{form.errors.code}</small>}</label>
            <label className="grid gap-1.5 text-xs font-semibold text-slate-600">Coin price<input type="number" min={1} max={100000} step={1} aria-invalid={Boolean(form.errors.coin_price)} value={form.data.coin_price} onChange={(event) => form.setData('coin_price', Number(event.target.value))} className={inputClass} /><small className="font-normal text-slate-400">Whole coins, 1 to 100,000.</small>{form.errors.coin_price && <small className="text-rose-700">{form.errors.coin_price}</small>}</label>
            <label className="flex items-center gap-2 self-end pb-2 text-sm text-slate-700"><input type="checkbox" checked={form.data.is_active} onChange={(event) => form.setData('is_active', event.target.checked)} className="size-4 accent-violet-600" />Active (members can pick it)</label>
        </div>
        <div className="mt-4 grid gap-2 text-xs font-semibold text-slate-600"><label htmlFor="gift-image">Gift image (optional)</label><div className="flex flex-wrap items-center gap-3">{previewImageUrl ? <img src={previewImageUrl} alt="Gift image preview" className="size-16 rounded-xl border border-[#e9e5f5] bg-white object-contain" /> : <span aria-hidden="true" className="grid size-16 place-items-center rounded-xl bg-violet-50 text-violet-400"><Gift className="size-5" /></span>}<input key={imageKey} id="gift-image" type="file" accept="image/png,image/jpeg,image/webp" aria-invalid={Boolean(form.errors.image || imageNote)} aria-describedby="gift-image-hint" onChange={(event) => chooseImage(event.target.files?.[0] ?? null)} className="max-w-full text-sm font-normal file:mr-3 file:h-9 file:rounded-lg file:border-0 file:bg-violet-50 file:px-3 file:text-sm file:font-semibold file:text-violet-700" /></div><small id="gift-image-hint" className="font-normal text-slate-400">PNG, JPG or WebP, up to 1 MB, 64 to 2048 px per side. Without one the apps draw a built-in gift icon.</small>{(imageNote || form.errors.image) && <small role="alert" className="text-rose-700">{imageNote || form.errors.image}</small>}{currentImageUrl && !form.data.image && <label className="flex items-center gap-2 text-sm font-normal text-slate-700"><input type="checkbox" checked={form.data.remove_image} onChange={(event) => form.setData('remove_image', event.target.checked)} className="size-4 accent-violet-600" />Remove image</label>}</div>
        <label className="mt-4 grid gap-1.5 text-xs font-semibold text-slate-600">Change reason <span className="font-normal text-rose-600">Required · up to 1000 characters</span><textarea maxLength={1000} rows={3} aria-invalid={Boolean(form.errors.reason)} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} className="resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal" placeholder="Explain why this gift is being created or changed." />{form.errors.reason && <small className="text-rose-700">{form.errors.reason}</small>}</label>
        <div className="admin-dialog__actions mt-5 border-t border-slate-100 pt-4"><button type="button" onClick={() => dialog.current?.close()} className="h-10 rounded-lg border border-slate-200 px-4 text-sm font-semibold text-slate-600">Cancel</button><button disabled={form.processing} className="h-10 rounded-lg bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:opacity-60">{form.processing ? 'Saving…' : 'Save gift'}</button></div>
    </form>
    {confirming === 'save' && <AdminConfirmDialog title={editing === null ? `Create gift “${giftLabel}”?` : `Update gift “${giftLabel}”?`} description={`${count(form.data.coin_price)} coins. ${form.data.is_active ? 'Members can pick it' : 'Hidden from members'}.${form.data.image ? ' A new image replaces the current one.' : form.data.remove_image ? ' The image is removed.' : ''}${giftReason ? ` Reason: “${giftReason}”` : ''}`} confirmLabel={editing === null ? 'Create gift' : 'Update gift'} tone="primary" processing={form.processing} onConfirm={confirmSave} onCancel={closeConfirm} />}
    </dialog>

    <dialog ref={removeDialog} aria-labelledby="gift-remove-title" onCancel={keepOpenWhileConfirming} onClose={() => removeForm.clearErrors()} className="admin-dialog"><form noValidate onSubmit={(event) => { event.preventDefault(); openConfirm('remove'); }} className="admin-dialog__content"><div className="flex items-start justify-between"><div><p className="text-xs font-bold uppercase tracking-wider text-rose-700">Remove gift</p><h2 id="gift-remove-title" className="mt-1 text-xl font-semibold text-[#24134b]">{removing?.name}</h2></div><button type="button" aria-label="Close" onClick={() => removeDialog.current?.close()} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X className="size-4" /></button></div>
        <p className="mt-3 text-sm text-slate-600">{removing?.inHistory ? 'This gift is in call history, so it will be deactivated and kept.' : 'This gift has never been sent or asked for, so it will be deleted with its image.'}</p>
        <label className="mt-4 grid gap-1.5 text-xs font-semibold text-slate-600">Reason <span className="font-normal text-rose-600">Required · up to 1000 characters</span><textarea maxLength={1000} rows={3} aria-invalid={Boolean(removeForm.errors.reason)} value={removeForm.data.reason} onChange={(event) => removeForm.setData('reason', event.target.value)} className="resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal" />{removeForm.errors.reason && <small className="text-rose-700">{removeForm.errors.reason}</small>}</label>
        <div className="admin-dialog__actions mt-5 border-t border-slate-100 pt-4"><button type="button" onClick={() => removeDialog.current?.close()} className="h-10 rounded-lg border border-slate-200 px-4 text-sm font-semibold text-slate-600">Cancel</button><button disabled={removeForm.processing} className="h-10 rounded-lg bg-rose-600 px-4 text-sm font-semibold text-white disabled:opacity-60">Remove gift</button></div>
    </form>
    {confirming === 'remove' && <AdminConfirmDialog title={`Remove gift “${removing?.name ?? ''}”?`} description={removing?.inHistory ? 'It stays in call history and is deactivated, so members can no longer pick it.' : 'It is deleted for good.'} confirmLabel="Remove gift" tone="danger" processing={removeForm.processing} onConfirm={confirmRemove} onCancel={closeConfirm} />}
    </dialog>
    </AdminLayout>;
}
