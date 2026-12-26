<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\DB;

/** What the bot says in the administrator's own words. Each bot has its own, for each language. */
final class Texts
{
    /** Where each text stands on the page. A name with * at its end means all that begin like this. */
    public const array GROUPS = [
        'start' => ['hello', 'help_*', 'start_*', 'link_text', 'linked', 'linked_already', 'not_linked', 'not_linked_yet', 'two_factor', 'unlink_ask', 'unlinked', 'test_private'],
        'menu' => ['menu_*'],
        'server' => ['state', 'state_*', 'address', 'players', 'since', 'cpu', 'memory', 'disk', 'console_*', 'players_*', 'about_*', 'schedule_tasks', 'schedules_*', 'backups_*', 'rules_*', 'game_*', 'player_*', 'from_*', 'backup_busy', 'backup_away', 'backup_with', 'is_on',
            'is_off', 'choose_*', 'your_servers', 'no_servers', 'page'],
        'ask' => ['ask_*', 'sure', 'did_*', 'restoring', 'nothing_done', 'already_*', 'just', 'nothing_said', 'text_refused', 'role_on', 'role_off'],
        'events' => ['news_*', 'ev_*', 'evn_*', 'backup_ready', 'backup_broken', 'off'],
        'shop' => ['shop_*'],
        'team' => ['status_*', 'tickets_*'],
        'refuse' => ['elsewhere', 'slow', 'unknown', 'failed', 'no_right', 'no_server', 'not_here', 'not_your_role', 'not_yours', 'not_there', 'not_shown', 'not_private', 'only_admin', 'offline', 'busy', 'silent', 'gone', 'late', 'wait', 'schedule_gone', 'schedule_no',
            'backup_gone', 'backups_full', 'backups_none', 'backups_soon', 'restore_no', 'player_not', 'player_unsure', 'player_name_no', 'role_not', 'role_may_not'],
        'buttons' => ['start', 'stop', 'restart', 'kill', 'console', 'backup', 'backups', 'schedules', 'rules', 'game', 'refresh', 'manage', 'open_panel', 'before', 'next', 'older', 'newer', 'cancel', 'yes', 'write', 'write_title', 'back', 'run', 'restore', 'switch_*', 'unlink',
            'link_open', 'link_now', 'note_*'],
    ];

    /** The descriptions of the commands are changed with the commands; the last two are no texts of their own. */
    private const array FIXED = ['c_*', 'o_*', 'write_example', 'they_say'];

    /** Without these a text does not do its work. */
    private const array NEEDED = ['link_text' => ['number']];

    private const int SENTENCE = 600;

    private const int LONG = 1000;

    /** Names of buttons, titles of forms and lines of a card. */
    private const int LABEL = 45;

    /** @var array<string, array{until: float, texts: array<string, string>}> what was read a moment ago: a card asks for dozens of texts */
    private static array $read = [];

    /** @var array<string, string>|null group of each text */
    private static ?array $places = null;

    /** @return array<string, string> the own texts of the bot that speaks */
    public static function of(string $language): array
    {
        $bot = self::bot();
        $now = microtime(true);
        if (($kept = self::$read["$bot:$language"] ?? null) !== null && $kept['until'] > $now) {
            return $kept['texts'];
        }
        $texts = array_map(strval(...), DB::table('zrzurbot_texts')->where('bot', $bot)->where('language', $language)->pluck('text', 'name')->all());
        // The listener runs for days, so nothing stays longer than a few seconds.
        self::$read["$bot:$language"] = ['until' => $now + 5, 'texts' => $texts];

        return $texts;
    }

    /** @param array<string, string|int> $names */
    public static function fill(string $text, array $names): string
    {
        $swap = [];
        foreach ($names as $name => $value) {
            $swap[":$name"] = (string) $value;
        }

        // Longer names first, and what was put in is not looked at again.
        return strtr($text, $swap);
    }

    /** @return array<string, string> the text it came with, by name */
    public static function originals(string $language): array
    {
        $all = trans('ext-'.Bot::ID.'::chat', [], $language);

        return is_array($all) ? array_filter($all, is_string(...)) : [];
    }

    /** Where a text stands; null: it cannot be changed here. */
    public static function group(string $name): ?string
    {
        if (self::$places === null) {
            self::$places = [];
            $first = array_keys(self::originals('en'));
            // Whole names before beginnings, so that "backup_ready" can stand elsewhere than "backup_*".
            foreach ([false, true] as $many) {
                foreach (['' => self::FIXED] + self::GROUPS as $group => $names) {
                    foreach ($names as $one) {
                        if (str_ends_with($one, '*') !== $many) {
                            continue;
                        }
                        foreach ($many ? array_filter($first, static fn (string $name): bool => str_starts_with($name, substr($one, 0, -1))) : [$one] as $name) {
                            self::$places[$name] ??= (string) $group;
                        }
                    }
                }
            }
        }

        return (self::$places[$name] ?? '') === '' ? null : self::$places[$name];
    }

    /** @return list<string> what the bot puts into it by itself */
    public static function names(string $original): array
    {
        preg_match_all('/:([a-z]+)/', $original, $found);

        return array_values(array_unique($found[1]));
    }

    /** One short line, as on a button. */
    public static function short(string $original): bool
    {
        return mb_strlen($original) <= 40 && preg_match('/[.!?。？！؟]$|\n|:[a-z]/u', $original) !== 1;
    }

    /** How long it may be, so that a message with it still fits into Zrzur. */
    public static function most(string $name, string $original): int
    {
        return $name === 'link_text' ? self::LONG : (self::short($original) ? self::LABEL : self::SENTENCE);
    }

    /** As it is stored; null: it is the original. @throws \Symfony\Component\HttpKernel\Exception\HttpException when it cannot be used */
    public static function clean(string $name, string $language, string $text): ?string
    {
        $original = self::group($name) === null ? null : self::originals($language)[$name] ?? null;
        if ($original === null) {
            throw Problem::of(404, 'gone');
        }
        $text = str_replace("\r", '', $text);
        if (trim($text) === '') {
            return null;
        }
        // Looked at in English: whether it is a label does not depend on the language.
        $first = self::originals('en')[$name];
        $text = self::short($first) ? Text::quiet(Text::label($text, self::LABEL)) : trim(Text::quiet($text));
        if (mb_strlen($text) > self::most($name, $first) + 20) {
            throw Problem::of(422, 'text_long');
        }
        foreach (self::NEEDED[$name] ?? [] as $needed) {
            if (! str_contains($text, ":$needed")) {
                throw Problem::of(422, 'text_needs');
            }
        }

        return $text === $original ? null : $text;
    }

    public static function set(string $name, string $language, ?string $text): void
    {
        $here = ['bot' => self::bot(), 'language' => $language, 'name' => $name];
        $text === null ? DB::table('zrzurbot_texts')->where($here)->delete() : DB::table('zrzurbot_texts')->updateOrInsert($here, ['text' => $text]);
        self::forget();
    }

    /** Back to the first words: of one language, or of all. */
    public static function clear(?int $bot, ?string $language = null): void
    {
        DB::table('zrzurbot_texts')->where('bot', $bot ?? 0)->when($language !== null, static fn ($query) => $query->where('language', $language))->delete();
        self::forget();
    }

    /** One bot takes over the words of another. */
    public static function copy(?int $from, int $to): void
    {
        $rows = DB::table('zrzurbot_texts')->where('bot', $from ?? 0)->get(['language', 'name', 'text'])->map(static fn (object $row): array => ['bot' => $to] + (array) $row)->all();
        self::clear($to);
        foreach (array_chunk($rows, 200) as $some) {
            DB::table('zrzurbot_texts')->insert($some);
        }
    }

    /** @return array<string, int> how many own texts each language has */
    public static function counts(): array
    {
        return array_map(intval(...), DB::table('zrzurbot_texts')->where('bot', self::bot())->selectRaw('language, count(*) as many')->groupBy('language')->pluck('many', 'language')->all());
    }

    public static function forget(): void
    {
        self::$read = [];
    }

    /** The bot of one server speaks in the words of the panel's first one. */
    private static function bot(): int
    {
        return Bot::$own !== null && Bot::$own->server_id === null ? Bot::$own->id : 0;
    }
}
