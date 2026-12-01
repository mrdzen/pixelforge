<?php

namespace App\Enums;

/**
 * Why our app gave up on a generation, with the message the user sees.
 * Every message ends with "You were not charged." — it is only ever shown
 * once that is true (see GiveUpGeneration).
 */
enum FailureReason: string
{
    case Busy = 'pixelforge_busy';
    case ContentPolicy = 'content_policy_violation';
    case DailyLimit = 'daily_limit_exceeded';
    case Internal = 'app_error';

    public function message(): string
    {
        return match ($this) {
            self::Busy => 'Pixelforge is busy right now. Please try again. You were not charged.',
            self::ContentPolicy => 'Pixelforge rejected this prompt. You were not charged.',
            self::DailyLimit => "Today's generation limit is used up. Try again tomorrow. You were not charged.",
            self::Internal => 'Something went wrong on our side. You were not charged.',
        };
    }
}
