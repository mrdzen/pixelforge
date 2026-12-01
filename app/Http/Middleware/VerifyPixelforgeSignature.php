<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a webhook through only when `Pixelforge-Signature: t=<unix>,v1=<hex>` is an
 * HMAC-SHA256 of "<t>.<raw body>" with our signing secret and t is within the
 * tolerance of now (past or future). Checked on the raw body, before anything
 * decodes it; answers 400 itself so nothing downstream runs.
 */
class VerifyPixelforgeSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.pixelforge.webhook_secret');

        if ($secret === '') {
            Log::critical('Pixelforge webhook received but no signing secret is configured.');

            return response()->noContent(400);
        }

        [$timestamp, $signatures] = $this->parse((string) $request->header('Pixelforge-Signature'));
        $tolerance = (int) config('pixelforge.webhook.tolerance_seconds');

        if ($timestamp === null || $signatures === [] || abs(now()->getTimestamp() - $timestamp) > $tolerance) {
            return response()->noContent(400);
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return $next($request);
            }
        }

        return response()->noContent(400);
    }

    /**
     * @return array{0: int|null, 1: list<string>} the timestamp and every v1 signature
     */
    private function parse(string $header): array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        return [$timestamp, $signatures];
    }
}
