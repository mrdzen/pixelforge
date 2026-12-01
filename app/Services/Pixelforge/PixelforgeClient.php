<?php

namespace App\Services\Pixelforge;

use App\Services\Pixelforge\Data\GenerationPage;
use App\Services\Pixelforge\Data\NewGeneration;
use App\Services\Pixelforge\Data\Pricing;
use App\Services\Pixelforge\Data\ProviderGeneration;
use App\Services\Pixelforge\Data\UsageDay;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use App\Services\Pixelforge\Exceptions\PixelforgeRequestFailed;
use App\Services\Pixelforge\Exceptions\PixelforgeUnreachable;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * The Pixelforge HTTP API. Every method returns a typed result or throws:
 * PixelforgeUnreachable (no answer), PixelforgeRequestFailed (non-2xx),
 * or InvalidProviderData (a 2xx body we cannot read).
 *
 * Called only from queued jobs and scheduled commands, never from a web request.
 */
class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $connectTimeoutSeconds,
        private readonly int $timeoutSeconds,
    ) {}

    /**
     * @throws RuntimeException when the base URL or API key is not configured — a
     *                          missing key must fail loudly, not as Pixelforge 401s that
     *                          would look like ordinary rejections.
     */
    public static function fromConfig(): self
    {
        $baseUrl = (string) config('services.pixelforge.base_url');
        $apiKey = (string) config('services.pixelforge.api_key');

        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException('Pixelforge is not configured: set PIXELFORGE_BASE_URL and PIXELFORGE_API_KEY.');
        }

        return new self(
            $baseUrl,
            $apiKey,
            (int) config('pixelforge.http.connect_timeout'),
            (int) config('pixelforge.http.timeout'),
        );
    }

    /**
     * POST /v1/generations. Our uuid is the Idempotency-Key, so a retry returns the
     * same generation instead of creating a second one.
     */
    public function createGeneration(NewGeneration $generation): ProviderGeneration
    {
        return ProviderGeneration::fromArray($this->json(fn (PendingRequest $request) => $request
            ->withHeaders(['Idempotency-Key' => $generation->generationUuid])
            ->post('generations', $generation->toBody())));
    }

    public function getGeneration(string $providerId): ProviderGeneration
    {
        return ProviderGeneration::fromArray($this->json(fn (PendingRequest $request) => $request
            ->get('generations/'.rawurlencode($providerId))));
    }

    /**
     * GET /v1/generations — newest first, cursor-paginated.
     */
    public function listGenerations(?string $cursor = null, int $limit = 100): GenerationPage
    {
        $query = array_filter(['limit' => $limit, 'cursor' => $cursor], fn ($value) => $value !== null);
        $body = $this->json(fn (PendingRequest $request) => $request->get('generations', $query));

        if (! is_bool($body['has_more'] ?? null)) {
            throw new InvalidProviderData('Generation list has no has_more flag.');
        }

        $nextCursor = $body['next_cursor'] ?? null;

        if ($body['has_more'] && (! is_string($nextCursor) || $nextCursor === '')) {
            throw new InvalidProviderData('Generation list has more pages but no next_cursor.');
        }

        if (! is_array($body['data'] ?? null)) {
            throw new InvalidProviderData('Generation list has no data array.');
        }

        // The list covers the whole account, so one odd item (a new status, another
        // client's data) must not make the page unreadable: it is set aside instead.
        $generations = [];
        $unreadable = [];

        foreach ($body['data'] as $item) {
            try {
                $generations[] = ProviderGeneration::fromArray(is_array($item) ? $item : throw new InvalidProviderData('Generation list item is not an object.'));
            } catch (InvalidProviderData $e) {
                $uuid = is_array($item) ? ($item['metadata']['generation_id'] ?? null) : null;
                $unreadable[] = ['generationUuid' => is_string($uuid) ? $uuid : null, 'error' => $e->getMessage()];
            }
        }

        return new GenerationPage($generations, $body['has_more'], $body['has_more'] ? $nextCursor : null, $unreadable);
    }

    /**
     * GET /v1/pricing, validated: a rate we cannot bill exactly throws.
     */
    public function pricing(): Pricing
    {
        return Pricing::fromArray($this->json(fn (PendingRequest $request) => $request->get('pricing')));
    }

    /**
     * GET /v1/usage for an inclusive range of UTC days (at most 92). A day listed
     * twice makes the answer unreadable: it cannot say which copy is right.
     *
     * @return list<UsageDay>
     */
    public function usage(string $startDate, string $endDate): array
    {
        $body = $this->json(fn (PendingRequest $request) => $request
            ->get('usage', ['start_date' => $startDate, 'end_date' => $endDate]));

        $days = $this->mapData($body, UsageDay::fromArray(...), 'Usage response');
        $dates = array_map(fn (UsageDay $day) => $day->date, $days);

        if (count($dates) !== count(array_unique($dates))) {
            throw new InvalidProviderData('Usage response lists a day more than once.');
        }

        return $days;
    }

    /**
     * Seconds to wait from a Retry-After header: delay-seconds or an HTTP date.
     */
    public static function parseRetryAfter(?string $header): ?int
    {
        $header = trim((string) $header);

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header;
        }

        try {
            $at = CarbonImmutable::createFromFormat(DATE_RFC7231, $header, 'UTC');
        } catch (Throwable) {
            return null;
        }

        return $at === null ? null : max(0, (int) CarbonImmutable::now()->diffInSeconds($at, false));
    }

    /**
     * Send a request and return its decoded JSON object.
     *
     * @param  Closure(PendingRequest): Response  $call
     * @return array<mixed>
     */
    private function json(Closure $call): array
    {
        try {
            $response = $call($this->request());
        } catch (ConnectionException $e) {
            throw new PixelforgeUnreachable('Pixelforge did not answer: '.$e->getMessage(), previous: $e);
        }

        if ($response->successful()) {
            $body = $response->json();

            if (! is_array($body)) {
                throw new InvalidProviderData('Pixelforge returned a body that is not a JSON object.');
            }

            return $body;
        }

        $code = $response->json('error.code');
        $message = $response->json('error.message');

        throw new PixelforgeRequestFailed(
            status: $response->status(),
            errorCode: (is_string($code) ? PixelforgeErrorCode::tryFrom($code) : null) ?? PixelforgeErrorCode::Unknown,
            message: is_string($message) ? $message : 'No error message.',
            retryAfterSeconds: self::parseRetryAfter($response->header('Retry-After')),
        );
    }

    /**
     * Map every item of a response's `data` array; an item that is not an object is an error.
     *
     * @template T
     *
     * @param  array<mixed>  $body
     * @param  Closure(array<mixed>): T  $fromArray
     * @return list<T>
     */
    private function mapData(array $body, Closure $fromArray, string $context): array
    {
        if (! is_array($body['data'] ?? null)) {
            throw new InvalidProviderData("{$context} has no data array.");
        }

        return array_values(array_map(function (mixed $item) use ($fromArray, $context) {
            if (! is_array($item)) {
                throw new InvalidProviderData("{$context} has an item that is not an object.");
            }

            return $fromArray($item);
        }, $body['data']));
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout($this->connectTimeoutSeconds)
            ->timeout($this->timeoutSeconds);
    }
}
