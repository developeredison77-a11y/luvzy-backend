/** Labels shared by the admin referral pages. Risk is only ever shown as these flag codes, never as hashes. */
export const riskFlagLabels: Record<string, string> = {
    shared_device: 'Same device as referrer',
    shared_upi: 'Same UPI id as referrer',
    shared_payment_contact: 'Same payer phone as referrer',
    shared_payment_email: 'Same payer email as referrer',
    payer_contact_is_referrer_phone: "Payer phone is the referrer's own phone",
    shared_signup_network: 'Signed up from the same network',
    referral_cluster: 'Several friends of this referrer share a signal',
};

export const holdReasonLabels: Record<string, string> = {
    admin_approval_required: 'Every referral reward needs admin approval before coins are credited',
    program_paused: 'Rewards were switched off',
    monthly_cap: 'Monthly reward cap reached',
    lifetime_cap: 'Lifetime reward cap reached',
    strong_risk: 'Strong fraud signal',
    referrer_inactive: 'Referrer account is not active',
    account_type_changed: 'An account type changed',
    play_qualified_limit: 'Referrer already has 3 or more friends who qualified with Google Play purchases',
};

export const rewardStatusLabels: Record<string, string> = {
    credited: 'Credited',
    pending_review: 'Pending approval',
    voided: 'Rejected',
    reversed: 'Reversed',
};

export const reversalReasonLabels: Record<string, string> = {
    refund: 'Refund',
    dispute_lost: 'Dispute lost',
    refund_and_dispute: 'Refund and lost dispute',
};

export const eventLabels: Record<string, string> = {
    attributed: 'Friend signed up with the code',
    evaluated: 'Payments checked',
    qualified: 'Reached the threshold',
    reward_credited: 'Reward credited',
    reward_held: 'Reward waiting for approval',
    reward_approved: 'Reward approved',
    reward_voided: 'Reward rejected',
    reward_reversed: 'Reward reversed',
    case_opened: 'Case opened',
    case_resolved: 'Case resolved',
    risk_flagged: 'Risk flagged',
    reviewed: 'Marked reviewed',
    earnings_held: 'Host earnings held',
    earnings_released: 'Host earnings released',
    note: 'Note',
    code_disabled: 'Referral code disabled',
    code_enabled: 'Referral code enabled',
};

export const holdBasisLabels: Record<string, string> = { dispute_pending: 'Pending chargeback', reversal: 'Reward reversed' };
export const holdReleaseLabels: Record<string, string> = { dispute_cleared: 'Dispute cleared', superseded_by_reversal: 'Superseded by reversal', recovered_from_referrer: 'Recovered from referrer', source_reversed: 'Source refunded', case_resolved: 'Case resolved by an admin' };

export const rupees = (minor: number) => new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' }).format(minor / 100);
export const count = (value: number) => new Intl.NumberFormat('en-IN').format(value);
export const when = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
