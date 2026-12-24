<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Validation\ValidationException;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Schedules\ProcessesSchedules;
use Pterodactyl\Contracts\Servers\ReadsServerLogs;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Http\Server\ServerStateConflictException;
use Pterodactyl\Exceptions\Service\Backup\TooManyBackupsException;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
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

    /** @return list<string> */
    public static function lines(Link $link, Server $server, int $most = 25): array
    {
        return self::on($link, $server, 'console', fn (): array => array_values(app(ReadsServerLogs::class)->read($server, $most)));
    }

    public static function backup(Link $link, Server $server, ?string $name): string
    {
        return self::on($link, $server, 'backup', fn (): string => app(InitiatesBackups::class)->initiate($server, $name)->name);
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
     * @param  \Closure(): T  $work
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

            return Byline::as($user, '@'.$link->name, $work);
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
                $action === 'backup' && $problem->getStatusCode() === 429 => 'backups_soon',
                default => 'failed',
            });
        }
    }
}
