<?php

/*
| Business and timing rules for Pixelforge image generation.
| Credentials and the base URL live in config/services.php ('pixelforge').
*/

return [

    // Our markup on the provider cost, in basis points (2500 = 25%).
    'markup_bps' => 2500,

    'http' => [
        // Seconds. They nest inside the job timeout, which nests inside the
        // queue's retry_after (90 s), so a hung call ends inside the job.
        'connect_timeout' => 5,
        'timeout' => 15,
    ],

    'submit' => [
        // Seconds the SubmitGeneration job may run before it is killed.
        'job_timeout' => 30,
        // A generation not accepted this many seconds after creation is given up.
        'deadline_seconds' => 180,
        // Extra time after the deadline for the job's retryUntil.
        'retry_until_margin_seconds' => 60,
        // Transient errors (429 rate limit, 503, 5xx, timeouts) retried after the first call,
        // with these pauses (seconds) — never shorter than the provider's Retry-After.
        'max_transient_retries' => 3,
        'transient_backoff_seconds' => [2, 5, 10],
        // Pixelforge runs at most this many generations at once per account.
        'provider_slots' => 3,
        // Pause when all our slots are busy, in seconds.
        'slot_wait_seconds' => 5,
        // Growing pause for concurrency_limit_exceeded: base doubled each time, capped.
        'concurrency_backoff_base_seconds' => 5,
        'concurrency_backoff_max_seconds' => 60,
    ],

    // Unfinished generations a single user may have at once.
    'user_active_limit' => 3,

    'credits' => [
        // What one "Buy credits" press adds to the balance, in exact USD. Never read from input.
        'pack_usd' => '5.00',
    ],

    'pricing' => [
        'cache_key' => 'pixelforge.pricing',
        // Older copies are treated as missing: the price is unavailable.
        'max_age_seconds' => 600,
    ],

    'usage' => [
        // UTC days, ending today, copied from GET /v1/usage on each sync (the API's maximum
        // range). Also the longest admin report range: older days have no provider copy.
        'sync_days' => 92,
    ],

    'report' => [
        // The admin report's range when none is given.
        'default_days' => 30,
    ],

    'webhook' => [
        // Signatures older or newer than this (seconds) are rejected, as the docs' example does.
        'tolerance_seconds' => 300,
    ],

    'reconcile' => [
        // Accepted generations not updated for this long are polled.
        'poll_after_seconds' => 120,
        'poll_batch' => 20,
        // A scan must start this long after the last create call to prove absence.
        'scan_grace_seconds' => 60,
        'list_page_size' => 100,
        // A scan reads at most this many pages; a capped scan counts as incomplete.
        'max_scan_pages' => 20,
        // Margin for Pixelforge's clock running behind ours when deciding the scan reached the oldest candidate.
        'clock_skew_seconds' => 300,
        // A queued generation with no provider id this long past its job's retry window lost its job.
        'lost_job_grace_seconds' => 60,
        // Confirming longer than this is logged as critical on every run.
        'confirming_alert_seconds' => 900,
    ],

];
