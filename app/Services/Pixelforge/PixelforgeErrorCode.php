<?php

namespace App\Services\Pixelforge;

/**
 * Every error `code` the Pixelforge API documents, plus `Unknown` for a failed
 * response without a recognizable error envelope (an unexpected 5xx, a proxy page).
 */
enum PixelforgeErrorCode: string
{
    case InvalidApiKey = 'invalid_api_key';                    // 401
    case ValidationFailed = 'validation_failed';               // 422
    case ContentPolicyViolation = 'content_policy_violation';  // 400
    case NotFound = 'not_found';                               // 404
    case IdempotencyKeyReused = 'idempotency_key_reused';      // 409
    case RateLimitExceeded = 'rate_limit_exceeded';            // 429
    case ConcurrencyLimitExceeded = 'concurrency_limit_exceeded'; // 429
    case DailyLimitExceeded = 'daily_limit_exceeded';          // 429
    case Overloaded = 'overloaded';                            // 503
    case DateRangeTooLong = 'date_range_too_long';             // 422
    case Unknown = 'unknown';
}
