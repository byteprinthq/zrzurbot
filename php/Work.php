<?php

declare(strict_types=1);

namespace ZrzurBot;

use Throwable;

/**
 * Whether there is anything to do, asked inside the scheduler before a process is started for it: each one costs seconds of processor.
 * Every answer is false while something is missing, also the tables.
 */
final class Work
{
    public static function events(): bool
    {
        return self::ask(static fn (): bool => Rule::query()->where('enabled', true)->exists() || Entry::query()->where('state', 'waiting')->exists()
            || Prefs::query()->whereNotNull('chosen_at')->exists());
    }

    /** Cards to bring up to date, or commands that read differently since an update. */
    public static function watch(): bool
    {
        return self::ask(static fn (): bool => Post::query()->exists() || (Bot::ready() && Bot::text('commands') !== Commands::mark()));
    }

    public static function listen(): bool
    {
        return self::ask(static fn (): bool => ! Gateway::running() && Gateway::wanted());
    }

    private static function ask(callable $question): bool
    {
        try {
            return Bot::speaks() && $question();
        } catch (Throwable) {
            return false;
        }
    }
}
