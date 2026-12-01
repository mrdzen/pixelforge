<?php

namespace App\Services\Pixelforge\Exceptions;

use RuntimeException;

/**
 * Pixelforge returned data we cannot use exactly: a missing field, a wrong type,
 * or a rate that is not a whole number of nanodollars per token. Never rounded
 * or defaulted — callers log it as critical and stop.
 *
 * Deliberately not a PixelforgeException: the call itself succeeded (2xx), so for
 * a create call it proves nothing about the outcome and must never be handled as
 * a rejection — the write-ahead `create_outcome_unknown` flag stays set.
 */
class InvalidProviderData extends RuntimeException {}
