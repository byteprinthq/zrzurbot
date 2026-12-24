<?php

declare(strict_types=1);

namespace ZrzurBot;

/** The signature on every request from Zrzur: v1= and the hex HMAC-SHA256 of "v1:<time>:<body as it came>". */
final class Signature
{
    /** How far the time of a request may be from the clock here, in seconds. */
    public const int TOLERANCE = 300;

    public static function sign(#[\SensitiveParameter] string $secret, int $time, string $body): string
    {
        return 'v1='.hash_hmac('sha256', "v1:$time:$body", $secret);
    }

    public static function valid(#[\SensitiveParameter] string $secret, string $time, string $body, string $signature, int $now): bool
    {
        if ($secret === '' || preg_match('/^\d{1,12}$/D', $time) !== 1 || abs((int) $time - $now) > self::TOLERANCE) {
            return false;
        }

        return hash_equals(self::sign($secret, (int) $time, $body), $signature);
    }
}
