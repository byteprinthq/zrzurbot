<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/** Who is playing. Known for Minecraft Java servers: they tell it to every game client that shows them in its list. */
final class Players
{
    public static function knows(Server $server): bool
    {
        return in_array('eula', (array) $server->egg->inherit_features, true) && $server->allocation !== null;
    }

    /** @return array{online: int, most: int, names: list<string>}|null */
    public static function of(Server $server, bool $fresh = false): ?array
    {
        if (! self::knows($server)) {
            return null;
        }
        $key = "zrzurbot:players:$server->uuid";
        if ($fresh) {
            Cache::forget($key);
        }
        $found = Cache::remember($key, 30, static function () use ($server): array {
            $given = $server->allocation->ip;
            $hosts = array_unique(array_filter([$server->node->fqdn, in_array($given, ['0.0.0.0', '::'], true) ? null : $given]));
            foreach ($hosts as $host) {
                $answer = self::ask($host, $server->allocation->port);
                if ($answer !== null) {
                    return $answer;
                }
            }

            return [];
        });

        return $found === [] ? null : $found;
    }

    /**
     * Host and port come from the node and the allocation, which only administrators can set, never from the chat or the owner of a server.
     * Nodes often stand in the same private network, so private addresses are fine here. What comes back is only read as a number and names.
     *
     * @return array{online: int, most: int, names: list<string>}|null
     */
    private static function ask(string $host, int $port): ?array
    {
        $address = Outside::node($host);
        if ($address === null) {
            return null;
        }
        $to = str_contains($address, ':') ? "[$address]" : $address;
        $line = @stream_socket_client("tcp://$to:$port", $code, $why, 1.5);
        if ($line === false) {
            return null;
        }
        stream_set_timeout($line, 2);
        try {
            $hello = "\0".self::number(767).self::number(strlen($host)).$host.pack('n', $port).self::number(1);
            fwrite($line, self::number(strlen($hello)).$hello."\x01\x00");
            $until = microtime(true) + 3;
            $size = self::read($line);
            if ($size < 3 || $size > 300_000) {
                return null;
            }
            self::read($line);
            $long = self::read($line);
            if ($long < 2 || $long > 300_000) {
                return null;
            }
            $text = '';
            while (strlen($text) < $long && microtime(true) < $until) {
                $part = fread($line, min(8192, $long - strlen($text)));
                if ($part === false || $part === '') {
                    break;
                }
                $text .= $part;
            }

            return self::understand($text);
        } finally {
            fclose($line);
        }
    }

    /** @return array{online: int, most: int, names: list<string>}|null */
    public static function understand(string $text): ?array
    {
        $players = json_decode($text, true)['players'] ?? null;
        if (! is_array($players) || ! is_int($players['online'] ?? null)) {
            return null;
        }
        $names = [];
        foreach (is_array($players['sample'] ?? null) ? $players['sample'] : [] as $one) {
            // Some servers write their own lines in here, with colours and spaces.
            if (is_string($one['name'] ?? null) && preg_match('/^[\w.\-]{2,32}$/D', $one['name']) === 1) {
                $names[] = $one['name'];
            }
        }

        return ['online' => max(0, $players['online']), 'most' => max(0, (int) ($players['max'] ?? 0)), 'names' => array_slice(array_values(array_unique($names)), 0, 50)];
    }

    /** A whole number in the way of Minecraft: seven bits in each byte. */
    private static function number(int $value): string
    {
        $bytes = '';
        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            $bytes .= chr($value > 0 ? $byte | 0x80 : $byte);
        } while ($value > 0);

        return $bytes;
    }

    /** @param resource $line */
    private static function read($line): int
    {
        $value = 0;
        for ($place = 0; $place < 5; $place++) {
            $byte = fread($line, 1);
            if ($byte === false || $byte === '') {
                return -1;
            }
            $value |= (ord($byte) & 0x7F) << (7 * $place);
            if ((ord($byte) & 0x80) === 0) {
                return $value;
            }
        }

        return -1;
    }
}
