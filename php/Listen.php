<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Pterodactyl\Events\Auth\DirectLogin;
use Pterodactyl\Events\Extensions\ExtensionInstalled;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Events\Server\Deleted;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Events\Subuser\Created as SubuserCreated;
use Pterodactyl\Events\Subuser\Deleted as SubuserDeleted;
use Pterodactyl\Events\User\Created as UserCreated;
use Pterodactyl\Events\User\Deleted as UserDeleted;
use Pterodactyl\Jobs\Schedule\RunTaskJob;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;

/** What the panel says by itself. A trouble here never breaks what the panel is doing. */
final class Listen
{
    public static function start(): void
    {
        Event::listen(Deleted::class, static fn (Deleted $event) => rescue(static fn () => Tell::that('deleted', $event->server)));
        Event::listen(UserCreated::class, static fn (UserCreated $event) => rescue(static fn () => Tell::that('user_created', null, ['user' => $event->user->username])));
        Event::listen(UserDeleted::class, static fn (UserDeleted $event) => rescue(static fn () => Tell::that('user_deleted', null, ['user' => $event->user->username])));
        // What was kept about a person goes with the account.
        Event::listen(UserDeleted::class, static fn (UserDeleted $event) => rescue(static function () use ($event): void {
            Prefs::query()->whereKey($event->user->id)->delete();
            Link::query()->where('user_id', $event->user->id)->delete();
        }));
        Event::listen(DirectLogin::class, static function (DirectLogin $event): void {
            if ($event->user->root_admin) {
                rescue(static fn () => Tell::that('admin_login', null, ['user' => $event->user->username]));
            }
        });
        foreach ([SubuserCreated::class => 'subuser_added', SubuserDeleted::class => 'subuser_removed'] as $class => $word) {
            Event::listen($class, static fn (object $event) => rescue(static fn () => Tell::that($word, $event->subuser->server, ['user' => $event->subuser->user?->username])));
        }
        Event::listen(ExtensionInstalled::class, static fn (ExtensionInstalled $event) => rescue(static fn () => Tell::that('ext_installed', null, ['detail' => $event->manifest->name])));
        Event::listen(ExtensionRemoved::class, static fn (ExtensionRemoved $event) => $event->identifier === Bot::ID ? null : rescue(static fn () => Tell::that('ext_removed', null, ['detail' => $event->identifier])));
        Event::listen(JobFailed::class, static function (JobFailed $event): void {
            rescue(static function () use ($event): void {
                if ($event->job->resolveName() !== RunTaskJob::class) {
                    return;
                }
                $job = unserialize($event->job->payload()['data']['command']);
                $schedule = $job->task->schedule;
                Tell::that('schedule_failed', $schedule->server, ['detail' => $schedule->name]);
            });
        });
    }

    /** The results of operations on servers. */
    public static function operation(OperationCompleted $event): void
    {
        $word = match ($event->operation) {
            'provision' => 'created',
            'suspend' => 'suspended',
            'unsuspend' => 'unsuspended',
            'install' => $event->successful ? 'installed' : 'install_failed',
            'reinstall' => $event->successful ? 'reinstalled' : 'reinstall_failed',
            'transfer' => $event->successful ? 'transferred' : 'transfer_failed',
            'backup' => $event->successful ? 'backup_done' : 'backup_failed',
            default => null,
        };
        $server = $word === null ? null : Server::query()->where('uuid', $event->serverUuid)->first();
        if ($server === null) {
            return;
        }
        Tell::that($word, $server, ['detail' => $event->operation === 'backup' ? Backup::query()->where('uuid', $event->resourceUuid)->value('name') : null]);
    }
}
