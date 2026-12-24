<?php

declare(strict_types=1);

namespace ZrzurBot;

use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;

/** What the extensions that are on declare in their zrzur.json (see CONTRACT.md). */
final class Kinds
{
    public const array GROUPS = ['servers', 'backups', 'support', 'signins', 'security', 'news', 'other'];

    /** @var array<string, array<string, mixed>> */
    private static array $read = [];

    /** @return array<string, array{extension: string, kind: string, group: string, person: bool, event: bool, on: bool, mail: bool, admins: bool}> by "extension.kind" */
    public static function all(): array
    {
        $all = [];
        foreach (app(ExtensionRepository::class)->enabled()->keys() as $extension) {
            foreach (self::file((string) $extension)['kinds'] ?? [] as $one) {
                $kind = (string) ($one['id'] ?? '');
                if (preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $kind) !== 1) {
                    continue;
                }
                $for = (array) ($one['for'] ?? []);
                $all["$extension.$kind"] = [
                    'extension' => (string) $extension, 'kind' => $kind, 'group' => in_array($one['group'] ?? '', self::GROUPS, true) ? $one['group'] : 'other',
                    'person' => in_array('person', $for, true), 'event' => in_array('event', $for, true), 'on' => ($one['on'] ?? false) === true, 'mail' => ($one['mail'] ?? false) === true,
                    // Any value of "only" closes the kind to normal accounts, so that a mistyped one never opens it.
                    'admins' => isset($one['only']),
                ];
            }
        }

        return $all;
    }

    /** Whether this person may be told at all: asked when the page is shown, when something is handed over and again when it is sent. */
    public static function open(array $kind, User $user): bool
    {
        return ! $kind['admins'] || (bool) $user->root_admin;
    }

    /** The class that answers the buttons of an extension, when it has one. */
    public static function handler(string $extension): ?string
    {
        $class = app(ExtensionRepository::class)->enabled()->has($extension) ? (self::file($extension)['handler'] ?? null) : null;

        return is_string($class) && class_exists($class) && method_exists($class, 'zrzur') ? $class : null;
    }

    /** @param array<string, string|int> $names */
    public static function say(string $extension, string $key, string $language, array $names = []): string
    {
        $text = trans("ext-$extension::zrzur.$key", $names, $language);

        return is_string($text) && $text !== "ext-$extension::zrzur.$key" ? $text : $key;
    }

    public static function name(string $id, string $language): string
    {
        [$extension, $kind] = explode('.', $id, 2) + [1 => ''];

        return self::say($extension, $kind, $language);
    }

    /** @return array<string, mixed> */
    private static function file(string $extension): array
    {
        if (preg_match('/^[a-z][a-z0-9-]{0,39}$/D', $extension) !== 1) {
            return [];
        }
        $file = dirname(__DIR__, 2)."/$extension/zrzur.json";
        if (! is_file($file)) {
            return [];
        }

        return self::$read[$file.filemtime($file)] ??= (array) (json_decode((string) file_get_contents($file), true) ?: []);
    }
}
