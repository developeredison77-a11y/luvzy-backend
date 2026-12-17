import AdminLayout from '@/components/admin/AdminLayout';
import AgoraTab from '@/components/admin/accounts-analytics/AgoraTab';
import AlertsPanel from '@/components/admin/accounts-analytics/AlertsPanel';
import ApiTxtTab from '@/components/admin/accounts-analytics/ApiTxtTab';
import ExportDialog from '@/components/admin/accounts-analytics/ExportDialog';
import { istDateTime } from '@/components/admin/accounts-analytics/format';
import OverviewTab from '@/components/admin/accounts-analytics/OverviewTab';
import PeriodFilter, { BASE_URL, periodQuery } from '@/components/admin/accounts-analytics/PeriodFilter';
import ProviderStatusCard from '@/components/admin/accounts-analytics/ProviderStatusCard';
import RazorpayTab from '@/components/admin/accounts-analytics/RazorpayTab';
import SettingsPanel from '@/components/admin/accounts-analytics/SettingsPanel';
import { EmptyState, Notice, secondaryButton } from '@/components/admin/accounts-analytics/shared';
import { useSyncStatus } from '@/components/admin/accounts-analytics/useSyncStatus';
import type { AccountsAnalyticsProps } from '@/types/accounts-analytics';
import { Head, Link } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useState } from 'react';

export default function AccountsAnalyticsIndex({ tab, tabs, period, providers: initialProviders, alerts, exportDatasets, generatedAt, can, overview, agora, razorpay, apitxt }: AccountsAnalyticsProps) {
    const { providers, starting, feedback, pollError, start } = useSyncStatus(initialProviders, tab);
    const [exporting, setExporting] = useState(false);
    const providerLabels = Object.fromEntries(providers.map((status) => [status.provider, status.label]));
    const activeProvider = providers.find((status) => status.provider === tab);
    const tabHref = (key: string) => `${BASE_URL}?${new URLSearchParams(periodQuery(key, period)).toString()}`;

    const providerSection = (settings: { enabled: boolean; config: object; updatedAt: string | null; updatedBy: string | null } | undefined) => activeProvider && <>
        <ProviderStatusCard status={activeProvider} canSync={can.sync} starting={starting === activeProvider.provider} feedback={feedback[activeProvider.provider]} pollError={pollError} onSync={() => void start(activeProvider.provider)} />
        {settings && <SettingsPanel provider={activeProvider.provider} label={activeProvider.label} settings={settings} canManage={can.manage} />}
    </>;

    return <AdminLayout><Head title="Accounts Analytics" />
        <div className="space-y-5 sm:space-y-6">
            <header className="flex flex-wrap items-end justify-between gap-3">
                <div><p className="text-sm font-semibold text-violet-700">Finance operations</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Accounts Analytics</h1><p className="mt-2 max-w-2xl text-sm text-slate-500">Read-only view of payment volume, video call usage and SMS usage from Razorpay, Agora and APITXT. Each figure says where it comes from.</p></div>
                <div className="flex flex-wrap items-center gap-2">
                    <div className="flex items-center gap-2 rounded-full border border-violet-100 bg-white px-3 py-2 text-[11px] font-semibold text-violet-800"><span className="size-2 rounded-full bg-emerald-500" />Page loaded {istDateTime(generatedAt)}</div>
                    {can.export && exportDatasets.length > 0 && <button type="button" onClick={() => setExporting(true)} className={secondaryButton}><Download aria-hidden="true" className="size-4 shrink-0" />Export CSV</button>}
                </div>
            </header>

            <PeriodFilter tab={tab} period={period} />

            <nav aria-label="Accounts analytics sections" className="flex flex-wrap gap-2">{tabs.map((item) => <Link key={item.key} href={tabHref(item.key)} preserveScroll aria-current={tab === item.key ? 'page' : undefined} className={`rounded-xl px-4 py-2.5 text-sm font-semibold ${tab === item.key ? 'bg-violet-700 text-white' : 'border border-violet-100 bg-white text-violet-800 hover:bg-violet-50'}`}>{item.label}</Link>)}</nav>

            <AlertsPanel alerts={alerts} canAcknowledge={can.sync} providerLabels={providerLabels} />

            {tab === 'overview' && (overview ? <OverviewTab data={overview} providers={providers} period={period} /> : <EmptyState message="Overview unavailable" detail="The overview could not be built. Reload the page." />)}
            {tab === 'agora' && (agora ? <>{providerSection(agora.settings)}<AgoraTab data={agora} /></> : <EmptyState message="Agora data unavailable" />)}
            {tab === 'razorpay' && (razorpay ? <>{providerSection(razorpay.settings)}<RazorpayTab data={razorpay} period={period} canViewUsers={can.viewUsers} /></> : <EmptyState message="Razorpay data unavailable" />)}
            {tab === 'apitxt' && (apitxt ? <>{providerSection(apitxt.settings)}<ApiTxtTab data={apitxt} period={period} tab={tab} /></> : <EmptyState message="APITXT data unavailable" />)}
            {tab !== 'overview' && tab !== 'agora' && tab !== 'razorpay' && tab !== 'apitxt' && <Notice tone="warning">This section has no screen in this version of the admin panel.</Notice>}
        </div>
        {can.export && <ExportDialog open={exporting} onClose={() => setExporting(false)} datasets={exportDatasets} tab={tab} period={period} />}
    </AdminLayout>;
}
