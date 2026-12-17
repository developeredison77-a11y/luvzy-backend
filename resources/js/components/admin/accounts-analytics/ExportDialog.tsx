import type { ExportDataset, Period, TabKey } from '@/types/accounts-analytics';
import { X } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { csrfToken } from './format';
import { inputClass, labelClass, primaryButton } from './shared';

type Props = { open: boolean; onClose: () => void; datasets: ExportDataset[]; tab: TabKey; period: Period };

export default function ExportDialog({ open, onClose, datasets, tab, period }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const scoped = datasets.filter((dataset) => tab === 'overview' || dataset.provider === tab);
    const choices = scoped.length ? scoped : datasets;
    const [dataset, setDataset] = useState(choices[0]?.key ?? '');
    const [reason, setReason] = useState('');
    const [error, setError] = useState('');

    useEffect(() => {
        if (!open) { if (dialog.current?.open) dialog.current.close(); return; }
        setDataset(choices.some((choice) => choice.key === dataset) ? dataset : choices[0]?.key ?? '');
        setReason('');
        setError('');
        if (dialog.current && !dialog.current.open) dialog.current.showModal();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const submit = (event: FormEvent<HTMLFormElement>) => {
        if (reason.trim() === '' || dataset === '') { event.preventDefault(); setError(dataset === '' ? 'Choose a dataset.' : 'Enter a reason.'); return; }
        setError('');
        onClose();
    };

    return <dialog ref={dialog} aria-labelledby="aa-export-title" onClose={onClose} onClick={(event) => { if (event.target === event.currentTarget) onClose(); }} className="admin-dialog admin-dialog--medium">
        <div className="admin-dialog__content">
            <div className="flex items-start justify-between gap-4"><div className="min-w-0"><h2 id="aa-export-title" className="text-lg font-semibold text-[#24134b]">Export CSV</h2><p className="mt-1 text-sm text-slate-500">Exports the selected dataset for {period.from} to {period.to} (IST). Phone numbers are limited to the last 4 digits. At most 10,000 rows; narrow the dates if there are more. This access is recorded.</p></div><button type="button" aria-label="Close export dialog" onClick={onClose} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100"><X aria-hidden="true" className="size-4" /></button></div>
            <form noValidate method="post" action="/admin/accounts-analytics/export" target="_blank" onSubmit={submit} className="mt-5 space-y-4">
                <input type="hidden" name="_token" value={csrfToken()} />
                <input type="hidden" name="preset" value={period.preset} />
                {period.preset === 'custom' && <><input type="hidden" name="from" value={period.from} /><input type="hidden" name="to" value={period.to} /></>}
                <label className={labelClass}>Dataset<select name="dataset" value={dataset} onChange={(event) => setDataset(event.target.value)} className={inputClass}>{choices.map((choice) => <option key={choice.key} value={choice.key}>{choice.label}</option>)}</select></label>
                <label className="grid gap-1.5 text-sm font-medium text-slate-700">Reason for export <span className="text-xs font-normal text-slate-500">Required for the audit record; do not include sensitive member information.</span><textarea name="reason" aria-invalid={Boolean(error)} maxLength={1000} value={reason} onChange={(event) => { setReason(event.target.value); setError(''); }} className="min-h-24 rounded-xl border border-slate-200 p-3 text-sm font-normal outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" placeholder="Describe the operational purpose" />{error && <p role="alert" className="text-xs text-rose-700">{error}</p>}</label>
                <div className="admin-dialog__actions"><button type="button" onClick={onClose} className="h-10 rounded-xl px-4 text-sm font-semibold text-slate-600 hover:bg-slate-50">Cancel</button><button type="submit" className={primaryButton}>Download CSV</button></div>
            </form>
        </div>
    </dialog>;
}
