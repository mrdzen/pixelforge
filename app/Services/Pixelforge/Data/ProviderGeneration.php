<?php

namespace App\Services\Pixelforge\Data;

use App\Enums\GenerationStatus;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * A Pixelforge generation object — from a create response, a GET, the list,
 * or a webhook event. `usage` and `rates` are kept as received and parsed only
 * where they are billed, so a bad value fails loudly at that point.
 */
final readonly class ProviderGeneration
{
    /**
     * @param  array<string, string>  $metadata
     * @param  array<mixed>|null  $rates
     * @param  array<mixed>|null  $usage
     */
    public function __construct(
        public string $id,
        public GenerationStatus $status,
        public array $metadata,
        public ?array $rates,
        public ?array $usage,
        public ?string $imageUrl,
        public ?CarbonImmutable $imageUrlExpiresAt,
        public ?string $errorCode,
        public ?string $errorMessage,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $completedAt,
    ) {}

    /**
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;

        if (! is_string($id) || ! str_starts_with($id, 'gen_')) {
            throw new InvalidProviderData('Generation object has no gen_ id.');
        }

        $status = is_string($data['status'] ?? null) ? GenerationStatus::tryFrom($data['status']) : null;

        if ($status === null) {
            throw new InvalidProviderData("Generation [{$id}] has an unknown status.");
        }

        $metadata = $data['metadata'] ?? [];

        if (! is_array($metadata)) {
            throw new InvalidProviderData("Generation [{$id}] has invalid metadata.");
        }

        $error = is_array($data['error'] ?? null) ? $data['error'] : [];

        return new self(
            id: $id,
            status: $status,
            metadata: array_filter($metadata, is_string(...)),
            rates: self::optionalArray($data, 'rates', $id),
            usage: self::optionalArray($data, 'usage', $id),
            imageUrl: self::optionalString($data, 'image_url', $id),
            imageUrlExpiresAt: self::optionalTime($data, 'image_url_expires_at', $id),
            errorCode: self::optionalString($error, 'code', $id),
            errorMessage: self::optionalString($error, 'message', $id),
            createdAt: self::optionalTime($data, 'created_at', $id),
            startedAt: self::optionalTime($data, 'started_at', $id),
            completedAt: self::optionalTime($data, 'completed_at', $id),
        );
    }

    /** Our generation's uuid, sent as metadata.generation_id. */
    public function generationUuid(): ?string
    {
        return $this->metadata['generation_id'] ?? null;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>|null
     */
    private static function optionalArray(array $data, string $key, string $id): ?array
    {
        $value = $data[$key] ?? null;

        if ($value !== null && ! is_array($value)) {
            throw new InvalidProviderData("Generation [{$id}] field [{$key}] is not an object.");
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function optionalString(array $data, string $key, string $id): ?string
    {
        $value = $data[$key] ?? null;

        if ($value !== null && ! is_string($value)) {
            throw new InvalidProviderData("Generation [{$id}] field [{$key}] is not a string.");
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function optionalTime(array $data, string $key, string $id): ?CarbonImmutable
    {
        $value = self::optionalString($data, $key, $id);

        if ($value === null) {
            return null;
        }

        // Strict ISO 8601 with a zone: Carbon::parse() would turn "" or "tomorrow" into a
        // time, and a wrong completed_at puts the cost on the wrong UTC day.
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            throw new InvalidProviderData("Generation [{$id}] field [{$key}] is not an ISO 8601 timestamp.");
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable $e) {
            throw new InvalidProviderData("Generation [{$id}] field [{$key}] is not a timestamp.", previous: $e);
        }
    }
}
