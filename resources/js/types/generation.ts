// Money reaches the browser only as strings: a display value and the exact 9-decimal amount.
export type Amount = {
    formatted: string;
    exact: string;
};

export type GenerationStatus = 'queued' | 'processing' | 'succeeded' | 'failed';

export type GenerationOptions = {
    sizes: string[];
    qualities: string[];
    maxPromptLength: number;
    maxReferenceImages: number;
};

export type GenerationEstimate = {
    max: Amount;
    min: Amount;
};

// Phase 2 subset of the history card; Phase 4 completes it (GenerationResource).
export type GenerationListItem = {
    id: string;
    status: GenerationStatus;
    prompt: string;
    size: string;
    quality: string;
    estimatedCost: Amount;
    errorMessage: string | null;
    createdAt: string;
};

// The parts of Laravel's paginator JSON the pages use.
export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    next_page_url: string | null;
    prev_page_url: string | null;
    total: number;
};
