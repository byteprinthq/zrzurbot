<?php

declare(strict_types=1);

namespace ZrzurBot;

use Closure;

/**
 * The first answers, spoken by the process that holds the connections. Zrzur waits three seconds for one, so nothing here waits for anything:
 * no database, no cache, no name to look up. Many are on their way at the same time, and one that hangs holds up no other.
 */
final class Mouth
{
    /** Later than this after the press there is no use in another try. */
    private const float LAST = 2.3;

    /** The number of the one try made after LAST, when no word came back at all. */
    private const int ASKED_AGAIN = 5;

    private readonly \CurlMultiHandle $all;

    /** @var array<int, array{line: \CurlHandle, id: string, key: string, answer: array<string, mixed>, done: Closure, born: float, try: int, said: string}> */
    private array $open = [];

    /** @var list<array{float, string, string, array<string, mixed>, Closure, float, int}> what is said again, and when */
    private array $again = [];

    /** @var array{host: string, ip: string, port: int, secure: bool, path: string}|null */
    private ?array $place = null;

    private string $base = '';

    public function __construct()
    {
        $this->all = curl_multi_init();
    }

    /** @param array{host: string, ip: string, port: int, secure: bool, path: string} $place the checked address behind this base */
    public function at(string $base, array $place): void
    {
        $this->base = $base;
        $this->place = $place;
    }

    public function busy(): bool
    {
        return $this->open !== [] || $this->again !== [];
    }

    /**
     * Sends a first answer and comes back at once.
     *
     * @param  array<string, mixed>  $answer
     * @param  Closure(int, int): void  $done  gets the status, 0 for no answer, and which try it was
     */
    public function say(string $id, #[\SensitiveParameter] string $key, array $answer, Closure $done, ?float $born = null, int $try = 1): void
    {
        $born ??= microtime(true);
        if ($this->place === null) {
            $done(0, $try);

            return;
        }
        ['host' => $host, 'ip' => $ip, 'port' => $port] = $this->place;
        $line = curl_init($this->base.'/interactions/'.rawurlencode($id).'/'.rawurlencode($key).'/callback');
        $said = '';
        curl_setopt_array($line, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Expect:'],
            CURLOPT_USERAGENT => 'Byteprint-ZrzurBot/1.0',
            CURLOPT_RESOLVE => ["$host:$port:".(str_contains($ip, ':') ? "[$ip]" : $ip)],
            CURLOPT_PROXY => '',
            CURLOPT_NOSIGNAL => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_CONNECTTIMEOUT_MS => 1500,
            CURLOPT_TIMEOUT_MS => 4000,
            CURLOPT_WRITEFUNCTION => function (\CurlHandle $line, string $part): int {
                $at = spl_object_id($line);
                if (isset($this->open[$at]) && strlen($this->open[$at]['said']) < 2000) {
                    $this->open[$at]['said'] .= $part;
                }

                return strlen($part);
            },
        ]);
        $this->open[spl_object_id($line)] = compact('line', 'id', 'key', 'answer', 'done', 'born', 'try', 'said');
        curl_multi_add_handle($this->all, $line);
        curl_multi_exec($this->all, $running);
    }

    /** Moves everything on as far as it goes now. */
    public function turn(): void
    {
        foreach ($this->again as $at => [$when, $id, $key, $answer, $done, $born, $try]) {
            if ($when <= microtime(true)) {
                unset($this->again[$at]);
                $this->say($id, $key, $answer, $done, $born, $try);
            }
        }
        $this->again = array_values($this->again);
        if ($this->open === []) {
            return;
        }
        curl_multi_exec($this->all, $running);
        while (($told = curl_multi_info_read($this->all)) !== false) {
            $line = $told['handle'];
            $one = $this->open[spl_object_id($line)] ?? null;
            $status = $told['result'] === CURLE_OK ? (int) curl_getinfo($line, CURLINFO_RESPONSE_CODE) : 0;
            unset($this->open[spl_object_id($line)]);
            curl_multi_remove_handle($this->all, $line);
            if ($one === null) {
                continue;
            }
            $wait = 0.1;
            if ($status === 429) {
                $wait = max(0.05, (float) (json_decode($one['said'], true)['retry_after'] ?? 100) / 1000);
            }
            $late = microtime(true) + $wait >= $one['born'] + self::LAST;
            if (($status === 0 || $status === 429 || $status >= 500) && $one['try'] < 4 && ! $late) {
                $this->again[] = [microtime(true) + $wait, $one['id'], $one['key'], $one['answer'], $one['done'], $one['born'], $one['try'] + 1];

                continue;
            }
            // No word at all, and it may have arrived: then the person sees "working on it" and waits. Said once more, Zrzur
            // answers 409 to what it already has, and the work is done. What did not arrive is too late for Zrzur and stays undone.
            if ($status === 0 && $late && $one['try'] < self::ASKED_AGAIN) {
                $this->again[] = [microtime(true) + $wait, $one['id'], $one['key'], $one['answer'], $one['done'], $one['born'], self::ASKED_AGAIN];

                continue;
            }
            ($one['done'])($status, $one['try']);
        }
    }
}
