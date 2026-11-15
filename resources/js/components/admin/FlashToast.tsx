import { AlertCircle, CheckCircle2, X } from 'lucide-react';
import { useEffect, useState } from 'react';

type FlashToastProps = {
    message?: string | null;
    type: 'success' | 'error';
    trigger?: unknown;
};

export default function FlashToast({ message, type, trigger }: FlashToastProps) {
    const [visible, setVisible] = useState(false);
    const isError = type === 'error';

    useEffect(() => {
        if (!message) {
            setVisible(false);
            return;
        }

        setVisible(true);
        const timeout = window.setTimeout(() => setVisible(false), isError ? 8000 : 5000);

        return () => window.clearTimeout(timeout);
    }, [message, isError, trigger]);

    if (!message || !visible) return null;

    const Icon = isError ? AlertCircle : CheckCircle2;

    return <div className="pointer-events-none fixed inset-x-0 bottom-0 z-[100] flex justify-end px-3 pb-[calc(env(safe-area-inset-bottom)+0.75rem)] sm:inset-x-auto sm:bottom-5 sm:right-5 sm:w-[min(26rem,calc(100vw-2.5rem))] sm:px-0 sm:pb-0">
        <div role={isError ? 'alert' : 'status'} aria-live={isError ? 'assertive' : 'polite'} aria-atomic="true" className="pointer-events-auto flex w-full items-start gap-3 rounded-xl border border-slate-200/90 bg-white p-4 text-slate-700 shadow-[0_16px_48px_-18px_rgba(30,20,55,.32)] ring-1 ring-black/[.03]">
            <span className={`grid size-9 shrink-0 place-items-center rounded-lg ${isError ? 'bg-rose-50 text-rose-600' : 'bg-emerald-50 text-emerald-600'}`}>
                <Icon aria-hidden="true" className="size-[18px]" />
            </span>
            <div className="min-w-0 flex-1 pt-0.5">
                <p className="text-xs font-semibold text-slate-900">{isError ? 'Unable to complete' : 'Success'}</p>
                <p className="mt-1 break-words text-sm leading-5 text-slate-600">{message}</p>
            </div>
            <button type="button" aria-label="Dismiss notification" onClick={() => setVisible(false)} className="-mr-1 -mt-1 grid size-8 shrink-0 cursor-pointer place-items-center rounded-lg text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-violet-500">
                <X aria-hidden="true" className="size-4" />
            </button>
        </div>
    </div>;
}
