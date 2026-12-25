<?php

declare(strict_types=1);

namespace ZrzurBot;

use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Backups of a server: those of the panel (p…) and those of the extension Backups Plus (b…), when it is there and this person may see them. */
final class Store
{
    /**
     * @return array{0: list<array{ref: string, name: string, at: int, size: int, state: string}>, 1: array{make: bool, restore: bool}} the newest first
     */
    public static function list(User $user, Server $server, string $language): array
    {
        $all = [];
        foreach (Backup::query()->where('server_id', $server->id)->nonFailed()->orderByDesc('created_at')->limit(100)->get() as $backup) {
            $all[] = ['ref' => "p$backup->id", 'name' => (string) $backup->name, 'at' => (int) $backup->created_at->getTimestamp(), 'size' => (int) $backup->bytes, 'state' => $backup->completed_at === null ? 'busy' : 'done'];
        }
        $may = ['make' => false, 'restore' => false];
        if (Neighbour::backups()) {
            try {
                $there = Neighbour::ask('backups-plus', \Backups\ServerController::class, 'index', $user, $server, $language);
                $works = ($there['trouble'] ?? null) === null;
                $may = ['make' => $works && ($there['may']['make'] ?? false) === true, 'restore' => $works && ($there['may']['restore'] ?? false) === true];
                foreach (array_slice((array) ($there['backups'] ?? []), 0, 100) as $one) {
                    if (! is_int($one['id'] ?? null)) {
                        continue;
                    }
                    $note = trim((string) ($one['note'] ?? ''));
                    $all[] = ['ref' => "b$one[id]", 'name' => $note !== '' ? $note : Neighbour::name('backups-plus'), 'at' => (int) strtotime((string) ($one['at'] ?? '')), 'size' => (int) ($one['size'] ?? 0),
                        'state' => ($one['missing'] ?? false) || ($one['away'] ?? false) ? 'away' : 'done'];
                }
            } catch (Refused) {
                // Not for this person, or not on this server: then only those of the panel.
            }
        }
        usort($all, static fn (array $one, array $other): int => $other['at'] <=> $one['at']);

        return [$all, $may];
    }

    /** @return array{ref: string, name: string, at: int, size: int, state: string} one that can be restored, looked up anew */
    public static function find(User $user, Server $server, string $language, string $ref): array
    {
        [$all] = self::list($user, $server, $language);

        return array_find($all, static fn (array $one): bool => $one['ref'] === $ref && $one['state'] === 'done') ?? throw new Refused('backup_gone');
    }

    public static function restore(Link $link, Server $server, string $language, string $ref): void
    {
        if ($ref[0] === 'p') {
            $backup = Backup::query()->where('server_id', $server->id)->find((int) substr($ref, 1)) ?? throw new Refused('backup_gone');
            Act::restore($link, $server, $backup);

            return;
        }
        // Over the files that are there, with a backup of now before it, as its own page suggests. Databases stay as they are.
        Act::there($link, $server, 'restore', static fn (User $user): array => Neighbour::ask('backups-plus', \Backups\ServerController::class, 'restore', $user, $server, $language,
            ['paths' => [], 'how' => 'over', 'stop' => true, 'start' => true, 'safety' => true, 'databases' => []], ['backup' => (int) substr($ref, 1)]));
    }

    /** True when it is over, null while it runs, false when nobody can say from here. */
    public static function restored(Server $server, string $ref): ?bool
    {
        if ($ref[0] !== 'p') {
            return false;
        }

        return Server::query()->whereKey($server->id)->value('status') === Server::STATUS_RESTORING_BACKUP ? null : true;
    }
}
