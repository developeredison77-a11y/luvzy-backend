import { useEffect, useId, useRef, type ReactNode } from 'react';

type AdminConfirmDialogProps = {
    title: string;
    description: ReactNode;
    confirmLabel: string;
    /** `danger` for removals and deletions, `primary` for approvals and restoring visibility. */
    tone?: 'danger' | 'warning' | 'primary';
    processing?: boolean;
    error?: string;
    onConfirm: () => void;
    onCancel: () => void;
};

const toneClasses = {
    danger: 'bg-rose-600 hover:bg-rose-700',
    warning: 'bg-amber-600 hover:bg-amber-700',
    primary: 'bg-violet-700 hover:bg-violet-800',
} as const;

/** Asks an administrator to confirm an action before it is sent. Same look as AdminReasonDialog. */
export default function AdminConfirmDialog({ title, description, confirmLabel, tone = 'danger', processing = false, error, onConfirm, onCancel }: AdminConfirmDialogProps) {
    const id = useId();
    const dialog = useRef<HTMLDivElement>(null);
    const cancelButton = useRef<HTMLButtonElement>(null);
    const latest = useRef({ onCancel, processing });
    latest.current = { onCancel, processing };

    useEffect(() => {
        // Focus starts on Cancel so a stray Enter never confirms a destructive action, and returns to the opener on close.
        const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        cancelButton.current?.focus();
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                // Escape belongs to this dialog only: without preventDefault the browser would also close a native
                // <dialog> underneath (e.g. the reason form that Cancel just reopened), losing what was typed.
                event.preventDefault();
                event.stopPropagation();
                if (!latest.current.processing) latest.current.onCancel();
                return;
            }
            if (event.key !== 'Tab' || !dialog.current) return;
            // Keep keyboard focus inside the dialog.
            const items = [...dialog.current.querySelectorAll<HTMLButtonElement>('button:not([disabled])')];
            if (!items.length) { event.preventDefault(); return; }
            const first = items[0], last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
            else if (!dialog.current.contains(document.activeElement)) { event.preventDefault(); first.focus(); }
        };
        window.addEventListener('keydown', onKey, true);
        return () => { window.removeEventListener('keydown', onKey, true); opener?.focus(); };
    }, []);

    return <div className="fixed inset-0 z-50 grid place-items-center bg-[#24134b]/40 p-4" onMouseDown={(event) => { if (event.target === event.currentTarget && !processing) onCancel(); }}>
        <div ref={dialog} role="alertdialog" aria-modal="true" aria-labelledby={`${id}-title`} aria-describedby={`${id}-description`} className="w-full max-w-md space-y-4 rounded-2xl border border-[#e9e5f5] bg-white p-6 shadow-xl shadow-violet-950/10">
            <div><h2 id={`${id}-title`} className="text-lg font-semibold text-[#24134b]">{title}</h2><div id={`${id}-description`} className="mt-1 text-sm text-slate-500">{description}</div></div>
            {error && <p role="alert" className="text-xs text-rose-700">{error}</p>}
            <div className="flex justify-end gap-2"><button ref={cancelButton} type="button" onClick={onCancel} disabled={processing} className="h-10 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-600 disabled:opacity-50">Cancel</button><button type="button" onClick={onConfirm} disabled={processing} className={`h-10 rounded-xl px-4 text-sm font-semibold text-white disabled:opacity-50 ${toneClasses[tone]}`}>{processing ? 'Working…' : confirmLabel}</button></div>
        </div>
    </div>;
}
