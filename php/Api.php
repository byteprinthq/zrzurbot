<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** The part of Zrzur's REST API the bot needs. */
final class Api
{
    /** Zrzur counts each bot for itself, so a pause of one is none for the others. */
    private readonly string $pause;

    public function __construct(private readonly string $base, #[\SensitiveParameter] private readonly string $token, private readonly bool $private)
    {
        $this->pause = 'zrzurbot:pause'.(Bot::$own === null ? '' : ':'.Bot::$own->id);
    }

    public static function bot(): self
    {
        return new self(Bot::api(), Bot::text('token'), Bot::privateNetwork());
    }

    /** @return array<mixed> */
    public function node(): array
    {
        return $this->call('GET', '/', token: false);
    }

    /** The answer to an interaction that came over the bot's own connection. */
    public function callback(string $interaction, #[\SensitiveParameter] string $key, array $answer): void
    {
        $this->call('POST', '/interactions/'.rawurlencode($interaction).'/'.rawurlencode($key).'/callback', $answer, token: false);
    }

    /** @param array<string, mixed> $message a further message for who pressed, beside what they pressed on */
    public function followup(string $interaction, #[\SensitiveParameter] string $key, array $message): void
    {
        $this->call('POST', '/interactions/'.rawurlencode($interaction).'/'.rawurlencode($key).'/followups', $message, token: false);
    }

    /** Takes the first answer away again. */
    public function drop(string $interaction, #[\SensitiveParameter] string $key): void
    {
        $this->call('DELETE', '/interactions/'.rawurlencode($interaction).'/'.rawurlencode($key).'/original', token: false);
    }

    /** Zrzur tells anybody about a public bot, and nobody but the owner about another. */
    public function isPublic(string $bot): bool
    {
        $this->call('GET', "/bots/$bot/invite", token: false);

        return true;
    }

    /** @return array<mixed> */
    public function me(): array
    {
        return $this->call('GET', '/users/@me');
    }

    /** @return array<mixed> the server with the channels the bot sees */
    public function server(string $id): array
    {
        return $this->call('GET', "/servers/$id?include_channels=true");
    }

    /** @param list<array<string, mixed>> $commands */
    public function commands(string $bot, string $server, array $commands): void
    {
        $this->call('PUT', "/applications/$bot/servers/$server/commands", $commands);
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  string  $once  with the same key a second time Zrzur says DuplicateNonce instead of sending
     */
    public function send(string $channel, array $message, string $once = ''): string
    {
        $name = Bot::shownName();
        if ($name !== '') {
            $message += ['masquerade' => ['name' => $name]];
        }
        $headers = $once === '' ? [] : ['Idempotency-Key' => $once];
        try {
            $sent = $this->call('POST', "/channels/$channel/messages", $message, $headers);
        } catch (ApiProblem $problem) {
            // Without the right to another name the message still goes out, under the bot's own.
            if ($problem->status !== 403 || ! isset($message['masquerade'])) {
                throw $problem;
            }
            unset($message['masquerade']);
            $sent = $this->call('POST', "/channels/$channel/messages", $message, $headers);
        }

        return Bot::isId($sent['_id'] ?? null) ? $sent['_id'] : throw new ApiProblem(502, 'NoMessage');
    }

    /** The private conversation with this person. Zrzur refuses it when their privacy settings or a missing common server do not allow it. */
    public function direct(string $user): string
    {
        $channel = $this->call('GET', "/users/$user/dm");

        return Bot::isId($channel['_id'] ?? null) ? $channel['_id'] : throw new ApiProblem(502, 'NoChannel');
    }

    /**
     * A message through a webhook of this Zrzur. The address holds its key.
     *
     * @param  array<string, mixed>  $message
     */
    public static function webhook(#[\SensitiveParameter] string $address, array $message, string $once = ''): void
    {
        $path = self::webhookPath($address) ?? throw new Unusable('This is not a webhook of this Zrzur.');
        $name = Bot::shownName();
        self::bot()->call('POST', $path, $message + ($name === '' ? [] : ['username' => $name]), $once === '' ? [] : ['Idempotency-Key' => $once], false);
    }

    /** "/webhooks/<id>/<key>" when the address is a webhook of the Zrzur the bot is on, otherwise null. So no other address is ever called. */
    public static function webhookPath(#[\SensitiveParameter] string $address): ?string
    {
        $address = trim($address);
        $base = Bot::api().'/';
        if (! str_starts_with($address, $base)) {
            return null;
        }
        $rest = substr($address, strlen($base) - 1);

        return preg_match('~^/webhooks/[0-9A-HJKMNP-TV-Z]{26}/[A-Za-z0-9_-]{16,128}$~D', $rest) === 1 ? $rest : null;
    }

    /** @return array<mixed> the member with its roles */
    /** @return array<string, mixed> */
    public function channel(string $id): array
    {
        return $this->call('GET', "/channels/$id");
    }

    public function member(string $server, string $user): array
    {
        return $this->call('GET', "/servers/$server/members/$user");
    }

    /** @param list<string> $roles all roles this person wears from now on */
    public function wears(string $server, string $user, array $roles): void
    {
        $this->call('PATCH', "/servers/$server/members/$user", ['roles' => $roles]);
    }

    /** @param array<string, mixed> $message */
    public function edit(string $channel, string $id, array $message): void
    {
        // Here an empty text is refused; one that is missing stays as it is.
        $this->call('PATCH', "/channels/$channel/messages/$id", array_filter($message, fn (mixed $part): bool => $part !== ''));
    }

    public function delete(string $channel, string $id): void
    {
        $this->call('DELETE', "/channels/$channel/messages/$id");
    }

    /** Takes a message out as well as it can. Zrzur slows many in one channel down, so it waits its turn as long as there is time. */
    public function gone(string $channel, string $id, float $until = 0.0): void
    {
        $until = $until ?: microtime(true) + 3;
        while (true) {
            try {
                $this->delete($channel, $id);

                return;
            } catch (ApiProblem $problem) {
                $wait = max(100, $problem->wait) / 1000;
                if ($problem->status !== 429 || microtime(true) + $wait > $until) {
                    return;
                }
                usleep((int) ($wait * 1_000_000));
            } catch (RuntimeException $trouble) {
                // What led to it goes on: the rest is still taken out, and the page answers. Why one stayed can be read in the log.
                Log::notice('Zrzur Bot: a message stays in its channel', ['why' => $trouble->getMessage()]);

                return;
            }
        }
    }

    /**
     * Finish an answer that was put off. The path holds the key, so the bot's token stays here.
     *
     * @param  array<string, mixed>  $message
     */
    public function finish(string $interaction, #[\SensitiveParameter] string $key, array $message): void
    {
        // Zrzur may still be reading our first answer when this arrives: then it says InvalidOperation.
        foreach ([200, 400, 900, 0] as $wait) {
            try {
                $this->call('PATCH', '/interactions/'.rawurlencode($interaction).'/'.rawurlencode($key).'/original', $message, token: false);

                return;
            } catch (ApiProblem $problem) {
                if ($wait === 0 || $problem->type !== 'InvalidOperation') {
                    throw $problem;
                }
                usleep($wait * 1000);
            }
        }
    }

    /**
     * @param  array<mixed>|null  $body
     * @param  array<string, string>  $headers
     * @return array<mixed>
     */
    private function call(string $method, string $path, ?array $body = null, array $headers = [], bool $token = true): array
    {
        $pause = (int) Cache::get($this->pause, 0) - (int) (microtime(true) * 1000);
        if ($pause > 2000) {
            throw new ApiProblem(429, 'RateLimited', $pause);
        }
        if ($pause > 0) {
            usleep($pause * 1000);
        }
        if ($token) {
            $headers['x-bot-token'] = $this->token;
        }
        for ($try = 1; ; $try++) {
            try {
                $answer = Outside::to($this->base.$path, 10, $this->private)->acceptJson()->withHeaders($headers)
                    ->send($method, $this->base.$path, $body === null ? [] : ['json' => $body]);
            } catch (Throwable $problem) {
                // The message of the exception can hold the address, and with it the key of an interaction.
                throw $problem instanceof Unusable ? $problem : new ApiProblem(0, 'NoAnswer');
            }
            $data = json_decode($answer->body(), true);
            $data = is_array($data) ? $data : [];
            if ($answer->successful()) {
                return $data;
            }
            $type = is_string($data['type'] ?? null) ? $data['type'] : '';
            $wait = is_numeric($data['retry_after'] ?? null) ? (int) $data['retry_after'] : 0;
            // Without a type it is the limit of requests, with one it is a no.
            if ($answer->status() === 429 && $type === '') {
                if (($data['global'] ?? false) === true) {
                    Cache::put($this->pause, (int) (microtime(true) * 1000) + $wait, max(1, intdiv($wait, 1000) + 1));
                }
                if ($try < 3 && $wait <= 2000) {
                    usleep(max(50, $wait) * 1000);

                    continue;
                }
                $type = 'RateLimited';
            }
            $detail = is_string($data['error'] ?? null) ? Text::cut($data['error'], 200) : '';
            if ($answer->status() !== 404 && $answer->status() !== 429 && $type !== 'InvalidOperation') {
                Log::notice('Zrzur Bot: '.$method.' was refused', ['status' => $answer->status(), 'type' => Text::cut($type, 60), 'detail' => $detail]);
            }
            throw new ApiProblem($answer->status(), $type ?: 'Unknown', $wait, $detail);
        }
    }
}
