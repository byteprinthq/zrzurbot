<?php

declare(strict_types=1);

namespace ZrzurBot;

use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A no in the panel, in the language of the person who reads it. */
final class Problem
{
    public static function of(int $status, string $word): HttpException
    {
        // The panel only sets the language of the person on its pages, not on the requests behind them.
        return new HttpException($status, (string) trans('ext-'.Bot::ID."::ui.no_$word", [], request()->user()?->language));
    }

    public static function from(RuntimeException $problem): HttpException
    {
        return self::of(422, $problem instanceof ApiProblem ? 'api_'.$problem->reason() : 'address');
    }
}
