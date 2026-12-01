import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminLayout from '@/components/admin/AdminLayout';
import { Head, router } from '@inertiajs/react';
import { KeyRound, ShieldCheck } from 'lucide-react';
import { useState } from 'react';

type Props = { mfa: { enrolled: boolean; confirmedAt: string | null; recoveryCodesRemaining: number; enforced: boolean } };

export default function Security({ mfa }: Props) {
    const [confirming, setConfirming] = useState(false);
    const [processing, setProcessing] = useState(false);
    const low = mfa.recoveryCodesRemaining <= 3;
    const regenerate = () => router.post('/admin/security/recovery-codes', {}, { onStart: () => setProcessing(true), onFinish: () => { setProcessing(false); setConfirming(false); } });

    return <AdminLayout><Head title="Account security" /><div className="space-y-6"><div><p className="text-sm font-medium text-[#705caa]">Your account</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Security</h1><p className="mt-2 text-sm text-slate-500">Two-factor authentication protects the administration workspace and is required for every administrator.</p></div>
        <section className="rounded-2xl border border-[#e9e5f5] bg-white p-5 shadow-sm"><div className="flex flex-wrap items-start justify-between gap-4"><div className="flex items-start gap-3"><span className="grid size-10 place-items-center rounded-xl bg-violet-50 text-violet-700"><ShieldCheck className="size-5" /></span><div><h2 className="text-base font-semibold text-[#24134b]">Authenticator app</h2><p className="mt-1 text-sm text-slate-500">{mfa.enrolled ? <>Enabled{mfa.confirmedAt ? ` since ${new Date(mfa.confirmedAt).toLocaleDateString()}` : ''}. It cannot be switched off. If you lose your device, use a recovery code or ask a Super Admin to reset it.</> : 'Not set up yet.'}</p></div></div><span className={`rounded-full px-3 py-1 text-xs font-semibold ${mfa.enrolled ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'}`}>{mfa.enrolled ? 'Enabled' : 'Setup required'}</span></div></section>
        {mfa.enrolled && <section className="rounded-2xl border border-[#e9e5f5] bg-white p-5 shadow-sm"><div className="flex flex-wrap items-start justify-between gap-4"><div className="flex items-start gap-3"><span className="grid size-10 place-items-center rounded-xl bg-violet-50 text-violet-700"><KeyRound className="size-5" /></span><div><h2 className="text-base font-semibold text-[#24134b]">Recovery codes</h2><p className="mt-1 text-sm text-slate-500"><span className={low ? 'font-semibold text-amber-700' : 'font-semibold text-slate-700'}>{mfa.recoveryCodesRemaining}</span> of 10 unused codes remain. Generating new codes replaces all of them. You will be asked for an authentication code first.</p></div></div><button type="button" onClick={() => setConfirming(true)} className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white shadow-sm hover:bg-[#5438e5]">Generate new codes</button></div></section>}
        {confirming && <AdminConfirmDialog title="Generate new recovery codes?" description="Your current recovery codes stop working immediately. The new codes are shown once, so be ready to save them." confirmLabel="Generate codes" tone="warning" processing={processing} onConfirm={regenerate} onCancel={() => setConfirming(false)} />}
    </div></AdminLayout>;
}
