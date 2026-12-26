<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use RuntimeException;

/** What the owner of one server, or a helper with the right, may set up: messages about that server into a channel they may write in. */
final class OwnerRules
{
    private const int VIEW = 1 << 20;

    private const int SEND = 1 << 22;

    public const int DEFAULT = 5;

    /** @param string $what messages, or bot for the server's own bot */
    public static function may(User $user, Server $server, string $what = 'messages'): bool
    {
        return $user->root_admin || $server->owner_id === $user->id || $user->can("ext.zrzurbot.$what", $server);
    }

    /** How many rules this server may have; 0: none. With a bot of its own it does not need the panel's. */
    public static function limit(Server $server, ?Own $own = null): int
    {
        return ($own !== null || Bot::ownersMay()) && Allowed::open($server) ? (int) Allowed::limit($server, 'rules', self::DEFAULT) : 0;
    }

    /** Asked before every send: whoever lost the right, or a channel taken back, stops the messages. */
    public static function still(Rule $rule): bool
    {
        if ($rule->server_id === null) {
            // The further bot it goes through may be switched off or gone.
            return $rule->own_id === null || rescue(static fn (): bool => $rule->bot()?->runs() === true, false, false);
        }
        $user = User::query()->find($rule->user_id);
        if ($rule->own_id !== null) {
            return $user !== null && $rule->server !== null && self::may($user, $rule->server) && Own::writes($rule->server)?->id === $rule->own_id;
        }

        return Bot::ownersMay() && $user !== null && $rule->server !== null && self::may($user, $rule->server) && Allowed::open($rule->server)
            && in_array($rule->channel_id, Bot::ownerChannels(), true) && in_array($rule->channel_id, array_column(self::writes($user) ?? [['id' => $rule->channel_id]], 'id'), true);
    }

    /**
     * The channels the owner of the panel opened for this in which this person may write in the chat.
     *
     * @return list<array{id: string, name: string}>
     */
    public static function channels(User $user): array
    {
        return self::writes($user) ?? [];
    }

    /** @return list<array{id: string, name: string}> the channels the server's own bot sees; none while Zrzur does not answer */
    public static function ownChannels(Own $own): array
    {
        return Cache::remember("zrzurbot:own-channels:$own->id:$own->chat_id", 30, static function () use ($own): ?array {
            try {
                return Own::as($own, static fn (): array => AdminController::there()['channels']);
            } catch (RuntimeException) {
                return null;
            }
        }) ?? [];
    }

    /** @return list<array{id: string, name: string}>|null null when Zrzur cannot tell at the moment */
    private static function writes(User $user): ?array
    {
        $link = Who::of($user);
        $open = Bot::ownerChannels();
        if ($link === null || $open === [] || ! Bot::ready()) {
            return [];
        }

        return Cache::remember("zrzurbot:writes:$link->zrzur_id:".md5(implode(',', $open)), 60, static function () use ($link, $open): ?array {
            try {
                $there = Api::bot()->server(Bot::text('server_id'));
                $member = Api::bot()->member(Bot::text('server_id'), $link->zrzur_id);
            } catch (RuntimeException $problem) {
                // Not on the chat server any more, or no word from Zrzur, which is not remembered.
                return $problem instanceof ApiProblem && in_array($problem->status, [403, 404], true) ? [] : null;
            }
            $found = [];
            foreach ((array) ($there['channels'] ?? []) as $channel) {
                if (is_array($channel) && in_array($channel['_id'] ?? '', $open, true)
                    && (self::permissions($there, $channel, $member, $link->zrzur_id) & (self::VIEW | self::SEND)) === (self::VIEW | self::SEND)) {
                    $found[] = ['id' => (string) $channel['_id'], 'name' => Text::label((string) ($channel['name'] ?? ''), 60)];
                }
            }

            return $found;
        });
    }

    /**
     * As Zrzur works it out: the server's default, then the roles from the lowest to the highest, then the same two for the channel.
     *
     * @param  array<mixed>  $server
     * @param  array<mixed>  $channel
     * @param  array<mixed>  $member
     */
    public static function permissions(array $server, array $channel, array $member, string $user): int
    {
        if (($server['owner'] ?? null) === $user) {
            return PHP_INT_MAX;
        }
        $apply = static fn (int $value, mixed $change): int => is_array($change) ? ($value | (int) ($change['a'] ?? 0)) & ~(int) ($change['d'] ?? 0) : $value;
        $roles = array_intersect_key((array) ($server['roles'] ?? []), array_flip(array_filter((array) ($member['roles'] ?? []), is_string(...))));
        uasort($roles, static fn (mixed $a, mixed $b): int => (int) ($b['rank'] ?? 0) <=> (int) ($a['rank'] ?? 0));
        $value = (int) ($server['default_permissions'] ?? 0);
        foreach ($roles as $role) {
            $value = $apply($value, $role['permissions'] ?? null);
        }
        $value = $apply($value, $channel['default_permissions'] ?? null);
        foreach (array_keys($roles) as $id) {
            $value = $apply($value, $channel['role_permissions'][$id] ?? null);
        }

        return $value;
    }
}
