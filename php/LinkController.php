<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\User;
use Throwable;

/** A person's own connection with Zrzur. It is only made here, by somebody who is signed in, never from the chat. */
final class LinkController
{
    public function show(Request $request): JsonResponse
    {
        $link = Who::of($this->person($request));

        return new JsonResponse([
            'left' => Who::left($this->person($request)),
            'bot' => Bot::ready() ? ['name' => Bot::text('bot_name'), 'server' => Bot::text('server_name')] : self::others($this->person($request)),
            'link' => $link === null ? null : ['by' => $link->exists ? 'bot' : 'signin', 'name' => $link->name, 'id' => $link->zrzur_id, 'since' => $link->created_at?->toIso8601String(), 'used' => $link->used_at?->toIso8601String()],
        ]);
    }

    /**
     * Without a bot of the panel somebody may still have one through a server of theirs. The first of those is named.
     *
     * @return array{name: string, server: string}|null
     */
    private static function others(User $user): ?array
    {
        if (! Own::any()) {
            return null;
        }
        $own = Own::query()->whereNotNull('chat_id')->when(! $user->root_admin, static fn ($query) => $query->whereIn('server_id', $user->accessibleServers()->pluck('servers.id')))->orderBy('id')->first();

        return $own === null ? null : ['name' => $own->name, 'server' => (string) $own->chat_name];
    }

    /** Whose link this is, before the person agrees. */
    public function look(Request $request): JsonResponse
    {
        $user = $this->person($request);
        $request->validate(['code' => ['required', 'string', 'max:100']]);
        $kept = Codes::look($request->string('code')->toString()) ?? throw Problem::of(404, 'over');

        return new JsonResponse(['name' => $kept['name'], 'id' => $kept['zrzur'], 'known' => $known = Who::signsInAs($user, $kept['zrzur']), 'signin' => $known ? null : Who::signinWay()]);
    }

    public function link(Request $request): JsonResponse
    {
        $user = $this->person($request);
        $request->validate(['code' => ['required', 'string', 'max:100'], 'number' => ['nullable', 'string', 'regex:/^\d{6}$/D']]);
        $code = $request->string('code')->toString();
        $asked = Codes::look($code) ?? throw Problem::of(404, 'over');
        if (Link::query()->where('user_id', $user->id)->exists()) {
            throw Problem::of(409, 'yours');
        }
        if (Who::signsInAsAnother($user, $asked['zrzur'])) {
            throw Problem::of(409, 'other');
        }
        // Signing in with this very account proves more than the number does. Everybody else needs the number.
        $known = Who::signsInAs($user, $asked['zrzur']);
        if (! $known && $request->string('number')->toString() === '') {
            throw Problem::of(422, 'number');
        }
        $kept = ($known ? Codes::known($code) : Codes::take($code, $request->string('number')->toString()))
            ?? throw Problem::of(422, Codes::look($code) === null ? 'over' : 'number');
        try {
            $link = Link::query()->create(['user_id' => $user->id, 'zrzur_id' => $kept['zrzur'], 'name' => $kept['name']]);
        } catch (UniqueConstraintViolationException) {
            throw Problem::of(409, 'theirs');
        }
        Prefs::query()->whereKey($user->id)->update(['left_at' => null]);
        Activity::event('user:zrzur.link')->subject($user)->property('name', '@'.$link->name)->log();
        $language = Bot::language($user->language);
        app()->terminating(static function () use ($kept, $language, $user): void {
            try {
                Bot::speaks() && Api::bot()->finish($kept['interaction'], $kept['key'], Cards::message(Bot::say('linked', $language, ['name' => Text::name($user->username)])));
            } catch (Throwable) {
                // The message in the chat may be gone or too old. The link is there anyway.
            }
        });

        return $this->show($request);
    }

    /** Connect again with the account they sign in with: their own yes, after they had disconnected. */
    public function back(Request $request): JsonResponse
    {
        Prefs::query()->whereKey($this->person($request)->id)->update(['left_at' => null]);

        return $this->show($request);
    }

    public function unlink(Request $request): Response
    {
        $link = Who::of($this->person($request));
        if ($link !== null) {
            self::end($link);
        }

        return new Response(status: 204);
    }

    public static function end(Link $link): void
    {
        $log = Activity::event('user:zrzur.unlink')->property('name', '@'.$link->name);
        if ($link->user !== null) {
            $log->subject($link->user);
        }
        // Their no holds also against a sign-in with Zrzur, until they connect again themselves.
        Prefs::query()->updateOrCreate(['user_id' => $link->user_id], ['left_at' => now()]);
        $link->delete();
        $log->log();
    }

    /** Somebody at the screen. A program with a key of the API must not be able to connect a chat account. */
    private function person(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User || $user->currentAccessToken() instanceof \Pterodactyl\Models\ApiKey) {
            throw Problem::of(403, 'session');
        }

        return $user;
    }
}
