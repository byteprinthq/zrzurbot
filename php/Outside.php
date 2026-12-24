<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Questions to the outside. An address a person can choose never leads back into the owner's own network. */
final class Outside
{
    private const int MOST_BYTES = 4_000_000;

    /**
     * A request to this address only: checked, bound to the address that was checked, without being sent on.
     * $private is for a Zrzur of one's own in the same network; only the command zrzurbot:network switches it on.
     */
    public static function to(string $url, int $seconds = 15, bool $private = false): PendingRequest
    {
        [$scheme, $host, $port] = self::parts($url, $private);
        $address = self::address($host, $private);
        if ($scheme === 'http' && self::isPublic($address)) {
            throw new Unusable('Only complete https addresses can be used.');
        }

        return Http::withHeaders(['User-Agent' => 'Byteprint-ZrzurBot/1.0'])
            ->timeout($seconds)
            ->connectTimeout(min(5, $seconds))
            ->withOptions([
                'allow_redirects' => false,
                // The name is not looked up a second time, so it cannot change its mind in between.
                'curl' => [CURLOPT_RESOLVE => ["$host:$port:".(str_contains($address, ':') ? "[$address]" : $address)]],
                'proxy' => '',
                'progress' => static function (mixed $total, mixed $loaded): void {
                    if ($loaded > self::MOST_BYTES) {
                        throw new Unusable('The answer is too large.');
                    }
                },
            ]);
    }

    /**
     * The same checks for the bot's own connection.
     *
     * @return array{host: string, ip: string, port: int, secure: bool, path: string}
     */
    public static function socket(string $url, bool $private = false): array
    {
        $web = (string) preg_replace('~^ws(s?)://~', 'http$1://', $url);
        [$scheme, $host, $port] = self::parts($web, $private);
        $address = self::address($host, $private);
        if ($scheme === 'http' && self::isPublic($address)) {
            throw new Unusable('Only complete wss addresses can be used.');
        }
        $parts = parse_url($web) ?: [];

        return ['host' => $host, 'ip' => $address, 'port' => $port, 'secure' => $scheme === 'https', 'path' => ($parts['path'] ?? '/').(isset($parts['query']) ? "?{$parts['query']}" : '')];
    }

    /** @return array{string, string, int} */
    public static function parts(string $url, bool $private = false): array
    {
        $parts = parse_url($url) ?: [];
        $scheme = $parts['scheme'] ?? '';
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if (! ($scheme === 'https' || ($private && $scheme === 'http')) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new Unusable('Only complete https addresses can be used.');
        }

        return [$scheme, $host, $parts['port'] ?? ($scheme === 'http' ? 80 : 443)];
    }

    private static function address(string $host, bool $private): string
    {
        $all = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
            array_column(dns_get_record($host, DNS_A) ?: [], 'ip'),
            array_column(dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );
        if ($all === [] && $private) {
            // Names of the own network often stand in the hosts file only.
            $all = gethostbynamel($host) ?: [];
        }
        foreach ($all as $address) {
            if (! $private && ! self::isPublic($address)) {
                throw new Unusable('This address leads into a private network.');
            }
        }

        return $all[0] ?? throw new Unusable('This address was not found.');
    }

    /**
     * The address of a node, looked up once so that what was checked is what is called. Private ones are normal for nodes;
     * "everywhere", link-local (where clouds keep their keys) and addresses for many are not.
     */
    public static function node(string $host): ?string
    {
        $host = trim($host, '[]');
        $found = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : (gethostbynamel($host) ?: array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));
        $address = $found[0] ?? null;

        return $address !== null && self::isNode($address) ? $address : null;
    }

    public static function isNode(string $address): bool
    {
        $raw = (string) @inet_pton($address);
        if (strlen($raw) === 16) {
            if (str_starts_with($raw, str_repeat("\0", 10)."\xff\xff") || str_starts_with($raw, "\x00\x64\xff\x9b".str_repeat("\0", 8))) {
                return self::isNode((string) inet_ntop(substr($raw, 12)));
            }

            return $raw !== str_repeat("\0", 16) && $raw[0] !== "\xff" && ! ($raw[0] === "\xfe" && (ord($raw[1]) & 0xC0) === 0x80)
                // fd00:ec2::254, where Amazon answers over IPv6
                && ! str_starts_with($raw, "\xfd\x00\x0e\xc2");
        }

        return strlen($raw) === 4 && ord($raw[0]) !== 0 && ord($raw[0]) < 224 && ! str_starts_with($raw, "\xa9\xfe");
    }

    public static function isPublic(string $address): bool
    {
        $raw = inet_pton($address);
        // An IPv4 address in an IPv6 coat: ::ffff:a.b.c.d, 64:ff9b::a.b.c.d and 2002:abcd::.
        if ($raw !== false && strlen($raw) === 16) {
            $inner = match (true) {
                str_starts_with($raw, str_repeat("\0", 10)."\xff\xff"), str_starts_with($raw, "\x00\x64\xff\x9b".str_repeat("\0", 8)) => substr($raw, 12),
                str_starts_with($raw, "\x20\x02") => substr($raw, 2, 4),
                default => null,
            };
            if ($inner !== null) {
                return self::isPublic((string) inet_ntop($inner));
            }
        }
        // 100.64.0.0/10 belongs to providers and private meshes; PHP counts it as public.
        if (str_starts_with($address, '100.') && ($second = (int) explode('.', $address)[1]) >= 64 && $second < 128) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
