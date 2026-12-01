<?php

namespace App\Enums;

/**
 * Who decided a generation failed. A failure decided by our app (deadline, retries
 * exhausted) can be overridden by a later provider object; Pixelforge's is final.
 */
enum FailureSource: string
{
    case Provider = 'provider';
    case App = 'app';
}
