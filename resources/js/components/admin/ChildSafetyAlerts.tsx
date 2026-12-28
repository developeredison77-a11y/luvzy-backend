import '../../echo';
import { Link, router, usePage } from '@inertiajs/react';
import { useEcho } from '@laravel/echo-react';
import { ShieldAlert, X } from 'lucide-react';
import { useState } from 'react';
import { categoryLabel, isChildSafetyCategory } from '@/components/admin/reportCategories';

type Alert = { report_id: number; category: string; created_at: string | null };

/** Urgent report toast for child safety reviewers. Render only for admins who hold the permission. */
export default function ChildSafetyAlerts() {
    const { url } = usePage();
    const [alert, setAlert] = useState<Alert | null>(null);
    useEcho<Alert>('Admin.ChildSafetyReports', '.child-safety-report.received', (payload) => {
        setAlert(payload);
        // A detail page is left alone: reloading it would record another view and could ask for MFA again.
        if (!/^\/admin\/child-safety-reports\/\d+/.test(url)) router.reload({ only: ['navigationCounts'] });
    });

    if (!alert) return null;

    const href = isChildSafetyCategory(alert.category) ? `/admin/child-safety-reports/${alert.report_id}` : `/admin/reports/${alert.report_id}`;

    return <div role="alert" className="fixed right-3 top-3 z-[110] flex w-[min(24rem,calc(100vw-1.5rem))] items-start gap-3 rounded-xl border border-rose-200 bg-white p-4 shadow-xl">
        <span className="grid size-9 shrink-0 place-items-center rounded-lg bg-rose-50 text-rose-600"><ShieldAlert aria-hidden="true" className="size-[18px]" /></span>
        <div className="min-w-0 flex-1">
            <p className="text-xs font-semibold text-rose-700">Urgent report received</p>
            <p className="mt-1 text-sm capitalize text-slate-700">{categoryLabel(alert.category)}</p>
            <Link href={href} onClick={() => setAlert(null)} className="mt-1 inline-block text-sm font-semibold text-violet-700 underline-offset-4 hover:underline">Open report #{alert.report_id}</Link>
        </div>
        <button type="button" aria-label="Dismiss alert" onClick={() => setAlert(null)} className="grid size-8 shrink-0 place-items-center rounded-lg text-slate-400 hover:bg-slate-100"><X aria-hidden="true" className="size-4" /></button>
    </div>;
}
