<?php

namespace App\Actions\Generation;

use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Services\Pixelforge\Data\ProviderGeneration;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use App\Services\Pixelforge\Exceptions\PixelforgeException;
use App\Services\Pixelforge\Exceptions\PixelforgeRequestFailed;
use App\Services\Pixelforge\Exceptions\PixelforgeUnreachable;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings our generations in line with Pixelforge without relying on webhooks.
 * Three passes, each safe to repeat:
 *  1. poll accepted generations that have gone quiet;
 *  2. find generations whose create call may have succeeded unseen, by our uuid in
 *     Pixelforge's list — and prove absence only with a complete, late-enough scan;
 *  3. give up on generations whose submission job was lost.
 * A row that fails in an unexpected way is reported and skipped, so one bad row
 * never stops the run for everyone else.
 */
class ReconcileGenerations
{
    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly ApplyGenerationUpdate $apply,
        private readonly FailGeneration $fail,
        private readonly GiveUpGeneration $giveUp,
    ) {}

    public function handle(): void
    {
        $this->pollAccepted();
        $this->findUnknownCreates();
        $this->giveUpOnLostSubmissions();
    }

    /**
     * Pass 1. A rate limit or an unreachable Pixelforge ends the pass, so polling never
     * eats the budget create calls need nor stretches a run while Pixelforge is down.
     */
    private function pollAccepted(): void
    {
        $generations = Generation::query()
            ->unfinished()
            ->whereNotNull('provider_id')
            ->where('updated_at', '<=', now()->subSeconds((int) config('pixelforge.reconcile.poll_after_seconds')))
            ->orderBy('updated_at')
            ->limit((int) config('pixelforge.reconcile.poll_batch'))
            ->get();

        foreach ($generations as $generation) {
            try {
                $this->apply->handle($generation, $this->client->getGeneration((string) $generation->provider_id));
            } catch (PixelforgeUnreachable|PixelforgeRequestFailed $e) {
                if ($e instanceof PixelforgeUnreachable || $e->status === 429) {
                    Log::warning('Reconcile polling stopped: Pixelforge is unreachable or rate-limiting.', ['error' => $e->getMessage()]);

                    return;
                }

                if ($e->errorCode === PixelforgeErrorCode::NotFound) {
                    Log::error('Pixelforge does not know an accepted generation.', ['generation_id' => $generation->id, 'provider_id' => $generation->provider_id]);
                    $this->fail->handle($generation, 'provider_not_found', FailureReason::Internal->message());
                } else {
                    Log::warning('Reconcile could not poll a generation.', ['generation_id' => $generation->id, 'error' => $e->getMessage()]);
                }
            } catch (Throwable $e) {
                // Includes InvalidProviderData (already logged as critical when billing).
                report($e);
            }

            // Polled at most once per interval, whatever the outcome.
            $generation->touch();
        }
    }

    /**
     * Pass 2. Settles `create_outcome_unknown` for generations with no provider id —
     * whatever their status — by scanning Pixelforge's list (newest first) back to the
     * oldest one. A match is applied; absence is accepted only from a scan that read
     * every page it needed without an error and started at least the grace period
     * after the generation's last create call. An incomplete scan settles nothing.
     */
    private function findUnknownCreates(): void
    {
        $this->alertLongConfirming();

        $candidates = Generation::query()
            ->where('create_outcome_unknown', true)
            ->whereNull('provider_id')
            ->get()
            ->keyBy('uuid');

        if ($candidates->isEmpty()) {
            return;
        }

        $scanStartedAt = now();
        $found = $this->scanFor($candidates);

        if ($found === null) {
            return;
        }

        foreach ($candidates as $uuid => $generation) {
            try {
                if (isset($found[$uuid])) {
                    $this->apply->handle($generation, $found[$uuid]);
                } elseif ($this->graceElapsed($generation, $scanStartedAt)) {
                    $this->settleAsNeverCreated($generation, $scanStartedAt);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Pass 3. A queued generation past its job's retry window with no provider id lost its job. */
    private function giveUpOnLostSubmissions(): void
    {
        $limit = SubmitGeneration::retryWindowSeconds() + (int) config('pixelforge.reconcile.lost_job_grace_seconds');

        Generation::query()
            ->where('status', GenerationStatus::Queued)
            ->whereNull('provider_id')
            ->whereNull('confirming_since')
            ->where('created_at', '<', now()->subSeconds($limit))
            ->eachById(function (Generation $generation): void {
                try {
                    $this->giveUp->handle($generation, FailureReason::Busy);
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }

    /**
     * Page back until the oldest candidate's creation. Null when the scan is incomplete:
     * an error, the page cap, or an unreadable item that carries one of our uuids.
     * Unreadable items of other generations are logged and skipped.
     *
     * @param  Collection<string, Generation>  $candidates
     * @return array<string, ProviderGeneration>|null found objects by our uuid
     */
    private function scanFor(Collection $candidates): ?array
    {
        $stopBefore = (int) $candidates->min(fn (Generation $generation) => $generation->created_at->getTimestamp())
            - (int) config('pixelforge.reconcile.clock_skew_seconds');
        $maxPages = (int) config('pixelforge.reconcile.max_scan_pages');
        $found = [];
        $cursor = null;

        try {
            for ($pages = 1; ; $pages++) {
                $page = $this->client->listGenerations($cursor, (int) config('pixelforge.reconcile.list_page_size'));

                foreach ($page->unreadable as $item) {
                    if ($item['generationUuid'] !== null && $candidates->has($item['generationUuid'])) {
                        Log::critical('Pixelforge lists one of our generations in a form we cannot read; scan incomplete.', $item);

                        return null;
                    }

                    Log::warning('Reconcile skipped a Pixelforge list item it cannot read.', $item);
                }

                foreach ($page->generations as $object) {
                    $uuid = $object->generationUuid();

                    if ($uuid !== null && $candidates->has($uuid)) {
                        $found[$uuid] = $object;
                    }
                }

                $last = $page->generations === [] ? null : $page->generations[array_key_last($page->generations)];

                if (! $page->hasMore || ($last?->createdAt !== null && $last->createdAt->getTimestamp() < $stopBefore)) {
                    return $found;
                }

                if ($pages >= $maxPages) {
                    Log::warning('Reconcile scan stopped at the page cap; nothing settled.', ['pages' => $pages]);

                    return null;
                }

                $cursor = $page->nextCursor;
            }
        } catch (PixelforgeException|InvalidProviderData $e) {
            Log::warning('Reconcile scan of Pixelforge generations did not complete; nothing settled.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** The scan started late enough after the last create call to prove that call created nothing. */
    private function graceElapsed(Generation $generation, CarbonImmutable $scanStartedAt): bool
    {
        $lastSubmit = $generation->last_submit_at ?? $generation->created_at;

        return $scanStartedAt->greaterThanOrEqualTo($lastSubmit->addSeconds((int) config('pixelforge.reconcile.scan_grace_seconds')));
    }

    /**
     * Clear the flag under the row lock, re-checking that nothing changed since the
     * candidates were read; a confirming generation is then failed with its kept reason.
     */
    private function settleAsNeverCreated(Generation $generation, CarbonImmutable $scanStartedAt): void
    {
        DB::transaction(function () use ($generation, $scanStartedAt): void {
            $row = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if (! $row->create_outcome_unknown || $row->provider_id !== null || ! $this->graceElapsed($row, $scanStartedAt)) {
                return;
            }

            $row->forceFill(['create_outcome_unknown' => false])->save();

            if ($row->isConfirming()) {
                $this->fail->handle(
                    $row,
                    $row->error_code ?? FailureReason::Busy->value,
                    $row->error_message ?? FailureReason::Busy->message(),
                );
            }
        });
    }

    private function alertLongConfirming(): void
    {
        Generation::query()
            ->whereNotNull('confirming_since')
            ->where('confirming_since', '<', now()->subSeconds((int) config('pixelforge.reconcile.confirming_alert_seconds')))
            ->unfinished()
            ->eachById(fn (Generation $generation) => Log::critical('Generation has been confirming with Pixelforge for too long.', [
                'generation_id' => $generation->id, 'confirming_since' => $generation->confirming_since?->toIso8601String(),
            ]));
    }
}
