<?php

namespace App\Jobs;

use App\Actions\Generation\ApplyGenerationUpdate;
use App\Actions\Generation\GiveUpGeneration;
use App\Enums\FailureReason;
use App\Models\Generation;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use App\Services\Pixelforge\Exceptions\PixelforgeRequestFailed;
use App\Services\Pixelforge\Exceptions\PixelforgeUnreachable;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeErrorCode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Send one generation to Pixelforge, waiting in our own queue while Pixelforge has
 * no capacity. Idempotent: our uuid is the Idempotency-Key, and every retry sends
 * the same body built from the stored row.
 *
 * Attempts are unlimited and bounded by retryUntil (the deadline plus a margin):
 * a released job counts as an attempt, so slot waits and transient errors are
 * tracked separately — the deadline by time, transient errors by `submit_errors`.
 */
class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    /** Pause before retrying after an unexpected exception. */
    public int $backoff = 5;

    public int $timeout;

    public function __construct(public int $generationId)
    {
        $this->timeout = (int) config('pixelforge.submit.job_timeout');
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addSeconds(self::retryWindowSeconds());
    }

    /** How long after dispatch a job may still run; reconcile pass 3 waits this out. */
    public static function retryWindowSeconds(): int
    {
        return (int) config('pixelforge.submit.deadline_seconds') + (int) config('pixelforge.submit.retry_until_margin_seconds');
    }

    public function handle(PixelforgeClient $client, ApplyGenerationUpdate $apply, GiveUpGeneration $giveUp): void
    {
        $generation = Generation::find($this->generationId);

        if ($generation === null || ! $this->stillToSubmit($generation)) {
            return;
        }

        $deadline = $generation->created_at->addSeconds((int) config('pixelforge.submit.deadline_seconds'));

        if (now()->greaterThanOrEqualTo($deadline)) {
            $giveUp->handle($generation, FailureReason::Busy);

            return;
        }

        // Slot gate: do not call Pixelforge while all of the account's slots are ours.
        if (Generation::query()->inFlightAtProvider()->count() >= (int) config('pixelforge.submit.provider_slots')) {
            $this->pauseOrGiveUp($generation, (int) config('pixelforge.submit.slot_wait_seconds'), $deadline, $giveUp);

            return;
        }

        $flagBefore = $this->writeAhead($generation);

        if ($flagBefore === null) {
            return;
        }

        try {
            $object = $client->createGeneration($generation->toNewGeneration());
        } catch (PixelforgeUnreachable $e) {
            // No answer: Pixelforge may have created it, so the flag stays set.
            Log::warning('Pixelforge create call got no answer.', ['generation_id' => $generation->id, 'error' => $e->getMessage()]);
            $this->transientError($generation, null, $deadline, $giveUp);

            return;
        } catch (PixelforgeRequestFailed $e) {
            $this->rejected($generation, $e, $flagBefore, $deadline, $giveUp);

            return;
        } catch (InvalidProviderData $e) {
            // A 2xx we cannot read may still mean it was created: the flag stays set.
            Log::critical('Pixelforge answered a create call with data we cannot read.', ['generation_id' => $generation->id, 'error' => $e->getMessage()]);
            $this->transientError($generation, null, $deadline, $giveUp);

            return;
        }

        $apply->handle($generation, $object);
    }

    /** The backstop if the job dies for good: give up as busy. */
    public function failed(?Throwable $exception): void
    {
        $generation = Generation::find($this->generationId);

        if ($generation !== null) {
            app(GiveUpGeneration::class)->handle($generation, FailureReason::Busy);
        }
    }

    private function stillToSubmit(Generation $generation): bool
    {
        return ! $generation->status->isFinal()
            && $generation->provider_id === null
            && ! $generation->isConfirming();
    }

    /**
     * Mark the outcome unknown and commit it before the HTTP call, so a worker that
     * dies mid-call leaves a trace reconcile can follow.
     *
     * @return bool|null the flag's earlier value, or null when the generation no longer needs submitting
     */
    private function writeAhead(Generation $generation): ?bool
    {
        return DB::transaction(function () use ($generation): ?bool {
            $row = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if (! $this->stillToSubmit($row)) {
                return null;
            }

            $before = $row->create_outcome_unknown;
            $row->forceFill(['create_outcome_unknown' => true, 'last_submit_at' => now()])->save();

            return $before;
        });
    }

    private function rejected(Generation $generation, PixelforgeRequestFailed $e, bool $flagBefore, CarbonImmutable $deadline, GiveUpGeneration $giveUp): void
    {
        // A definite rejection proves only that this call created nothing.
        if ($e->isDefiniteRejection() && ! $this->restoreFlag($generation, $flagBefore)) {
            return;
        }

        match ($e->errorCode) {
            PixelforgeErrorCode::ConcurrencyLimitExceeded => $this->pauseOrGiveUp($generation, $this->concurrencyPause($e->retryAfterSeconds), $deadline, $giveUp),
            PixelforgeErrorCode::RateLimitExceeded, PixelforgeErrorCode::Overloaded => $this->transientError($generation, $e->retryAfterSeconds, $deadline, $giveUp),
            PixelforgeErrorCode::ContentPolicyViolation => $giveUp->handle($generation, FailureReason::ContentPolicy),
            PixelforgeErrorCode::DailyLimitExceeded => $giveUp->handle($generation, FailureReason::DailyLimit),
            PixelforgeErrorCode::IdempotencyKeyReused => $this->idempotencyConflict($generation, $e, $giveUp),
            PixelforgeErrorCode::Unknown => $e->status >= 500
                ? $this->transientError($generation, $e->retryAfterSeconds, $deadline, $giveUp)
                : $this->unexpected($generation, $e, $giveUp),
            default => $this->unexpected($generation, $e, $giveUp),
        };
    }

    /**
     * Put the flag back to its value before this call — never clearing a flag left by
     * an earlier unanswered call. Skipped, and the job stops, if a provider object was
     * applied in the meantime (a webhook won the race).
     */
    private function restoreFlag(Generation $generation, bool $flagBefore): bool
    {
        return DB::transaction(function () use ($generation, $flagBefore): bool {
            $row = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if ($row->provider_id !== null) {
                return false;
            }

            $row->forceFill(['create_outcome_unknown' => $flagBefore])->save();

            return true;
        });
    }

    private function transientError(Generation $generation, ?int $retryAfter, CarbonImmutable $deadline, GiveUpGeneration $giveUp): void
    {
        $errors = DB::transaction(function () use ($generation): int {
            $row = Generation::query()->lockForUpdate()->findOrFail($generation->id);
            $row->increment('submit_errors');

            return $row->submit_errors;
        });

        if ($errors > (int) config('pixelforge.submit.max_transient_retries')) {
            $giveUp->handle($generation, FailureReason::Busy);

            return;
        }

        /** @var list<int> $backoff */
        $backoff = config('pixelforge.submit.transient_backoff_seconds');
        $pause = max($backoff[min($errors, count($backoff)) - 1], $retryAfter ?? 0);

        $this->pauseOrGiveUp($generation, $pause, $deadline, $giveUp);
    }

    /** 5 s, 10 s, 20 s… capped, and never shorter than Retry-After. */
    private function concurrencyPause(?int $retryAfter): int
    {
        $base = (int) config('pixelforge.submit.concurrency_backoff_base_seconds');
        $max = (int) config('pixelforge.submit.concurrency_backoff_max_seconds');
        $grown = min($max, $base * 2 ** min(max($this->attempts() - 1, 0), 10));

        return max($grown, $retryAfter ?? 0);
    }

    /** Wait in our queue, unless the pause would end after the deadline. */
    private function pauseOrGiveUp(Generation $generation, int $seconds, CarbonImmutable $deadline, GiveUpGeneration $giveUp): void
    {
        if (now()->addSeconds($seconds)->greaterThan($deadline)) {
            $giveUp->handle($generation, FailureReason::Busy);

            return;
        }

        $this->release($seconds);
    }

    private function idempotencyConflict(Generation $generation, PixelforgeRequestFailed $e, GiveUpGeneration $giveUp): void
    {
        // A generation already exists under our key with a different body. The flag
        // stays set, so giving up means confirming and reconcile finds it.
        Log::critical('Pixelforge reports our idempotency key reused with different parameters.', [
            'generation_id' => $generation->id, 'error' => $e->getMessage(),
        ]);

        $giveUp->handle($generation, FailureReason::Internal, $e->errorCode->value);
    }

    private function unexpected(Generation $generation, PixelforgeRequestFailed $e, GiveUpGeneration $giveUp): void
    {
        Log::error('Pixelforge rejected a generation.', ['generation_id' => $generation->id, 'error' => $e->getMessage()]);

        $giveUp->handle($generation, FailureReason::Internal, $e->errorCode->value);
    }
}
