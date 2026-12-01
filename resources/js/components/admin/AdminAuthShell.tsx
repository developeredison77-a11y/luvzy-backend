import { usePage } from '@inertiajs/react';
import { LockKeyhole } from 'lucide-react';
import type { ReactNode } from 'react';
import FlashToast from '@/components/admin/FlashToast';
import type { SharedPageProps } from '@/types/admin';

type AdminAuthShellProps = { eyebrow: string; title: string; description: ReactNode; children: ReactNode; footer?: ReactNode };

/** Split-screen frame shared with the sign-in page, used by the two-factor pages. */
export default function AdminAuthShell({ eyebrow, title, description, children, footer }: AdminAuthShellProps) {
    const page = usePage<SharedPageProps>();

    return <>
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
                    <p className="text-xs font-bold uppercase tracking-[.18em] text-[#7658e8]">{eyebrow}</p>
                    <h2 className="mt-3 text-3xl font-semibold tracking-tight text-[#24134b]">{title}</h2>
                    <p className="mt-2 text-sm leading-6 text-slate-500">{description}</p>
                    {children}
                    {footer && <div className="mt-8 border-t border-slate-100 pt-5 text-xs leading-5 text-slate-400">{footer}</div>}
                </div>
            </section>
        </main>
    </>;
}

export const authInputClass = 'h-12 w-full rounded-xl border border-slate-200 bg-white px-4 text-sm text-slate-900 shadow-sm outline-none transition placeholder:text-slate-400 focus:border-violet-400 focus:ring-4 focus:ring-violet-100';
export const authButtonClass = 'flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white shadow-lg shadow-violet-200 transition hover:bg-[#5438e5] disabled:cursor-not-allowed disabled:opacity-60';
