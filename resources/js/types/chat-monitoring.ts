/** Contract for the read-only admin Chat Monitoring module. Keep every server shape here. */

export type ChatStatus = 'active' | 'empty' | 'blocked_chat' | 'blocked_all';
export type ChatSide = 'boy' | 'girl';

export type ChatParticipant = {
    id: number;
    name: string;
    status: string | null;
    isVerified: boolean;
    photoUrl: string | null;
    profileUrl: string | null;
};

export type ChatConversationRow = {
    id: number;
    participants: { boy: ChatParticipant; girl: ChatParticipant };
    lastActivityAt: string | null;
    messageCount: number;
    status: ChatStatus | string;
    reports: { total: number; open: number };
    preview: string | null;
    lastMessageAt: string | null;
};

/** Laravel CursorPaginator JSON. */
export type CursorPage<T> = {
    data: T[];
    path?: string;
    per_page: number;
    next_cursor?: string | null;
    next_page_url: string | null;
    prev_cursor?: string | null;
    prev_page_url: string | null;
};

export type ChatIndexFilters = {
    search?: string | null;
    status?: string | null;
    reported?: boolean | string | number | null;
    from?: string | null;
    to?: string | null;
    sort?: string | null;
};

export type ChatStats = {
    totalConversations: number;
    messagesToday: number;
    activeConversationsToday: number;
    pendingReportedMessages: number;
    generatedAt: string | null;
};

export type ChatIndexProps = {
    conversations: CursorPage<ChatConversationRow>;
    filters: ChatIndexFilters;
    stats: ChatStats | null;
    can: { viewMessages?: boolean; viewUsers?: boolean; viewProfilePhotos?: boolean; reviewReports?: boolean };
    confirmUrl: string | null;
    previewsLocked: boolean;
    nameMatchesCapped: boolean;
};

export type ChatReportedMessage = {
    reportId: number;
    reportStatus: string;
    category: string;
    chatMessageId: number | null;
    senderId: number | null;
    sentAt: string | null;
    snapshot?: string | null;
    originalAvailable: boolean;
};

export type ChatPairReport = {
    id: number;
    category: string;
    status: string;
    createdAt: string | null;
    reporterId: number | null;
    reportedId: number | null;
};

/** blockerId / blockedId are only sent to admins with reports.review. */
export type ChatBlock = { blockerId?: number; blockedId?: number; scope: 'all' | 'chat'; since: string | null };

export type ChatReportSummary = { reportedMessages: number; reportsBetween: number };

export type ChatDetail = {
    id: number;
    createdAt: string | null;
    lastActivityAt: string | null;
    messageCount: number;
    status: ChatStatus | string;
    participants: { boy: ChatParticipant; girl: ChatParticipant };
    moderation?: {
        restricted?: boolean;
        reportSummary?: ChatReportSummary;
        reportedMessages?: ChatReportedMessage[];
        reports?: ChatPairReport[];
        blocks?: ChatBlock[];
    };
};

/** Show-page `detail` exactly as ChatMonitoringService::detail() returns it; flattened into ChatDetail by toChatDetail(). */
export type ChatDetailPayload = {
    conversation: { id: number; createdAt: string | null; lastActivityAt: string | null; messageCount: number; status: ChatStatus | string };
    participants: { boy: ChatParticipant; girl: ChatParticipant };
    /** Without reports.review the lists are empty and `restricted` is true; only counts and block scope remain. */
    moderation: { restricted: boolean; reportSummary: ChatReportSummary; reportedMessages: ChatReportedMessage[]; reportsBetween: ChatPairReport[]; blocks: ChatBlock[] };
};

export const toChatDetail = (payload: ChatDetailPayload): ChatDetail => ({
    ...payload.conversation,
    participants: payload.participants,
    moderation: { restricted: payload.moderation.restricted, reportSummary: payload.moderation.reportSummary, reportedMessages: payload.moderation.reportedMessages, reports: payload.moderation.reportsBetween, blocks: payload.moderation.blocks },
});

export type ChatShowProps = {
    detail: ChatDetailPayload;
    anchorMessageId: number | null;
    can: { viewMessages: boolean; viewUsers: boolean; viewProfilePhotos: boolean; reviewReports: boolean };
    /** True when snapshots are withheld until a recent two-factor check; confirmUrl then leads there. */
    contentLocked: boolean;
    confirmUrl: string | null;
};

export type ChatMessage = {
    id: number;
    senderId: number;
    side: ChatSide;
    type: 'text';
    body: string;
    createdAt: string;
    deliveredAt: string | null;
    readAt: string | null;
    reported: boolean;
};

export type ChatMessagesResponse = { data: ChatMessage[]; hasOlder: boolean; hasNewer: boolean };

export type ChatSearchHit = Pick<ChatMessage, 'id' | 'senderId' | 'side' | 'body' | 'createdAt'>;

export type ChatSearchResponse = { data: ChatSearchHit[]; nextBeforeId: number | null; exhausted: boolean; searchedBackTo: string | null };

export type ChatLocked = { redirect: string };
