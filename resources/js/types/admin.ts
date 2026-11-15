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
        withdrawals: number | null;
    };
    flash: {
        success?: string | null;
        error?: string | null;
    };
};
