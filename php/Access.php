<?php

declare(strict_types=1);

namespace ZrzurBot;

/** Who may use which command where. The chat and the page "Who may do what where" ask the same question here, so that the page never says anything else. */
final class Access
{
    /** Longest wait between two uses. */
    public const int WAIT = 3600;

    /** The rule of a command when nothing was set. */
    public const array RULE = ['on' => true, 'roles' => [], 'people' => [], 'channels' => [], 'closed' => [], 'private' => true, 'wait' => 0, 'share' => true, 'name' => '', 'about' => ''];

    /**
     * What the administrator saved, with everything that is missing or broken as if it was never set.
     *
     * @param  array<mixed>  $saved
     * @return array{on: bool, roles: list<string>, people: list<string>, channels: list<string>, closed: list<string>, private: bool, wait: int, share: bool, name: string, about: string}
     */
    public static function rule(array $saved): array
    {
        $rule = self::RULE;
        foreach (['on', 'private', 'share'] as $key) {
            $rule[$key] = ($saved[$key] ?? true) !== false;
        }
        foreach (['roles', 'people', 'channels', 'closed'] as $key) {
            $rule[$key] = array_values(array_filter(is_array($saved[$key] ?? null) ? $saved[$key] : [], is_string(...)));
        }
        foreach (['name', 'about'] as $key) {
            $rule[$key] = is_string($saved[$key] ?? null) ? $saved[$key] : '';
        }
        $rule['wait'] = is_int($saved['wait'] ?? null) ? max(0, min(self::WAIT, $saved['wait'])) : 0;

        return $rule;
    }

    /**
     * Why not, as a word of the chat; null: yes.
     *
     * @param  array<string, mixed>|null  $rule  of the command; null: only the limits for everything
     * @param  list<string>  $roles  what the person wears
     * @param  string|null  $channel  null: the private chat, which has no channel to limit
     */
    public static function no(?array $rule, array $roles, string $zrzur, ?string $channel): ?string
    {
        if ($rule !== null) {
            if (! $rule['on']) {
                return 'off';
            }
            if ($channel === null && ! $rule['private']) {
                return 'not_private';
            }
            if ($channel !== null && (in_array($channel, $rule['closed'], true) || ($rule['channels'] !== [] && ! in_array($channel, $rule['channels'], true)))) {
                return 'not_here';
            }
            if (($rule['roles'] !== [] || $rule['people'] !== []) && ! in_array($zrzur, $rule['people'], true) && array_intersect($rule['roles'], $roles) === []) {
                return 'not_your_role';
            }
        }
        $channels = Bot::many('channels');
        if ($channel !== null && $channels !== [] && ! in_array($channel, $channels, true)) {
            return 'not_here';
        }
        $allowed = Bot::many('roles');

        return $allowed !== [] && array_intersect($allowed, $roles) === [] ? 'not_your_role' : null;
    }

    /** @return array<string, string> what a command is called in this chat server instead of its first name */
    public static function names(): array
    {
        $names = [];
        foreach (Bot::COMMANDS as $command) {
            $name = Bot::commandRule($command)['name'];
            if ($name !== '' && $name !== $command) {
                $names[$command] = $name;
            }
        }

        return $names;
    }

    /** As Zrzur wants the name of a command: small letters of any alphabet, digits, - and _. */
    public static function isName(string $name): bool
    {
        return preg_match('/^[\p{Ll}\p{Lm}\p{Lo}\p{M}\p{N}_-]{1,32}$/Du', $name) === 1;
    }
}
