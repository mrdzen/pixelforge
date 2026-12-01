<?php

namespace App\Actions\Webhook;

use App\Actions\Generation\ApplyGenerationUpdate;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Data\ProviderGeneration;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Record a verified Pixelforge event once and apply it. One transaction: the event
 * row is inserted with insertOrIgnore on its event id, and only an actual insert is
 * applied — a redelivery is "zero rows", never a caught unique violation (which on
 * Postgres would abort the transaction). If applying throws, the insert rolls back
 * and Pixelforge retries the delivery.
 */
class HandlePixelforgeEvent
{
    public function __construct(private readonly ApplyGenerationUpdate $apply) {}

    /**
     * @param  array<mixed>  $event  the decoded, signature-verified body
     *
     * @throws InvalidProviderData when a generation event carries an object we cannot read
     */
    public function handle(array $event): void
    {
        $eventId = $event['id'] ?? null;
        $type = $event['type'] ?? null;

        if (! is_string($eventId) || $eventId === '' || ! is_string($type)) {
            Log::warning('Pixelforge webhook without an event id or type ignored.', ['event' => $event]);

            return;
        }

        $object = $this->generationObject($type, $event);

        DB::transaction(function () use ($event, $eventId, $type, $object): void {
            $inserted = WebhookEvent::query()->insertOrIgnore([
                'event_id' => $eventId,
                'type' => $type,
                'provider_generation_id' => $object?->id,
                'payload' => json_encode($event, JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            if ($inserted === 0 || $object === null) {
                return;
            }

            $generation = $this->findGeneration($object);

            if ($generation === null) {
                Log::info('Pixelforge event for a generation we do not know.', ['event_id' => $eventId, 'provider_id' => $object->id]);

                return;
            }

            $this->apply->handle($generation, $object);
        });
    }

    /**
     * The generation object of a `generation.*` event; null for `ping` and unknown types.
     *
     * @param  array<mixed>  $event
     */
    private function generationObject(string $type, array $event): ?ProviderGeneration
    {
        if (! str_starts_with($type, 'generation.')) {
            return null;
        }

        $object = $event['data']['object'] ?? null;

        if (! is_array($object)) {
            throw new InvalidProviderData("Pixelforge event [{$type}] has no generation object.");
        }

        return ProviderGeneration::fromArray($object);
    }

    /**
     * By our uuid only: an event can arrive before the create response, and an object
     * without our uuid could never be applied anyway. A value that is not a uuid is
     * not ours (and would be a query error on Postgres's uuid column).
     */
    private function findGeneration(ProviderGeneration $object): ?Generation
    {
        $uuid = $object->generationUuid();

        return $uuid !== null && Str::isUuid($uuid)
            ? Generation::query()->where('uuid', $uuid)->first()
            : null;
    }
}
