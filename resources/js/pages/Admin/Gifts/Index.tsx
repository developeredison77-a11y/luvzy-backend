import AdminLayout from '@/components/admin/AdminLayout';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import type { SharedPageProps } from '@/types/admin';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Download, Gift, Save, X } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';

type Person = { id: number; name: string } | null;
type GiftRow = {
    id: number; createdAt: string | null; sender: Person; recipient: Person; callId: number | null;
    coins: number; hostPaise: number; grossPaise: number; platformPaise: number; fromRequest: boolean; requestId: number | null;
};
type CapChange = { by: string | null; at: string | null; reason: string | null };
type CapHistory = CapChange & { id: number; key: 'per_sender' | 'per_pair' | 'manual_max'; value: number };
type Props = {
    gifts: { data: GiftRow[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number; per_page?: number };
    filters: Record<string, string>;
    summary: { count: number; coins: number; hostPaise: number; grossPaise: number; platformPaise: number };
    caps: { min: number; manualMax: number; manualMaxCeiling: number; perSender: number; perPair: number; defaults: { manualMax: number; perSender: number; perPair: number }; lastChange: CapChange | null; history: CapHistory[] };
    can: { export: boolean; manageCaps: boolean };
};

const number = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const amount = (paise: number) => new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' }).format(paise / 100);
const istFormatter = new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Kolkata' });
const ist = (value: string | null) => value ? `${istFormatter.format(new Date(value))} IST` : '—';
const inputClass = 'h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300';
const labelClass = 'grid gap-1.5 text-[11px] font-semibold text-slate-500';
const cardClass = 'rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm';

export default function GiftsIndex({ gifts, filters, summary, caps, can }: Props) {
    const permissions = usePage<SharedPageProps>().props.auth.admin?.permissions ?? [];
    const canViewUser = permissions.includes('users.view');
    const canViewCall = permissions.includes('calls.view');
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const [sender, setSender] = useState(filters.sender ?? '');
    const [recipient, setRecipient] = useState(filters.recipient ?? '');
    const [minCoins, setMinCoins] = useState(filters.min_coins ?? '');
    const [source, setSource] = useState(filters.source ?? '');
    const [perPage, setPerPage] = useState(filters.per_page ?? '10');
    const exportDialog = useRef<HTMLDialogElement>(null);
    const [exportReason, setExportReason] = useState('');
    const [exportReasonError, setExportReasonError] = useState('');
    const form = useForm({ manual_max_coins: String(caps.manualMax), per_sender_coins: String(caps.perSender), per_pair_coins: String(caps.perPair), reason: '' });
    const [hint, setHint] = useState('');

    const apply = (event?: FormEvent) => {
        event?.preventDefault();
        const params = { from, to, sender: sender.trim(), recipient: recipient.trim(), min_coins: minCoins.trim(), source, per_page: perPage };
        router.get('/admin/gifts', Object.fromEntries(Object.entries(params).filter(([, value]) => value !== '')), { preserveState: true, preserveScroll: true, replace: true });
    };
    const clear = () => router.get('/admin/gifts', {}, { replace: true });
    const submitExport = (event: FormEvent<HTMLFormElement>) => {
        if (exportReason.trim().length === 0) {
            event.preventDefault();
            setExportReasonError('Enter a reason.');
            return;
        }
        setExportReasonError('');
        exportDialog.current?.close();
    };
    const saveCaps = (event: FormEvent) => {
        event.preventDefault();
        const perSender = Number(form.data.per_sender_coins);
        const perPair = Number(form.data.per_pair_coins);
        if (!Number.isInteger(perSender) || !Number.isInteger(perPair) || perSender < caps.min || perPair < caps.min) { setHint(`Each cap must be a whole number of at least ${caps.min} coins.`); return; }
        const manualMax = Number(form.data.manual_max_coins);
        if (!Number.isInteger(manualMax) || manualMax < caps.min || manualMax > caps.manualMaxCeiling) { setHint(`The maximum gift must be a whole number from ${caps.min} to ${number(caps.manualMaxCeiling)} coins.`); return; }
        if (perPair > perSender) { setHint('The per pair cap cannot be higher than the per boy cap.'); return; }
        if (form.data.reason.trim().length === 0) { setHint('Enter a reason.'); return; }
        setHint('');
        form.patch('/admin/gifts/settings', { preserveScroll: true, onSuccess: () => form.reset('reason') });
    };
    const personLink = (person: Person) => !person ? <span className="text-slate-400">Deleted account</span> : canViewUser ? <Link href={`/admin/users/${person.id}`} className="font-semibold text-violet-700 underline-offset-4 hover:underline">{person.name}</Link> : <span>{person.name}</span>;
    const readOnlyCaps = [['Maximum gift', caps.manualMax, caps.defaults.manualMax], ['Per boy per day', caps.perSender, caps.defaults.perSender], ['Per pair per day', caps.perPair, caps.defaults.perPair]] as const;
    const exportFields = Object.entries({ from, to, sender: sender.trim(), recipient: recipient.trim(), min_coins: minCoins.trim(), source }).filter(([, value]) => value);
    const changeText = (change: CapChange) => `${change.by ?? 'Unknown'} on ${ist(change.at)}${change.reason ? `: ${change.reason}` : ''}`;
    const fieldError = (message?: string) => message ? <span role="alert" className="text-xs font-normal text-rose-700">{message}</span> : null;

    return <AdminLayout><Head title="Gifts" /><div className="space-y-6">
        <div className="flex flex-wrap items-start justify-between gap-3"><div><p className="text-sm font-medium text-[#705caa]">Finance operations</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Gifts</h1><p className="mt-2 text-sm text-slate-500">Coin gifts sent during calls, with host earnings and platform share. Daily caps reset at midnight IST.</p></div>
            {can.export && <button type="button" onClick={() => exportDialog.current?.showModal()} className="inline-flex h-10 items-center justify-center gap-2 rounded-xl border border-violet-200 bg-white px-4 text-[13px] font-semibold text-violet-800 hover:bg-violet-50"><Download aria-hidden="true" className="size-4 shrink-0" />Export CSV</button>}</div>
        <section aria-label="Gift summary" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
            <article className={cardClass}><p className="text-xs font-medium text-slate-500">Gifts</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{number(summary.count)}</p><p className="mt-1 text-xs text-slate-400">Matching the filters</p></article>
            <article className={cardClass}><p className="text-xs font-medium text-slate-500">Coins</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{number(summary.coins)}</p><p className="mt-1 text-xs text-slate-400">Debited from senders</p></article>
            <article className={cardClass}><p className="text-xs font-medium text-slate-500">Host earnings</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{amount(summary.hostPaise)}</p><p className="mt-1 text-xs text-slate-400">Credited to hosts</p></article>
            <article className={cardClass}><p className="text-xs font-medium text-slate-500">Platform share</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{amount(summary.platformPaise)}</p><p className="mt-1 text-xs text-slate-400">Gross minus host earnings</p></article>
            <article className={cardClass}><p className="text-xs font-medium text-slate-500">Gross value</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{amount(summary.grossPaise)}</p><p className="mt-1 text-xs text-slate-400">Coins at their call value</p></article>
        </section>
        <section aria-labelledby="gift-caps-title" className={cardClass}>
            <h2 id="gift-caps-title" className="text-lg font-semibold text-[#24134b]">Gift limits</h2>
            <p className="mt-1 text-sm text-slate-500">The largest custom gift or gift request, and the most coins a boy can gift in one IST day, in total and to a single host. Changes apply to the next gift.</p>
            {can.manageCaps ? <form noValidate onSubmit={saveCaps} className="mt-4 grid gap-4 md:grid-cols-2">
                <label className={`${labelClass} md:col-span-2`}>Maximum gift (send and request)<input type="number" inputMode="numeric" min={caps.min} max={caps.manualMaxCeiling} step={1} value={form.data.manual_max_coins} onChange={(event) => form.setData('manual_max_coins', event.target.value)} aria-invalid={Boolean(form.errors.manual_max_coins)} className={inputClass} /><span className="text-xs font-normal text-slate-500">Default {number(caps.defaults.manualMax)}. Between {caps.min} and {number(caps.manualMaxCeiling)}. Any gift or request above it is refused, and quick-pick packages above it are hidden.</span>{fieldError(form.errors.manual_max_coins)}</label>
                <label className={labelClass}>Per boy (coins per day)<input type="number" inputMode="numeric" min={caps.min} step={1} value={form.data.per_sender_coins} onChange={(event) => form.setData('per_sender_coins', event.target.value)} aria-invalid={Boolean(form.errors.per_sender_coins)} className={inputClass} /><span className="text-xs font-normal text-slate-500">Default {number(caps.defaults.perSender)}. Minimum {caps.min}.</span>{fieldError(form.errors.per_sender_coins)}</label>
                <label className={labelClass}>Per pair (coins per day)<input type="number" inputMode="numeric" min={caps.min} step={1} value={form.data.per_pair_coins} onChange={(event) => form.setData('per_pair_coins', event.target.value)} aria-invalid={Boolean(form.errors.per_pair_coins)} className={inputClass} /><span className="text-xs font-normal text-slate-500">Default {number(caps.defaults.perPair)}. Minimum {caps.min}, and not above the per boy cap.</span>{fieldError(form.errors.per_pair_coins)}</label>
                <label className={`${labelClass} md:col-span-2`}>Reason for change<textarea value={form.data.reason} maxLength={1000} onChange={(event) => form.setData('reason', event.target.value)} aria-invalid={Boolean(form.errors.reason)} placeholder="Why are the caps changing" className="min-h-20 rounded-xl border border-[#e9e5f5] p-3 text-[13px] font-normal text-[#3b3156] focus-visible:outline-violet-300" /><span className="text-xs font-normal text-slate-500">Required for the audit record.</span>{fieldError(form.errors.reason)}</label>
                {hint && <p role="alert" className="text-xs text-rose-700 md:col-span-2">{hint}</p>}
                <div className="md:col-span-2"><button type="submit" disabled={form.processing} className="inline-flex h-10 items-center gap-2 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:opacity-60"><Save aria-hidden="true" className="size-4" />{form.processing ? 'Saving…' : 'Save caps'}</button></div>
            </form> : <dl className="mt-4 grid gap-3 sm:grid-cols-2">{readOnlyCaps.map(([label, value, fallback]) => <div key={label} className="rounded-xl bg-slate-50 p-3"><dt className="text-xs font-medium text-slate-500">{label}</dt><dd className="mt-1 text-xl font-semibold text-[#24134b]">{number(value)} coins</dd><dd className="text-xs text-slate-400">Default {number(fallback)}</dd></div>)}</dl>}
            <p className="mt-4 text-xs text-slate-500">{caps.lastChange ? `Last changed by ${changeText(caps.lastChange)}` : 'Never changed. Defaults apply.'}</p>
            {caps.history.length > 0 && <details className="mt-3"><summary className="cursor-pointer text-xs font-semibold text-violet-700">Change history ({caps.history.length})</summary><ul className="mt-2 space-y-1.5 text-xs text-slate-600">{caps.history.map((item) => <li key={item.id}><span className="font-semibold">{item.key === 'per_sender' ? 'Per boy' : item.key === 'manual_max' ? 'Maximum gift' : 'Per pair'} set to {number(item.value)}</span> by {changeText(item)}</li>)}</ul></details>}
        </section>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel"><form noValidate onSubmit={apply} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4">
            <label className={labelClass}>From (IST)<AdminDatePicker ariaLabel="From date, IST" value={from} max={to || undefined} onChange={setFrom} /></label>
            <label className={labelClass}>To (IST)<AdminDatePicker ariaLabel="To date, IST" value={to} min={from || undefined} onChange={setTo} /></label>
            <label className={labelClass}><span>Sender</span><input type="search" value={sender} maxLength={100} onChange={(event) => setSender(event.target.value)} placeholder="Name or id" className={inputClass} /></label>
            <label className={labelClass}><span>Recipient</span><input type="search" value={recipient} maxLength={100} onChange={(event) => setRecipient(event.target.value)} placeholder="Name or id" className={inputClass} /></label>
            <label className={labelClass}><span>Min coins</span><input type="number" inputMode="numeric" min={0} value={minCoins} onChange={(event) => setMinCoins(event.target.value)} className={`${inputClass} w-28`} /></label>
            <label className={labelClass}>Source<select value={source} onChange={(event) => setSource(event.target.value)} className={`${inputClass} min-w-36`}><option value="">All</option><option value="direct">Direct</option><option value="request">From request</option></select></label>
            <label className={labelClass}>Per page<select value={perPage} onChange={(event) => setPerPage(event.target.value)} className={`${inputClass} min-w-24`}>{['10', '25', '50', '100'].map((size) => <option key={size} value={size}>{size}</option>)}</select></label>
            <div className="admin-table-toolbar-actions"><button className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white">Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600">Clear</button></div></form>
            <div role="region" aria-label="Gifts table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[900px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th scope="col" className="px-5 py-3">Time (IST)</th><th scope="col" className="px-4 py-3">Sender</th><th scope="col" className="px-4 py-3">Recipient</th><th scope="col" className="px-4 py-3">Call</th><th scope="col" className="px-4 py-3 text-right">Coins</th><th scope="col" className="px-4 py-3 text-right">Host ₹</th><th scope="col" className="px-4 py-3 text-right">Platform ₹</th><th scope="col" className="px-5 py-3">Source</th></tr></thead>
                <tbody className="divide-y divide-slate-100">{gifts.data.map((row) => <tr key={row.id} className="hover:bg-violet-50/35"><td className="px-5 py-4 text-xs text-slate-500">{ist(row.createdAt)}</td><td className="px-4 py-4 text-sm text-slate-600">{personLink(row.sender)}</td><td className="px-4 py-4 text-sm text-slate-600">{personLink(row.recipient)}</td><td className="px-4 py-4 text-sm text-slate-600">{row.callId === null ? '—' : canViewCall ? <Link href={`/admin/calls/${row.callId}`} className="font-semibold text-violet-700 underline-offset-4 hover:underline">#{row.callId}</Link> : `#${row.callId}`}</td><td className="px-4 py-4 text-right text-sm font-semibold text-slate-700">{number(row.coins)}</td><td className="px-4 py-4 text-right text-sm text-slate-600">{amount(row.hostPaise)}</td><td className="px-4 py-4 text-right text-sm text-slate-600">{amount(row.platformPaise)}</td><td className="px-5 py-4 text-sm text-slate-600">{row.fromRequest ? `Request${row.requestId ? ` #${row.requestId}` : ''}` : 'Direct'}</td></tr>)}
                {!gifts.data.length && <tr><td colSpan={8} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><Gift aria-hidden="true" className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No gifts found</p><p className="mt-1 text-xs text-slate-400">Gifts appear when members send coins during calls.</p></td></tr>}</tbody></table></div>
            <AdminTablePagination pagination={gifts} />
        </section>
        {can.export && <dialog ref={exportDialog} aria-labelledby="gift-export-title" className="admin-dialog admin-dialog--medium" onClick={(event) => { if (event.target === event.currentTarget) exportDialog.current?.close(); }}>
            <div className="admin-dialog__content"><div className="flex items-start justify-between gap-4"><div className="min-w-0"><h2 id="gift-export-title" className="text-lg font-semibold text-[#24134b]">Export gifts</h2><p className="mt-1 text-sm text-slate-500">Exports at most 10,000 gifts matching the current filters. If there are more, narrow the filters (for example a shorter date range) and try again. This access is recorded.</p></div><button type="button" aria-label="Close export dialog" onClick={() => exportDialog.current?.close()} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X aria-hidden="true" className="size-4" /></button></div>
                <form noValidate method="post" action="/admin/gifts/export" target="_blank" onSubmit={submitExport} className="mt-5 space-y-4"><input type="hidden" name="_token" value={document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''} />{exportFields.map(([key, value]) => <input key={key} type="hidden" name={key} value={value} />)}
                    <label className="grid gap-1.5 text-sm font-medium text-slate-700">Reason for export <span className="text-xs font-normal text-slate-500">Required for the audit record; do not include sensitive member information.</span><textarea name="reason" aria-invalid={Boolean(exportReasonError)} maxLength={1000} value={exportReason} onChange={(event) => { setExportReason(event.target.value); setExportReasonError(''); }} className="min-h-24 rounded-xl border border-slate-200 p-3 text-sm font-normal outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" placeholder="Describe the operational purpose" />{exportReasonError && <p role="alert" className="text-xs text-rose-700">{exportReasonError}</p>}</label>
                    <div className="admin-dialog__actions"><button type="button" onClick={() => exportDialog.current?.close()} className="h-10 rounded-xl px-4 text-sm font-semibold text-slate-600 hover:bg-slate-50">Cancel</button><button type="submit" className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white">Download CSV</button></div></form></div>
        </dialog>}
    </div></AdminLayout>;
}
