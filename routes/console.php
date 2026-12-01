<?php

use Illuminate\Support\Facades\Schedule;

// Pages read only this copy; it goes stale after pixelforge.pricing.max_age_seconds.
// The overlap lock expires after 2 minutes (one run is bounded by the HTTP timeouts),
// so a killed run cannot block refreshes for the default 24 hours.
Schedule::command('pixelforge:refresh-pricing')->everyFiveMinutes()->withoutOverlapping(2);

// Completes generations whose webhooks never arrived and settles lost create responses.
// A run is bounded: polling stops when Pixelforge is unreachable or rate-limiting, and a
// list scan stops at pixelforge.reconcile.max_scan_pages. The overlap lock therefore
// expires after 10 minutes instead of 24 hours.
Schedule::command('pixelforge:reconcile')->everyMinute()->withoutOverlapping(10);

// The admin report compares our costs with this copy of Pixelforge's usage. One call
// per run, bounded by the HTTP timeouts, so the overlap lock expires after 2 minutes.
Schedule::command('pixelforge:sync-usage')->everyTenMinutes()->withoutOverlapping(2);
