<?php

declare(strict_types=1);

namespace ZrzurBot;

use RuntimeException;

/** A no with a reason the person can read. The message is a word of chat.php. */
final class Refused extends RuntimeException
{
    /** @param array<string, string|int> $names */
    public function __construct(public readonly string $word, public readonly array $names = [])
    {
        parent::__construct($word);
    }

    /** A no to a person is no failure: the panel must not write the extension down as broken for it. */
    public function report(): bool
    {
        return true;
    }
}
