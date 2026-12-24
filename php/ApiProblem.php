<?php

declare(strict_types=1);

namespace ZrzurBot;

use RuntimeException;

/** Zrzur said no, or did not answer (status 0). */
final class ApiProblem extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $type, public readonly int $wait = 0, public readonly string $detail = '')
    {
        parent::__construct("Zrzur: $status $type");
    }

    /** Zrzur being down or saying no is no failure of ours: the panel must not write the extension down as broken for it. */
    public function report(): bool
    {
        return true;
    }

    /** A word for the person who set this up; the texts are in the language files. */
    public function reason(): string
    {
        return match (true) {
            $this->status === 0 => 'silent',
            $this->status === 401 => 'token',
            $this->status === 403 => 'forbidden',
            $this->status === 404 => 'missing',
            $this->status === 429 => 'slow',
            $this->status >= 500 => 'broken',
            default => 'refused',
        };
    }
}
