<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\Cache;

/** Roles of the chat server that a button gives and takes back. Only for the person who presses, and never one that looks after others. */
final class Roles
{
    /** Channels, server, permissions, roles, emojis, stickers, remove, ban, time out, assign, nicknames, avatars, messages, webhooks, mute, deafen, move, mention all, join requests, administrator. */
    private const array POWER = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 11, 13, 23, 24, 33, 34, 35, 37, 42, 46];

    /**
     * Whether a button may give this role, as the chat server has it now.
     *
     * @param  array<string, mixed>  $role
     */
    public static function givable(array $role): bool
    {
        $allows = is_numeric($role['permissions']['a'] ?? null) ? (int) $role['permissions']['a'] : 0;

        // With an owner it is the role of a bot, which nobody can give by hand.
        return ($role['owner'] ?? null) === null && array_all(self::POWER, static fn (int $bit): bool => ($allows & (1 << $bit)) === 0);
    }

    /** Puts it on, or takes it off again. @return array{0: bool, 1: string} whether they wear it now, and its name */
    public static function turn(string $zrzur, string $role): array
    {
        [, $wears, $name] = self::change($zrzur, $role, null);

        return [$wears, $name];
    }

    /** Puts it on or takes it off. @return bool whether that changed anything */
    public static function put(string $zrzur, string $role, bool $on): bool
    {
        return self::change($zrzur, $role, $on)[0];
    }

    /** @return array{0: bool, 1: bool, 2: string} */
    private static function change(string $zrzur, string $role, ?bool $on): array
    {
        $server = Bot::text('server_id');
        // Two buttons at the same moment: each writes all roles of the person, so one after the other.
        $lock = Cache::lock("zrzurbot:roles:$server:$zrzur", 20);
        if (! $lock->block(8)) {
            throw new Refused('slow');
        }
        try {
            $one = Api::bot()->server($server)['roles'][$role] ?? null;
            if (! is_array($one) || ! self::givable($one)) {
                throw new Refused('role_not');
            }
            $has = array_values(array_filter((array) (Api::bot()->member($server, $zrzur)['roles'] ?? []), is_string(...)));
            $wears = in_array($role, $has, true);
            $on ??= ! $wears;
            if ($on !== $wears) {
                Api::bot()->wears($server, $zrzur, $on ? [...$has, $role] : array_values(array_diff($has, [$role])));
            }

            return [$on !== $wears, $on, Text::name((string) ($one['name'] ?? ''), 60)];
        } catch (ApiProblem $problem) {
            throw $problem->status === 403 ? new Refused('role_may_not') : $problem;
        } finally {
            $lock->release();
        }
    }
}
