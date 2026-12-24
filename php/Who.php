<?php

declare(strict_types=1);

namespace ZrzurBot;

use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/**
 * Which account of Zrzur belongs to which account here. The bot's own connection comes first, then a sign-in with Zrzur (extension Sign-in).
 * Somebody who disconnected the bot has none, however they sign in. A connection through Sign-in is a Link that is not saved.
 */
final class Who
{
    public static function of(User $user): ?Link
    {
        if (Prefs::query()->whereKey($user->id)->whereNotNull('left_at')->exists()) {
            return null;
        }
        $link = Link::query()->where('user_id', $user->id)->first();
        if ($link !== null) {
            return $link->setRelation('user', $user);
        }
        $found = self::signin('of', $user);

        return is_array($found) && Bot::isId($found['id'] ?? null) && ! Link::query()->where('zrzur_id', $found['id'])->exists()
            ? self::through($user, $found['id'], (string) ($found['name'] ?? '')) : null;
    }

    public static function zrzur(string $zrzur): ?Link
    {
        if (! Bot::isId($zrzur)) {
            return null;
        }
        $link = Link::query()->with('user')->where('zrzur_id', $zrzur)->first();
        if ($link !== null) {
            return $link;
        }
        $user = self::signin('user', $zrzur);
        if (! $user instanceof User) {
            return null;
        }
        $theirs = self::of($user);

        // Not when they disconnected, or connected the bot to another account of Zrzur.
        return $theirs?->zrzur_id === $zrzur ? $theirs : (Link::query()->where('user_id', $user->id)->exists() || self::left($user) ? null : self::through($user, $zrzur, ''));
    }

    /** Whether they sign in here with another account of Zrzur than this one: then this one is not theirs. */
    public static function signsInAsAnother(User $user, string $zrzur): bool
    {
        $found = self::signin('of', $user);

        return is_array($found) && Bot::isId($found['id'] ?? null) && $found['id'] !== $zrzur;
    }

    public static function left(User $user): bool
    {
        return Prefs::query()->whereKey($user->id)->whereNotNull('left_at')->exists();
    }

    private static function through(User $user, string $zrzur, string $name): Link
    {
        return (new Link(['user_id' => $user->id, 'zrzur_id' => $zrzur, 'name' => $name === '' ? $user->username : $name]))->setRelation('user', $user);
    }

    private static function signin(string $method, mixed $argument): mixed
    {
        try {
            // The tests bind their own stand-in.
            $class = app()->bound('zrzurbot.signin') ? app('zrzurbot.signin')
                : (app(ExtensionRepository::class)->enabled()->has('signin') && class_exists(\Signin\Zrzur::class) ? \Signin\Zrzur::class : null);

            return $class === null ? null : $class::$method($argument);
        } catch (Throwable $trouble) {
            report($trouble);

            return null;
        }
    }
}
