<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use RuntimeException;

/** Messages and the log, for administrators. */
final class RuleController
{
    public const int MOST = 100;

    public function choices(): JsonResponse
    {
        return new JsonResponse([
            'groups' => Events::groups(), 'names' => Events::names(Bot::language(request()->user()?->language)), 'sets' => array_map(fn (array $set): array => array_values(array_intersect($set, Events::all())), Events::SETS),
            'eggs' => Egg::query()->orderBy('name')->get(['id', 'name'])->toBase()->map(fn (Egg $one): array => ['id' => $one->id, 'name' => $one->name])->values(),
            'nodes' => Node::query()->orderBy('name')->get(['id', 'name'])->toBase()->map(fn (Node $one): array => ['id' => $one->id, 'name' => $one->name])->values(),
        ]);
    }

    /** The rules of the bot that is meant. @return \Illuminate\Database\Eloquent\Builder<Rule> */
    private static function mine(): \Illuminate\Database\Eloquent\Builder
    {
        return Rule::query()->whereNull('server_id')->where('own_id', Bot::$own?->id);
    }

    public function index(): JsonResponse
    {
        return new JsonResponse(self::mine()->orderBy('id')->get()->map(Form::show(...))->values());
    }

    public function store(Request $request): JsonResponse
    {
        $this->ready();
        if (self::mine()->count() >= self::MOST) {
            throw Problem::of(422, 'limit');
        }
        Rule::query()->create(Form::read($request, null, null) + ['own_id' => Bot::$own?->id]);

        return $this->index();
    }

    public function update(Request $request, int $rule): JsonResponse
    {
        $this->ready();
        $found = self::mine()->find($rule) ?? throw Problem::of(404, 'gone');
        $found->update(Form::read($request, $found, null));
        // What still waits goes by the new rule, not by a quiet time or bundle of the old one.
        Entry::query()->where('rule_id', $found->id)->where('state', 'waiting')->update(['due_at' => now(), 'tries' => 0]);

        return $this->index();
    }

    public function destroy(int $rule): Response
    {
        $found = self::mine()->find($rule) ?? throw Problem::of(404, 'gone');
        Entry::query()->where('rule_id', $found->id)->where('state', 'waiting')->delete();
        $found->delete();

        return new Response(status: 204);
    }

    public function preview(Request $request): JsonResponse
    {
        return new JsonResponse(['content' => Form::preview($request, null), 'name' => Bot::shownName() ?: Bot::text('bot_name')]);
    }

    public function test(Request $request, int $rule): JsonResponse
    {
        $this->ready();
        $found = self::mine()->find($rule) ?? throw Problem::of(404, 'gone');

        return self::sendTest($found, $request);
    }

    public static function sendTest(Rule $rule, Request $request): JsonResponse
    {
        if (! RateLimiter::attempt('zrzurbot:test:'.$request->user()->id, 10, static fn () => true)) {
            throw Problem::of(429, 'slow');
        }
        $language = Send::language($rule);
        $event = $rule->events[0];
        $content = Bot::say('ev_test', $language)."\n".Tell::message($rule, collect([Form::sample($event, $rule->server)]), $language);
        // A test never pings.
        $content = str_replace('@everyone', '@'."\u{200B}".'everyone', (string) preg_replace('/<%/', "<\u{200B}%", $content));
        try {
            Send::out($rule, $content);
        } catch (RuntimeException $trouble) {
            Entry::query()->create(['kind' => 'message', 'rule_id' => $rule->id, 'server_id' => $rule->server_id, 'event' => 'test', 'state' => 'failed', 'reason' => $trouble instanceof ApiProblem ? $trouble->reason() : 'address', 'done_at' => now()]);
            throw Problem::from($trouble);
        }
        Entry::query()->create(['kind' => 'message', 'rule_id' => $rule->id, 'server_id' => $rule->server_id, 'event' => 'test', 'state' => 'sent', 'done_at' => now()]);

        return new JsonResponse(['sent' => true]);
    }

    public function log(Request $request): JsonResponse
    {
        $only = $request->string('only')->toString();
        $page = Entry::query()->when($only === 'failed', fn ($query) => $query->where('state', 'failed'))
            ->when($only === 'waiting', fn ($query) => $query->where('state', 'waiting'))->orderByDesc('id')->paginate(20, page: max(1, $request->integer('page', 1)));

        return new JsonResponse(['pages' => $page->lastPage(), 'total' => $page->total(), 'entries' => self::lines(collect($page->items()), $request->user()->language)]);
    }

    /**
     * What the log says about these, in the language of whoever reads it.
     *
     * @param  \Illuminate\Support\Collection<int, Entry>  $entries
     * @return list<array<string, mixed>>
     */
    public static function lines(\Illuminate\Support\Collection $entries, string $language): array
    {
        $rules = Rule::query()->whereIn('id', $entries->pluck('rule_id')->filter()->unique())->pluck('name', 'id');
        $language = Bot::language($language);
        $servers = Server::query()->whereIn('id', $entries->pluck('server_id')->filter()->unique())->pluck('name', 'id');

        return $entries->map(fn (Entry $one): array => [
            'title' => str_contains($one->event, '.') ? Kinds::name($one->event, $language) : null,
            'why' => $one->kind === 'command' && $one->reason !== null ? Bot::say($one->reason, $language) : null,
            'id' => $one->id, 'kind' => $one->kind, 'event' => $one->event, 'who' => $one->who, 'rule' => $rules[$one->rule_id] ?? null,
            'server' => $servers[$one->server_id] ?? ($one->data['server'] ?? null), 'subject' => $one->data['user'] ?? $one->data['node'] ?? null,
            'state' => $one->state, 'reason' => $one->reason, 'tries' => $one->tries,
            'at' => ($one->done_at ?? $one->created_at)?->toIso8601String(), 'due' => $one->state === 'waiting' ? $one->due_at?->toIso8601String() : null,
        ])->values()->all();
    }

    public function again(int $entry): Response
    {
        $this->ready();
        $found = Entry::query()->whereIn('kind', ['message', 'person'])->where('state', '!=', 'sent')->where('event', '!=', 'test')->find($entry) ?? throw Problem::of(404, 'gone');
        $found->kind === 'person' || Rule::query()->whereKey($found->rule_id)->where('enabled', true)->exists() || throw Problem::of(422, 'rule_off');
        $found->update(['state' => 'waiting', 'reason' => null, 'tries' => 0, 'due_at' => now(), 'done_at' => null]);
        rescue(static fn () => Deliver::dispatch());

        return new Response(status: 204);
    }

    public function clear(): Response
    {
        Entry::query()->where('state', '!=', 'waiting')->delete();

        return new Response(status: 204);
    }

    private function ready(): void
    {
        if (! Bot::ready()) {
            throw Problem::of(409, 'token_first');
        }
    }
}
