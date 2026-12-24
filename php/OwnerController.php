<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;

/** Messages about one server, set by the people of that server. */
final class OwnerController
{
    public function show(Request $request, Server $server): JsonResponse
    {
        $this->allow($request, $server);
        $limit = OwnerRules::limit($server);

        return new JsonResponse([
            'limit' => $limit,
            'ready' => Bot::ready(),
            'linked' => Who::of($request->user()) !== null,
            'channels' => $limit > 0 ? OwnerRules::channels($request->user()) : [],
            'groups' => Events::groups(true),
            'rules' => $limit > 0 ? Rule::query()->where('server_id', $server->id)->orderBy('id')->get()->map(Form::show(...))->values() : [],
        ]);
    }

    public function store(Request $request, Server $server): JsonResponse
    {
        $this->allow($request, $server);
        $columns = $this->columns($request, $server, null);
        // Counted inside the transaction, so that two at once cannot pass the limit.
        DB::transaction(function () use ($request, $server, $columns): void {
            Server::query()->whereKey($server->id)->lockForUpdate()->first();
            if (Rule::query()->where('server_id', $server->id)->count() >= OwnerRules::limit($server)) {
                throw Problem::of(422, 'limit');
            }
            Rule::query()->create($columns + ['server_id' => $server->id, 'user_id' => $request->user()->id]);
        });
        $this->written($server, 'create', $columns['name']);

        return $this->show($request, $server);
    }

    public function update(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->allow($request, $server);
        $found = $this->find($server, $rule);
        $found->update($this->columns($request, $server, $found) + ['user_id' => $request->user()->id]);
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

        return new JsonResponse(['content' => Form::preview($request, $server), 'name' => Bot::shownName() ?: Bot::text('bot_name')]);
    }

    public function test(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->allow($request, $server);
        $found = $this->find($server, $rule);
        if (OwnerRules::limit($server) === 0 || ! in_array($found->channel_id, array_column(OwnerRules::channels($request->user()), 'id'), true)) {
            throw Problem::of(403, 'not_your_channel');
        }

        return RuleController::sendTest($found, $request);
    }

    /** @return array<string, mixed> */
    private function columns(Request $request, Server $server, ?Rule $old): array
    {
        if (! Bot::ready() || OwnerRules::limit($server) === 0) {
            throw Problem::of(403, 'owners_off');
        }
        $columns = Form::read($request, $old, $server);
        in_array($columns['channel_id'], array_column(OwnerRules::channels($request->user()), 'id'), true) ?: throw Problem::of(403, 'not_your_channel');

        return $columns;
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
