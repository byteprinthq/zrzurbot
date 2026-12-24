<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** The door for Zrzur. Nothing is read, looked up or written before the signature is right. */
final class InteractionController
{
    private const int MOST_BYTES = 512 * 1024;

    public function __invoke(Request $request): JsonResponse
    {
        if ((int) $request->headers->get('Content-Length', '0') > self::MOST_BYTES) {
            return new JsonResponse(['error' => 'too large'], 413);
        }
        $body = $request->getContent();
        if (! Signature::valid(Bot::text('secret'), (string) $request->headers->get('X-Zrzur-Timestamp', ''), $body, (string) $request->headers->get('X-Zrzur-Signature', ''), time())) {
            return new JsonResponse(['error' => 'signature'], 401);
        }
        $asked = json_decode($body, true, 64);
        if (! is_array($asked) || ! Bot::isId($asked['_id'] ?? null)) {
            return new JsonResponse(['error' => 'unknown request'], 400);
        }
        // The id is inside the signed body: the same one a second time is a copy somebody kept.
        if (! Cache::add('zrzurbot:seen:'.$asked['_id'], true, 2 * Signature::TOLERANCE + 60)) {
            return new JsonResponse(['error' => 'seen before'], 409);
        }
        if (($asked['application_id'] ?? null) !== Bot::text('bot_id')) {
            Bot::settings()->set('other_bot', true);

            return new JsonResponse(['error' => 'another bot'], 400);
        }
        if (($asked['type'] ?? null) === 'Ping') {
            Answer::note(true);

            return new JsonResponse(['type' => 'Pong']);
        }
        if (($first = Answer::first($asked)) !== null) {
            app()->terminating(static function () use ($asked, $first): void {
                Answer::note(false);
                Answer::rest($asked, $first);
            });

            return new JsonResponse($first);
        }
        Answer::note(false);
        [$answer, $after] = Answer::to($asked);
        if ($after !== null) {
            app()->terminating($after);
        }

        return new JsonResponse($answer);
    }
}
