<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A signature-verified Pixelforge event, stored once per event id. Written only
 * by HandlePixelforgeEvent with insertOrIgnore; kept for audit and debugging.
 *
 * @property int $id
 * @property string $event_id
 * @property string $type
 * @property string|null $provider_generation_id
 * @property array<string, mixed> $payload
 * @property CarbonImmutable|null $created_at
 */
class WebhookEvent extends Model
{
    public const null UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }
}
