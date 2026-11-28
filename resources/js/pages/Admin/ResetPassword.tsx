import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, KeyRound } from 'lucide-react';
import type { FormEvent } from 'react';
import FlashToast from '@/components/admin/FlashToast';
import type { SharedPageProps } from '@/types/admin';

export default function ResetPassword({ token, email }: { token: string; email: string }) {
    const page = usePage<SharedPageProps>();
    const form = useForm({ token, email, password: '', password_confirmation: '' });
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (form.data.password !== form.data.password_confirmation) {
            form.setError('password_confirmation', 'The password confirmation does not match.');
            return;
        }
        form.clearErrors('password_confirmation');
        form.post('/admin/password/reset');
    };

    return <><Head title="Choose a new password" /><FlashToast message={page.props.flash.error || page.props.flash.success} type={page.props.flash.error ? 'error' : 'success'} trigger={page} /><main className="admin-auth-shell grid min-h-screen place-items-center bg-[#f8f7ff] px-5 py-12"><section className="w-full max-w-[440px] rounded-3xl border border-[#e9e5f5] bg-white p-7 shadow-xl shadow-violet-950/[.04] sm:p-10"><span className="grid size-11 place-items-center rounded-2xl bg-violet-100 text-violet-700"><KeyRound className="size-5" /></span><p className="mt-7 text-xs font-bold uppercase tracking-[.16em] text-violet-700">Account recovery</p><h1 className="mt-2 text-2xl font-semibold tracking-tight text-[#24134b]">Choose a new password</h1><p className="mt-2 text-sm leading-6 text-slate-500">Use at least 14 characters. Reset links expire after one hour.</p>
        <form noValidate onSubmit={submit} className="mt-7 space-y-4"><div><label htmlFor="email" className="mb-2 block text-sm font-semibold text-slate-700">Work email</label><input id="email" type="email" autoComplete="email" aria-invalid={Boolean(form.errors.email)} value={form.data.email} onChange={(event) => form.setData('email', event.target.value)} className="h-12 w-full rounded-xl border border-slate-200 px-4 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" />{form.errors.email && <p role="alert" className="mt-2 text-xs text-rose-700">{form.errors.email}</p>}</div><div><label htmlFor="password" className="mb-2 block text-sm font-semibold text-slate-700">New password</label><input id="password" type="password" autoComplete="new-password" minLength={14} aria-invalid={Boolean(form.errors.password)} value={form.data.password} onChange={(event) => form.setData('password', event.target.value)} className="h-12 w-full rounded-xl border border-slate-200 px-4 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" />{form.errors.password && <p role="alert" className="mt-2 text-xs text-rose-700">{form.errors.password}</p>}</div><div><label htmlFor="password_confirmation" className="mb-2 block text-sm font-semibold text-slate-700">Confirm new password</label><input id="password_confirmation" type="password" autoComplete="new-password" minLength={14} aria-invalid={Boolean(form.errors.password_confirmation)} aria-describedby={form.errors.password_confirmation ? 'password-confirmation-error' : undefined} value={form.data.password_confirmation} onChange={(event) => { form.setData('password_confirmation', event.target.value); form.clearErrors('password_confirmation'); }} className="h-12 w-full rounded-xl border border-slate-200 px-4 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" />{form.errors.password_confirmation && <p id="password-confirmation-error" role="alert" className="text-xs text-rose-700">{form.errors.password_confirmation}</p>}</div><button disabled={form.processing} className="h-12 w-full rounded-xl bg-[#6c4dff] text-sm font-semibold text-white hover:bg-[#5438e5] disabled:opacity-60">{form.processing ? 'Updating…' : 'Update password'}</button></form>
        <Link href="/admin/login" className="mt-6 inline-flex items-center gap-2 text-sm font-semibold text-slate-500 hover:text-violet-700"><ArrowLeft className="size-4" />Back to sign in</Link>
    </section></main></>;
}
