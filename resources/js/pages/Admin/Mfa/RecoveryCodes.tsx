import { Head, useForm } from '@inertiajs/react';
import { ArrowRight, Copy, Download } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import AdminAuthShell, { authButtonClass } from '@/components/admin/AdminAuthShell';

export default function RecoveryCodes({ codes }: { codes: string[] }) {
    const form = useForm({ acknowledged: false });
    const [copied, setCopied] = useState(false);
    const text = codes.join('\n');
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.post('/admin/mfa/recovery-codes');
    };
    const copy = async () => {
        try { await navigator.clipboard.writeText(text); setCopied(true); } catch { setCopied(false); }
    };
    const download = () => {
        const url = URL.createObjectURL(new Blob([`LUVZY administrator recovery codes\nEach code works once.\n\n${text}\n`], { type: 'text/plain' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = 'luvzy-recovery-codes.txt';
        link.click();
        URL.revokeObjectURL(url);
    };

    return <>
        <Head title="Save your recovery codes" />
        <AdminAuthShell eyebrow="Two-factor authentication is on" title="Save your recovery codes" description="Each code signs you in once if you lose your authenticator. They are shown only now, so store them somewhere safe such as a password manager." footer="Anyone with a recovery code and your password can sign in. Never share them.">
            <ul aria-label="Recovery codes" className="mt-6 grid grid-cols-2 gap-2 rounded-2xl border border-slate-200 bg-slate-50/60 p-4 font-mono text-sm font-semibold text-[#24134b]">{codes.map((code) => <li key={code} className="rounded-lg bg-white px-3 py-2 text-center tracking-wider shadow-sm">{code}</li>)}</ul>
            <div className="mt-3 flex gap-2"><button type="button" onClick={copy} className="flex h-10 flex-1 items-center justify-center gap-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-600 hover:bg-slate-50"><Copy className="size-4" />{copied ? 'Copied' : 'Copy'}</button><button type="button" onClick={download} className="flex h-10 flex-1 items-center justify-center gap-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-600 hover:bg-slate-50"><Download className="size-4" />Download</button></div>
            <form noValidate onSubmit={submit} className="mt-6 space-y-5">
                <label className="flex items-start gap-2.5 text-sm text-slate-600"><input type="checkbox" checked={form.data.acknowledged} onChange={(event) => form.setData('acknowledged', event.target.checked)} className="mt-0.5 size-4 rounded border-slate-300 accent-violet-600" />I have saved these recovery codes and understand they will not be shown again.</label>
                {form.errors.acknowledged && <p role="alert" className="text-xs text-rose-700">Confirm that you saved the codes to continue.</p>}
                <button type="submit" disabled={form.processing || !form.data.acknowledged} className={authButtonClass}>{form.processing ? 'Saving…' : 'Continue to the dashboard'}{!form.processing && <ArrowRight className="size-4" />}</button>
            </form>
        </AdminAuthShell>
    </>;
}
