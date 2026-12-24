<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\JsonResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\User;

/** How a person wants to be reached. Nothing is sent through Zrzur before they said yes here. */
final class NotifyController
{
    public function show(Request $request): JsonResponse
    {
        $user = $this->person($request);
        $prefs = Prefs::for($user->id);
        $language = Bot::language($user->language);
        $groups = [];
        foreach (self::kinds($user) as $id => $kind) {
            [$zrzur, $mail] = $prefs->choice($id, $kind);
            // An e-mail switch only where an e-mail exists to begin with.
            $groups[$kind['group']][] = ['id' => $id, 'name' => Kinds::name($id, $language), 'zrzur' => $zrzur, 'mail' => $mail, 'has_mail' => $kind['mail']];
        }
        $last = Entry::query()->where('kind', 'person')->where('user_id', $user->id)->where('state', '!=', 'waiting')->orderByDesc('id')->first();

        // The link to the bot's own page in Zrzur, when this Zrzur and this bot allow writing to it without a shared server.
        $open = Bot::ready() && Bot::settings()->get('dms') === true && Bot::settings()->get('public') === true
            ? Bot::text('app').'/bot/'.Bot::text('bot_id').'?start' : null;

        return new JsonResponse([
            'open' => $open,
            'why_no_open' => $open !== null || ! Bot::ready() ? null : (Bot::settings()->get('dms') === true ? 'public' : 'dms'),
            'connected' => Bot::ready() && Who::of($user) !== null,
            // Somebody said yes in Zrzur and waits for this person's word.
            'offer' => Bot::ready() && ! Link::query()->where('user_id', $user->id)->exists() && ($offer = Codes::offered($user->id)) !== null
                ? array_diff_key($offer, ['code' => 0]) : null,
            'chosen' => $prefs->chosen_at !== null,
            // Zrzur refused the last private message: e-mail took over.
            'closed' => $last?->reason === 'closed' && (int) Cache::get("zrzurbot:open-again:$user->id") !== $last->id,
            'groups' => array_values(array_map(
                static fn (string $group): array => ['group' => $group, 'kinds' => $groups[$group]],
                array_filter(Kinds::GROUPS, static fn (string $group): bool => isset($groups[$group])),
            )),
        ]);
    }

    /** A one-time link: opening it and pressing Start in Zrzur connects this account. */
    public function connect(Request $request): JsonResponse
    {
        $user = $this->person($request);
        if (! Bot::ready() || Bot::settings()->get('dms') !== true || Bot::settings()->get('public') !== true) {
            throw Problem::of(409, 'gone');
        }

        return new JsonResponse(['url' => Bot::text('app').'/bot/'.Bot::text('bot_id').'?start='.Codes::start($user->id)]);
    }

    /** "Connect" under "Is this you?". The id is what they saw: a later yes from somebody else does not slip in between. */
    public function yes(Request $request): JsonResponse
    {
        $user = $this->person($request);
        $request->validate(['id' => ['required', 'string', 'max:26']]);
        $offer = Bot::ready() ? Codes::offered($user->id) : null;
        if ($offer === null || $offer['id'] !== $request->string('id')->toString()) {
            throw Problem::of(409, 'offer');
        }
        if (Who::signsInAsAnother($user, $offer['id'])) {
            throw Problem::of(409, 'other');
        }
        if (Link::query()->where('user_id', $user->id)->exists()) {
            throw Problem::of(409, 'yours');
        }
        Codes::answered($user->id);
        try {
            Link::query()->create(['user_id' => $user->id, 'zrzur_id' => $offer['id'], 'name' => $offer['name']]);
        } catch (UniqueConstraintViolationException) {
            throw Problem::of(409, 'theirs');
        }
        Prefs::query()->whereKey($user->id)->update(['left_at' => null]);
        Activity::event('user:zrzur.link')->subject($user)->property('name', '@'.$offer['name'])->log();
        $language = Bot::language($user->language);
        app()->terminating(static function () use ($user, $offer, $language): void {
            // The menu in their private chat; the connection holds without it.
            rescue(static fn () => Api::bot()->send(Api::bot()->direct($offer['id']), array_filter(Menu::for($user, $language)->home('linked'))), null, false);
        });

        return $this->show($request);
    }

    public function no(Request $request): JsonResponse
    {
        $user = $this->person($request);
        Codes::answered($user->id);

        return $this->show($request);
    }

    /** After they unblocked the bot: one message now, and the warning about the refused one goes. */
    public function test(Request $request): JsonResponse
    {
        $user = $this->person($request);
        $who = Bot::ready() ? Who::of($user) : null;
        if ($who === null) {
            throw Problem::of(409, 'gone');
        }
        try {
            $api = Api::bot();
            $api->send($api->direct($who->zrzur_id), ['content' => Bot::say('test_private', Bot::language($user->language), ['panel' => Text::name((string) config('app.name'))])]);
        } catch (ApiProblem $problem) {
            throw Problem::of(422, in_array($problem->status, [400, 403, 404], true) ? 'still_closed' : 'api_'.$problem->reason());
        }
        $last = Entry::query()->where('kind', 'person')->where('user_id', $user->id)->where('state', '!=', 'waiting')->max('id');
        if ($last !== null) {
            Cache::put("zrzurbot:open-again:$user->id", (int) $last, now()->addDays(30));
        }

        return $this->show($request);
    }

    public function save(Request $request): JsonResponse
    {
        $user = $this->person($request);
        $request->validate(['choices' => ['present', 'array', 'max:200'], 'choices.*.zrzur' => ['required', 'boolean'], 'choices.*.mail' => ['required', 'boolean']]);
        if (Who::of($user) === null) {
            throw Problem::of(409, 'gone');
        }
        $known = self::kinds($user);
        $choices = Prefs::for($user->id)->choices ?? [];
        foreach ($request->array('choices') as $id => $one) {
            if (isset($known[$id])) {
                $choices[$id] = ['zrzur' => (bool) $one['zrzur'], 'mail' => $known[$id]['mail'] && (bool) $one['mail']];
            }
        }
        Prefs::query()->updateOrCreate(['user_id' => $user->id], ['chosen_at' => now(), 'choices' => $choices]);

        return $this->show($request);
    }

    /** @return array<string, array<string, mixed>> what a person can be told about */
    private static function kinds(User $user): array
    {
        return array_filter(Kinds::all(), static fn (array $kind): bool => $kind['person'] && Kinds::open($kind, $user));
    }

    private function person(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User || $user->currentAccessToken() instanceof \Pterodactyl\Models\ApiKey) {
            throw Problem::of(403, 'session');
        }

        return $user;
    }
}
