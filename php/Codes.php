<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/** One-time links for /link. The address holds the code; the number is only shown in the chat, so a passed-on address alone is worth nothing. */
final class Codes
{
    public const int MINUTES = 10;

    private const int TRIES = 3;

    /** @return array{code: string, number: string} */
    public static function make(string $zrzur, string $name, string $interaction, #[\SensitiveParameter] string $key): array
    {
        $code = Str::random(48);
        $number = (string) random_int(100000, 999999);
        // A new link ends the one before.
        $old = Cache::get("zrzurbot:code-of:$zrzur");
        if (is_string($old)) {
            Cache::forget($old);
        }
        $place = self::place($code);
        $until = now()->addMinutes(self::MINUTES);
        Cache::put($place, Crypt::encrypt(['zrzur' => $zrzur, 'name' => $name, 'number' => $number, 'interaction' => $interaction, 'key' => $key]), $until);
        Cache::put("zrzurbot:code-of:$zrzur", $place, $until);

        return ['code' => $code, 'number' => $number];
    }

    /** @return array{zrzur: string, name: string, number: string, interaction: string, key: string}|null */
    public static function look(string $code): ?array
    {
        $kept = strlen($code) === 48 ? Cache::get(self::place($code)) : null;

        return is_string($kept) ? Crypt::decrypt($kept) : null;
    }

    /** @return array{zrzur: string, name: string, number: string, interaction: string, key: string}|null null for a wrong number; after three of them the link is over */
    public static function take(string $code, string $number): ?array
    {
        $kept = self::look($code);
        if ($kept === null) {
            return null;
        }
        $place = self::place($code);
        if (! hash_equals($kept['number'], $number)) {
            Cache::add("$place:tries", 0, now()->addMinutes(self::MINUTES));
            if ((int) Cache::increment("$place:tries") >= self::TRIES) {
                Cache::forget($place);
            }

            return null;
        }

        // Two clicks at the same time: only one of them gets it.
        return Cache::pull($place) === null ? null : $kept;
    }

    /**
     * The same for somebody whose sign-in shows that this account of Zrzur is theirs. The caller has asked that.
     *
     * @return array{zrzur: string, name: string, number: string, interaction: string, key: string}|null
     */
    public static function known(string $code): ?array
    {
        $kept = self::look($code);

        return $kept === null || Cache::pull(self::place($code)) === null ? null : $kept;
    }

    private static function place(string $code): string
    {
        return 'zrzurbot:code:'.hash('sha256', $code);
    }

    /** The other way round: the panel makes a code for the person signed in there, and Start in Zrzur brings it back. */
    public static function start(int $user): string
    {
        $code = bin2hex(random_bytes(24));
        \Illuminate\Support\Facades\Cache::put('zrzurbot:start:'.hash('sha256', $code), $user, self::MINUTES * 60);

        return $code;
    }

    /**
     * Somebody said yes in Zrzur after Start. Nothing is connected: the panel asks its own person whether that account is theirs.
     * A later yes takes the place of an earlier one, so whoever opened the link first cannot keep the right one out.
     *
     * @param  array{id: string, name: string, avatar: string|null, code: string}  $offer
     */
    public static function offer(int $user, #[\SensitiveParameter] array $offer): void
    {
        Cache::put("zrzurbot:offer:$user", Crypt::encrypt($offer), self::MINUTES * 60);
    }

    /** @return array{id: string, name: string, avatar: string|null, code: string}|null null as well once the link it came from has ended */
    public static function offered(int $user): ?array
    {
        $kept = Cache::get("zrzurbot:offer:$user");
        $offer = is_string($kept) ? Crypt::decrypt($kept) : null;

        return $offer !== null && self::started($offer['code']) === $user ? $offer : null;
    }

    /** The answer was given: with a no, the link is over too. */
    public static function answered(int $user): void
    {
        $offer = self::offered($user);
        if ($offer !== null) {
            self::started($offer['code'], true);
        }
        Cache::forget("zrzurbot:offer:$user");
    }

    /** Whose code this is. Taken: it is used up. */
    public static function started(string $code, bool $take = false): ?int
    {
        $key = 'zrzurbot:start:'.hash('sha256', $code);
        $user = $take ? \Illuminate\Support\Facades\Cache::pull($key) : \Illuminate\Support\Facades\Cache::get($key);

        return is_numeric($user) ? (int) $user : null;
    }
}
