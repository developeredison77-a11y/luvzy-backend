import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowRight, LockKeyhole } from 'lucide-react';
import type { FormEvent } from 'react';
import FlashToast from '@/components/admin/FlashToast';
import type { SharedPageProps } from '@/types/admin';

export default function Login() {
    const page = usePage<SharedPageProps>();
    const form = useForm({ email: '', password: '', remember: false });
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.post('/admin/login');
    };

    return <>
        <Head title="Administrator sign in" />
        <FlashToast message={page.props.flash.error || page.props.flash.success} type={page.props.flash.error ? 'error' : 'success'} trigger={page} />
        <main className="admin-auth-shell grid min-h-screen bg-white lg:grid-cols-[minmax(0,1fr)_minmax(420px,.9fr)]">
            <section className="relative hidden overflow-hidden bg-[#21183b] px-12 py-14 text-white lg:flex lg:flex-col lg:justify-between xl:px-20">
                <div className="absolute -right-32 -top-36 size-[520px] rounded-full border border-white/10" />
                <div className="absolute -right-12 -top-16 size-[360px] rounded-full border border-white/10" />
                <div className="relative"><img src="/images/default/transparent-full-logo.png" alt="Luvzy" className="h-14 w-56 object-contain object-left" /></div>
                <div className="relative max-w-xl pb-16"><p className="mb-5 text-xs font-bold uppercase tracking-[.24em] text-violet-200">Administration workspace</p><h1 className="text-5xl font-semibold leading-[1.12] tracking-[-.04em] xl:text-6xl">A thoughtful space to care for the community.</h1><p className="mt-6 max-w-lg text-base leading-7 text-violet-100/70">Manage operations with clarity, care, and accountability.</p><div className="mt-10 flex items-center gap-2 text-xs text-violet-100/55"><LockKeyhole className="size-4" /> Restricted access for authorized administrators</div></div>
                <p className="relative text-xs text-violet-100/40">© {new Date().getFullYear()} LUVZY</p>
            </section>
            <section className="flex items-center justify-center px-5 py-12 sm:px-10">
                <div className="w-full max-w-[420px]">
                    <div className="mb-10 lg:hidden"><img src="/images/default/transparent-full-logo.png" alt="Luvzy" className="h-12 w-48 object-contain object-left" /></div>
                    <p className="text-xs font-bold uppercase tracking-[.18em] text-[#7658e8]">Secure sign in</p>
                    <h2 className="mt-3 text-3xl font-semibold tracking-tight text-[#24134b]">Welcome back</h2>
                    <p className="mt-2 text-sm leading-6 text-slate-500">Use your administrator account to continue.</p>
                    <form noValidate onSubmit={submit} className="mt-8 space-y-5">
                        <div><label htmlFor="email" className="mb-2 block text-sm font-semibold text-slate-700">Work email</label><input id="email" type="email" autoComplete="username" autoFocus aria-invalid={Boolean(form.errors.email)} value={form.data.email} onChange={(event) => form.setData('email', event.target.value)} className="h-12 w-full rounded-xl border border-slate-200 bg-white px-4 text-sm text-slate-900 shadow-sm outline-none transition placeholder:text-slate-400 focus:border-violet-400 focus:ring-4 focus:ring-violet-100" placeholder="name@company.com" />{form.errors.email && <p role="alert" className="mt-2 text-xs text-rose-700">{form.errors.email}</p>}</div>
                        <div><label htmlFor="password" className="mb-2 block text-sm font-semibold text-slate-700">Password</label><input id="password" type="password" autoComplete="current-password" aria-invalid={Boolean(form.errors.password)} value={form.data.password} onChange={(event) => form.setData('password', event.target.value)} className="h-12 w-full rounded-xl border border-slate-200 bg-white px-4 text-sm text-slate-900 shadow-sm outline-none transition placeholder:text-slate-400 focus:border-violet-400 focus:ring-4 focus:ring-violet-100" placeholder="Enter your password" />{form.errors.password && <p role="alert" className="mt-2 text-xs text-rose-700">{form.errors.password}</p>}</div>
                        <div className="flex items-center justify-between gap-3"><label className="flex items-center gap-2.5 text-sm text-slate-600"><input type="checkbox" checked={form.data.remember} onChange={(event) => form.setData('remember', event.target.checked)} className="size-4 rounded border-slate-300 accent-violet-600" />Keep me signed in</label><Link href="/admin/password/forgot" className="text-xs font-semibold text-violet-700 hover:text-violet-900">Forgot password?</Link></div>
                        <button type="submit" disabled={form.processing} className="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white shadow-lg shadow-violet-200 transition hover:bg-[#5438e5] disabled:cursor-not-allowed disabled:opacity-60">{form.processing ? 'Signing in…' : 'Sign in'}{!form.processing && <ArrowRight className="size-4" />}</button>
                    </form>
                    <p className="mt-8 border-t border-slate-100 pt-5 text-xs leading-5 text-slate-400">Access is limited to accounts provisioned by your organization. Contact your administrator if you need help.</p>
                </div>
            </section>
        </main>
    </>;
}
