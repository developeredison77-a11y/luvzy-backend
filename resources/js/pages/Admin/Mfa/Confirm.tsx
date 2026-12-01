import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import AdminAuthShell, { authButtonClass, authInputClass } from '@/components/admin/AdminAuthShell';

export default function Confirm({ intended }: { intended: string }) {
    const [recovery, setRecovery] = useState(false);
    const form = useForm({ code: '', recovery_code: '', intended });
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.transform((data) => (recovery ? { recovery_code: data.recovery_code, intended: data.intended } : { code: data.code, intended: data.intended }));
        form.post('/admin/mfa/confirm', { onFinish: () => form.reset('code', 'recovery_code') });
    };
    const field = recovery ? 'recovery_code' : 'code';
    const error = form.errors[field];

    return <>
        <Head title="Confirm your identity" />
        <AdminAuthShell eyebrow="Sensitive action" title="Confirm your identity" description={recovery ? 'This action needs a fresh two-factor check. Enter one of your recovery codes. Each code works once.' : 'This action needs a fresh two-factor check. Enter the 6-digit code from your authenticator app.'} footer={<>Changed your mind? <Link href={intended} className="font-semibold text-violet-700 hover:text-violet-900">Go back</Link></>}>
            <form noValidate onSubmit={submit} className="mt-8 space-y-5">
                <div><label htmlFor={field} className="mb-2 block text-sm font-semibold text-slate-700">{recovery ? 'Recovery code' : 'Authentication code'}</label>
                    {recovery
                        ? <input id="recovery_code" autoComplete="off" autoFocus spellCheck={false} maxLength={20} aria-invalid={Boolean(error)} value={form.data.recovery_code} onChange={(event) => form.setData('recovery_code', event.target.value)} className={`${authInputClass} font-mono tracking-widest`} placeholder="xxxxx-xxxxx" />
                        : <input id="code" inputMode="numeric" autoComplete="one-time-code" autoFocus maxLength={7} aria-invalid={Boolean(error)} value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} className={`${authInputClass} text-center font-mono text-lg tracking-[.4em]`} placeholder="000000" />}
                    {error && <p role="alert" className="mt-2 text-xs text-rose-700">{error}</p>}
                    {!recovery && <p className="mt-2 text-xs text-slate-400">A code can be used once. If yours was just used, wait for the next one.</p>}</div>
                <button type="submit" disabled={form.processing || (recovery ? form.data.recovery_code.trim().length < 10 : form.data.code.replace(/\s/g, '').length < 6)} className={authButtonClass}>{form.processing ? 'Verifying…' : 'Confirm and continue'}{!form.processing && <ArrowRight className="size-4" />}</button>
                <button type="button" onClick={() => { setRecovery(!recovery); form.clearErrors(); form.reset('code', 'recovery_code'); }} className="w-full text-center text-xs font-semibold text-violet-700 hover:text-violet-900">{recovery ? 'Use my authenticator app instead' : 'Lost your device? Use a recovery code'}</button>
            </form>
        </AdminAuthShell>
    </>;
}
