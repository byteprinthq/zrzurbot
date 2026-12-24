<?php

declare(strict_types=1);

namespace ZrzurBot;

use RuntimeException;

/** An address or an answer that cannot be used. The fault is outside. */
final class Unusable extends RuntimeException
{
    /** No failure of the extension: the panel must not write the extension down as broken for it. */
    public function report(): bool
    {
        return true;
    }
}
