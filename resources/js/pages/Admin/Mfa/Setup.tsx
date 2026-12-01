import { Head, router, useForm } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import type { FormEvent } from 'react';
import AdminAuthShell, { authButtonClass, authInputClass } from '@/components/admin/AdminAuthShell';

type Props = { qrCode: string; manualKey: string; email: string };

export default function Setup({ qrCode, manualKey, email }: Props) {
    const form = useForm({ code: '' });
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.post('/admin/mfa/setup', { onFinish: () => form.reset('code') });
    };

    return <>
        <Head title="Set up two-factor authentication" />
        <AdminAuthShell eyebrow="Required security step" title="Set up two-factor authentication" description={<>Two-factor authentication is mandatory for every administrator. Signed in as {email}.</>} footer={<>Need to leave? <button type="button" onClick={() => router.post('/admin/logout')} className="font-semibold text-violet-700 hover:text-violet-900">Sign out</button></>}>
            <ol className="mt-6 space-y-2 text-sm leading-6 text-slate-600"><li><span className="font-semibold text-slate-700">1.</span> Open an authenticator app (Google Authenticator, 1Password, Authy).</li><li><span className="font-semibold text-slate-700">2.</span> Scan the QR code, or type the key below.</li><li><span className="font-semibold text-slate-700">3.</span> Enter the 6-digit code it shows.</li></ol>
            <div className="mt-6 flex flex-col items-center gap-4 rounded-2xl border border-slate-200 bg-slate-50/60 p-5">
                <img src={qrCode} alt={`QR code to add ${email} to your authenticator app`} width={200} height={200} className="size-[200px] rounded-lg bg-white p-2" />
                <div className="w-full text-center"><p className="text-[11px] font-bold uppercase tracking-[.14em] text-slate-400">Manual key</p><p className="mt-1 break-all font-mono text-sm font-semibold tracking-wider text-[#24134b]" data-testid="manual-key">{manualKey}</p></div>
            </div>
            <form noValidate onSubmit={submit} className="mt-6 space-y-5">
                <div><label htmlFor="code" className="mb-2 block text-sm font-semibold text-slate-700">Authentication code</label><input id="code" inputMode="numeric" autoComplete="one-time-code" autoFocus maxLength={7} aria-invalid={Boolean(form.errors.code)} value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} className={`${authInputClass} text-center font-mono text-lg tracking-[.4em]`} placeholder="000000" />{form.errors.code && <p role="alert" className="mt-2 text-xs text-rose-700">{form.errors.code}</p>}</div>
                <button type="submit" disabled={form.processing || form.data.code.replace(/\s/g, '').length < 6} className={authButtonClass}>{form.processing ? 'Verifying…' : 'Verify and continue'}{!form.processing && <ArrowRight className="size-4" />}</button>
            </form>
        </AdminAuthShell>
    </>;
}
