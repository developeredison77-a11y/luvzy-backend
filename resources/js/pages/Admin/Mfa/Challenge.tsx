import { Head, router, useForm } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import AdminAuthShell, { authButtonClass, authInputClass } from '@/components/admin/AdminAuthShell';

export default function Challenge({ email }: { email: string }) {
    const [recovery, setRecovery] = useState(false);
    const form = useForm({ code: '', recovery_code: '' });
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.transform((data) => (recovery ? { recovery_code: data.recovery_code } : { code: data.code }));
        form.post('/admin/mfa/challenge', { onFinish: () => form.reset('code', 'recovery_code') });
    };
    const field = recovery ? 'recovery_code' : 'code';
    const error = form.errors[field];

    return <>
        <Head title="Two-factor verification" />
        <AdminAuthShell eyebrow="Two-factor verification" title="Confirm it is you" description={<>{recovery ? 'Enter one of your recovery codes. Each code works once.' : 'Enter the 6-digit code from your authenticator app.'} Signed in as {email}.</>} footer={<>Wrong account? <button type="button" onClick={() => router.post('/admin/logout')} className="font-semibold text-violet-700 hover:text-violet-900">Sign out</button></>}>
            <form noValidate onSubmit={submit} className="mt-8 space-y-5">
                <div><label htmlFor={field} className="mb-2 block text-sm font-semibold text-slate-700">{recovery ? 'Recovery code' : 'Authentication code'}</label>
                    {recovery
                        ? <input id="recovery_code" autoComplete="off" autoFocus spellCheck={false} maxLength={20} aria-invalid={Boolean(error)} value={form.data.recovery_code} onChange={(event) => form.setData('recovery_code', event.target.value)} className={`${authInputClass} font-mono tracking-widest`} placeholder="xxxxx-xxxxx" />
                        : <input id="code" inputMode="numeric" autoComplete="one-time-code" autoFocus maxLength={7} aria-invalid={Boolean(error)} value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} className={`${authInputClass} text-center font-mono text-lg tracking-[.4em]`} placeholder="000000" />}
                    {error && <p role="alert" className="mt-2 text-xs text-rose-700">{error}</p>}</div>
                <button type="submit" disabled={form.processing || (recovery ? form.data.recovery_code.trim().length < 10 : form.data.code.replace(/\s/g, '').length < 6)} className={authButtonClass}>{form.processing ? 'Verifying…' : 'Verify'}{!form.processing && <ArrowRight className="size-4" />}</button>
                <button type="button" onClick={() => { setRecovery(!recovery); form.clearErrors(); form.reset('code', 'recovery_code'); }} className="w-full text-center text-xs font-semibold text-violet-700 hover:text-violet-900">{recovery ? 'Use my authenticator app instead' : 'Lost your device? Use a recovery code'}</button>
            </form>
        </AdminAuthShell>
    </>;
}
