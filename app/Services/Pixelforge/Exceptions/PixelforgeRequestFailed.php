<?php

namespace App\Services\Pixelforge\Exceptions;

use App\Services\Pixelforge\PixelforgeErrorCode;

/**
 * Pixelforge answered with a non-2xx status.
 */
class PixelforgeRequestFailed extends PixelforgeException
{
    public function __construct(
        public readonly int $status,
        public readonly PixelforgeErrorCode $errorCode,
        string $message,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct("Pixelforge {$status} {$errorCode->value}: {$message}");
    }

    /**
     * Whether this answer proves the call created nothing. True for every documented
     * error code except `idempotency_key_reused`, which proves the opposite: a
     * generation already exists under our key. A response we cannot read (an
     * unexpected 5xx) proves nothing either way.
     */
    public function isDefiniteRejection(): bool
    {
        return $this->errorCode !== PixelforgeErrorCode::Unknown
            && $this->errorCode !== PixelforgeErrorCode::IdempotencyKeyReused;
    }
}
