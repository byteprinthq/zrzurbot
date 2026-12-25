<?php

declare(strict_types=1);

namespace ZrzurBot;

/** One bot's connection inside the listener: the bot of the panel, or the bot of one server. */
final class Line
{
    /** Presses of one server's bot the listener takes in ten seconds. More is somebody playing with it, and the others wait. */
    private const int PRESSES = 20;

    public ?Socket $socket = null;

    /** idle, opening, signing or open */
    public string $state = 'idle';

    /** When to try again, when to ping again, when Zrzur last said something. */
    public float $retry = 0;

    public float $ping = 0;

    public float $heard = 0;

    /** When the commands of this bot are compared with what is registered. */
    public float $compare = 0;

    public int $tries = 0;

    /** Whether it has been signed in, or failed, once. */
    public bool $tried = false;

    /** Something more is here already, though the network shows nothing. */
    public bool $more = false;

    /** @var list<float> */
    private array $presses = [];

    /** @param int|null $own the bot of a server, by its number; null for the panel's bot */
    public function __construct(public readonly string $key, public readonly ?int $own, public readonly string $bot, #[\SensitiveParameter] public readonly string $token, private readonly string $chat, public readonly string $hash) {}

    public function same(self $other): bool
    {
        return $this->bot === $other->bot && $this->token === $other->token && ($this->own === null || $this->chat === $other->chat);
    }

    public function takes(float $now): bool
    {
        $this->presses = array_values(array_filter($this->presses, static fn (float $at): bool => $at > $now - 10));
        if (count($this->presses) >= self::PRESSES) {
            return false;
        }
        $this->presses[] = $now;

        return true;
    }

    public function close(): void
    {
        $this->socket?->close();
        $this->socket = null;
        $this->state = 'idle';
        $this->more = false;
    }
}
