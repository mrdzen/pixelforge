<?php

use Illuminate\Support\Facades\Schedule;

// Pages read only this copy; it goes stale after pixelforge.pricing.max_age_seconds.
// The overlap lock expires after 2 minutes (one run is bounded by the HTTP timeouts),
// so a killed run cannot block refreshes for the default 24 hours.
Schedule::command('pixelforge:refresh-pricing')->everyFiveMinutes()->withoutOverlapping(2);
