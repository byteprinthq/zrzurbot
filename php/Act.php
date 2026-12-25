<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Validation\ValidationException;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Backups\RestoresBackups;
use Pterodactyl\Contracts\Schedules\ProcessesSchedules;
use Pterodactyl\Contracts\Schedules\UpdatesSchedules;
use Pterodactyl\Contracts\Servers\ReadsServerLogs;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Http\Server\ServerStateConflictException;
use Pterodactyl\Exceptions\Service\Backup\TooManyBackupsException;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Everything the chat can do to a server, through the panel's own actions. The right is asked again here, right before it happens. */
final class Act
{
    public static function power(Link $link, Server $server, string $signal): void
    {
        self::on($link, $server, $signal, fn () => app(SendsServerPower::class)->send($server, $signal));
    }

    public static function command(Link $link, Server $server, string $command): void
    {
        self::on($link, $server, 'command', fn () => app(SendsServerCommands::class)->send($server, $command));
    }

    /** @return list<string> as many as the node gives, without what is private */
    public static function lines(Link $link, Server $server, int $most = 100): array
    {
        return self::on($link, $server, 'console', fn (): array => Neighbour::clean($server, array_values(app(ReadsServerLogs::class)->read($server, $most))));
    }

    public static function backup(Link $link, Server $server, ?string $name): Backup
    {
        return self::on($link, $server, 'backup', fn (): Backup => app(InitiatesBackups::class)->initiate($server, $name));
    }

    public static function restore(Link $link, Server $server, Backup $backup): void
    {
        self::on($link, $server, 'restore', function (User $user) use ($server, $backup): void {
            if ($backup->server_id !== $server->id) {
                throw new Refused('backup_gone');
            }
            app(RestoresBackups::class)->restore($server, $backup, $user, false);
        });
    }

    /** Switches a schedule on or off; everything else about it stays. */
    public static function turn(Link $link, Server $server, Schedule $schedule, bool $on): void
    {
        self::on($link, $server, 'schedule', function () use ($server, $schedule, $on): void {
            if ($schedule->server_id !== $server->id) {
                throw new Refused('schedule_gone');
            }
            app(UpdatesSchedules::class)->update($schedule, [
                'name' => $schedule->name, 'minute' => $schedule->cron_minute, 'hour' => $schedule->cron_hour, 'day_of_month' => $schedule->cron_day_of_month,
                'month' => $schedule->cron_month, 'day_of_week' => $schedule->cron_day_of_week, 'is_active' => $on, 'only_when_online' => $schedule->only_when_online,
            ]);
        });
    }

    /**
     * Something another extension does, with this person's rights there.
     *
     * @template T
     *
     * @param  \Closure(User): T  $work
     * @return T
     */
    public static function there(Link $link, Server $server, string $action, \Closure $work): mixed
    {
        return self::on($link, $server, $action, $work);
    }

    public static function schedule(Link $link, Server $server, Schedule $schedule): void
    {
        self::on($link, $server, 'schedule', function () use ($server, $schedule): void {
            if ($schedule->server_id !== $server->id) {
                throw new Refused('schedule_gone');
            }
            app(ProcessesSchedules::class)->process($schedule, true);
        });
    }

    /**
     * @template T
     *
     * @param  \Closure(User): T  $work
     * @return T
     */
    private static function on(Link $link, Server $server, string $action, \Closure $work): mixed
    {
        $user = $link->user()->first();
        if ($user === null || ! People::may($user, $server, $action)) {
            throw new Refused('no_right');
        }
        try {
            $server->validateCurrentState();

            return Byline::as($user, '@'.$link->name, static fn (): mixed => $work($user));
        } catch (ServerStateConflictException) {
            throw new Refused('busy');
        } catch (TooManyBackupsException) {
            throw new Refused($server->backup_limit > 0 ? 'backups_full' : 'backups_none', ['count' => (int) $server->backup_limit]);
        } catch (DaemonConnectionException $problem) {
            throw new Refused($problem->getStatusCode() === 409 ? 'busy' : 'silent');
        } catch (DisplayException $problem) {
            throw new Refused($action === 'schedule' ? 'schedule_no' : 'failed');
        } catch (ValidationException) {
            throw new Refused('failed');
        } catch (HttpExceptionInterface $problem) {
            throw new Refused(match (true) {
                $action === 'command' && $problem->getStatusCode() === 502 => 'offline',
                $action === 'restore' && $problem->getStatusCode() === 400 => 'restore_no',
                $action === 'backup' && $problem->getStatusCode() === 429 => 'backups_soon',
                default => 'failed',
            });
        }
    }
}
