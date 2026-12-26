<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule as Must;

/** The bot in the administrator's own words. */
final class TextController
{
    /** What stands in for the parts the bot puts in, in pictures and in test messages. */
    private const array SAMPLES = ['name' => 'Survival', 'server' => 'Survival', 'user' => 'alex', 'player' => 'Steve', 'node' => 'Node 1', 'backup' => 'Monday', 'schedule' => 'Restart', 'command' => 'say hello', 'number' => '482 913', 'minutes' => '10', 'seconds' => '5', 'count' => '3', 'most' => '20',
        'page' => '1', 'pages' => '4', 'percent' => '95', 'on' => '12', 'all' => '15', 'memory' => '24 GiB', 'of' => '64 GiB', 'time' => '18:30', 'detail' => 'Roost', 'amount' => '5.00', 'code' => 'K7MQ-2XWD'];

    public function index(Request $request): JsonResponse
    {
        $request->validate(['language' => ['nullable', 'string', Must::in(Bot::LANGUAGES)]]);
        $language = $request->string('language')->toString() ?: Bot::ownLanguage();
        $own = Texts::of($language);
        $first = Texts::originals('en');
        $groups = array_fill_keys(array_keys(Texts::GROUPS), []);
        foreach (Texts::originals($language) as $name => $original) {
            $group = Texts::group($name);
            if ($group !== null && isset($first[$name])) {
                $groups[$group][] = ['name' => $name, 'original' => $original, 'own' => $own[$name] ?? null, 'parts' => Texts::names($first[$name]), 'short' => Texts::short($first[$name]), 'most' => Texts::most($name, $first[$name])];
            }
        }

        if (! Shopping::there()) {
            unset($groups['shop']);
        }

        return new JsonResponse([
            'language' => $language, 'counts' => (object) Texts::counts(), 'groups' => $groups, 'samples' => ['panel' => (string) config('app.name')] + self::SAMPLES,
            'bot' => Bot::shownName() ?: Bot::text('bot_name'), 'avatar' => Bot::text('avatar') ?: null, 'me' => Link::query()->where('user_id', $request->user()->id)->exists(),
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        [$name, $language, $text] = $this->given($request);
        Texts::set($name, $language, $text);
        $this->shown();

        return $this->index($request);
    }

    /** All words of one language, or of every language, as they came. */
    public function clear(Request $request): JsonResponse
    {
        $request->validate(['language' => ['required', 'string', Must::in(Bot::LANGUAGES)], 'all' => ['required', 'boolean']]);
        Texts::clear(Bot::$own?->id, $request->boolean('all') ? null : $request->string('language')->toString());
        $this->shown();

        return $this->index($request);
    }

    /** The text as it is being written, sent to the administrator who writes it, in private. Nothing is stored. */
    public function test(Request $request): JsonResponse
    {
        [$name, $language, $text] = $this->given($request);
        Bot::ready() || throw Problem::of(409, 'token_first');
        $user = $request->user();
        $link = Link::query()->where('user_id', $user->id)->first() ?? throw Problem::of(409, 'text_nobody');
        if (! RateLimiter::attempt("zrzurbot:text-test:$user->id", 10, static fn (): bool => true, 300)) {
            throw Problem::of(429, 'slow');
        }
        $text = Texts::fill($text ?? Texts::originals($language)[$name], ['panel' => Text::name((string) config('app.name'))] + self::SAMPLES);
        try {
            $api = Api::bot();
            $api->send($api->direct($link->zrzur_id), ['content' => Text::cut($text, 2000)]);
        } catch (ApiProblem $problem) {
            throw Problem::of(422, in_array($problem->status, [400, 403, 404], true) ? 'still_closed' : 'api_'.$problem->reason());
        }

        return new JsonResponse(['sent' => true]);
    }

    /** @return array{string, string, string|null} */
    private function given(Request $request): array
    {
        $request->validate(['name' => ['required', 'string', 'max:64', 'regex:/^[a-z_]+$/D'], 'language' => ['required', 'string', Must::in(Bot::LANGUAGES)], 'text' => ['present', 'nullable', 'string', 'max:4000']]);
        $name = $request->string('name')->toString();
        $language = $request->string('language')->toString();

        return [$name, $language, Texts::clean($name, $language, $request->string('text')->toString())];
    }

    /** What already stands in a channel is written anew in the new words. */
    private function shown(): void
    {
        Post::query()->where('own_id', Bot::$own?->id)->update(['shown' => null, 'shown_at' => null]);
        if (Bot::ready()) {
            Note::again();
        }
    }
}
