import type { Amount } from './generation';

// Mirrors the props of App\Http\Controllers\Admin\ReportController. Every amount is exact (9 decimals).
export type ReportFigures = {
    generations: number;
    spend: Amount;
    providerCost: Amount;
    profit: Amount;
};

export type ReportUser = {
    id: number;
    name: string;
    email: string;
};

export type ReportDay = {
    date: string;
    rows: Array<{ user: ReportUser } & ReportFigures>;
    total: ReportFigures;
};

export type ReconciliationStatus =
    | 'match'
    | 'mismatch'
    | 'awaiting_sync'
    | 'not_synced';

export type ReconciliationDay = {
    date: string;
    ours: Amount;
    // Null when Pixelforge's usage for the day has not been synced yet.
    pixelforge: Amount | null;
    oursGenerations: number;
    pixelforgeGenerations: number | null;
    // All four token types summed.
    oursTokens: number;
    pixelforgeTokens: number | null;
    status: ReconciliationStatus;
};

export type ReportFilters = {
    startDate: string;
    endDate: string;
};
