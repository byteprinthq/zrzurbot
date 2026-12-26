<?php

declare(strict_types=1);

namespace ZrzurBot;

/** One bot's connection inside the listener: one of the panel's, or the bot of one server. */
final class Line
{
    /** Presses of one server's bot the listener takes in ten seconds. More is somebody playing with it: the others are told to wait. */
    private const int PRESSES = 20;

    /** How many of the others are told so in ten seconds. Telling costs one request and no work; beyond this even that is left. */
    private const int REFUSALS = 300;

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

    /** The language a bot that answers everybody in one language is fixed to; empty while it follows the person. */
    public string $says = '';

    /** @var array<string, list<float>> */
    private array $taken = [];

    /**
     * @param  int|null  $own  the bot's number; null for the panel's first
     * @param  bool  $small  the bot of one server, which gets less of everything than those of the panel
     */
    public function __construct(public readonly string $key, public readonly ?int $own, public readonly string $bot, #[\SensitiveParameter] public readonly string $token, private readonly string $chat, public readonly string $hash, public readonly bool $small) {}

    public function same(self $other): bool
    {
        return $this->bot === $other->bot && $this->token === $other->token && ($this->own === null || $this->chat === $other->chat);
    }

    /** Suggestions while somebody types are counted apart, so that typing takes no press away from anybody. */
    public function takes(float $now, bool $typing = false): bool
    {
        return $this->count($typing ? 'typing' : 'press', self::PRESSES, $now);
    }

    public function refuses(float $now): bool
    {
        return $this->count('refusal', self::REFUSALS, $now);
    }

    private function count(string $what, int $most, float $now): bool
    {
        $this->taken[$what] = array_values(array_filter($this->taken[$what] ?? [], static fn (float $at): bool => $at > $now - 10));
        if (count($this->taken[$what]) >= $most) {
            return false;
        }
        $this->taken[$what][] = $now;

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
