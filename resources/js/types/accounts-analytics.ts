// Props and JSON contract for the Accounts Analytics admin module (design section 3).

export type ProviderKey = 'agora' | 'razorpay' | 'apitxt' | (string & {});
export type TabKey = 'overview' | ProviderKey;
export type Source = 'provider' | 'app' | 'config' | 'estimate' | 'billed';
export type Kind = 'revenue' | 'expense' | 'usage' | 'activity' | 'balance' | 'rate';
export type Unit = 'count' | 'seconds' | 'minutes' | 'standard_minutes' | 'paise' | 'inr' | 'usd' | 'percent';
export type Tier = 'audio' | 'hd' | 'fhd' | '2k' | '2k_plus';

export type Metric = {
    key: string;
    label: string;
    value: number | null;
    unit: Unit;
    source: Source;
    kind: Kind;
    note: string | null;
    unavailableReason: string | null;
};

export type SyncLog = {
    id: number;
    provider: ProviderKey;
    trigger: 'scheduled' | 'manual' | 'command';
    status: 'queued' | 'running' | 'succeeded' | 'partial' | 'failed' | 'skipped';
    queuedAt: string | null;
    startedAt: string | null;
    finishedAt: string | null;
    durationMs: number | null;
    windowFrom: string | null;
    windowTo: string | null;
    recordsFetched: number;
    apiCalls: number;
    snapshotsWritten: number;
    error: { code: string; message: string } | null;
    requestedBy: string | null;
};

export type ProviderStatus = {
    provider: ProviderKey;
    label: string;
    enabled: boolean;
    configured: boolean;
    configurationIssues: string[];
    connection: 'ok' | 'error' | 'never_synced' | 'not_configured' | 'disabled';
    lastAttemptAt: string | null;
    lastSuccessAt: string | null;
    lastError: { code: string; message: string } | null;
    consecutiveFailures: number;
    activeSync: SyncLog | null;
    mode: 'test' | 'live' | null;
};

export type Alert = {
    id: number;
    provider: ProviderKey;
    rule: string;
    severity: 'info' | 'warning' | 'critical';
    status: 'open' | 'resolved';
    title: string;
    message: string;
    firstSeenAt: string;
    lastSeenAt: string;
    occurrences: number;
    acknowledgedAt: string | null;
};

export type Period = {
    preset: string;
    from: string;
    to: string;
    timezone: 'Asia/Kolkata';
    minDate: string;
    maxDate: string;
    days: number;
};

export type ProviderSettingsProps<C> = { enabled: boolean; config: C; updatedAt: string | null; updatedBy: string | null };

export type Paginated<T> = {
    data: T[];
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number | null;
    to: number | null;
};

export type ExportDataset = { key: string; label: string; provider: ProviderKey };

export type OverviewTab = {
    revenue: Metric[];
    billed: Metric[];
    estimates: Metric[];
    usage: Metric[];
    balances: Metric[];
    dailyRevenue: { date: string; capturedPaise: number | null }[];
    dailyUsage: { date: string; smsSent: number | null; agoraStandardMinutes: number | null }[];
};

export type AgoraConfig = {
    package: 'free' | 'paid';
    free_minutes_per_month: number;
    standard_ratios: Record<Tier, number>;
    prices_usd_per_1000: Record<Tier, number>;
    overage_usd_per_1000_standard: number;
    field_tier_map: Record<string, Tier>;
    usd_to_inr: number | null;
    quota_alert_thresholds: number[];
};

export type AgoraTab = {
    settings: ProviderSettingsProps<AgoraConfig>;
    project: { id: string; name: string } | null;
    dataThrough: string | null;
    quota: {
        month: string;
        applicable: boolean;
        freeMinutes: number;
        usedStandardMinutes: number | null;
        percent: number | null;
        remainingMinutes: number | null;
        projectedStandardMinutes: number | null;
    };
    usage: Metric[];
    estimates: Metric[];
    estimateComplete: boolean;
    notes: string[];
    // minutes
    daily: { date: string; audio: number | null; hd: number | null; fhd: number | null; k2: number | null; k2Plus: number | null; unmapped: number | null; standard: number | null }[];
    calls: {
        metrics: Metric[];
        daily: { date: string; total: number; completed: number; audio: number; video: number; durationMinutes: number; billedMinutes: number }[];
    };
    comparison: { agoraMinutes: number | null; appParticipantMinutes: number; ratio: number | null; note: string };
};

export type RazorpayConfig = {
    backfill_days: number;
    resync_days: number;
    failure_rate_pct: number;
    failure_min_attempts: number;
    refund_alert_min_count: number;
    refund_alert_pct: number;
    refund_alert_multiplier: number;
};

export type RazorpayTab = {
    settings: ProviderSettingsProps<RazorpayConfig>;
    mode: 'test' | 'live' | null;
    dataThrough: string | null;
    currency: string;
    metrics: Metric[];
    daily: { date: string; capturedPaise: number; capturedCount: number; failedCount: number; attemptedCount: number; refundsProcessedPaise: number; feePaise: number; taxPaise: number }[];
    byMethod: { method: string; count: number; amountPaise: number }[];
    byStatus: { status: string; count: number }[];
    refunds: { status: 'pending' | 'processed' | 'failed'; count: number; amountPaise: number }[];
    settlements: { count: number; amountPaise: number; feesPaise: number; taxPaise: number; byStatus: { status: string; count: number }[] };
    reconciliation: {
        rows: { date: string; apiCapturedPaise: number | null; apiCapturedCount: number | null; appPaidPaise: number; appPaidCount: number; diffPaise: number | null; diffCount: number | null }[];
        totals: { apiCapturedPaise: number | null; appPaidPaise: number; diffPaise: number | null };
        note: string;
    };
    transactions: { endpoint: string; statuses: string[]; methods: string[]; maxDays: number; cap: number };
};

export type ApiTxtConfig = {
    low_balance_threshold: number;
    daily_sms_threshold: number;
    unusual_multiplier: number;
    unusual_min_count: number;
};

export type SmsLogRow = {
    id: number;
    createdAt: string;
    provider: string;
    purpose: string | null;
    phone: string; // already masked, for example '••••••1234'
    status: 'sent' | 'failed';
    providerStatus: string | null;
    providerMessage: string | null;
    requestId: string | null;
    cost: number | null;
    currency: string | null;
    deliveryStatus: 'pending' | 'delivered' | 'failed' | 'unknown' | null;
    deliveryRawStatus: string | null;
    deliveryDescription: string | null;
    deliveryFailedReason: string | null;
    deliveryReportedAt: string | null;
};

export type ApiTxtTab = {
    settings: ProviderSettingsProps<ApiTxtConfig>;
    balance: { value: number | null; currency: string | null; fetchedAt: string | null; note?: string; unavailableReason?: string };
    metrics: Metric[];
    daily: { date: string; sent: number; sendFailed: number; delivered: number; deliveryFailed: number; pending: number; unknown: number; cost: number }[];
    balanceHistory: { date: string; balance: number }[];
    byPurpose: { purpose: string; count: number }[];
    logs: Paginated<SmsLogRow>; // page param 'sms_page'
    logFilters: { sms_status?: string; sms_delivery?: string; sms_purpose?: string; sms_last4?: string };
    webhook: { configured: boolean; lastReceivedAt: string | null; silent: boolean; silentMessage: string | null };
};

export type AccountsAnalyticsProps = {
    tab: TabKey;
    tabs: { key: TabKey; label: string }[];
    period: Period;
    providers: ProviderStatus[];
    alerts: Alert[];
    exportDatasets: ExportDataset[];
    generatedAt: string;
    can: { sync: boolean; manage: boolean; export: boolean; viewUsers: boolean };
    overview: OverviewTab | null;
    agora: AgoraTab | null;
    razorpay: RazorpayTab | null;
    apitxt: ApiTxtTab | null;
};

export type RazorpayTransaction = {
    id: string;
    orderId: string | null;
    createdAt: string;
    amountPaise: number;
    currency: string;
    status: string;
    method: string | null;
    captured: boolean;
    amountRefundedPaise: number;
    refundStatus: 'partial' | 'full' | null;
    feePaise: number | null;
    taxPaise: number | null;
    errorCode: string | null;
    errorDescription: string | null;
    emailMasked: string | null;
    contactMasked: string | null;
    customer: { userId: number; name: string; publicId: string | null } | null;
    localPurchase: { id: number; status: string } | null;
};

export type RazorpayTransactionsResponse = {
    data: RazorpayTransaction[];
    meta: { current_page: number; per_page: number; total: number; last_page: number; from: number | null; to: number | null };
    source: 'razorpay_api';
    mode: 'test' | 'live';
    fetchedAt: string;
    cachedUntil: string;
    truncated: boolean;
    cap: number;
    range: { from: string; to: string; timezone: 'Asia/Kolkata' };
};

export type SyncStatusResponse = { providers: ProviderStatus[]; logs: SyncLog[]; serverTime: string };
export type SyncStartResponse = { sync: SyncLog; alreadyRunning: boolean };
