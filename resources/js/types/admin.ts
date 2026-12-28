export type AdminIdentity = {
    id: number;
    name: string;
    email: string;
    permissions: string[];
};

export type SharedPageProps = {
    auth: { admin: AdminIdentity | null };
    navigationCounts: {
        userReports: number | null;
        storyReports: number | null;
        childSafetyReports: number | null;
        pendingStories: number | null;
        pendingHostVerifications: number | null;
        profileImageReviews: number | null;
        withdrawals: number | null;
        supportChats: number | null;
    };
    flash: {
        success?: string | null;
        error?: string | null;
    };
};

export type ReferralMember = { id: number; name: string | null; phone: string | null; status: string | null };

export type ReferralListRow = {
    id: number;
    code: string | null;
    codeActive: boolean;
    referrer: ReferralMember | null;
    friend: ReferralMember | null;
    source: string;
    status: 'pending' | 'qualified';
    qualifyingMinor: number;
    thresholdMinor: number;
    rewardStatus: 'credited' | 'pending_review' | 'voided' | 'reversed' | null;
    rewardCoins: number | null;
    caseStatus: 'open' | 'resolved' | null;
    playQualified: boolean;
    riskLevel: 'none' | 'weak' | 'strong';
    riskFlags: string[];
    suspicious: boolean;
    createdAt: string | null;
};

export type ReferralMetrics = { invited: number; qualified: number; coinsCredited: number; coinsReversed: number; pendingReview: number; openCases: number };

export type ReferralSettingsData = {
    rewards_enabled: boolean;
    monthly_cap: number;
    lifetime_cap: number | null;
    hold_on_strong_risk: boolean;
    threshold_minor: number;
    reward_coins: number;
};

export type ReferralPurchase = {
    id: number;
    amountMinor: number;
    refundedMinor: number;
    status: string;
    mode: string | null;
    provider: string;
    disputeStatus: string | null;
    paidAt: string | null;
    createdAt: string | null;
    counted: boolean;
    reason: string | null;
};

export type ReferralHoldRow = {
    id: number; status: 'active' | 'released'; basis: 'dispute_pending' | 'reversal'; hostUserId: number; rewardId: number;
    referralId: number | null; caseNumber: number; caseStatus: string | null; caseReason: string | null; referrerUserId: number;
    source: string; spentAt: string | null; coinsSpent: number; rewardCoins: number; earningPaise: number; heldPaise: number;
    releasedAt: string | null; releaseReason: string | null;
};

export type ReferralAffectedEarnings = { holds: ReferralHoldRow[]; activeCount: number; activeHeldPaise: number; activeHostCount: number; releasedCount: number };

export type ReferralRewardDetail = {
    id: number;
    status: 'credited' | 'pending_review' | 'voided' | 'reversed';
    coins: number;
    thresholdMinor: number;
    qualifyingMinor: number;
    holdReasons: string[];
    playQualified: boolean;
    creditedAt: string | null;
    approvedBy: string | null;
    voidedAt: string | null;
    voidedBy: string | null;
    reversedUnits: number;
    reversalShortfall: number;
    reversalReason: string | null;
    reversedAt: string | null;
    caseStatus: 'none' | 'open' | 'resolved';
    caseReason: string | null;
    caseResolvedAt: string | null;
    caseResolvedBy: string | null;
    canApprove: boolean;
    canVoid: boolean;
    noLongerQualifies: boolean;
    capUsage: { month: number; monthlyCap: number; lifetime: number; lifetimeCap: number | null; approvalReachesCap: boolean; approvalExceedsCap: boolean };
    canResolveCase: boolean;
};

export type ReferralLedgerEntry = { id: number; direction: string; units: number; balanceAfter: number; type: string | null; reason: string | null; createdAt: string | null };

export type ReferralEventRow = {
    id: number;
    type: string;
    actor: string | null;
    note: string | null;
    data: Record<string, string | number | boolean | null | (string | number | boolean | null)[]> | null;
    createdAt: string | null;
};
