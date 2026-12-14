import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { AdminDetailField, AdminDetailPage, AdminDetailSection } from '@/components/admin/AdminDetailPage';
import { Head } from '@inertiajs/react';
import { BadgeIndianRupee, CalendarDays, Coins, PackageCheck } from 'lucide-react';

type Package = {
    id: number;
    code: string;
    name: string;
    coinAmount: number;
    bonusCoins: number;
    priceMinor: number;
    currencyCode: string;
    isActive: boolean;
    availabilityStatus: 'available' | 'scheduled' | 'expired' | 'disabled';
    availableFrom: string | null;
    availableUntil: string | null;
    displayOrder: number;
    promotionalLabel: string | null;
    isFirstPurchaseOnly: boolean;
    imageUrl: string | null;
    createdAt: string | null;
    updatedAt: string | null;
};

const count = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const price = (minor: number, currency: string) => new Intl.NumberFormat('en-IN', { style: 'currency', currency, minimumFractionDigits: 2 }).format(minor / 100);
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone: 'UTC' }).format(new Date(value)) : 'Not scheduled';
const dateTime = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' }).format(new Date(value)) : '—';

export default function CoinPackageShow({ package: item }: { package: Package }) {
    return <AdminLayout>
        <Head title={`${item.name} · Coin package`} />
        <AdminDetailPage
            backHref="/admin/coin-packages"
            backLabel="Back to coin packages"
            eyebrow={`Coin package · #${item.id}`}
            title={item.name}
            description="Package settings apply to future purchases. Existing purchase records remain unchanged."
            leading={item.imageUrl ? <img src={item.imageUrl} alt="" className="size-14 rounded-2xl border border-[#e9e5f5] bg-white object-contain" /> : <span className="grid size-14 place-items-center rounded-2xl bg-violet-50 text-violet-700"><Coins aria-hidden="true" className="size-6" /></span>}
            actions={<AdminTableStatus status={item.availabilityStatus} />}
        >
            <AdminDetailSection title="Package offer" description="Commercial terms and customer-facing details." icon={<PackageCheck aria-hidden="true" className="size-4" />}>
                <dl className="admin-detail-fields">
                    <AdminDetailField label="Package name">{item.name}</AdminDetailField>
                    <AdminDetailField label="Package code"><span className="font-mono text-sm">{item.code}</span></AdminDetailField>
                    <AdminDetailField label="Coin amount">{count(item.coinAmount)} coins</AdminDetailField>
                    <AdminDetailField label="Bonus coins">{item.bonusCoins ? `${count(item.bonusCoins)} coins` : 'No bonus'}</AdminDetailField>
                    <AdminDetailField label="Price"><span className="inline-flex items-center gap-1.5"><BadgeIndianRupee aria-hidden="true" className="size-4 text-slate-400" />{price(item.priceMinor, item.currencyCode)}</span></AdminDetailField>
                    <AdminDetailField label="Promotional label">{item.promotionalLabel || 'None'}</AdminDetailField>
                    <AdminDetailField label="Coin image">{item.imageUrl ? <img src={item.imageUrl} alt={`${item.name} coin image`} className="size-24 rounded-xl border border-[#e9e5f5] bg-white object-contain" /> : 'None (the app uses its built-in art)'}</AdminDetailField>
                </dl>
            </AdminDetailSection>

            <AdminDetailSection title="Availability and display" description="Controls whether the package can be offered and its position in the catalog." icon={<CalendarDays aria-hidden="true" className="size-4" />}>
                <dl className="admin-detail-fields">
                    <AdminDetailField label="Availability"><span className="capitalize">{item.availabilityStatus}</span></AdminDetailField>
                    <AdminDetailField label="Enabled for future purchase">{item.isActive ? 'Yes' : 'No'}</AdminDetailField>
                    <AdminDetailField label="Available from">{date(item.availableFrom)}</AdminDetailField>
                    <AdminDetailField label="Available until">{date(item.availableUntil)}</AdminDetailField>
                    <AdminDetailField label="Listing position">{item.displayOrder}</AdminDetailField>
                    <AdminDetailField label="Plan type">{item.isFirstPurchaseOnly ? 'Welcome plan (first purchase only)' : 'Special plan'}</AdminDetailField>
                    <AdminDetailField label="Last updated">{dateTime(item.updatedAt)}</AdminDetailField>
                    <AdminDetailField label="Created">{dateTime(item.createdAt)}</AdminDetailField>
                </dl>
            </AdminDetailSection>
        </AdminDetailPage>
    </AdminLayout>;
}
