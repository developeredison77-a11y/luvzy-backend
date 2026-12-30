import AdminLayout from '@/components/admin/AdminLayout';
import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import { AdminDetailField, AdminDetailPage, AdminDetailSection } from '@/components/admin/AdminDetailPage';
import UserProfileAvatar from '@/components/admin/UserProfileAvatar';
import { useAdminUserUpdates, useThrottledRun } from '@/components/admin/useAdminUserUpdates';
import { affectsUser } from '@/components/admin/userUpdates';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Activity, Ban, BookImage, Camera, Check, Clock3, CreditCard, Flag, Landmark, MessageCircle, Pencil, Phone, ShieldCheck, Sparkles, UserRound, Video, Wallet } from 'lucide-react';
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';

type Recent<T> = T[];
type Details = {
    account: { deletion: { status: string; source: string; requestedAt: string | null; erasedAt: string | null; retainUntil: string | null; violation: boolean; lastErrorCode: string | null } | null; orderNumber: number; presenceStatus: string; lastSeenAt: string | null; presenceStale: boolean; callReadiness?: { ready: boolean; reason: 'no_device' | 'notifications_denied' | 'call_alerts_blocked' | null } | null; presenceHistory: { from: string | null; to: string; source: string; admin: string | null; createdAt: string | null }[]; presenceHistoryHasMore?: boolean; isVerified: boolean; hostTerms?: { status: 'accepted' | 'required'; currentVersion: string; acceptedVersion: string | null; acceptedAt: string | null } | null; exploreVisible: boolean; earningsHeldAt?: string | null; earningsHoldReason?: string | null; earningsHoldDisputes?: { purchaseId: number; payerUserId: number; status: string; amountMinor: number; disputedAt: string | null }[]; coinSpendingPausedAt?: string | null; coinSpendingPauseReason?: string | null; notificationsEnabled: boolean; updatedAt: string | null; lastActiveAt: string | null; signInMethod: string };
    contactDetails: { phoneNumber: string | null; phoneVerifiedAt: string | null; email: string | null; emailVerifiedAt: string | null } | null;
    profileDetails: {
        dateOfBirth: string | null; dateOfBirthConfirmedAt?: string | null; dateOfBirthConfirmedBy?: number | null; dateOfBirthSource?: 'member' | 'registration' | 'backfill' | 'admin' | 'admin_edit' | null; age: number | null; bio: string | null; interests: string[]; notificationsEnabled: boolean;
        photo: { status: string | null; hasPendingPhoto: boolean; submittedAt: string | null; reviewedAt: string | null; reason: string | null };
    } | null;
    communication: {
        videoCallEnabled: boolean; audioCallEnabled: boolean; chatEnabled: boolean; isPaidHost: boolean;
        hostPlan: { name: string; selectedAt: string | null; videoCoinsPerMinute: number; audioCoinsPerMinute: number; chatMessageLimit: number; chatCoinsPerPackage: number; commissionPercentage: string } | null;
        planHistory: { name: string; selectedAt: string | null }[]; planHistoryHasMore?: boolean;
    };
    activity: Record<'likesSent' | 'likesReceived' | 'interestsSent' | 'interestsReceived' | 'blockedByThem' | 'blockedThem' | 'storyViews' | 'storyComments' | 'storyReactions' | 'notifications' | 'unreadNotifications', number>;
    wallet: {
        coins: { id: number; balance: number; isActive: boolean } | null;
        earnings: { id: number; balance: number; isActive: boolean } | null;
        recent: Recent<{ id: number; asset: string; direction: string; units: number; balanceAfter: number; description: string; createdAt: string | null }>;
        recentHasMore?: boolean;
    } | null;
    payments: { count: number; paidCount: number; paidMinor: number; refundedMinor: number; coinsBought: number; recent: Recent<{ id: number; package: string; coins: number; amountMinor: number; currency: string; status: string; createdAt: string | null }>; recentHasMore?: boolean } | null;
    withdrawals: {
        count: number; pendingCount: number; paidMinor: number;
        payoutAccount: { bankName: string | null; last4: string | null; verificationStatus: string | null } | null;
        recent: Recent<{ id: number; reference: string; amountMinor: number; currency: string; status: string; requestedAt: string | null }>;
        recentHasMore?: boolean;
    } | null;
    calls: { ratings: { count: number; average: number | null; skippedCount: number; distribution: Record<string, number>; recent: { id: number; callId: number; stars: number; comment: string | null; rater: { id: number; name: string } | null; createdAt: string | null }[] } | null; count: number; answeredCount: number; billedMinutes: number; coinsSpent: number; earningsPaise: number; recent: Recent<{ id: number; type: string; status: string; direction: string; otherUser: { id: number; name: string } | null; billedMinutes: number; active: boolean; createdAt: string | null }>; recentHasMore?: boolean } | null;
    chats: { conversations: number; messagesSent: number; messagesReceived: number } | null;
    stories: { count: number; byStatus: Record<string, number>; recent: Recent<{ id: number; mediaType: string; status: string; caption: string | null; createdAt: string | null }>; recentHasMore?: boolean } | null;
    reports: { against: number; openAgainst: number; made: number; storyReportsMade: number; recent: Recent<{ id: number; role: string; category: string; status: string; priority: string; createdAt: string | null }>; recentHasMore?: boolean } | null;
    spotlight: { count: number; coinsSpent: number; recent: Recent<{ id: number; reference: string; days: number; coins: number; status: string; createdAt: string | null }>; recentHasMore?: boolean } | null;
};

type Props = {
    user: {
        id: number; name: string; profileImageUrl: string | null; status: string; createdAt: string | null;
        contact: { email: string } | null;
        profile: { accountType: string | null; city: string | null; occupation: string | null } | null;
        statusHistory: { from: string; to: string; reason: string; actor: string; createdAt: string | null }[]; statusHistoryHasMore?: boolean;
    };
    details: Details;
    /** Every star rating this host received; null for members who are not hosts or without calls.view. */
    ratingList: RatingList | null;
    filters: Record<string, string>;
    can: { suspend: boolean; managePresence: boolean; manageVerification: boolean; manageNotifications: boolean; manageExploreVisibility: boolean; manageEarningsHold?: boolean; confirmDateOfBirth?: boolean; manageCoinSpending?: boolean; reviewProfileImages?: boolean; edit: boolean };
};

const formatDate = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const formatDay = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium' }).format(new Date(`${value}T00:00:00`)) : '—';
const presenceSourceLabels: Record<string, string> = { member: 'Member (app)', admin: 'Admin', missed_calls: 'Automatic: missed calls', session_ended: 'Signed out', no_ring_device: 'No phone that can ring' };
const callReadinessLabels: Record<string, string> = { no_device: 'No phone that can ring', notifications_denied: 'Notifications denied', call_alerts_blocked: 'Incoming calls category off' };
const relativeTime = (value: string) => {
    const seconds = Math.round((new Date(value).getTime() - Date.now()) / 1000);
    const units: [Intl.RelativeTimeFormatUnit, number][] = [['day', 86400], ['hour', 3600], ['minute', 60]];
    const formatter = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });
    for (const [unit, size] of units) if (Math.abs(seconds) >= size) return formatter.format(Math.round(seconds / size), unit);
    return 'just now';
};
const number = (value: number) => new Intl.NumberFormat('en-IN').format(value);
const money = (minor: number, currency = 'INR') => new Intl.NumberFormat('en-IN', { style: 'currency', currency }).format(minor / 100);
const label = (value: string | null | undefined) => value ? value.replace(/[_-]+/g, ' ') : '—';
const linkClass = 'font-semibold text-violet-700 hover:text-violet-900 hover:underline';

type RatingList = {
    data: { id: number; callId: number; stars: number; comment: string | null; rater: { id: number; name: string; accountType: string | null } | null; createdAt: string | null }[];
    from: number | null; to: number | null; total: number; per_page: number; current_page: number; last_page: number;
};

const EMPTY: never[] = [];
const loadMoreButtonClass = 'inline-flex h-8 items-center justify-center rounded-lg border border-slate-200 bg-slate-50 px-3 text-xs font-semibold text-slate-700 transition-colors hover:bg-slate-100 disabled:opacity-60 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-500';

type LoadMore<T> = { items: T[]; hasMore: boolean; loading: boolean; error: boolean; loadMore: () => void };

/** Shows the first page from the server props, then appends further pages from the listings endpoint. */
function useLoadMore<T>(userId: number, list: string, initialItems: T[], initialHasMore: boolean): LoadMore<T> {
    const [items, setItems] = useState<T[]>(initialItems);
    const [hasMore, setHasMore] = useState(initialHasMore);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(false);
    const controller = useRef<AbortController | null>(null);
    const busy = useRef(false);
    const itemsRef = useRef<T[]>(initialItems);
    itemsRef.current = items;
    const latestInitial = useRef({ items: initialItems, hasMore: initialHasMore });
    latestInitial.current = { items: initialItems, hasMore: initialHasMore };
    // Live updates and the fallback poll reload the page props often; compare the first page by value so an
    // unchanged list keeps the rows the admin already loaded, and only a changed first page starts over.
    const firstPage = JSON.stringify([initialItems, initialHasMore]);

    useEffect(() => {
        controller.current?.abort();
        busy.current = false;
        setItems(latestInitial.current.items);
        setHasMore(latestInitial.current.hasMore);
        setLoading(false);
        setError(false);
    }, [firstPage]);

    useEffect(() => () => controller.current?.abort(), []);

    const loadMore = useCallback(() => {
        if (busy.current) return;
        busy.current = true;
        controller.current?.abort();
        const request = new AbortController();
        controller.current = request;
        setLoading(true);
        setError(false);
        void (async () => {
            try {
                const response = await fetch(`/admin/users/${userId}/listings/${list}?offset=${itemsRef.current.length}`, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    signal: request.signal,
                });
                if (!response.ok) throw new Error('load failed');
                const payload = await response.json() as { data: T[]; hasMore: boolean };
                if (request.signal.aborted) return;
                setItems((current) => {
                    const seen = new Set(current.map((item) => (item as { id?: unknown }).id).filter((id) => id !== undefined));
                    return [...current, ...payload.data.filter((item) => { const id = (item as { id?: unknown }).id; return id === undefined || !seen.has(id); })];
                });
                setHasMore(Boolean(payload.hasMore));
            } catch {
                if (!request.signal.aborted) setError(true);
            } finally {
                if (!request.signal.aborted) { busy.current = false; setLoading(false); }
            }
        })();
    }, [userId, list]);

    return { items, hasMore, loading, error, loadMore };
}

function LoadMoreControls({ state }: { state: LoadMore<unknown> }) {
    if (!state.hasMore && !state.error) return null;
    return <div className="mt-3 flex flex-wrap items-center gap-3">
        {state.hasMore && <button type="button" onClick={state.loadMore} disabled={state.loading} aria-busy={state.loading} className={loadMoreButtonClass}>{state.loading ? 'Loading…' : 'Load more'}</button>}
        {state.error && <p role="alert" className="text-xs text-rose-700">Could not load more. Try again.</p>}
    </div>;
}

/** All star ratings a host received, newest first, with who rated (linked to their member page) and the call. */
function RatingsTable({ ratings, userId }: { ratings: RatingList | null; userId: number }) {
    const more = useLoadMore(userId, 'ratings', ratings?.data ?? (EMPTY as RatingList['data']), ratings ? ratings.current_page < ratings.last_page : false);
    if (!ratings) return null;
    return <div className="mt-4" data-testid="all-ratings">
        <h3 className="text-sm font-semibold text-[#24134b]">All ratings <span className="font-normal text-slate-400">({number(ratings.total)})</span></h3>
        {more.items.length === 0 ? <p className="mt-2 text-sm text-slate-500">No ratings yet.</p> : <div className="mt-2 overflow-hidden rounded-xl border border-slate-100">
            <div role="region" aria-label="All ratings. Scroll horizontally to view all columns." tabIndex={0} className="overflow-x-auto"><table className="w-full min-w-[640px] border-collapse text-left text-sm">
                <thead className="bg-slate-50/70"><tr className="text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><th scope="col" className="px-4 py-3">Stars</th><th scope="col" className="px-4 py-3">Rated by</th><th scope="col" className="px-4 py-3">Comment</th><th scope="col" className="px-4 py-3">Call</th><th scope="col" className="px-4 py-3">Date</th></tr></thead>
                <tbody className="divide-y divide-slate-100">{more.items.map((rating) => <tr key={rating.id}>
                    <td className="whitespace-nowrap px-4 py-3" aria-label={`${rating.stars} out of 5 stars`}><span aria-hidden="true" className="text-amber-500">{'★'.repeat(rating.stars)}</span><span aria-hidden="true" className="text-slate-300">{'★'.repeat(5 - rating.stars)}</span></td>
                    <td className="px-4 py-3">{rating.rater ? <Link href={`/admin/users/${rating.rater.id}${rating.rater.accountType ? `?account_type=${rating.rater.accountType}` : ''}`} className={linkClass}>{rating.rater.name}</Link> : <span className="text-slate-400">Deleted member</span>}{rating.rater && <span className="block text-[11px] text-slate-400">User #{rating.rater.id}</span>}</td>
                    <td className="max-w-[320px] px-4 py-3 text-slate-600">{rating.comment ? <span className="whitespace-pre-wrap break-words">“{rating.comment}”</span> : <span className="text-slate-400">—</span>}</td>
                    <td className="whitespace-nowrap px-4 py-3"><Link href={`/admin/calls/${rating.callId}`} className={linkClass}>Call #{rating.callId}</Link></td>
                    <td className="whitespace-nowrap px-4 py-3 text-xs text-slate-500">{formatDate(rating.createdAt)}</td>
                </tr>)}</tbody>
            </table></div>
            {(more.hasMore || more.error) && <div className="border-t border-slate-100 px-4 pb-3"><LoadMoreControls state={more} /></div>}
        </div>}
    </div>;
}

function hostTermsLabel(terms: { status: 'accepted' | 'required'; currentVersion: string; acceptedVersion: string | null; acceptedAt: string | null }) {
    if (terms.status === 'accepted') return `Accepted · v${terms.currentVersion} · ${formatDate(terms.acceptedAt)}`;
    if (terms.acceptedVersion) return `Accepted older v${terms.acceptedVersion} — current v${terms.currentVersion} required`;
    return `Not accepted (current v${terms.currentVersion})`;
}

function YesNo({ value, yes = 'On', no = 'Off' }: { value: boolean; yes?: string; no?: string }) {
    return <span className={`inline-flex items-center gap-1.5 ${value ? 'text-emerald-700' : 'text-slate-500'}`}><span aria-hidden="true" className={`size-2 rounded-full ${value ? 'bg-emerald-500' : 'bg-slate-300'}`} />{value ? yes : no}</span>;
}

function SwitchButton({ checked, label, onClick }: { checked: boolean; label: string; onClick: () => void }) {
    return <button type="button" role="switch" aria-checked={checked} aria-label={label} onClick={onClick} className="inline-flex min-h-8 items-center rounded-lg px-1 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500"><span aria-hidden="true" className={`relative block h-5 w-9 rounded-full transition-colors ${checked ? 'bg-emerald-500' : 'bg-slate-300'}`}><span className={`absolute left-0.5 top-0.5 size-4 rounded-full bg-white shadow-sm transition-transform ${checked ? 'translate-x-4' : ''}`} /></span></button>;
}

function Badge({ children }: { children: ReactNode }) {
    return <span className="inline-flex rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold capitalize text-slate-600">{children}</span>;
}

function Fields({ children }: { children: ReactNode }) {
    return <dl className="admin-detail-fields">{children}</dl>;
}

/** A short "latest items" list under a section; each row links to its own admin page when there is one. */
function RecentList<T>({ title, items, empty, row, loadMore }: { title: string; items: T[]; empty: string; row: (item: T) => ReactNode; loadMore?: LoadMore<T> }) {
    const shown = loadMore ? loadMore.items : items;
    return <div className="mt-4"><p className="mb-2 text-[11px] font-bold uppercase tracking-wider text-slate-500">{title}</p>
        {shown.length ? <ul className="divide-y divide-slate-100 rounded-xl border border-slate-100">{shown.map((item, index) => <li key={(item as { id?: string | number }).id ?? index} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-3 py-2.5 text-sm text-slate-700">{row(item)}</li>)}</ul>
            : <p className="rounded-xl bg-slate-50 px-4 py-4 text-center text-sm text-slate-400">{empty}</p>}
        {loadMore && <LoadMoreControls state={loadMore} />}
    </div>;
}

function Restricted({ permission }: { permission: string }) {
    return <p className="flex items-center gap-2 rounded-xl border border-slate-100 bg-slate-50 px-3 py-2.5 text-xs text-slate-500"><ShieldCheck className="size-4 shrink-0 text-slate-400" />Requires the `{permission}` permission.</p>;
}

type ChangeKind = 'account' | 'presence' | 'verification' | 'notifications' | 'explore' | 'earningsHold' | 'coinSpending' | 'dateOfBirth';
type Change = { kind: ChangeKind; next: string };

/** Wording for the reason dialog, the confirmation and its button, per kind of change. */
function describeChange(change: Change, user: Props['user'], currentPresence: string) {
    if (change.kind === 'account') {
        const suspending = change.next === 'suspended';
        return {
            heading: suspending ? 'Suspend this user?' : 'Reactivate this user?',
            help: 'A reason is required and will be retained in the account status history.',
            title: suspending ? `Suspend ${user.name}’s account?` : `Reactivate ${user.name}’s account?`,
            body: <>The account status changes from <span className="capitalize">{user.status}</span> to {change.next}. The change is added to the account status history.</>,
            confirm: suspending ? 'Suspend account' : 'Reactivate account',
            tone: suspending ? 'danger' as const : 'warning' as const,
        };
    }
    if (change.kind === 'presence') {
        return {
            heading: change.next === 'online' ? 'Set user online?' : 'Set user offline?',
            help: 'This is a manual admin-set status. It does not detect whether the user is currently connected to the app.',
            title: change.next === 'online' ? `Show ${user.name} as online?` : `Show ${user.name} as offline?`,
            body: <>Presence changes from {currentPresence} to {change.next}. {change.next === 'offline' ? 'Offline members are hidden from the active list on the website.' : 'Online members can appear in the active list on the website.'} The change is recorded in the audit log.</>,
            confirm: change.next === 'online' ? 'Set online' : 'Set offline',
            tone: 'warning' as const,
        };
    }
    if (change.kind === 'notifications') {
        const on = change.next === 'true';
        return {
            heading: on ? 'Turn on in-app notifications?' : 'Turn off in-app notifications?',
            help: 'The change is recorded in the admin audit log and shows on the member’s Settings page straight away.',
            title: on ? `Turn on notifications for ${user.name}?` : `Turn off notifications for ${user.name}?`,
            body: on ? <>The member gets notifications about messages, calls, likes and updates again.</> : <>The member stops getting any in-app notifications (messages, calls, likes, online alerts, wallet and announcements) until they or an administrator turn them back on.</>,
            confirm: on ? 'Turn on' : 'Turn off',
            tone: on ? 'primary' as const : 'warning' as const,
        };
    }
    if (change.kind === 'coinSpending') {
        const pausing = change.next === 'true';
        return {
            heading: pausing ? 'Pause this member’s coin spending?' : 'Resume this member’s coin spending?',
            help: 'Spending pauses automatically while a chargeback on one of the member’s purchases is open. The change is recorded in the admin audit log.',
            title: pausing ? `Pause ${user.name}’s coin spending?` : `Resume ${user.name}’s coin spending?`,
            body: pausing ? <>The member cannot buy chat packs, book Spotlight or start paid calls. Buying coins and refunds still work.</> : <>The member can spend coins again on chat packs, Spotlight and calls. Resume only after the chargeback is resolved.</>,
            confirm: pausing ? 'Pause spending' : 'Resume spending',
            tone: pausing ? 'danger' as const : 'primary' as const,
        };
    }
    if (change.kind === 'earningsHold') {
        const holding = change.next === 'true';
        return {
            heading: holding ? 'Put this host’s earnings on hold?' : 'Release this host’s earnings hold?',
            help: 'Holds are placed automatically when a payment that paid this host is refunded after being spent or charged back. The change is recorded in the admin audit log.',
            title: holding ? `Hold ${user.name}’s earnings?` : `Release ${user.name}’s earnings?`,
            body: holding ? <>She cannot request a withdrawal and pending withdrawals cannot be approved until the hold is released. Earnings keep adding up.</> : <>She can request withdrawals again and pending ones can be approved. Release only after reviewing the refunded or disputed payment.</>,
            confirm: holding ? 'Hold earnings' : 'Release hold',
            tone: holding ? 'danger' as const : 'primary' as const,
        };
    }
    if (change.kind === 'dateOfBirth') {
        return {
            heading: 'Confirm this date of birth?',
            help: 'Give a reason of 5 to 500 characters, for example the document you checked. Your name, the time and the reason are recorded in the admin audit log.',
            title: `Confirm ${user.name}’s date of birth?`,
            body: <>You confirm that {formatDay(change.next)} is this member’s date of birth. If it shows under 18, the account is restricted and any ringing or ongoing call is ended.</>,
            confirm: 'Confirm date of birth',
            tone: 'warning' as const,
        };
    }
    if (change.kind === 'explore') {
        const visible = change.next === 'true';
        return {
            heading: visible ? 'Show this member in Explore?' : 'Hide this member from Explore?',
            help: 'The change is recorded in the admin audit log and updates open Explore and Home pages straight away.',
            title: visible ? `Show ${user.name} in Explore?` : `Hide ${user.name} from Explore?`,
            body: visible ? <>The member appears again in Explore, Home’s active list and random calls.</> : <>The member disappears from Explore, Home’s active list and random calls, and their online alerts stop. Existing chats and saved favourites still work.</>,
            confirm: visible ? 'Show in Explore' : 'Hide from Explore',
            tone: visible ? 'primary' as const : 'danger' as const,
        };
    }
    const verifying = change.next === 'true';
    return {
        heading: verifying ? 'Verify this user?' : 'Remove user verification?',
        help: 'The verification change will be recorded in the admin audit log.',
        title: verifying ? `Verify ${user.name}?` : `Remove ${user.name}’s verification?`,
        body: user.profile?.accountType === 'girl'
            ? (verifying
                ? <>She can use LUVZY straight away: her waiting page opens Home, she gets a “Your profile is verified” notification and she can be listed on the website.</>
                : <>She is signed out on every device. When she signs in again she sees the Account unverified page and cannot use Home, Explore, chats, calls, wallet or earnings until she is verified again. Any ringing or ongoing call of hers is ended.</>)
            : (verifying ? <>The member is marked as verified and can be listed on the website.</> : <>He is signed out on every device and hidden from other members. When he signs in again he sees the Account unverified page until he is verified again. Any ringing or ongoing call of his is ended.</>),
        confirm: verifying ? 'Verify user' : 'Remove verification',
        tone: verifying ? 'primary' as const : 'danger' as const,
    };
}

const birthDateSourceLabels: Record<string, string> = { member: 'by the member', registration: 'at sign-up', backfill: 'saved before confirmation was required', admin: 'by admin' };

const changeUrl: Record<ChangeKind, string> = { account: 'status', presence: 'presence', verification: 'verification', notifications: 'notifications', explore: 'explore-visibility', earningsHold: 'earnings-hold', coinSpending: 'coin-spending', dateOfBirth: 'date-of-birth-confirmation' };
const changeField: Record<ChangeKind, string> = { account: 'status', presence: 'presence', verification: 'is_verified', notifications: 'notifications_enabled', explore: 'explore_visible', earningsHold: 'earnings_held', coinSpending: 'coin_spending_paused', dateOfBirth: 'date_of_birth' };

export default function UserShow({ user, details, ratingList, filters, can }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const nextStatus = user.status === 'active' ? 'suspended' : 'active';
    const form = useForm({ reason: '' });
    const back = new URLSearchParams(filters).toString();
    const { account, contactDetails: contact, profileDetails: profile, communication, activity, wallet, payments, withdrawals, calls, chats, stories, reports, spotlight } = details;
    const isGirl = user.profile?.accountType === 'girl';
    const isBoy = user.profile?.accountType === 'boy';
    const moreStatus = useLoadMore(user.id, 'status-history', user.statusHistory, user.statusHistoryHasMore ?? false);
    const morePresence = useLoadMore(user.id, 'presence-history', account.presenceHistory, account.presenceHistoryHasMore ?? false);
    const morePlans = useLoadMore(user.id, 'plan-history', communication.planHistory, communication.planHistoryHasMore ?? false);
    const moreWallet = useLoadMore(user.id, 'wallet', wallet?.recent ?? (EMPTY as NonNullable<Details['wallet']>['recent']), wallet?.recentHasMore ?? false);
    const morePayments = useLoadMore(user.id, 'payments', payments?.recent ?? (EMPTY as NonNullable<Details['payments']>['recent']), payments?.recentHasMore ?? false);
    const moreWithdrawals = useLoadMore(user.id, 'withdrawals', withdrawals?.recent ?? (EMPTY as NonNullable<Details['withdrawals']>['recent']), withdrawals?.recentHasMore ?? false);
    const moreCalls = useLoadMore(user.id, 'calls', calls?.recent ?? (EMPTY as NonNullable<Details['calls']>['recent']), calls?.recentHasMore ?? false);
    const moreStories = useLoadMore(user.id, 'stories', stories?.recent ?? (EMPTY as NonNullable<Details['stories']>['recent']), stories?.recentHasMore ?? false);
    const moreReports = useLoadMore(user.id, 'reports', reports?.recent ?? (EMPTY as NonNullable<Details['reports']>['recent']), reports?.recentHasMore ?? false);
    const moreSpotlight = useLoadMore(user.id, 'spotlight', spotlight?.recent ?? (EMPTY as NonNullable<Details['spotlight']>['recent']), spotlight?.recentHasMore ?? false);
    const nextPresence = account.presenceStatus === 'online' ? 'offline' : 'online';

    // Each change asks for a reason first, then hands over to a confirmation; nothing is sent until it is confirmed.
    const [change, setChange] = useState<Change | null>(null);
    const [confirming, setConfirming] = useState(false);
    const [reasonOpen, setReasonOpen] = useState(false);
    // Live updates: held while the reason or confirm dialog is open, then run once it closes.
    const requestReload = useThrottledRun(() => router.reload({ only: ['user', 'details', 'ratingList'] }), reasonOpen || confirming);
    useAdminUserUpdates((event) => { if (affectsUser(event, user.id)) requestReload(); });
    const wording = change ? describeChange(change, user, account.presenceStatus) : null;
    const openChange = (next: Change) => {
        setChange(next);
        form.setData('reason', '');
        form.clearErrors();
        setReasonOpen(true);
        dialog.current?.showModal();
    };
    const reopenReasonDialog = () => { if (!dialog.current?.open) { setReasonOpen(true); dialog.current?.showModal(); } };
    const submit = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        setConfirming(true);
        dialog.current?.close();
    };
    const cancelConfirm = () => { reopenReasonDialog(); setConfirming(false); };
    const sendChange = () => {
        if (!change) return;
        const payload = { [changeField[change.kind]]: change.kind === 'account' || change.kind === 'presence' || change.kind === 'dateOfBirth' ? change.next : change.next === 'true' };
        form.transform((data) => ({ ...payload, reason: data.reason }));
        form.patch(`/admin/users/${user.id}/${changeUrl[change.kind]}`, {
            preserveScroll: true,
            onSuccess: () => { setConfirming(false); dialog.current?.close(); setChange(null); form.reset('reason'); },
            onError: () => { reopenReasonDialog(); setConfirming(false); },
        });
    };
    const decisionError = change ? (form.errors as Record<string, string | undefined>)[changeField[change.kind]] : undefined;
    const manageButton = 'inline-flex h-8 items-center justify-center rounded-lg border px-3 text-xs font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-500';

    return <AdminLayout><Head title={`User ${user.id}`} />
    <AdminDetailPage backHref={`/admin/users${back ? `?${back}` : ''}`} backLabel="Back to users" eyebrow={`User account · #${user.id}`} title={user.name} description={`Registered ${formatDate(user.createdAt)}`} leading={<UserProfileAvatar src={user.profileImageUrl} name={user.name} className="size-14 rounded-2xl" />} actions={<>
        <span className={`rounded-full px-3 py-1.5 text-xs font-semibold capitalize ${user.status === 'active' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'}`}>{user.status}</span>
        {can.edit && <Link href={`/admin/users/${user.id}/edit${back ? `?${back}` : ''}`} className="inline-flex h-10 items-center gap-2 rounded-xl border border-violet-200 px-4 text-sm font-semibold text-violet-800 hover:bg-violet-50"><Pencil className="size-4" />Edit details</Link>}
        {can.suspend && <button type="button" onClick={() => openChange({ kind: 'account', next: nextStatus })} className={`inline-flex h-10 items-center gap-2 rounded-xl px-4 text-sm font-semibold ${nextStatus === 'suspended' ? 'bg-rose-600 text-white hover:bg-rose-700' : 'bg-emerald-600 text-white hover:bg-emerald-700'}`}>{nextStatus === 'suspended' ? <Ban className="size-4" /> : <Check className="size-4" />}{nextStatus === 'suspended' ? 'Suspend user' : 'Reactivate user'}</button>}
    </>}>
        <AdminDetailSection title="Account" description="Sign-in, status and activity of this account." icon={<ShieldCheck aria-hidden="true" className="size-4" />}>
            <Fields>
                <AdminDetailField label="User ID">#{user.id}</AdminDetailField>
                <AdminDetailField label="Account status"><span className="flex flex-wrap items-center justify-between gap-2"><YesNo value={user.status === 'active'} yes="Active" no={user.status === 'suspended' ? 'Suspended' : label(user.status)} />
                    {can.suspend && <button type="button" onClick={() => openChange({ kind: 'account', next: nextStatus })} aria-label={nextStatus === 'suspended' ? `Suspend ${user.name}` : `Reactivate ${user.name}`} className={`${manageButton} ${nextStatus === 'suspended' ? 'border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100' : 'border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100'}`}>{nextStatus === 'suspended' ? 'Suspend' : 'Reactivate'}</button>}</span></AdminDetailField>
                <AdminDetailField label="Presence"><span className="flex flex-wrap items-center justify-between gap-2">{isBoy ? <YesNo value yes="Always online" /> : <YesNo value={account.presenceStatus === 'online'} yes="Online" no={account.presenceStatus === 'offline' ? 'Offline' : 'Unknown'} />}
                    {can.managePresence && !isBoy && <button type="button" onClick={() => openChange({ kind: 'presence', next: nextPresence })} aria-label={`Set ${user.name} ${nextPresence}`} className={`${manageButton} ${nextPresence === 'online' ? 'border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100' : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'}`}>{nextPresence === 'online' ? 'Make online' : 'Make offline'}</button>}</span>
                    {isBoy && <span className="mt-1 block text-xs font-normal text-slate-400">Boy accounts are always shown as online.</span>}</AdminDetailField>
                {account.callReadiness && <AdminDetailField label="Call readiness"><YesNo value={account.callReadiness.ready} yes="Ready" no={callReadinessLabels[account.callReadiness.reason ?? ''] ?? 'Not ready'} /></AdminDetailField>}
                <AdminDetailField label="Last seen">{account.lastSeenAt ? <>{relativeTime(account.lastSeenAt)} <span className="text-xs font-normal text-slate-400">· {formatDate(account.lastSeenAt)}</span></> : 'No recorded activity'}
                    {account.presenceStale && <span role="status" className="mt-1 block text-xs font-normal text-amber-700">Shown online, but not seen for over 15 minutes — she may have closed the app.</span>}</AdminDetailField>
                <AdminDetailField label="Verified"><span className="flex flex-wrap items-center justify-between gap-2"><YesNo value={account.isVerified} yes="Verified" no="Not verified" />
                    {can.manageVerification && <button type="button" role="switch" aria-checked={account.isVerified} aria-label={`${account.isVerified ? 'Unverify' : 'Verify'} ${user.name}`} onClick={() => openChange({ kind: 'verification', next: String(!account.isVerified) })} className="inline-flex min-h-8 items-center rounded-lg px-1 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-500"><span aria-hidden="true" className={`relative block h-5 w-9 rounded-full transition-colors ${account.isVerified ? 'bg-emerald-500' : 'bg-slate-300'}`}><span className={`absolute left-0.5 top-0.5 size-4 rounded-full bg-white shadow-sm transition-transform ${account.isVerified ? 'translate-x-4' : ''}`} /></span></button>}</span></AdminDetailField>
                {account.hostTerms && <AdminDetailField label="Host Terms"><YesNo value={account.hostTerms.status === 'accepted'} yes={hostTermsLabel(account.hostTerms)} no={hostTermsLabel(account.hostTerms)} /></AdminDetailField>}
                <AdminDetailField label="In-app notifications"><span className="flex flex-wrap items-center justify-between gap-2"><YesNo value={account.notificationsEnabled} yes="On" no="Off" />
                    {can.manageNotifications && <SwitchButton checked={account.notificationsEnabled} label={`${account.notificationsEnabled ? 'Turn off' : 'Turn on'} in-app notifications for ${user.name}`} onClick={() => openChange({ kind: 'notifications', next: String(!account.notificationsEnabled) })} />}</span></AdminDetailField>
                <AdminDetailField label="Visible in Explore"><span className="flex flex-wrap items-center justify-between gap-2"><YesNo value={account.exploreVisible} yes="Visible" no="Hidden" />
                    {can.manageExploreVisibility && <SwitchButton checked={account.exploreVisible} label={`${account.exploreVisible ? 'Hide' : 'Show'} ${user.name} ${account.exploreVisible ? 'from' : 'in'} Explore`} onClick={() => openChange({ kind: 'explore', next: String(!account.exploreVisible) })} />}</span></AdminDetailField>
                {isBoy && <AdminDetailField label="Coin spending"><span className="flex flex-wrap items-center justify-between gap-2"><YesNo value={!account.coinSpendingPausedAt} yes="Allowed" no="Paused" />
                    {can.manageCoinSpending && <SwitchButton checked={!account.coinSpendingPausedAt} label={`${account.coinSpendingPausedAt ? 'Resume' : 'Pause'} ${user.name}’s coin spending`} onClick={() => openChange({ kind: 'coinSpending', next: String(!account.coinSpendingPausedAt) })} />}</span>
                    {account.coinSpendingPausedAt && <span className="mt-1 block text-xs font-normal text-rose-600">Paused {formatDate(account.coinSpendingPausedAt)}{account.coinSpendingPauseReason ? ` · ${account.coinSpendingPauseReason}` : ''}</span>}</AdminDetailField>}
                {isGirl && <AdminDetailField label="Earnings"><span className="flex flex-wrap items-center justify-between gap-2"><YesNo value={!account.earningsHeldAt} yes="Withdrawals allowed" no="On hold" />
                    {can.manageEarningsHold && <SwitchButton checked={!account.earningsHeldAt} label={`${account.earningsHeldAt ? 'Release' : 'Hold'} ${user.name}’s earnings`} onClick={() => openChange({ kind: 'earningsHold', next: String(!account.earningsHeldAt) })} />}</span>
                    {account.earningsHeldAt && <span className="mt-1 block text-xs font-normal text-rose-600">Held {formatDate(account.earningsHeldAt)}{account.earningsHoldReason ? ` · ${account.earningsHoldReason}` : ''}</span>}
                    {account.earningsHeldAt && Boolean(account.earningsHoldDisputes?.length) && <span role="note" className="mt-2 block rounded-lg border border-amber-200 bg-amber-50 p-2 text-xs font-normal text-amber-900"><strong>Open chargebacks on people who paid this host.</strong> Releasing the hold records this list in the audit log.<ul className="mt-1 list-disc pl-4">{account.earningsHoldDisputes?.map((dispute) => <li key={dispute.purchaseId}>Purchase #{dispute.purchaseId} by user #{dispute.payerUserId} · {(dispute.amountMinor / 100).toLocaleString('en-IN', { style: 'currency', currency: 'INR' })} · {dispute.status.replace(/_/g, ' ')}</li>)}</ul></span>}</AdminDetailField>}
                <AdminDetailField label="Sign-in method">{account.signInMethod}</AdminDetailField>
                {account.deletion && <>
                    <AdminDetailField label="Deletion requested">{formatDate(account.deletion.requestedAt)} <span className="text-xs font-normal text-slate-400">· {account.deletion.source}</span></AdminDetailField>
                    <AdminDetailField label="Data erasure"><span className="capitalize">{account.deletion.status}</span>{account.deletion.erasedAt && <span className="block text-xs font-normal text-slate-400">{formatDate(account.deletion.erasedAt)}</span>}{account.deletion.lastErrorCode && <span className="block text-xs font-normal text-rose-600">{account.deletion.lastErrorCode}</span>}</AdminDetailField>
                    <AdminDetailField label="Records kept until">{formatDate(account.deletion.retainUntil)}{account.deletion.violation && <span className="block text-xs font-normal text-rose-600">Safety evidence retained (suspension, open serious report or held report)</span>}</AdminDetailField>
                </>}
                <AdminDetailField label="Website listing position">{account.orderNumber || '—'}</AdminDetailField>
                <AdminDetailField label="Registered">{formatDate(user.createdAt)}</AdminDetailField>
                <AdminDetailField label="Last active">{account.lastActiveAt ? formatDate(account.lastActiveAt) : 'No recorded activity'}</AdminDetailField>
                <AdminDetailField label="Last updated">{formatDate(account.updatedAt)}</AdminDetailField>
            </Fields>
            <RecentList title="Presence history" items={account.presenceHistory} loadMore={morePresence} empty="No presence changes recorded yet." row={(entry) => <><span className="min-w-0 font-semibold"><span className="capitalize">{entry.from ?? 'unknown'}</span><span className="mx-2 text-slate-300">→</span><span className="capitalize">{entry.to}</span></span><span className="text-xs text-slate-500">{presenceSourceLabels[entry.source] ?? label(entry.source)}{entry.source === 'admin' && entry.admin ? ` · ${entry.admin}` : ''} · {formatDate(entry.createdAt)}</span></>} />
        </AdminDetailSection>

        <AdminDetailSection title="Contact" description="How this member signs in and can be reached." icon={<Phone aria-hidden="true" className="size-4" />}>
            {contact ? <Fields>
                <AdminDetailField label="Mobile number">{contact.phoneNumber ?? 'Not added'}</AdminDetailField>
                <AdminDetailField label="Mobile verified">{contact.phoneVerifiedAt ? formatDate(contact.phoneVerifiedAt) : 'Not verified'}</AdminDetailField>
                <AdminDetailField label="Email">{contact.email ?? 'Not added'}</AdminDetailField>
                {contact.email && <AdminDetailField label="Email verified">{contact.emailVerifiedAt ? formatDate(contact.emailVerifiedAt) : 'Not verified'}</AdminDetailField>}
            </Fields> : <Restricted permission="users.contact.view" />}
        </AdminDetailSection>

        <AdminDetailSection title="Profile" description="What the member shows on their profile." icon={<UserRound aria-hidden="true" className="size-4" />}>
            {user.profile && profile ? <>
                <Fields>
                    <AdminDetailField label="Account type"><span className="capitalize">{user.profile.accountType ?? 'Not set'}</span></AdminDetailField>
                    <AdminDetailField label="Date of birth">{profile.dateOfBirth ? `${formatDay(profile.dateOfBirth)} · ${profile.age} years` : 'Not provided'}
                        {profile.dateOfBirth && <span role="status" className={`mt-1 block text-xs font-normal ${profile.dateOfBirthConfirmedAt ? 'text-slate-400' : 'text-amber-700'}`}>{profile.dateOfBirthConfirmedAt
                            ? `Confirmed ${formatDate(profile.dateOfBirthConfirmedAt)} · ${birthDateSourceLabels[profile.dateOfBirthSource ?? ''] ?? 'source not recorded'}${profile.dateOfBirthConfirmedBy ? ` #${profile.dateOfBirthConfirmedBy}` : ''}`
                            : profile.dateOfBirthSource === 'admin_edit' ? 'Changed by an administrator · waiting for confirmation' : 'Not confirmed by the member'}</span>}
                        {can.confirmDateOfBirth && profile.dateOfBirth && !profile.dateOfBirthConfirmedAt && <button type="button" onClick={() => openChange({ kind: 'dateOfBirth', next: profile.dateOfBirth ?? '' })} className={`${manageButton} mt-2 border-violet-200 bg-violet-50 text-violet-800 hover:bg-violet-100`}>Confirm date of birth</button>}</AdminDetailField>
                    <AdminDetailField label="City">{user.profile.city || 'Not provided'}</AdminDetailField>
                    <AdminDetailField label="Occupation">{user.profile.occupation || 'Not provided'}</AdminDetailField>
                    <AdminDetailField label="Notifications"><YesNo value={profile.notificationsEnabled} /></AdminDetailField>
                    <AdminDetailField label="Bio" className="col-span-full">{profile.bio || 'Not provided'}</AdminDetailField>
                    <AdminDetailField label="Interests" className="col-span-full">{profile.interests.length ? <span className="flex flex-wrap gap-1.5">{profile.interests.map((interest) => <span key={interest} className="rounded-full bg-violet-50 px-2.5 py-0.5 text-xs font-semibold text-violet-700">{interest}</span>)}</span> : 'None added'}</AdminDetailField>
                </Fields>
            </> : user.profile === null && profile === null ? <Restricted permission="users.profile.view" /> : <p className="rounded-xl bg-slate-50 px-4 py-6 text-center text-sm text-slate-400">This member has not set up a profile yet.</p>}
        </AdminDetailSection>

        <AdminDetailSection title="Calls, chat and plan" description={isGirl ? 'What others can do with this member and the plan that prices it.' : 'What this member can use.'} icon={<Video aria-hidden="true" className="size-4" />}>
            <Fields>
                <AdminDetailField label="Video calls"><YesNo value={communication.videoCallEnabled} /></AdminDetailField>
                <AdminDetailField label="Audio calls"><YesNo value={communication.audioCallEnabled} /></AdminDetailField>
                <AdminDetailField label="Chat"><YesNo value={communication.chatEnabled} /></AdminDetailField>
                {isGirl && <>
                    <AdminDetailField label="Paid host"><YesNo value={communication.isPaidHost} yes="Yes" no="No" /></AdminDetailField>
                    <AdminDetailField label="Call plan">{communication.hostPlan ? <>{communication.hostPlan.name}{communication.hostPlan.selectedAt && <span className="block text-xs text-slate-400">Since {formatDate(communication.hostPlan.selectedAt)}</span>}</> : 'No plan'}</AdminDetailField>
                    {communication.hostPlan && <>
                        <AdminDetailField label="Video rate">{number(communication.hostPlan.videoCoinsPerMinute)} coins / min</AdminDetailField>
                        <AdminDetailField label="Audio rate">{number(communication.hostPlan.audioCoinsPerMinute)} coins / min</AdminDetailField>
                        <AdminDetailField label="Chat package">{number(communication.hostPlan.chatMessageLimit)} messages for {number(communication.hostPlan.chatCoinsPerPackage)} coins</AdminDetailField>
                        <AdminDetailField label="Commission">{communication.hostPlan.commissionPercentage}%</AdminDetailField>
                    </>}
                </>}
            </Fields>
            {isGirl && communication.planHistory.length > 1 && <RecentList title="Plan history" items={communication.planHistory} loadMore={morePlans} empty="" row={(entry) => <><span className="font-semibold">{entry.name}</span><time className="text-xs text-slate-400">{formatDate(entry.selectedAt)}</time></>} />}
        </AdminDetailSection>

        <AdminDetailSection title="Activity" description="Likes, interests, blocks and story activity." icon={<Activity aria-hidden="true" className="size-4" />}>
            <Fields>
                <AdminDetailField label="Likes">{number(activity.likesSent)} sent · {number(activity.likesReceived)} received</AdminDetailField>
                <AdminDetailField label="Interests">{number(activity.interestsSent)} sent · {number(activity.interestsReceived)} received</AdminDetailField>
                <AdminDetailField label="Blocks">Blocked {number(activity.blockedByThem)} · blocked by {number(activity.blockedThem)}</AdminDetailField>
                <AdminDetailField label="Stories watched">{number(activity.storyViews)}</AdminDetailField>
                <AdminDetailField label="Story comments and reactions">{number(activity.storyComments)} comments · {number(activity.storyReactions)} reactions</AdminDetailField>
                <AdminDetailField label="Notifications">{number(activity.notifications)} received · {number(activity.unreadNotifications)} unread</AdminDetailField>
                {chats && <>
                    <AdminDetailField label="Chats">{number(chats.conversations)} conversations</AdminDetailField>
                    <AdminDetailField label="Messages">{number(chats.messagesSent)} sent · {number(chats.messagesReceived)} received</AdminDetailField>
                </>}
            </Fields>
        </AdminDetailSection>

        <AdminDetailSection title="Wallet" description="Coin balance, earnings and the latest wallet entries." icon={<Wallet aria-hidden="true" className="size-4" />}>
            {wallet ? <>
                <Fields>
                    <AdminDetailField label="Coin balance">{wallet.coins ? <Link href={`/admin/wallets/${wallet.coins.id}`} className={linkClass}>{number(wallet.coins.balance)} coins</Link> : 'No wallet yet'}{wallet.coins && !wallet.coins.isActive && <span className="ml-2"><Badge>Inactive</Badge></span>}</AdminDetailField>
                    {isGirl && <AdminDetailField label="Earnings balance">{wallet.earnings ? <Link href={`/admin/wallets/${wallet.earnings.id}`} className={linkClass}>{money(wallet.earnings.balance)}</Link> : money(0)}</AdminDetailField>}
                </Fields>
                <RecentList title="Latest wallet entries" items={wallet.recent} loadMore={moreWallet} empty="No wallet entries yet." row={(entry) => <><span className="min-w-0"><span className={`font-semibold ${entry.direction === 'credit' ? 'text-emerald-700' : 'text-rose-700'}`}>{entry.direction === 'credit' ? '+' : '−'}{entry.asset === 'earnings' ? money(entry.units) : `${number(entry.units)} coins`}</span> <span className="text-slate-500">{entry.description}</span></span><span className="text-xs text-slate-400">Balance {entry.asset === 'earnings' ? money(entry.balanceAfter) : number(entry.balanceAfter)} · {formatDate(entry.createdAt)}</span></>} />
            </> : <Restricted permission="wallets.view" />}
        </AdminDetailSection>

        {isBoy && <AdminDetailSection title="Coin purchases" description="Payments made to buy coins." icon={<CreditCard aria-hidden="true" className="size-4" />}>
            {payments ? <>
                <Fields>
                    <AdminDetailField label="Purchases">{number(payments.paidCount)} paid of {number(payments.count)}</AdminDetailField>
                    <AdminDetailField label="Total paid">{money(payments.paidMinor)}</AdminDetailField>
                    <AdminDetailField label="Coins bought">{number(payments.coinsBought)}</AdminDetailField>
                    {payments.refundedMinor > 0 && <AdminDetailField label="Refunded">{money(payments.refundedMinor)}</AdminDetailField>}
                </Fields>
                <RecentList title="Latest purchases" items={payments.recent} loadMore={morePayments} empty="No coin purchases yet." row={(purchase) => <><Link href={`/admin/payments/${purchase.id}`} className={linkClass}>{purchase.package} · {number(purchase.coins)} coins</Link><span className="flex items-center gap-2 text-xs text-slate-500">{money(purchase.amountMinor, purchase.currency)} <Badge>{label(purchase.status)}</Badge> {formatDate(purchase.createdAt)}</span></>} />
            </> : <Restricted permission="payments.view" />}
        </AdminDetailSection>}

        {isGirl && <AdminDetailSection title="Withdrawals" description="Earnings paid out to this host." icon={<Landmark aria-hidden="true" className="size-4" />}>
            {withdrawals ? <>
                <Fields>
                    <AdminDetailField label="Requests">{number(withdrawals.count)} total · {number(withdrawals.pendingCount)} in progress</AdminDetailField>
                    <AdminDetailField label="Paid out">{money(withdrawals.paidMinor)}</AdminDetailField>
                    <AdminDetailField label="Payout account">{withdrawals.payoutAccount ? <>{withdrawals.payoutAccount.bankName ?? 'Bank'} ····{withdrawals.payoutAccount.last4 ?? '—'} <span className="ml-1"><Badge>{label(withdrawals.payoutAccount.verificationStatus)}</Badge></span></> : 'Not added'}</AdminDetailField>
                </Fields>
                <RecentList title="Latest requests" items={withdrawals.recent} loadMore={moreWithdrawals} empty="No withdrawal requests yet." row={(request) => <><Link href={`/admin/withdrawals/${request.id}`} className={linkClass}>{request.reference}</Link><span className="flex items-center gap-2 text-xs text-slate-500">{money(request.amountMinor, request.currency)} <Badge>{label(request.status)}</Badge> {formatDate(request.requestedAt)}</span></>} />
            </> : <Restricted permission="withdrawals.review" />}
        </AdminDetailSection>}

        <AdminDetailSection title="Calls" description="Audio and video calls made or received." icon={<Phone aria-hidden="true" className="size-4" />}>
            {calls ? <>
                <Fields>
                    <AdminDetailField label="Calls">{number(calls.count)} total · {number(calls.answeredCount)} answered</AdminDetailField>
                    <AdminDetailField label="Billed minutes">{number(calls.billedMinutes)}</AdminDetailField>
                    {isGirl ? <AdminDetailField label="Earned from calls">{money(calls.earningsPaise)}</AdminDetailField> : <AdminDetailField label="Coins spent on calls">{number(calls.coinsSpent)}</AdminDetailField>}
                </Fields>
                <RecentList title="Latest calls" items={calls.recent} loadMore={moreCalls} empty="No calls yet." row={(call) => <><span className="min-w-0"><Link href={`/admin/calls/${call.id}`} className={`${linkClass} capitalize`}>{call.direction} {call.type} call</Link>{call.otherUser && <> with <Link href={`/admin/users/${call.otherUser.id}`} className={linkClass}>{call.otherUser.name}</Link></>}</span><span className="flex items-center gap-2 text-xs text-slate-500">{number(call.billedMinutes)} min <Badge>{label(call.status)}</Badge> {formatDate(call.createdAt)}</span></>} />
                {calls.ratings && <div className="mt-4 border-t border-slate-100 pt-4" data-testid="call-ratings">
                    <Fields>
                        <AdminDetailField label="Average rating">{calls.ratings.average === null ? 'No ratings yet' : `${calls.ratings.average.toFixed(2)} / 5`}</AdminDetailField>
                        <AdminDetailField label="Ratings">{number(calls.ratings.count)} rated · {number(calls.ratings.skippedCount)} skipped</AdminDetailField>
                        <AdminDetailField label="Stars">{[5, 4, 3, 2, 1].map((stars) => `${stars}★ ${number(calls.ratings!.distribution[stars] ?? 0)}`).join(' · ')}</AdminDetailField>
                    </Fields>
                    <RatingsTable ratings={ratingList} userId={user.id} />
                </div>}
            </> : <Restricted permission="calls.view" />}
        </AdminDetailSection>

        <AdminDetailSection title="Stories" description="Stories this member posted." icon={<BookImage aria-hidden="true" className="size-4" />}>
            {stories ? <>
                <Fields>
                    <AdminDetailField label="Stories">{number(stories.count)}</AdminDetailField>
                    {Object.entries(stories.byStatus).map(([status, total]) => <AdminDetailField key={status} label={label(status)}>{number(total)}</AdminDetailField>)}
                </Fields>
                <RecentList title="Latest stories" items={stories.recent} loadMore={moreStories} empty="No stories yet." row={(story) => <><Link href={`/admin/stories/${story.id}`} className={`${linkClass} min-w-0 truncate`}>{story.caption || `${label(story.mediaType)} story #${story.id}`}</Link><span className="flex items-center gap-2 text-xs text-slate-500"><Badge>{label(story.status)}</Badge> {formatDate(story.createdAt)}</span></>} />
            </> : <Restricted permission="stories.view" />}
        </AdminDetailSection>

        <AdminDetailSection title="Reports" description="Reports about this member and reports they sent." icon={<Flag aria-hidden="true" className="size-4" />}>
            {reports ? <>
                <Fields>
                    <AdminDetailField label="Reported by others">{number(reports.against)} total · <span className={reports.openAgainst ? 'text-rose-700' : ''}>{number(reports.openAgainst)} open</span></AdminDetailField>
                    <AdminDetailField label="Reports sent">{number(reports.made)} members · {number(reports.storyReportsMade)} stories</AdminDetailField>
                </Fields>
                <RecentList title="Latest member reports" items={reports.recent} loadMore={moreReports} empty="No reports." row={(report) => <><Link href={`/admin/reports/${report.id}`} className={`${linkClass} capitalize`}>{label(report.category)}</Link><span className="flex items-center gap-2 text-xs text-slate-500">{report.role === 'reported' ? 'About this member' : 'Sent by this member'} <Badge>{label(report.status)}</Badge> <Badge>{label(report.priority)}</Badge> {formatDate(report.createdAt)}</span></>} />
            </> : <Restricted permission="reports.review" />}
        </AdminDetailSection>

        {isBoy && <AdminDetailSection title="Featured Spotlight" description="Spotlight bookings paid with coins." icon={<Sparkles aria-hidden="true" className="size-4" />}>
            {spotlight ? <>
                <Fields>
                    <AdminDetailField label="Bookings">{number(spotlight.count)}</AdminDetailField>
                    <AdminDetailField label="Coins spent">{number(spotlight.coinsSpent)}</AdminDetailField>
                </Fields>
                <RecentList title="Latest bookings" items={spotlight.recent} loadMore={moreSpotlight} empty="No spotlight bookings yet." row={(booking) => <><Link href={`/admin/spotlight/bookings/${booking.id}`} className={linkClass}>{booking.reference}</Link><span className="flex items-center gap-2 text-xs text-slate-500">{number(booking.days)} {booking.days === 1 ? 'day' : 'days'} · {number(booking.coins)} coins <Badge>{label(booking.status)}</Badge> {formatDate(booking.createdAt)}</span></>} />
            </> : <Restricted permission="spotlight.view" />}
        </AdminDetailSection>}

        {!chats && <AdminDetailSection title="Chats" description="Conversation and message counts." icon={<MessageCircle aria-hidden="true" className="size-4" />}><Restricted permission="conversations.view" /></AdminDetailSection>}

        <AdminDetailSection title="Account status history" description="Administrative status changes and their recorded reasons." icon={<Clock3 aria-hidden="true" className="size-4" />}>
            {moreStatus.items.length ? <><ol className="divide-y divide-slate-100">{moreStatus.items.map((entry, index) => <li key={`${entry.createdAt}-${index}`} className="grid gap-2 py-4 first:pt-0 last:pb-0 sm:grid-cols-[1fr_auto] sm:items-start"><div><p className="text-sm font-semibold text-slate-700"><span className="capitalize">{entry.from}</span><span className="mx-2 text-slate-300">→</span><span className="capitalize">{entry.to}</span></p><p className="mt-1 text-sm leading-6 text-slate-600">{entry.reason}</p><p className="mt-1 text-xs text-slate-400">By {entry.actor}</p></div><time className="text-xs text-slate-400">{formatDate(entry.createdAt)}</time></li>)}</ol><LoadMoreControls state={moreStatus} /></> : <div className="rounded-xl bg-slate-50 px-4 py-8 text-center text-sm text-slate-400">No status changes recorded.</div>}
        </AdminDetailSection>

        <AdminDetailSection title="Profile photo" description="The photo members see, and any new photo waiting for review." icon={<Camera aria-hidden="true" className="size-4" />}>
            {profile ? <>
                <div className="flex flex-col gap-5 sm:flex-row sm:items-start">
                    <UserProfileAvatar src={user.profileImageUrl} name={user.name} alt={`Profile photo of ${user.name}`} className="size-48 rounded-2xl sm:size-56" />
                    <div className="min-w-0 flex-1 space-y-3">
                        <Fields>
                            <AdminDetailField label="Photo status"><span className="capitalize">{user.profileImageUrl ? label(profile.photo.status) : 'No photo'}</span></AdminDetailField>
                            {profile.photo.reviewedAt && <AdminDetailField label="Reviewed">{formatDate(profile.photo.reviewedAt)}</AdminDetailField>}
                        </Fields>
                        {profile.photo.hasPendingPhoto && <p className="rounded-xl bg-amber-50 px-3 py-2.5 text-sm text-amber-800">New photo waiting for review{profile.photo.submittedAt ? ` since ${formatDate(profile.photo.submittedAt)}` : ''}.</p>}
                        {profile.photo.reason && <p className="rounded-xl bg-rose-50 px-3 py-2.5 text-sm text-rose-800">Rejection reason: {profile.photo.reason}</p>}
                        <div className="flex flex-wrap gap-2">
                            {profile.photo.hasPendingPhoto && can.reviewProfileImages && <Link href="/admin/profile-image-reviews" className="inline-flex h-10 items-center rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white hover:bg-violet-700">Review pending photo</Link>}
                            {can.edit && <Link href={`/admin/users/${user.id}/edit${back ? `?${back}` : ''}`} className="inline-flex h-10 items-center rounded-xl border border-violet-200 px-4 text-sm font-semibold text-violet-800 hover:bg-violet-50">Change photo</Link>}
                        </div>
                        <p className="text-xs text-slate-400">Only the current photo is kept; earlier photos are not stored.</p>
                    </div>
                </div>
            </> : <Restricted permission="users.profile.view" />}
        </AdminDetailSection>
    </AdminDetailPage>

    <dialog ref={dialog} aria-labelledby="user-status-dialog-title" onClose={() => { setReasonOpen(false); form.clearErrors(); }} className="admin-dialog">
        <form noValidate onSubmit={submit} className="admin-dialog__content"><p className="text-xs font-bold uppercase tracking-wider text-violet-700">Confirm account change</p><h2 id="user-status-dialog-title" aria-describedby={decisionError ? 'user-status-error' : undefined} className="mt-2 text-xl font-semibold text-[#24134b]">{wording?.heading}</h2>{decisionError && <p id="user-status-error" role="alert" className="text-xs text-rose-700">{decisionError}</p>}<p className="mt-2 text-sm leading-6 text-slate-500">{wording?.help}</p>
            <label htmlFor="reason" className="mb-2 mt-5 block text-sm font-semibold text-slate-700">Reason <span className="text-rose-600">*</span></label><textarea id="reason" maxLength={change?.kind === 'dateOfBirth' ? 500 : 1000} rows={4} aria-invalid={Boolean(form.errors.reason)} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} className="w-full resize-y rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100" placeholder={change?.kind === 'dateOfBirth' ? 'What did you check? (5–500 characters)' : 'Describe the operational reason (10–1000 characters).'} />{form.errors.reason && <p role="alert" className="text-xs text-rose-700">{form.errors.reason}</p>}
            <div className="admin-dialog__actions mt-5"><button type="button" onClick={() => dialog.current?.close()} className="h-10 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-600">Cancel</button><button type="submit" disabled={form.processing} className="h-10 rounded-xl bg-[#6c4dff] px-4 text-sm font-semibold text-white disabled:opacity-60">{form.processing ? 'Saving…' : 'Confirm'}</button></div>
        </form>
    </dialog>
    {confirming && wording && <AdminConfirmDialog
        title={wording.title}
        description={<><p>{wording.body}</p><p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Reason:</strong> {form.data.reason.trim()}</p></>}
        confirmLabel={wording.confirm}
        tone={wording.tone}
        processing={form.processing} onConfirm={sendChange} onCancel={cancelConfirm} />}
    </AdminLayout>;
}
