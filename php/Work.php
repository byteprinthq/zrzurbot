<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Whether there is anything to do, asked inside the scheduler before a process is started for it: each one costs seconds of processor.
 * Every answer is false while something is missing, also the tables.
 */
final class Work
{
    /** Said for a while after nobody was found who could write. Anything written takes it back (Mark). */
    public const string IDLE = 'zrzurbot:idle';

    public static function events(): bool
    {
        return self::ask(static fn (): bool => Rule::query()->where('enabled', true)->exists() || Entry::query()->where('state', 'waiting')->exists()
            || Prefs::query()->whereNotNull('chosen_at')->exists());
    }

    /** Cards to bring up to date, messages still to be written, or commands that read differently since an update. */
    public static function watch(): bool
    {
        return self::ask(static fn (): bool => Post::query()->exists() || Shopping::changed() || (Bot::ready() && Bot::text('commands') !== Commands::mark()) || Buyers::due() || Note::due());
    }

    public static function listen(): bool
    {
        // While one runs, nothing is asked.
        return ! Gateway::running() && self::ask(Gateway::wanted(...));
    }

    /** What is due every minute, done by the listener in a process beside it: starting PHP anew for it costs a hundred times as much. */
    public static function round(): void
    {
        Bot::together(static fn () => Cache::lock('zrzurbot:round', 600)->get(static function (): void {
            self::events() && Artisan::call('zrzurbot:events');
            self::watch() && Artisan::call('zrzurbot:watch', ['--apart' => true]);
        }));
    }

    private static function ask(callable $question): bool
    {
        try {
            // Before anything: found to be nobody a moment ago, not even the settings are read.
            return ! Cache::has(self::IDLE) && Bot::together(static function () use ($question): bool {
                if (! Bot::speaks()) {
                    Cache::put(self::IDLE, true, 600);

                    return false;
                }

                return (bool) $question();
            });
        } catch (Throwable) {
            return false;
        }
    }
}
