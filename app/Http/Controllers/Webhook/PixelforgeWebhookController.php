<?php

namespace App\Http\Controllers\Webhook;

use App\Actions\Webhook\HandlePixelforgeEvent;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Pixelforge events, already signature-checked by VerifyPixelforgeSignature. Every
 * verified delivery gets 204 — processed, duplicate, ping, unknown type or
 * generation — so Pixelforge retries only real failures (a thrown exception → 500).
 */
class PixelforgeWebhookController extends Controller
{
    public function __invoke(Request $request, HandlePixelforgeEvent $handle): Response
    {
        $handle->handle($request->json()->all());

        return response()->noContent();
    }
}
