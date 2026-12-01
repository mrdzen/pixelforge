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

// One history card; mirrors App\Http\Resources\GenerationResource.
export type GenerationListItem = {
    id: string;
    status: GenerationStatus;
    // Why a queued generation is waiting; null for any other status.
    statusDetail: string | null;
    prompt: string;
    size: string;
    quality: string;
    referenceImages: string[];
    estimatedCost: Amount;
    // Null until final; '$0.0000' when failed.
    actualCost: Amount | null;
    // Null unless succeeded and not expired.
    imageUrl: string | null;
    imageExpired: boolean;
    errorMessage: string | null;
    createdAt: string;
    completedAt: string | null;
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
