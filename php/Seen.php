<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\DB;

/** Every request of Zrzur counts once. Kept in the database, because the panel empties its cache whenever an extension is installed. */
final class Seen
{
    /** Longer than a signed request stays valid, and longer than two listeners hear the same press. */
    public const int KEPT = 2 * Signature::TOLERANCE + 300;

    /** True for the first one who asks, false for everybody after. */
    public static function first(string $id): bool
    {
        // Now and then what is over goes. No job of its own for that.
        if (random_int(1, 50) === 1) {
            DB::table('zrzurbot_requests')->where('until', '<', time())->limit(5000)->delete();
        }

        return DB::table('zrzurbot_requests')->insertOrIgnore(['id' => $id, 'until' => time() + self::KEPT]) === 1;
    }
}
