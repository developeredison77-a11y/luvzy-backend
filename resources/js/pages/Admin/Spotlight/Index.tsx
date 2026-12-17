import AdminLayout from '@/components/admin/AdminLayout';
import BookingsTab from '@/components/admin/spotlight/BookingsTab';
import CalendarTab from '@/components/admin/spotlight/CalendarTab';
import OverviewTab from '@/components/admin/spotlight/OverviewTab';
import SettingsTab from '@/components/admin/spotlight/SettingsTab';
import type { BookingPage, Slot, SpotlightCan, SpotlightFilters, SpotlightMetrics, SpotlightSettings } from '@/components/admin/spotlight/shared';
import { Head, Link } from '@inertiajs/react';
import { CalendarDays, Eye, EyeOff, LayoutDashboard, Settings2, ShoppingBag, Sparkles, TicketCheck } from 'lucide-react';

type Props = {
    tab: 'dashboard' | 'bookings' | 'calendar' | 'settings';
    settings: SpotlightSettings;
    metrics: SpotlightMetrics | null;
    trend: { date: string; bookings: number }[];
    upcomingAvailableDates: { date: string; gender: 'boy' | 'girl' }[];
    bookings: BookingPage;
    slots: Slot[];
    filters: SpotlightFilters;
    can: SpotlightCan;
};

const tabs = [
    { key: 'dashboard', label: 'Overview', Icon: LayoutDashboard },
    { key: 'bookings', label: 'Bookings', Icon: TicketCheck },
    { key: 'calendar', label: 'Calendar', Icon: CalendarDays },
    { key: 'settings', label: 'Pricing & settings', Icon: Settings2 },
] as const;

function Pill({ on, onLabel, offLabel, OnIcon, OffIcon }: { on: boolean; onLabel: string; offLabel: string; OnIcon: typeof Eye; OffIcon: typeof Eye }) {
    const Icon = on ? OnIcon : OffIcon;
    return <span className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-semibold ring-1 ring-inset ${on ? 'bg-emerald-50 text-emerald-700 ring-emerald-200' : 'bg-slate-100 text-slate-600 ring-slate-200'}`}><Icon aria-hidden="true" className="size-3.5" />{on ? onLabel : offLabel}</span>;
}

export default function SpotlightAdmin({ tab, settings, metrics, trend, upcomingAvailableDates, bookings, slots, filters, can }: Props) {
    return <AdminLayout><Head title="Featured Spotlight" /><main className="space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-4">
            <div className="flex min-w-0 items-center gap-4">
                <span className="hidden size-12 shrink-0 place-items-center rounded-2xl bg-gradient-to-br from-[#7c5cff] to-[#c026d3] text-white shadow-lg shadow-violet-500/20 sm:grid"><Sparkles className="size-6" /></span>
                <div className="min-w-0">
                    <p className="text-xs font-semibold uppercase tracking-widest text-violet-700">Promotion management</p>
                    <h1 className="mt-0.5 text-2xl font-semibold text-[#24134b]">Featured Spotlight</h1>
                    <p className="mt-0.5 text-sm text-slate-500">Paid profile placements, the boys calendar and pricing.</p>
                </div>
            </div>
            <div className="flex flex-wrap gap-2">
                <Pill on={settings.enabled} onLabel="Purchases enabled" offLabel="Purchases disabled" OnIcon={ShoppingBag} OffIcon={ShoppingBag} />
                <Pill on={settings.visible} onLabel="Visible to members" offLabel="Hidden from members" OnIcon={Eye} OffIcon={EyeOff} />
            </div>
        </header>

        <nav aria-label="Spotlight administration" className="-mx-1 overflow-x-auto px-1">
            <div className="inline-flex min-w-full gap-1 rounded-2xl border border-[#e9e5f5] bg-white p-1 shadow-sm sm:min-w-0">
                {tabs.filter(({ key }) => key !== 'dashboard' || can.viewAnalytics).map(({ key, label, Icon }) => <Link key={key} href={`/admin/spotlight?tab=${key}`} aria-current={tab === key ? 'page' : undefined} className={`inline-flex flex-1 items-center justify-center gap-2 whitespace-nowrap rounded-xl px-4 py-2.5 text-sm font-semibold transition sm:flex-none ${tab === key ? 'bg-violet-700 text-white shadow-sm' : 'text-slate-600 hover:bg-violet-50 hover:text-violet-800'}`}><Icon aria-hidden="true" className="size-4" />{label}</Link>)}
            </div>
        </nav>

        {tab === 'dashboard' && can.viewAnalytics && metrics && <OverviewTab metrics={metrics} trend={trend} upcomingAvailableDates={upcomingAvailableDates} filters={filters} timezone={settings.timezone} />}
        {tab === 'bookings' && <BookingsTab bookings={bookings} filters={filters} timezone={settings.timezone} can={can} />}
        {tab === 'calendar' && <CalendarTab slots={slots} filters={filters} timezone={settings.timezone} advanceDays={settings.advance_days} can={can} />}
        {tab === 'settings' && <SettingsTab settings={settings} canManage={can.manageSettings} />}
    </main></AdminLayout>;
}
