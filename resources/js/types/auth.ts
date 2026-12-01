// Mirrors the explicit `auth.user` array shared by HandleInertiaRequests.
export type User = {
    id: number;
    name: string;
    email: string;
};

// `user` is null for guests; components under the `auth` middleware narrow it.
// `can` only decides what navigation shows; the server enforces access.
export type Auth = {
    user: User | null;
    can: {
        viewAdminReport: boolean;
    };
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorConfigContent = {
    title: string;
    description: string;
    buttonText: string;
};
