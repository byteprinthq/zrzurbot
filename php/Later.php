<?php

declare(strict_types=1);

namespace ZrzurBot;

use Closure;

/** An answer in two steps: what Zrzur hears at once, and the work that makes the real message. */
final readonly class Later
{
    /**
     * @param  array<string, mixed>  $first
     * @param  Closure(Closure): array<string, mixed>  $work  gets a function that already shows something in between
     */
    public function __construct(public array $first, public Closure $work) {}
}
