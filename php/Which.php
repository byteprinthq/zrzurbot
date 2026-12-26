<?php

declare(strict_types=1);

namespace ZrzurBot;

use Closure;
use Illuminate\Http\Request;

/** Which bot of the panel the administrator means: ?bot= names a further one, without it the first. Everything behind this is about that bot. */
final class Which
{
    public function handle(Request $request, Closure $next): mixed
    {
        // Named but empty is no way to say "the first": that would change the wrong bot.
        $which = $request->query('bot');
        if (! $request->query->has('bot')) {
            return $next($request);
        }
        $bot = is_string($which) && ctype_digit($which) ? Own::query()->whereNull('server_id')->find((int) $which) : null;

        return Own::as($bot ?? throw Problem::of(404, 'gone'), static fn (): mixed => $next($request));
    }
}
