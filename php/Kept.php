<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\Crypt;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/**
 * The settings of a further bot of the panel, asked and written like those of the first one. What is the same for all of them (which Zrzur, the
 * network, bots of servers) comes from the panel's settings and is changed only there.
 */
final class Kept
{
    /** One word for all bots of this panel. */
    public const array SHARED = ['api', 'private_network', 'own_bots', 'own_most'];

    /** Only the first bot has these: the way over https, and what owners of servers may set through it. */
    private const array FIRST = ['secret', 'ping_at', 'contact_at', 'other_bot', 'owners', 'owner_channels'];

    private const array COLUMNS = ['app' => 'app', 'bot_id' => 'bot_id', 'bot_name' => 'name', 'avatar' => 'avatar', 'server_id' => 'chat_id', 'server_name' => 'chat_name',
        'language' => 'language', 'channels' => 'channels', 'roles' => 'roles', 'command_rules' => 'commands', 'commands' => 'mark'];

    public function __construct(private readonly Own $bot, private readonly ExtensionSettings $panel) {}

    public function get(string $key, mixed $default = null): mixed
    {
        if (in_array($key, self::SHARED, true)) {
            return $this->panel->get($key, $default);
        }
        if (in_array($key, self::FIRST, true)) {
            return $default;
        }
        if ($key === 'token') {
            return $this->bot->secret();
        }

        return (isset(self::COLUMNS[$key]) ? $this->bot->{self::COLUMNS[$key]} : ($this->bot->settings[$key] ?? null)) ?? $default;
    }

    /** @param array<string, mixed> $values */
    public function setMany(array $values): void
    {
        $columns = [];
        $more = $this->bot->settings ?? [];
        foreach ($values as $key => $value) {
            if (in_array($key, self::SHARED, true) || in_array($key, self::FIRST, true)) {
                throw new \LogicException("$key is not a setting of one bot.");
            }
            if (isset(self::COLUMNS[$key])) {
                $columns[self::COLUMNS[$key]] = $value;
            } else {
                $more[$key] = $value;
            }
        }
        $this->bot->update($columns + ['settings' => $more]);
    }

    public function set(string $key, mixed $value): void
    {
        $this->setMany([$key => $value]);
    }

    public function setSecret(string $key, #[\SensitiveParameter] mixed $value): void
    {
        if ($key !== 'token') {
            throw new \LogicException("$key is not a secret of one bot.");
        }
        $this->bot->update(['token' => Crypt::encryptString($value), 'token_hash' => Own::hash($value), 'problem' => null]);
    }

    public function forget(string $key): void
    {
        if (in_array($key, self::SHARED, true) || in_array($key, self::FIRST, true) || $key === 'token') {
            return;
        }
        $column = self::COLUMNS[$key] ?? null;
        if ($column === null) {
            $this->bot->update(['settings' => array_diff_key($this->bot->settings ?? [], [$key => true])]);
        } else {
            $this->bot->update([$column => in_array($column, ['chat_id', 'channels', 'roles', 'commands'], true) ? null : '']);
        }
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->panel->all();
    }
}
