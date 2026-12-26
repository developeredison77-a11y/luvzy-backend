import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import AdminLayout from '@/components/admin/AdminLayout';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import { count, riskFlagLabels, rewardStatusLabels, rupees, when } from '@/pages/Admin/Referrals/referralLabels';
import type { ReferralListRow, ReferralMember, ReferralMetrics, ReferralSettingsData } from '@/types/admin';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Eye, Save, UserPlus } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type Props = {
    referrals: { data: ReferralListRow[]; from: number | null; to: number | null; total: number; per_page: number; current_page: number; last_page: number };
    filters: Record<string, string>;
    metrics: ReferralMetrics;
    settings: ReferralSettingsData;
    can: { settings: boolean };
};

type SettingsForm = { rewards_enabled: boolean; monthly_cap: number | string; lifetime_cap: number | string; hold_on_strong_risk: boolean };

const selectClass = 'h-11 min-w-36 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]';
const sortOptions: [string, string][] = [['created_at', 'Signed up'], ['qualified_at', 'Qualified'], ['qualifying_minor', 'Spent'], ['status', 'Status'], ['risk_level', 'Risk']];
const riskClass: Record<string, string> = {
    strong: 'bg-rose-50 text-rose-700 ring-rose-200',
    weak: 'bg-amber-50 text-amber-700 ring-amber-200',
};

const memberCell = (member: ReferralMember | null) => member
    ? <><p className="text-sm text-slate-700">{member.name ?? `User #${member.id}`}</p><p className="mt-1 text-[10px] text-slate-400">{member.phone ?? `User #${member.id}`}</p></>
    : <span className="text-sm text-slate-400">Removed</span>;

export default function ReferralIndex({ referrals, filters, metrics, settings, can }: Props) {
    const [tab, setTab] = useState<'referrals' | 'settings'>(new URLSearchParams(window.location.search).get('tab') === 'settings' ? 'settings' : 'referrals');
    const [search, setSearch] = useState(filters.search ?? '');
    const [status, setStatus] = useState(filters.status ?? '');
    const [rewardStatus, setRewardStatus] = useState(filters.reward_status ?? '');
    const [openCase, setOpenCase] = useState(filters.open_case === '1');
    const [suspicious, setSuspicious] = useState(filters.suspicious === '1');
    const [playQualified, setPlayQualified] = useState(filters.play_qualified === '1');
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const [sort, setSort] = useState(filters.sort ?? 'created_at');
    const [direction, setDirection] = useState(filters.direction ?? 'desc');
    const apply = (event?: FormEvent) => {
        event?.preventDefault();
        router.get('/admin/referrals', {
            search: search.trim() || undefined, status: status || undefined, reward_status: rewardStatus || undefined,
            open_case: openCase ? 1 : undefined, suspicious: suspicious ? 1 : undefined, play_qualified: playQualified ? 1 : undefined, from: from || undefined, to: to || undefined,
            sort, direction, per_page: filters.per_page,
        }, { preserveState: true, preserveScroll: true, replace: true });
    };
    const clear = () => router.get('/admin/referrals', {}, { replace: true });

    const form = useForm<SettingsForm>({
        rewards_enabled: settings.rewards_enabled,
        monthly_cap: settings.monthly_cap,
        lifetime_cap: settings.lifetime_cap ?? '',
        hold_on_strong_risk: settings.hold_on_strong_risk,
    });
    const [confirming, setConfirming] = useState(false);
    const [dialogError, setDialogError] = useState<string | undefined>();
    const monthly = Number(form.data.monthly_cap);
    const lifetimeText = String(form.data.lifetime_cap).trim();
    const lifetime = lifetimeText === '' ? null : Number(lifetimeText);
    const monthlyInvalid = String(form.data.monthly_cap).trim() === '' || !Number.isInteger(monthly) || monthly < 0 || monthly > 1000;
    const lifetimeInvalid = lifetime !== null && (!Number.isInteger(lifetime) || lifetime < 1 || lifetime > 100000);
    const sendSettings = () => {
        setDialogError(undefined);
        form.transform((data) => ({
            rewards_enabled: data.rewards_enabled, monthly_cap: Number(data.monthly_cap),
            lifetime_cap: String(data.lifetime_cap).trim() === '' ? null : Number(data.lifetime_cap), hold_on_strong_risk: data.hold_on_strong_risk,
        }));
        // A redirect to the identity check (expired step-up) also counts as a successful visit, so only a redirect back here closes the dialog.
        form.patch('/admin/referrals/settings', {
            preserveScroll: true,
            onSuccess: (page) => {
                if (page.component === 'Admin/Referrals/Index') setConfirming(false);
                else if (!page.component.startsWith('Admin/Mfa/')) setDialogError('Not saved.');
            },
            onError: (errors) => setDialogError(Object.values(errors)[0] || 'Not saved.'),
        });
    };
    const onOff = (value: boolean) => value ? 'On' : 'Off';
    const metricCards: [string, string, string][] = [
        ['Friends invited', count(metrics.invited), 'Signed up with a referral code'],
        ['Qualified', count(metrics.qualified), `Spent ${rupees(settings.threshold_minor)} on coins`],
        ['Coins credited', count(metrics.coinsCredited), metrics.coinsReversed > 0 ? `${count(metrics.coinsReversed)} coins taken back since` : 'Reward coins paid to referrers'],
        ['Pending review', count(metrics.pendingReview), 'Rewards waiting for an admin'],
        ['Open cases', count(metrics.openCases), 'Reversals and disputes to follow up'],
    ];

    return <AdminLayout><Head title="Referrals" /><div className="space-y-6">
        <div><p className="text-sm font-medium text-[#705caa]">Finance operations</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Referrals</h1><p className="mt-2 text-sm text-slate-500">Members who invited friends with their referral code, the reward each friend earned, and anything that needs review.</p></div>
        <section aria-label="Referral summary" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">{metricCards.map(([label, value, hint]) => <article key={label} className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">{label}</p><p className="mt-2 text-2xl font-semibold text-[#24134b]">{value}</p><p className="mt-1 text-xs text-slate-400">{hint}</p></article>)}</section>
        <nav aria-label="Referral sections" className="flex flex-wrap gap-2">{([['referrals', 'Referrals'], ['settings', 'Settings']] as const).map(([key, label]) => <button key={key} type="button" aria-current={tab === key ? 'page' : undefined} onClick={() => setTab(key)} className={tab === key ? 'rounded-xl bg-violet-700 px-4 py-2 text-sm font-semibold text-white' : 'rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600'}>{label}</button>)}</nav>
        {tab === 'referrals' && <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel"><form noValidate onSubmit={apply} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4">
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500"><span>Search</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Code, name or phone" className="h-11 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156] shadow-sm placeholder:text-slate-400 focus-visible:outline-violet-300" /></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Status<select value={status} onChange={(event) => setStatus(event.target.value)} className={selectClass}><option value="">All statuses</option><option value="pending">In progress</option><option value="qualified">Qualified</option></select></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Reward<select value={rewardStatus} onChange={(event) => setRewardStatus(event.target.value)} className={selectClass}><option value="">Any reward</option><option value="none">No reward yet</option>{Object.entries(rewardStatusLabels).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">From<AdminDatePicker ariaLabel="From date" value={from} max={to || undefined} onChange={setFrom} /></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">To<AdminDatePicker ariaLabel="To date" value={to} min={from || undefined} max={new Date().toISOString().slice(0, 10)} onChange={setTo} /></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Sort by<select value={sort} onChange={(event) => setSort(event.target.value)} className={selectClass}>{sortOptions.map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></label>
            <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Order<select value={direction} onChange={(event) => setDirection(event.target.value)} className="h-11 min-w-28 rounded-xl border border-[#e9e5f5] bg-white px-3 text-[13px] font-medium text-[#3b3156]"><option value="desc">Newest first</option><option value="asc">Oldest first</option></select></label>
            <label className="flex h-11 items-center gap-2 text-[13px] font-semibold text-slate-600"><input type="checkbox" checked={openCase} onChange={(event) => setOpenCase(event.target.checked)} className="size-4 accent-violet-700" />Open case</label>
            <label className="flex h-11 items-center gap-2 text-[13px] font-semibold text-slate-600"><input type="checkbox" checked={suspicious} onChange={(event) => setSuspicious(event.target.checked)} className="size-4 accent-violet-700" />Suspicious</label>
            <label className="flex h-11 items-center gap-2 text-[13px] font-semibold text-slate-600"><input type="checkbox" checked={playQualified} onChange={(event) => setPlayQualified(event.target.checked)} className="size-4 accent-violet-700" />Google Play</label>
            <div className="admin-table-toolbar-actions"><button className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white">Apply</button><button type="button" onClick={clear} className="h-10 rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600">Clear</button></div>
        </form>
            <div role="region" aria-label="Referrals table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[1000px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">Code</th><th className="px-4 py-3">Referrer</th><th className="px-4 py-3">Friend</th><th className="px-4 py-3">Spent</th><th className="px-4 py-3">Reward</th><th className="px-4 py-3">Case</th><th className="px-4 py-3">Risk</th><th className="px-4 py-3">Signed up</th><th className="px-5 py-3 text-right">Actions</th></tr></thead>
                <tbody className="divide-y divide-slate-100">{referrals.data.map((row) => <tr key={row.id} className="hover:bg-violet-50/35">
                    <td className="px-5 py-4"><p className="font-mono text-sm font-semibold text-slate-700">{row.code ?? '—'}</p>{!row.codeActive && <p className="mt-1 text-[10px] font-semibold text-rose-600">Code disabled</p>}<p className="mt-1 text-[10px] capitalize text-slate-400">{row.source}</p></td>
                    <td className="px-4 py-4">{memberCell(row.referrer)}</td>
                    <td className="px-4 py-4">{memberCell(row.friend)}</td>
                    <td className="px-4 py-4 text-sm tabular-nums text-slate-600"><p className="font-semibold text-slate-700">{rupees(Math.min(row.qualifyingMinor, row.thresholdMinor))} <span className="font-normal text-slate-400">of {rupees(row.thresholdMinor)}</span></p><div aria-hidden="true" className="mt-1.5 h-1.5 w-28 overflow-hidden rounded-full bg-slate-100"><div className="h-full rounded-full bg-violet-500" style={{ width: `${Math.min(100, Math.floor((row.qualifyingMinor / Math.max(1, row.thresholdMinor)) * 100))}%` }} /></div></td>
                    <td className="px-4 py-4">{row.rewardStatus ? <><AdminTableStatus status={rewardStatusLabels[row.rewardStatus] ?? row.rewardStatus} />{row.playQualified && <span className="ml-1.5 inline-flex rounded-full bg-sky-50 px-2 py-1 text-[10px] font-semibold text-sky-700 ring-1 ring-inset ring-sky-200">Google Play</span>}{row.rewardCoins !== null && <p className="mt-1 text-[10px] text-slate-400">{count(row.rewardCoins)} coins</p>}</> : <span className="text-xs text-slate-400">No reward yet</span>}</td>
                    <td className="px-4 py-4">{row.caseStatus ? <span className={`inline-flex rounded-full px-2.5 py-1 text-[11px] font-medium capitalize ring-1 ring-inset ${row.caseStatus === 'open' ? 'bg-amber-50 text-amber-700 ring-amber-200' : 'bg-slate-50 text-slate-600 ring-slate-200'}`}>{row.caseStatus}</span> : <span className="text-xs text-slate-400">—</span>}</td>
                    <td className="px-4 py-4">{row.riskLevel !== 'none' ? <><span className={`inline-flex rounded-full px-2.5 py-1 text-[11px] font-medium capitalize ring-1 ring-inset ${riskClass[row.riskLevel] ?? ''}`}>{row.riskLevel} risk</span>{row.suspicious && <span className="ml-1.5 inline-flex rounded-full bg-rose-600 px-2 py-1 text-[10px] font-semibold uppercase text-white">Suspicious</span>}<ul className="mt-1.5 space-y-0.5 text-[10px] text-slate-500">{row.riskFlags.map((flag) => <li key={flag}>{riskFlagLabels[flag] ?? flag}</li>)}</ul></> : <span className="text-xs text-slate-400">None</span>}</td>
                    <td className="px-4 py-4 text-xs text-slate-500">{when(row.createdAt)}</td>
                    <td className="px-5 py-4 text-right"><Link href={`/admin/referrals/${row.id}`} aria-label={`Review referral ${row.id}`} title="Review referral" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></Link></td>
                </tr>)}{!referrals.data.length && <tr><td colSpan={9} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><UserPlus className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">No referrals found</p><p className="mt-1 text-xs text-slate-400">Referrals appear when a new member signs up with a referral code.</p></td></tr>}</tbody></table></div>
            <AdminTablePagination pagination={referrals} defaultPerPage={20} pageSizes={[20, 50]} label="Referral pages" />
        </section>}
        {tab === 'settings' && <form noValidate onSubmit={(event) => { event.preventDefault(); if (monthlyInvalid || lifetimeInvalid) return; setDialogError(undefined); setConfirming(true); }} className="space-y-5 rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm sm:p-6 lg:p-7">
            <p className="text-sm text-slate-500">These settings apply to rewards decided from now on. Every reward is reviewed and approved by an admin before coins are credited; these switches only add a reason the admin sees. Rewards already created are not changed.</p>
            <div className="grid gap-4 xl:grid-cols-2">
                <label className="flex h-full items-start justify-between gap-4 rounded-xl border border-slate-100 p-4"><span><strong className="block text-sm text-slate-800">Rewards enabled</strong><small className="mt-1 block text-xs text-slate-500">When off, rewards still wait for admin approval and are marked as created while rewards were switched off.</small></span><input type="checkbox" disabled={!can.settings} checked={form.data.rewards_enabled} onChange={(event) => form.setData('rewards_enabled', event.target.checked)} className="mt-1 size-5 shrink-0 accent-violet-700" /></label>
                <label className="flex h-full items-start justify-between gap-4 rounded-xl border border-slate-100 p-4"><span><strong className="block text-sm text-slate-800">Hold rewards on strong fraud signals</strong><small className="mt-1 block text-xs text-slate-500">Shared device, UPI id, payer phone or email with the referrer adds a strong-risk reason to the reward waiting for approval.</small></span><input type="checkbox" disabled={!can.settings} checked={form.data.hold_on_strong_risk} onChange={(event) => form.setData('hold_on_strong_risk', event.target.checked)} className="mt-1 size-5 shrink-0 accent-violet-700" /></label>
            </div>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <label className="grid min-w-0 content-start gap-1.5 text-sm font-semibold text-slate-700">Monthly reward cap<span className="relative"><input type="number" min={0} max={1000} disabled={!can.settings} aria-invalid={monthlyInvalid || Boolean(form.errors.monthly_cap)} value={form.data.monthly_cap} onChange={(event) => form.setData('monthly_cap', event.target.value)} className="h-11 w-full rounded-xl border border-[#e9e5f5] px-3 pr-20 text-sm font-medium focus-visible:outline-violet-300" /><span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs font-normal text-slate-400">per referrer</span></span><small className="font-normal text-slate-500">Calendar month, India time. 0 marks every reward as over the cap (a warning for the admin).</small>{(monthlyInvalid || form.errors.monthly_cap) && <small role="alert" className="text-rose-600">{form.errors.monthly_cap ?? 'Enter a whole number from 0 to 1000.'}</small>}</label>
                <label className="grid min-w-0 content-start gap-1.5 text-sm font-semibold text-slate-700">Lifetime reward cap<span className="relative"><input type="number" min={1} max={100000} placeholder="No limit" disabled={!can.settings} aria-invalid={lifetimeInvalid || Boolean(form.errors.lifetime_cap)} value={form.data.lifetime_cap} onChange={(event) => form.setData('lifetime_cap', event.target.value)} className="h-11 w-full rounded-xl border border-[#e9e5f5] px-3 pr-20 text-sm font-medium focus-visible:outline-violet-300" /><span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs font-normal text-slate-400">per referrer</span></span><small className="font-normal text-slate-500">Leave empty for no limit.</small>{(lifetimeInvalid || form.errors.lifetime_cap) && <small role="alert" className="text-rose-600">{form.errors.lifetime_cap ?? 'Enter a whole number from 1 to 100000, or leave empty.'}</small>}</label>
                <div className="grid min-w-0 content-start gap-1.5 text-sm font-semibold text-slate-700">Spend threshold<p className="flex h-11 items-center rounded-xl border border-slate-100 bg-slate-50 px-3 text-sm font-medium text-slate-600">{rupees(settings.threshold_minor)}</p><small className="font-normal text-slate-500">Fixed. Amount a friend must have paid.</small></div>
                <div className="grid min-w-0 content-start gap-1.5 text-sm font-semibold text-slate-700">Reward<p className="flex h-11 items-center rounded-xl border border-slate-100 bg-slate-50 px-3 text-sm font-medium text-slate-600">{count(settings.reward_coins)} coins</p><small className="font-normal text-slate-500">Fixed. Paid once per friend.</small></div>
            </div>
            {form.errors.rewards_enabled && <p role="alert" className="text-sm text-rose-600">{form.errors.rewards_enabled}</p>}
            {can.settings
                ? <footer className="flex flex-col justify-end gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center"><button disabled={form.processing || monthlyInvalid || lifetimeInvalid} className="inline-flex h-11 w-full shrink-0 items-center justify-center gap-2 rounded-xl bg-violet-700 px-5 text-sm font-semibold text-white hover:bg-violet-800 disabled:opacity-60 sm:w-auto"><Save className="size-4" />{form.processing ? 'Saving…' : 'Save settings'}</button></footer>
                : <p className="border-t border-slate-100 pt-4 text-xs text-slate-400">You can view these settings but not change them.</p>}
        </form>}
        {confirming && <AdminConfirmDialog
            title="Save referral settings?"
            description={<><p>These rules apply to rewards decided from now on.</p><ul className="mt-2 space-y-0.5 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><li><strong>Rewards:</strong> {onOff(form.data.rewards_enabled)}</li><li><strong>Hold on strong fraud signals:</strong> {onOff(form.data.hold_on_strong_risk)}</li><li><strong>Monthly cap:</strong> {monthly === 0 ? '0 (every reward is marked over the cap)' : count(monthly)}</li><li><strong>Lifetime cap:</strong> {lifetime === null ? 'No limit' : count(lifetime)}</li></ul></>}
            confirmLabel="Save settings" tone="warning" processing={form.processing} error={dialogError} onConfirm={sendSettings} onCancel={() => { setConfirming(false); setDialogError(undefined); }} />}
    </div></AdminLayout>;
}
