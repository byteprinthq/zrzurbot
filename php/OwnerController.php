<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Messages about one server, set by the people of that server. */
final class OwnerController
{
    public function show(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        $bot = OwnerRules::may($user, $server, 'bot');
        // Somebody may look after the bot without setting messages, and the other way round.
        $messages = OwnerRules::may($user, $server);
        $messages || $bot ?: throw Problem::of(403, 'no_right');
        $own = $messages ? Own::writes($server) : null;
        $panel = $messages && Bot::ready() ? OwnerRules::limit($server) : 0;
        $limit = $own === null ? $panel : OwnerRules::limit($server, $own);

        return new JsonResponse([
            'limit' => $limit,
            'ready' => Bot::ready(),
            'linked' => Who::of($user) !== null,
            // New rules go through the server's own bot when it has one. Those of the panel's bot stay what they are.
            'own' => $own !== null,
            'channels' => $own !== null ? OwnerRules::ownChannels($own) : ($panel > 0 ? OwnerRules::channels($user) : []),
            'panel_channels' => $own !== null && $panel > 0 ? OwnerRules::channels($user) : [],
            'groups' => Events::groups(true),
            'rules' => $limit > 0 ? Rule::query()->where('server_id', $server->id)->when($panel === 0, static fn ($query) => $query->whereNotNull('own_id'))->orderBy('id')->get()
                ->map(static fn (Rule $rule): array => ['own' => $rule->own_id !== null] + Form::show($rule))->values() : [],
            // An administrator can switch the panel's bot on from here.
            'switch' => $user->root_admin && Bot::ready() && ! Bot::ownersMay() && Allowed::open($server),
            'channels_open' => $user->root_admin ? Bot::ownerChannels() : [],
            'may_bot' => $bot,
            'own_open' => Own::open($server),
        ]);
    }

    /**
     * Whether the page of this server has anything for this person. The panel's answer about a server carries it along, so that the menu knows at once.
     *
     * @return array{show: bool}
     */
    public static function known(User $user, Server $server): array
    {
        $own = OwnerRules::may($user, $server, 'bot') && (Own::open($server) || Own::of($server) !== null);

        return ['show' => $own || (Allowed::open($server) && Bot::ready() && ($user->root_admin || (OwnerRules::may($user, $server) && OwnerRules::limit($server) > 0)))];
    }

    public function here(Request $request, Server $server): JsonResponse
    {
        return new JsonResponse(self::known($request->user(), $server));
    }

    public function store(Request $request, Server $server): JsonResponse
    {
        $this->allow($request, $server);
        $own = Own::writes($server);
        $columns = $this->columns($request, $server, null, $own);
        // Counted inside the transaction, so that two at once cannot pass the limit.
        DB::transaction(function () use ($request, $server, $columns, $own): void {
            Server::query()->whereKey($server->id)->lockForUpdate()->first();
            if (Rule::query()->where('server_id', $server->id)->count() >= OwnerRules::limit($server, $own)) {
                throw Problem::of(422, 'limit');
            }
            Rule::query()->create($columns + ['server_id' => $server->id, 'own_id' => $own?->id, 'user_id' => $request->user()->id]);
        });
        $this->written($server, 'create', $columns['name']);

        return $this->show($request, $server);
    }

    public function update(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->allow($request, $server);
        $found = $this->find($server, $rule);
        $found->update($this->columns($request, $server, $found, $this->through($server, $found)) + ['user_id' => $request->user()->id]);
        $this->written($server, 'update', $found->name);

        return $this->show($request, $server);
    }

    public function destroy(Request $request, Server $server, int $rule): Response
    {
        $this->allow($request, $server);
        $found = $this->find($server, $rule);
        Entry::query()->where('rule_id', $found->id)->where('state', 'waiting')->delete();
        $found->delete();
        $this->written($server, 'delete', $found->name);

        return new Response(status: 204);
    }

    public function preview(Request $request, Server $server): JsonResponse
    {
        $this->allow($request, $server);

        return new JsonResponse(['content' => Form::preview($request, $server), 'name' => Own::writes($server)?->name ?? (Bot::shownName() ?: Bot::text('bot_name'))]);
    }

    public function test(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->allow($request, $server);
        $found = $this->find($server, $rule);
        $own = $this->through($server, $found);
        if (OwnerRules::limit($server, $own) === 0 || ! in_array($found->channel_id, array_column($this->channels($request, $own), 'id'), true)) {
            throw Problem::of(403, 'not_your_channel');
        }

        return RuleController::sendTest($found, $request);
    }

    /** @return array<string, mixed> */
    private function columns(Request $request, Server $server, ?Rule $old, ?Own $own): array
    {
        if (($own === null && ! Bot::ready()) || OwnerRules::limit($server, $own) === 0) {
            throw Problem::of(403, 'owners_off');
        }
        $columns = Form::read($request, $old, $server);
        in_array($columns['channel_id'], array_column($this->channels($request, $own), 'id'), true) ?: throw Problem::of(403, 'not_your_channel');

        return $columns;
    }

    /** The bot a rule goes through; null: the panel's. */
    private function through(Server $server, Rule $rule): ?Own
    {
        if ($rule->own_id === null) {
            return null;
        }
        $own = Own::writes($server);

        return $own?->id === $rule->own_id ? $own : throw Problem::of(409, 'own_silent');
    }

    /** @return list<array{id: string, name: string}> */
    private function channels(Request $request, ?Own $own): array
    {
        return $own === null ? OwnerRules::channels($request->user()) : OwnerRules::ownChannels($own);
    }

    private function find(Server $server, int $rule): Rule
    {
        return Rule::query()->where('server_id', $server->id)->find($rule) ?? throw Problem::of(404, 'gone');
    }

    private function allow(Request $request, Server $server): void
    {
        OwnerRules::may($request->user(), $server) ?: throw Problem::of(403, 'no_right');
    }

    private function written(Server $server, string $what, string $name): void
    {
        \Pterodactyl\Facades\Activity::event("server:zrzurbot.rule-$what")->subject($server)->property('name', $name)->log();
    }
}
