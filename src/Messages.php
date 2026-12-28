<?php

declare(strict_types=1);

namespace EmailValidation\Yii;

/** The error a failed address gets, by verdict (English; replace them with the rule's or validator's `message`). */
final class Messages
{
    public const DEFAULT = [
        'invalid' => 'This email address cannot receive email. Please check it for typos.',
        'disposable' => 'Please use a permanent email address, not a disposable one.',
        'catch_all' => 'We could not confirm that this email address can receive email. Please use another address.',
        'unknown' => 'We could not confirm that this email address can receive email. Please try again or use another address.',
        'unavailable' => 'We could not check this email address right now. Please try again in a moment.',
    ];

    /** The message for a verdict: yours when given, else the default. */
    public static function for(string $verdict, ?string $message = null): string
    {
        return $message ?? self::DEFAULT[$verdict] ?? self::DEFAULT['invalid'];
    }
}
