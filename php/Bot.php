<?php

declare(strict_types=1);

namespace ZrzurBot;

use Pterodactyl\Facades\Extensions;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** What is stored about the bot. Token and signing secret are encrypted by the panel and never leave PHP again. */
final class Bot
{
    public const string ID = 'zrzurbot';

    public const string API = 'https://api.zrzur.com';

    /** What the owner of the panel can allow in the chat. Looking at a server is always possible. */
    public const array ACTIONS = ['start', 'stop', 'restart', 'kill', 'console', 'command', 'players', 'moderate', 'backup', 'restore', 'schedule', 'alerts'];

    /** The seven languages, as they are called in resources/lang. */
    public const array LANGUAGES = ['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans'];

    /** Set in the long-running listener: the panel keeps one copy of the settings per process, which would never change there. */
    public static bool $fresh = false;

    /** The bot of one server while it is the one that speaks; null: the bot of the panel. See Own::as(). */
    public static ?Own $own = null;

    public static function settings(): ExtensionSettings
    {
        return self::$fresh ? new ExtensionSettings(self::ID) : Extensions::settings(self::ID);
    }

    public static function text(string $key): string
    {
        if (self::$own !== null) {
            $own = match ($key) {
                'token' => self::$own->secret(),
                'bot_id' => self::$own->bot_id,
                'bot_name' => self::$own->name,
                'avatar' => self::$own->avatar,
                'app' => self::$own->app,
                'server_id' => (string) self::$own->chat_id,
                'server_name' => self::$own->chat_name,
                'commands' => self::$own->mark,
                'language' => self::$own->language,
                // It speaks under the name it was given in the portal, and has no address for interactions.
                'shown_name', 'secret', 'owner_id' => '',
                default => null,
            };
            if ($own !== null) {
                return $own;
            }
        }
        $value = self::settings()->get($key, '');

        return is_string($value) ? $value : '';
    }

    public static function forget(string ...$keys): void
    {
        foreach ($keys as $key) {
            self::settings()->forget($key);
        }
    }

    /** @return list<string> */
    public static function many(string $key): array
    {
        $value = self::$own !== null && in_array($key, ['channels', 'roles'], true) ? self::$own->{$key} : self::settings()->get($key, []);

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /** The commands of the chat. Each can be switched off or narrowed; /unlink never is. */
    public const array COMMANDS = ['help', 'link', 'servers', 'server', 'console', 'players', 'backup', 'schedule', 'status', 'tickets'];

    /** @return list<string> */
    public static function actions(): array
    {
        $set = self::settings()->get('actions');
        // Kill can lose what the game has not saved yet, so the owner switches it on.
        $set = is_array($set) ? array_values(array_intersect(self::ACTIONS, $set)) : array_values(array_diff(self::ACTIONS, ['kill']));
        $off = [];
        foreach (['console' => ['console', 'command'], 'players' => ['players', 'moderate'], 'backup' => ['backup', 'restore'], 'schedule' => ['schedule']] as $command => $actions) {
            if (! self::commandRule($command)['on']) {
                $off = [...$off, ...$actions];
            }
        }

        return array_values(array_diff($set, $off));
    }

    /** @return array{on: bool, roles: list<string>, channels: list<string>} empty lists: the limits for all commands alone */
    public static function commandRule(string $command): array
    {
        $panel = self::settings()->get('command_rules');
        $on = ! is_array($panel) || ($panel[$command]['on'] ?? true) !== false;
        // What the administrator switched off stays off for the bots of the servers. Who may use it where is said by each bot itself.
        $all = self::$own === null ? $panel : self::$own->commands;
        $one = is_array($all) && is_array($all[$command] ?? null) ? $all[$command] : [];

        return ['on' => $on && ($one['on'] ?? true) !== false, 'roles' => array_values(array_filter((array) ($one['roles'] ?? []), is_string(...))), 'channels' => array_values(array_filter((array) ($one['channels'] ?? []), is_string(...)))];
    }

    /** Whether owners of servers may set messages for their own server. */
    public static function ownersMay(): bool
    {
        return self::settings()->get('owners') === true;
    }

    /** @return list<string> the channels owners of servers may write to */
    public static function ownerChannels(): array
    {
        return self::many('owner_channels');
    }

    /** The name the bot's messages carry; empty: the name of the bot. */
    public static function shownName(): string
    {
        return self::text('shown_name');
    }

    /** The colour of all cards; empty: by the state of the server. */
    public static function cardColour(): string
    {
        return preg_match('/^#[0-9A-Fa-f]{6}$/D', self::text('card_colour')) === 1 ? self::text('card_colour') : '';
    }

    public static function api(): string
    {
        return rtrim(self::text('api') ?: self::API, '/');
    }

    /** Whether an answer everybody sees may name the address of a server. Off until the owner of the panel switches it on. */
    public static function showsAddress(): bool
    {
        return self::settings()->get('show_address') === true;
    }

    public static function privateNetwork(): bool
    {
        return self::settings()->get('private_network') === true;
    }

    /** Token and server are there: the bot can write. */
    public static function ready(): bool
    {
        return self::text('token') !== '' && self::text('bot_id') !== '' && self::text('server_id') !== '';
    }

    /** Somebody can write: the bot of the panel, or one of a server. */
    public static function speaks(): bool
    {
        return self::ready() || Own::any();
    }

    public static function language(?string $wanted): string
    {
        $wanted = strtolower(str_replace('_', '-', (string) $wanted));
        foreach (self::LANGUAGES as $language) {
            if ($wanted === strtolower($language) || str_starts_with($wanted, strtolower(explode('-', $language)[0]).'-') || $wanted === strtolower(explode('-', $language)[0])) {
                return $language;
            }
        }

        return 'en';
    }

    /** The language of messages nobody asked for. */
    public static function ownLanguage(): string
    {
        return self::language(self::text('language') ?: (string) config('app.locale', 'en'));
    }

    /** @param array<string, string|int> $names */
    public static function say(string $key, string $language, array $names = []): string
    {
        $text = trans('ext-'.self::ID."::chat.$key", $names, $language);

        return is_string($text) ? $text : $key;
    }

    public static function address(): string
    {
        return rtrim((string) config('app.url'), '/').'/extensions/'.self::ID.'/interactions';
    }

    public static function link(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    /** Ids of Zrzur are ULIDs. */
    public static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $value) === 1;
    }
}
