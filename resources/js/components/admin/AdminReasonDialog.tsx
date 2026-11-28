import { useEffect, useId, useRef, useState, type FormEvent } from 'react';

type AdminReasonDialogProps = {
    title: string;
    description: string;
    confirmLabel: string;
    minLength?: number;
    processing?: boolean;
    error?: string;
    onConfirm: (reason: string) => void;
    onCancel: () => void;
};

/** Modal that collects a required reason before a destructive admin action. */
export default function AdminReasonDialog({ title, description, confirmLabel, minLength = 10, processing = false, error, onConfirm, onCancel }: AdminReasonDialogProps) {
    const [reason, setReason] = useState('');
    const id = useId();
    const field = useRef<HTMLTextAreaElement>(null);
    const valid = reason.trim().length >= minLength;

    useEffect(() => {
        field.current?.focus();
        const onKey = (event: KeyboardEvent) => { if (event.key === 'Escape' && !processing) onCancel(); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onCancel, processing]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (valid && !processing) onConfirm(reason.trim());
    };

    return <div className="fixed inset-0 z-50 grid place-items-center bg-[#24134b]/40 p-4" onMouseDown={(event) => { if (event.target === event.currentTarget && !processing) onCancel(); }}>
        <form role="dialog" aria-modal="true" aria-labelledby={`${id}-title`} aria-describedby={`${id}-description`} onSubmit={submit} className="w-full max-w-md space-y-4 rounded-2xl border border-[#e9e5f5] bg-white p-6 shadow-xl shadow-violet-950/10">
            <div><h2 id={`${id}-title`} className="text-lg font-semibold text-[#24134b]">{title}</h2><p id={`${id}-description`} className="mt-1 text-sm text-slate-500">{description}</p></div>
            <div><label htmlFor={`${id}-reason`} className="mb-2 block text-xs font-semibold text-slate-600">Reason (required, at least {minLength} characters)</label><textarea ref={field} id={`${id}-reason`} rows={4} minLength={minLength} maxLength={1000} value={reason} onChange={(event) => setReason(event.target.value)} aria-invalid={Boolean(error)} placeholder="Record why this action is being taken." className="w-full resize-y rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" />{error && <p role="alert" className="mt-2 text-xs text-rose-700">{error}</p>}</div>
            <div className="flex justify-end gap-2"><button type="button" onClick={onCancel} disabled={processing} className="h-10 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-600 disabled:opacity-50">Cancel</button><button type="submit" disabled={!valid || processing} className="h-10 rounded-xl bg-rose-600 px-4 text-sm font-semibold text-white hover:bg-rose-700 disabled:opacity-50">{processing ? 'Working…' : confirmLabel}</button></div>
        </form>
    </div>;
}
