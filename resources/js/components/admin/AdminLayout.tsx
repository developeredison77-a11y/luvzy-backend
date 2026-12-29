import { Link, router, usePage } from '@inertiajs/react';
import { BanknoteArrowDown, Bell, BellRing, Camera, ChevronDown, ClipboardList, Coins, FileWarning, LayoutDashboard, LayoutGrid, KeyRound, LogOut, Menu, Moon, Search, Settings, Shield, ShieldAlert, UserRound, Users, WalletCards, type LucideIcon, X, BadgeDollarSign, ChartLine, Sparkles, PhoneCall, ReceiptText, Mail, Webhook, Gift, Landmark, Zap, MessagesSquare, MessageCircle, UserPlus, Smartphone } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import ChildSafetyAlerts from '@/components/admin/ChildSafetyAlerts';
import FlashToast from '@/components/admin/FlashToast';
import type { SharedPageProps } from '@/types/admin';

type NavigationItem = { label: string; href: string; Icon: LucideIcon; permission?: string; badge?: keyof SharedPageProps['navigationCounts']; /** Other URL prefixes that belong to this item, so it stays highlighted on its sub-pages. */ alsoActiveOn?: string[]; /** URL prefixes that never highlight this item, because a sibling item owns them. */ notActiveOn?: string[] };
type NavigationGroup = { label: string; Icon?: LucideIcon; collapsible?: boolean; items: NavigationItem[] };

const navigationGroups: NavigationGroup[] = [
    { label: 'Overview', items: [{ label: 'Dashboard', href: '/admin/dashboard', Icon: LayoutDashboard, permission: 'dashboard.view' }] },
    { label: 'Accounts Analytics', items: [{ label: 'Accounts Analytics', href: '/admin/accounts-analytics', Icon: ChartLine, permission: 'accounts_analytics.view' }] },
    { label: 'User Management', Icon: Users, collapsible: true, items: [
        { label: 'Users', href: '/admin/users', Icon: Users, permission: 'users.view' },
        { label: 'Profile Photo Review', href: '/admin/profile-image-reviews', Icon: Camera, permission: 'users.profile.moderate', badge: 'profileImageReviews' },
        { label: 'Stories & Moderation', href: '/admin/stories', Icon: Camera, permission: 'stories.view', badge: 'pendingStories' },
        { label: 'Story Settings', href: '/admin/stories/settings', Icon: Settings, permission: 'stories.settings.manage' },
    ] },
    { label: 'Host Management', Icon: UserRound, collapsible: true, items: [
        { label: 'Hosts', href: '/admin/hosts', Icon: UserRound, permission: 'users.view', badge: 'pendingHostVerifications' },
        { label: 'Bank Account Submissions', href: '/admin/payout-accounts', Icon: Landmark, permission: 'withdrawals.review' },
        { label: 'Host Plans', href: '/admin/host-plans', Icon: BadgeDollarSign, permission: 'host_plans.manage' },
        { label: 'Calls', href: '/admin/calls', Icon: PhoneCall, permission: 'calls.view' },
    ] },
    { label: 'Finance', Icon: WalletCards, collapsible: true, items: [
        { label: 'Coin Purchases', href: '/admin/payments', Icon: ReceiptText, permission: 'payments.view', notActiveOn: ['/admin/payments/webhooks'] },
        { label: 'Withdrawals', href: '/admin/withdrawals', Icon: BanknoteArrowDown, permission: 'withdrawals.review', badge: 'withdrawals' },
        { label: 'Wallet Ledger', href: '/admin/wallets', Icon: WalletCards, permission: 'wallets.view' },
        { label: 'Coin Packages', href: '/admin/coin-packages', Icon: Coins, permission: 'coin_packages.manage' },
        { label: 'Coin Economy & Revenue', href: '/admin/coin-economy', Icon: BadgeDollarSign, permission: 'coin_revenue.manage' },
        { label: 'Featured Spotlight', href: '/admin/spotlight?tab=bookings', Icon: Sparkles, permission: 'spotlight.view' },
        { label: 'Gift Management', href: '/admin/gift-catalog', Icon: Gift, permission: 'gifts.view' },
        { label: 'Gift Transactions', href: '/admin/gifts', Icon: Gift, permission: 'gifts.view' },
        { label: 'Referrals', href: '/admin/referrals', Icon: UserPlus, permission: 'referrals.view' },
        { label: 'Payment Webhooks', href: '/admin/payments/webhooks', Icon: Webhook, permission: 'payments.view' },
    ] },
    { label: 'Trust & Safety', Icon: ShieldAlert, collapsible: true, items: [
        { label: 'User Reports', href: '/admin/reports', Icon: FileWarning, permission: 'reports.review', badge: 'userReports' },
        { label: 'Story Reports', href: '/admin/story-reports', Icon: FileWarning, permission: 'reports.review', badge: 'storyReports' },
        { label: 'Child Safety Reports', href: '/admin/child-safety-reports', Icon: ShieldAlert, permission: 'reports.child_safety.review', badge: 'childSafetyReports' },
        { label: 'Contact Requests', href: '/admin/contact-requests', Icon: Mail, permission: 'support.manage', badge: 'supportChats' },
    ] },
    { label: 'Communication', Icon: MessagesSquare, collapsible: true, items: [
        { label: 'Chat Monitoring', href: '/admin/chat-monitoring', Icon: MessageCircle, permission: 'conversations.view' },
    ] },
    { label: 'Administration', Icon: Settings, collapsible: true, items: [
        { label: 'Automatic Notifications', href: '/admin/notifications/automatic', Icon: Zap, permission: 'notifications.automatic.manage' },
        { label: 'Campaigns & Templates', href: '/admin/notification-templates', Icon: BellRing, permission: 'notifications.templates.manage' },
        { label: 'Administrators', href: '/admin/administrators', Icon: Shield, permission: 'admins.manage' },
        { label: 'Audit Logs', href: '/admin/audit-logs', Icon: ClipboardList, permission: 'audit_logs.view' },
        { label: 'App Settings', href: '/admin/app-settings', Icon: Smartphone, permission: 'app_settings.view' },
    ] },
];

const matchesNavigationPrefix = (currentPath: string, prefix: string) => currentPath === prefix || currentPath.startsWith(`${prefix}/`);

function findActiveNavigationHref(groups: NavigationGroup[], currentPath: string): string | null {
    let activeHref: string | null = null;
    let longestMatch = 0;

    for (const group of groups) {
        for (const item of group.items) {
            if ((item.notActiveOn ?? []).some((prefix) => matchesNavigationPrefix(currentPath, prefix))) continue;

            const prefixes = [item.href.split('?')[0], ...(item.alsoActiveOn ?? [])];
            const matchLength = prefixes.reduce((longest, prefix) => matchesNavigationPrefix(currentPath, prefix) ? Math.max(longest, prefix.length) : longest, 0);

            if (matchLength > longestMatch) {
                longestMatch = matchLength;
                activeHref = item.href;
            }
        }
    }

    return activeHref;
}

const toNavigationGroupSlug = (label: string) => label.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/(^-|-$)/g, '');

function AdminBrand({ compact = false }: { compact?: boolean }) {
    return <div className={`flex min-w-0 items-center ${compact ? 'justify-center' : ''}`}>
        <img
            src={compact ? '/images/default/transparent-logo.png' : '/images/default/transparent-full-logo.png'}
            alt="Luvzy"
            className={compact ? 'size-9 shrink-0 rounded-lg object-cover' : 'h-12 w-full object-contain'}
        />
    </div>;
}

export default function AdminLayout({ children }: { children: React.ReactNode }) {
    const page = usePage<SharedPageProps>();
    const { auth, flash, navigationCounts } = page.props;
    const { url } = page;
    const [collapsed, setCollapsed] = useState(() => {
        try {
            return typeof window !== 'undefined' && window.localStorage.getItem('luvzy-admin-sidebar-collapsed') === 'true';
        } catch {
            return false;
        }
    });
    const [mobileOpen, setMobileOpen] = useState(false);
    const [profileMenuOpen, setProfileMenuOpen] = useState(false);
    const [pageSearch, setPageSearch] = useState('');
    const pageSearchRef = useRef<HTMLInputElement>(null);
    const profileMenuRef = useRef<HTMLDivElement>(null);
    const profileButtonRef = useRef<HTMLButtonElement>(null);
    const mobileMenuButtonRef = useRef<HTMLButtonElement>(null);
    const mobileCloseButtonRef = useRef<HTMLButtonElement>(null);
    const name = auth.admin?.name ?? 'Administrator';
    const initials = name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]).join('').toUpperCase();

    const visibleNavigationGroups = navigationGroups.map((group) => ({
        ...group,
        items: group.items.filter((item) => !item.permission || auth.admin?.permissions.includes(item.permission)),
    })).filter((group) => group.items.length > 0);

    const canManageNotifications = auth.admin?.permissions.includes('notifications.templates.manage') ?? false;
    const pageSearchResults = visibleNavigationGroups.flatMap((group) => group.items).filter((item) => item.label.toLowerCase().includes(pageSearch.trim().toLowerCase()));

    const currentPath = url.split('?')[0];
    const activeNavigationHref = findActiveNavigationHref(visibleNavigationGroups, currentPath);
    const activeGroup = activeNavigationHref ? visibleNavigationGroups.find((group) => group.items.some((item) => item.href === activeNavigationHref)) : undefined;
    const activeGroupLabel = activeGroup?.collapsible ? activeGroup.label : undefined;
    const [openGroups, setOpenGroups] = useState<Set<string>>(() => new Set(activeGroupLabel ? [activeGroupLabel] : []));

    useEffect(() => {
        try {
            window.localStorage.setItem('luvzy-admin-sidebar-collapsed', String(collapsed));
        } catch {
            // Sidebar state remains usable when browser storage is unavailable.
        }
    }, [collapsed]);

    useEffect(() => {
        if (activeGroupLabel) {
            setOpenGroups(new Set([activeGroupLabel]));
        }
    }, [activeGroupLabel]);

    useEffect(() => {
        if (!mobileOpen) return;

        const previousOverflow = document.body.style.overflow;
        const previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        document.body.style.overflow = 'hidden';
        mobileCloseButtonRef.current?.focus();

        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                setMobileOpen(false);
                return;
            }

            if (event.key !== 'Tab') return;
            const panel = document.getElementById('admin-mobile-navigation');
            const focusable = panel?.querySelectorAll<HTMLElement>('a[href], button:not(:disabled)');
            if (!focusable?.length) return;
            const first = focusable[0];
            const last = focusable[focusable.length - 1];

            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        };

        document.addEventListener('keydown', onKeyDown);

        return () => {
            document.body.style.overflow = previousOverflow;
            document.removeEventListener('keydown', onKeyDown);
            mobileMenuButtonRef.current?.focus();
            if (!mobileMenuButtonRef.current) previousFocus?.focus();
        };
    }, [mobileOpen]);

    useEffect(() => {
        if (!profileMenuOpen) return;

        const closeOnOutsideClick = (event: PointerEvent) => {
            if (event.target instanceof Node && !profileMenuRef.current?.contains(event.target)) {
                setProfileMenuOpen(false);
            }
        };
        const closeOnEscape = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                setProfileMenuOpen(false);
                profileButtonRef.current?.focus();
            }
        };

        document.addEventListener('pointerdown', closeOnOutsideClick);
        document.addEventListener('keydown', closeOnEscape);
        return () => {
            document.removeEventListener('pointerdown', closeOnOutsideClick);
            document.removeEventListener('keydown', closeOnEscape);
        };
    }, [profileMenuOpen]);

    useEffect(() => {
        const handleShortcut = (event: KeyboardEvent) => {
            if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                pageSearchRef.current?.focus();
            }

            if (event.key === 'Escape') setPageSearch('');
        };

        window.addEventListener('keydown', handleShortcut);

        return () => window.removeEventListener('keydown', handleShortcut);
    }, []);

    const pageSearchBar = <form noValidate
        role="search"
        className="relative hidden w-full max-w-[560px] flex-1 md:block"
        onSubmit={(event) => {
            event.preventDefault();
            const firstResult = pageSearchResults[0];
            if (firstResult) {
                setPageSearch('');
                router.visit(firstResult.href);
            }
        }}
    >
        <Search aria-hidden="true" className="pointer-events-none absolute left-3.5 top-1/2 size-[17px] -translate-y-1/2 text-slate-400" />
        <input
            ref={pageSearchRef}
            type="search"
            aria-label="Search admin pages"
            aria-keyshortcuts="Control+K Meta+K"
            aria-expanded={Boolean(pageSearch)}
            aria-controls="admin-page-search-results"
            value={pageSearch}
            onChange={(event) => setPageSearch(event.target.value)}
            placeholder="Search admin pages…"
            className="h-11 w-full rounded-full border border-[#e9e5f5] bg-white pl-12 pr-16 text-sm text-slate-700 placeholder:text-slate-400 focus:border-violet-300 focus:outline-none focus:ring-4 focus:ring-violet-100"
        />
        <kbd className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 rounded-md border border-slate-200 bg-white px-1.5 py-0.5 text-[10px] font-medium text-slate-400">⌘ K</kbd>
        {pageSearch && <div id="admin-page-search-results" role="listbox" aria-label="Matching admin pages" className="absolute left-0 right-0 top-[calc(100%+8px)] z-50 overflow-hidden rounded-xl border border-violet-100 bg-white p-1.5 shadow-xl shadow-violet-950/10">
            {pageSearchResults.length ? pageSearchResults.map(({ label, href, Icon }) => <Link
                key={href}
                href={href}
                role="option"
                aria-selected="false"
                onClick={() => setPageSearch('')}
                className="flex min-h-10 items-center gap-3 rounded-lg px-3 text-sm font-medium text-slate-700 hover:bg-violet-50 hover:text-violet-800"
            ><Icon aria-hidden="true" className="size-4 text-violet-600" />{label}</Link>) : <p className="px-3 py-3 text-xs text-slate-500">No pages match that search.</p>}
        </div>}
        <button type="submit" className="sr-only">Open first matching admin page</button>
    </form>;

    const toggleGroup = (label: string) => {
        setOpenGroups((current) => {
            const next = new Set(current);
            if (next.has(label)) {
                next.delete(label);
            } else {
                next.add(label);
            }
            return next;
        });
    };

    const renderItemLink = (item: NavigationItem, compact: boolean, variant: 'default' | 'child') => {
        const { label, href, Icon, badge } = item;
        const active = activeNavigationHref === href;
        const count = badge ? navigationCounts?.[badge] ?? 0 : 0;
        const showBadge = count > 0;
        const tooltip = showBadge ? `${label} · ${count} pending` : label;

        return <Link
            key={href}
            href={href}
            aria-current={active ? 'page' : undefined}
            aria-label={compact ? tooltip : undefined}
            onClick={() => setMobileOpen(false)}
            title={compact ? tooltip : undefined}
            className={`flex ${variant === 'child' ? 'min-h-10' : 'min-h-11'} items-center gap-3 rounded-xl px-3 text-sm font-semibold transition-colors ${active ? 'bg-violet-400/15 text-white shadow-[inset_3px_0_0_#a78bfa]' : 'text-white/65 hover:bg-white/[.07] hover:text-white'} ${compact ? 'relative justify-center' : ''}`}
        >
            <Icon aria-hidden="true" className={`${variant === 'child' ? 'size-4' : 'size-[18px]'} shrink-0 ${active ? 'text-violet-200' : ''}`} />
            {!compact && <span className="truncate">{label}</span>}
            {showBadge && <span title={`${count} pending`} className={`inline-flex min-w-5 items-center justify-center rounded-full bg-violet-300/20 px-1.5 text-[10px] font-bold leading-5 text-violet-100 ${compact ? 'absolute -right-1 -top-1 min-w-4 bg-violet-400 px-1 leading-4 text-white' : 'ml-auto'}`}>{count > 99 ? '99+' : count}</span>}
        </Link>;
    };

    const renderNavigation = (compact: boolean, idPrefix: string) => {
        if (compact) {
            return (
                <nav aria-label="Administration" className="space-y-1 px-3">
                    {visibleNavigationGroups.map((group, groupIndex) => <div key={group.label}>
                        {groupIndex > 0 && <div aria-hidden="true" className="my-2 h-px bg-white/10 mx-2" />}
                        <div className="space-y-1">{group.items.map((item) => renderItemLink(item, true, 'default'))}</div>
                    </div>)}
                </nav>
            );
        }

        const directGroups = visibleNavigationGroups.filter((group) => !group.collapsible);
        const collapsibleGroups = visibleNavigationGroups.filter((group) => group.collapsible);

        return (
            <nav aria-label="Administration" className="space-y-5 px-3">
                {directGroups.map((group) => <section key={group.label}>
                    <p className="px-3 pb-2 text-[10px] font-bold uppercase tracking-[.18em] text-white/40">{group.label}</p>
                    <div className="space-y-1">{group.items.map((item) => renderItemLink(item, false, 'default'))}</div>
                </section>)}
                <div className="space-y-1">
                    {collapsibleGroups.map((group) => {
                        const { label, Icon } = group;
                        const isOpen = openGroups.has(label);
                        const groupActive = activeGroupLabel === label;
                        const panelId = `admin-nav-group-${toNavigationGroupSlug(label)}-${idPrefix}`;
                        const badgeCount = group.items.reduce((total, item) => total + (item.badge ? navigationCounts?.[item.badge] ?? 0 : 0), 0);
                        const showGroupBadge = !isOpen && badgeCount > 0;

                        return <div key={label}>
                            <button
                                type="button"
                                aria-expanded={isOpen}
                                aria-controls={panelId}
                                onClick={() => toggleGroup(label)}
                                className={`flex min-h-11 w-full items-center gap-3 rounded-xl px-3 text-sm font-semibold transition-colors ${groupActive ? 'text-white' : 'text-white/65 hover:bg-white/[.07] hover:text-white'}`}
                            >
                                {Icon && <Icon aria-hidden="true" className={`size-[18px] shrink-0 ${groupActive ? 'text-violet-200' : ''}`} />}
                                {/* Typography sits on the span: the global unlayered `button { font: inherit }` rule overrides utility classes on the button. */}
                                <span className="truncate text-sm font-semibold">{label}</span>
                                {showGroupBadge && <span title={`${badgeCount} pending`} className="inline-flex min-w-5 items-center justify-center rounded-full bg-violet-300/20 px-1.5 text-[10px] font-bold leading-5 text-violet-100 ml-auto">{badgeCount > 99 ? '99+' : badgeCount}</span>}
                                <ChevronDown aria-hidden="true" className={`size-4 shrink-0 transition-transform duration-200 ${isOpen ? 'rotate-0' : '-rotate-90'} ${showGroupBadge ? '' : 'ml-auto'}`} />
                            </button>
                            <div
                                id={panelId}
                                aria-hidden={!isOpen}
                                inert={!isOpen}
                                className={`grid transition-[grid-template-rows] duration-200 ease-out ${isOpen ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]'}`}
                            >
                                <div className="overflow-hidden">
                                    <div className="ml-4 border-l border-white/10 pl-2 space-y-1 py-1">
                                        {group.items.map((item) => renderItemLink(item, false, 'child'))}
                                    </div>
                                </div>
                            </div>
                        </div>;
                    })}
                </div>
            </nav>
        );
    };

    return (
        <div className="admin-shell h-dvh overflow-hidden bg-[#392c4e] lg:flex lg:p-3">
            <a href="#main-content" className="sr-only z-50 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-violet-900 focus:not-sr-only focus:fixed focus:left-4 focus:top-4">Skip to main content</a>
            <aside className={`fixed inset-y-0 left-0 z-40 hidden flex-col bg-gradient-to-b from-[#17131f] via-[#261d39] to-[#312344] text-white ring-1 ring-white/10 transition-[width] duration-200 lg:inset-y-3 lg:left-3 lg:flex lg:rounded-2xl ${collapsed ? 'w-[76px]' : 'w-[252px]'}`}>
                <div className={`flex h-[76px] shrink-0 items-center border-b border-white/10 px-5 ${collapsed ? 'justify-center' : ''}`}><AdminBrand compact={collapsed} /></div>
                <div className="admin-sidebar-scroll min-h-0 flex-1 overflow-y-auto overscroll-contain py-5">{renderNavigation(collapsed, 'desk')}</div>
                <div className={`border-t border-white/10 p-3 ${collapsed ? 'flex justify-center' : ''}`}>
                    <div className={`flex min-w-0 items-center rounded-xl bg-white/6 ${collapsed ? 'flex-col gap-2 p-2' : 'gap-3 p-2.5'}`}>
                        <span title={collapsed ? `${name} · ${auth.admin?.email ?? ''}` : undefined} aria-label={collapsed ? `Signed in as ${name}, ${auth.admin?.email ?? ''}` : undefined} className="grid size-9 shrink-0 place-items-center rounded-full bg-violet-200 text-xs font-bold text-violet-950">{initials || 'A'}</span>
                        {!collapsed && <div className="min-w-0 flex-1"><p className="truncate text-xs font-semibold">{name}</p><p className="truncate text-[11px] text-white/45">{auth.admin?.email}</p></div>}
                        <button type="button" aria-label="Sign out" title="Sign out" onClick={() => router.post('/admin/logout')} className="grid size-9 shrink-0 cursor-pointer place-items-center rounded-lg text-white/60 transition-colors hover:bg-white/10 hover:text-white"><LogOut aria-hidden="true" className="size-4" /></button>
                    </div>
                </div>
            </aside>

            {mobileOpen && <div className="fixed inset-0 z-50 lg:hidden">
                <button type="button" aria-label="Close navigation" onClick={() => setMobileOpen(false)} className="absolute inset-0 bg-[#171128]/55" />
                <aside id="admin-mobile-navigation" role="dialog" aria-modal="true" aria-label="Admin navigation" className="relative flex h-full w-[min(84vw,300px)] flex-col bg-gradient-to-b from-[#17131f] via-[#261d39] to-[#312344] text-white shadow-2xl">
                    <div className="flex h-[76px] items-center justify-between border-b border-white/10 px-5"><AdminBrand /><button ref={mobileCloseButtonRef} type="button" aria-label="Close navigation" onClick={() => setMobileOpen(false)} className="grid size-11 shrink-0 place-items-center rounded-lg transition-colors hover:bg-white/10"><X aria-hidden="true" className="size-5" /></button></div>
                    <div className="admin-sidebar-scroll min-h-0 flex-1 overflow-y-auto overscroll-contain py-5">{renderNavigation(false, 'mob')}</div>
                    <div className="mt-auto flex min-w-0 items-center gap-3 border-t border-white/10 p-4">
                        <span className="grid size-9 shrink-0 place-items-center rounded-full bg-violet-200 text-xs font-bold text-violet-950">{initials || 'A'}</span>
                        <div className="min-w-0 flex-1"><p className="truncate text-xs font-semibold">{name}</p><p className="truncate text-[11px] text-white/55">{auth.admin?.email}</p></div>
                        <button type="button" aria-label="Sign out" onClick={() => router.post('/admin/logout')} className="grid size-11 shrink-0 cursor-pointer place-items-center rounded-lg transition-colors hover:bg-white/10"><LogOut aria-hidden="true" className="size-4" /></button>
                    </div>
                </aside>
            </div>}

            <div className={`flex h-full min-h-0 min-w-0 flex-1 flex-col overflow-hidden border border-[#e5e1eb] bg-[#f8f8fb] shadow-[0_18px_48px_-28px_rgba(8,5,18,.45)] transition-[margin] lg:rounded-2xl ${collapsed ? 'lg:ml-[88px]' : 'lg:ml-[264px]'}`}>
                <header className="relative z-30 flex h-[72px] shrink-0 items-center justify-between gap-4 border-b border-[#eee9f7] bg-white px-4 sm:px-7">
                    <div className="flex min-w-0 flex-1 items-center gap-5">
                        <button ref={mobileMenuButtonRef} type="button" aria-label="Open navigation" aria-controls="admin-mobile-navigation" aria-expanded={mobileOpen} onClick={() => setMobileOpen(true)} className="grid size-10 shrink-0 cursor-pointer place-items-center rounded-full border border-violet-200 text-slate-600 transition-colors hover:bg-violet-50 lg:hidden"><Menu aria-hidden="true" className="size-[18px]" /></button>
                        <button type="button" aria-label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'} onClick={() => setCollapsed((value) => !value)} className="hidden size-10 shrink-0 cursor-pointer place-items-center rounded-full border border-violet-200 text-slate-600 transition-colors hover:bg-violet-50 lg:grid"><LayoutGrid aria-hidden="true" className="size-[18px]" /></button>
                        {pageSearchBar}
                    </div>
                    <div className="flex shrink-0 items-center gap-2 sm:gap-2.5">
                        {canManageNotifications && <Link href="/admin/notification-templates" aria-label="Notification drafts" title="Notification drafts" aria-current={url.startsWith('/admin/notification-templates') ? 'page' : undefined} className="grid size-9 place-items-center rounded-full border border-violet-100 bg-white text-slate-600 transition-colors hover:border-violet-200 hover:bg-violet-50 hover:text-violet-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-500"><Bell aria-hidden="true" className="size-4" /></Link>}
                        <span aria-hidden="true" className="grid size-9 place-items-center rounded-full border border-violet-100 text-slate-600"><Moon className="size-4" /></span>
                        <span aria-hidden="true" className="grid size-9 place-items-center rounded-full border border-violet-100 text-slate-600"><Settings className="size-4" /></span>
                        <span aria-hidden="true" className="mx-1 h-7 w-px bg-slate-200" />
                        <div ref={profileMenuRef} className="relative">
                            <button
                                ref={profileButtonRef}
                                type="button"
                                aria-label={`Account menu for ${name}`}
                                aria-haspopup="menu"
                                aria-expanded={profileMenuOpen}
                                aria-controls="admin-profile-menu"
                                onClick={() => setProfileMenuOpen((open) => !open)}
                                className="grid size-9 cursor-pointer place-items-center rounded-full border border-violet-100 bg-white text-xs font-medium text-slate-700 transition-colors hover:border-violet-200 hover:bg-violet-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-500"
                            >{initials || 'A'}</button>
                            {profileMenuOpen && <div id="admin-profile-menu" role="menu" aria-label="Account menu" className="absolute right-0 top-[calc(100%+8px)] z-50 w-[min(18rem,calc(100vw-2rem))] overflow-hidden rounded-xl border border-violet-100 bg-white p-1.5 text-slate-800 shadow-xl shadow-violet-950/15">
                                <div className="flex items-center gap-3 px-2.5 py-3">
                                    <span aria-hidden="true" className="grid size-11 shrink-0 place-items-center rounded-full border border-violet-200 bg-violet-50 text-sm font-medium text-violet-900">{initials || 'A'}</span>
                                    <div className="min-w-0"><p className="truncate text-sm font-semibold">{name}</p><p className="truncate text-xs text-slate-500">{auth.admin?.email}</p><p className="mt-1 text-xs text-slate-500">Administrator</p></div>
                                </div>
                                <div className="border-t border-violet-100 pt-2">
                                    <Link href="/admin/security" role="menuitem" onClick={() => setProfileMenuOpen(false)} className="flex min-h-10 w-full cursor-pointer items-center gap-3 rounded-lg px-2.5 text-left text-sm font-medium text-slate-700 transition-colors hover:bg-violet-50 hover:text-violet-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500"><KeyRound aria-hidden="true" className="size-4" />Security</Link>
                                    <button type="button" role="menuitem" onClick={() => { setProfileMenuOpen(false); router.post('/admin/logout'); }} className="flex min-h-10 w-full cursor-pointer items-center gap-3 rounded-lg px-2.5 text-left text-sm font-medium text-slate-700 transition-colors hover:bg-violet-50 hover:text-violet-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500"><LogOut aria-hidden="true" className="size-4" />Log out</button>
                                </div>
                            </div>}
                        </div>
                    </div>
                </header>
                <FlashToast message={flash.error || flash.success} type={flash.error ? 'error' : 'success'} trigger={page} />
                {auth.admin?.permissions.includes('reports.child_safety.review') && <ChildSafetyAlerts />}
                <main id="main-content" className="mx-auto min-h-0 w-full max-w-[1680px] flex-1 overflow-y-auto overscroll-contain px-4 py-6 sm:px-7 sm:py-8">{children}</main>
            </div>
        </div>
    );
}
