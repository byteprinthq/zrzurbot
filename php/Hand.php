<?php

declare(strict_types=1);

namespace ZrzurBot;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What other extensions call, through their copy of share/Zrzur.php. CONTRACT.md says what true and false mean. */
final class Hand
{
    /**
     * @param  array<string, string|int>  $words
     * @param  list<array<string, mixed>>  $actions
     */
    public static function person(string $extension, User $user, string $kind, array $words, ?string $url = null, array $actions = []): bool
    {
        $id = "$extension.$kind";
        $declared = Kinds::all()[$id] ?? null;
        if ($declared === null || ! $declared['person'] || ! Kinds::open($declared, $user) || ! Bot::ready() || Who::of($user) === null) {
            return false;
        }
        $prefs = Prefs::for($user->id);
        // Before they chose, nothing is swallowed.
        if ($prefs->chosen_at === null) {
            return false;
        }
        [$zrzur, $mail] = $prefs->choice($id, $declared);
        if (! $zrzur) {
            return ! $mail;
        }
        Entry::query()->create(['kind' => 'person', 'user_id' => $user->id, 'event' => $id, 'who' => Text::label($user->username, 80), 'due_at' => now(), 'data' => [
            'words' => self::values($words), 'url' => self::url($url), 'actions' => self::actions($actions), 'mail' => $mail,
        ]]);
        rescue(static fn () => Deliver::dispatch());

        return ! $mail;
    }

    /** @param array<string, string|int> $facts */
    public static function event(string $extension, string $kind, ?Server $server, array $facts, ?string $url = null): bool
    {
        $id = "$extension.$kind";

        return (Kinds::all()[$id]['event'] ?? false) && Tell::that($id, $server, ['words' => self::values($facts), 'url' => self::url($url)]) > 0;
    }

    /** @param array<mixed> $words @return array<string, string> */
    private static function values(array $words): array
    {
        $kept = [];
        foreach (array_slice($words, 0, 12, true) as $key => $value) {
            if (is_string($key) && preg_match('/^[a-z_]{1,30}$/D', $key) === 1 && (is_string($value) || is_int($value))) {
                $kept[$key] = mb_substr((string) $value, 0, 500);
            }
        }

        return $kept;
    }

    /** Only pages of this panel. */
    private static function url(?string $url): ?string
    {
        return $url !== null && str_starts_with($url, Bot::link('/')) && strlen($url) <= 500 ? $url : null;
    }

    /** @param array<mixed> $actions @return list<array<string, mixed>> */
    private static function actions(array $actions): array
    {
        $kept = [];
        foreach ($actions as $one) {
            if (! is_array($one) || ! is_string($one['label'] ?? null)) {
                continue;
            }
            $url = is_string($one['url'] ?? null) ? self::url($one['url']) : null;
            $action = is_string($one['action'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,20}$/D', $one['action']) === 1 ? $one['action'] : null;
            $data = is_string($one['data'] ?? '') && preg_match('/^[A-Za-z0-9_-]{0,60}$/D', $one['data'] ?? '') === 1 ? ($one['data'] ?? '') : null;
            if ($url === null && ($action === null || $data === null)) {
                continue;
            }
            $kept[] = ['label' => mb_substr($one['label'], 0, 40), 'url' => $url, 'action' => $url === null ? $action : null, 'data' => $url === null ? $data : null,
                'style' => in_array($one['style'] ?? '', ['Success', 'Danger', 'Primary'], true) ? $one['style'] : 'Secondary', 'sure' => ($one['sure'] ?? false) === true, 'text' => ($one['text'] ?? false) === true];
        }

        return array_slice($kept, 0, 4);
    }
}
