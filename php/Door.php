<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\Response;

/**
 * Where the link from the chat leads. The code stands behind the #, which no browser sends to a server. This page keeps it for the tab and goes on,
 * so it is never in an address of the panel: not in the way over the sign-in page, not in the history, not in a log.
 */
final class Door
{
    private const string SCRIPT = <<<'JS'
        const code = /^#code=(\w{48})$/.exec(location.hash);
        if (code) sessionStorage.setItem('zbot-code', Date.now() + ' ' + code[1]);
        location.replace('/account/zrzur');
        JS;

    public function __invoke(): Response
    {
        return new Response('<!doctype html><meta charset="utf-8"><meta name="color-scheme" content="dark light"><title>Zrzur</title><script>'.self::SCRIPT.'</script>', 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; script-src 'sha256-".base64_encode(hash('sha256', self::SCRIPT, true))."'; frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store',
        ]);
    }
}
