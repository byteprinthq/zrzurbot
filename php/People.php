<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Database\Eloquent\Builder;
use Pterodactyl\Http\Middleware\RequireTwoFactorAuthentication;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Who somebody in the chat is in the panel, and what this person may do. Asked again at every use, nothing is remembered. */
final class People
{
    /** The right of the panel behind each action. */
    private const array RIGHTS = [
        'start' => 'control.start', 'stop' => 'control.stop', 'kill' => 'control.stop', 'restart' => 'control.restart',
        'console' => 'websocket.connect', 'command' => 'control.console', 'backup' => 'backup.create', 'schedule' => 'schedule.update', 'players' => null, 'view' => null,
    ];

    public static function linked(string $zrzur): ?Link
    {
        return Who::zrzur($zrzur);
    }

    /** The panel lets nobody work who still has to switch two-factor sign-in on. Neither does the chat. */
    public static function needsTwoFactor(User $user): bool
    {
        $level = (int) config('pterodactyl.auth.2fa_required');

        return ! $user->use_totp && ($level === RequireTwoFactorAuthentication::LEVEL_ALL || ($level === RequireTwoFactorAuthentication::LEVEL_ADMIN && $user->root_admin));
    }

    public static function reaches(User $user, Server $server): bool
    {
        return $user->root_admin || $server->owner_id === $user->id || $server->subusers()->where('user_id', $user->id)->exists();
    }

    /** Allowed by the owner of the panel for the chat, and by the panel for this person on this server. */
    public static function may(User $user, Server $server, string $action): bool
    {
        if (! array_key_exists($action, self::RIGHTS) || ($action !== 'view' && ! in_array($action, Bot::actions(), true)) || ! self::reaches($user, $server)) {
            return false;
        }
        // The extension Plans may close the bot, or some of its actions, for this server. It only ever takes away.
        if ($action !== 'view' && (! Allowed::open($server) || ! in_array($action, (array) Allowed::limit($server, 'actions', Bot::ACTIONS), true))) {
            return false;
        }
        $right = self::RIGHTS[$action];

        return $right === null || $user->can($right, $server);
    }

    /** @return Builder<Server> the own servers first; an administrator then has all the others too */
    public static function servers(User $user, string $search = ''): Builder
    {
        $mine = $user->accessibleServers()->pluck('servers.id')->all();
        $query = Server::query()->with(['node', 'allocation', 'egg']);
        if (! $user->root_admin) {
            $query->whereIn('id', $mine);
        }
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $any) => $any->where('name', 'like', $like)->orWhere('uuidShort', 'like', $like));
        }
        if ($user->root_admin && $mine !== []) {
            $query->orderByRaw('case when id in ('.implode(',', array_map(intval(...), $mine)).') then 0 else 1 end');
        }

        return $query->orderBy('name')->orderBy('id');
    }

    /** A server by its short id, or by its exact name when only one of this person's servers is called so. */
    public static function server(User $user, string $which): ?Server
    {
        // Zrzur may send back what its list showed, "Name (id)", instead of the id behind it.
        $which = (string) preg_replace('/^.*\(([0-9a-f]{8})\)$/su', '$1', trim($which));
        if ($which === '' || mb_strlen($which) > 200) {
            return null;
        }
        $found = self::servers($user)->where('uuidShort', $which)->first();
        if ($found !== null) {
            return $found;
        }
        $named = self::servers($user)->where('name', $which)->limit(2)->get();

        return $named->count() === 1 ? $named->first() : null;
    }
}
