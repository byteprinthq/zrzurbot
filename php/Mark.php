<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;

/**
 * Something the listener works with was written: a setting, a bot, a server, an extension. It reads this one small file while it waits,
 * instead of asking the database again and again whether anything is new. The same word goes into the cache, for a panel whose web and
 * listener do not share this file.
 */
final class Mark
{
    private const string TABLES = '~^\s*(?:insert\s+(?:ignore\s+)?into|update|delete\s+from)\s+[`"]?(extension_settings|extensions|servers|zrzurbot_bots)\b~i';

    public static function query(QueryExecuted $query): void
    {
        if (($query->sql[0] ?? 's') === 's' || preg_match(self::TABLES, $query->sql, $found) !== 1) {
            return;
        }
        // The settings of other extensions are none of its business.
        if ($found[1] !== 'extension_settings' || in_array(Bot::ID, $query->bindings, true)) {
            self::set();
        }
    }

    private const string SAID = 'zrzurbot:changed';

    public static function set(): void
    {
        rescue(static function (): void {
            $word = bin2hex(random_bytes(8));
            self::write($word);
            Cache::put(self::SAID, $word, 3600);
            Cache::forget(Work::IDLE);
        }, report: false);
    }

    /** In the listener, once a minute: a change that reached the cache and not this file. */
    public static function fetch(): void
    {
        $word = Cache::get(self::SAID);
        if (is_string($word) && $word !== self::read()) {
            self::write($word);
        }
    }

    public static function usable(): bool
    {
        clearstatcache(true, self::file());

        return is_file(self::file()) ? is_writable(self::file()) : is_writable(dirname(self::file()));
    }

    public static function read(): string
    {
        clearstatcache(true, self::file());

        return (string) @file_get_contents(self::file());
    }

    private static function write(string $word): void
    {
        $file = self::file();
        $new = ! is_file($file);
        @file_put_contents($file, $word);
        // A command run as another user writes it too.
        $new && @chmod($file, 0666);
    }

    private static function file(): string
    {
        return storage_path('framework/zrzurbot-changed');
    }
}
