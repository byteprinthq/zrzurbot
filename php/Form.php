<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule as Must;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use RuntimeException;

/** A rule as the pages send and get it, checked the same way for administrators and owners. */
final class Form
{
    private const string ID = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D';

    /**
     * @param  Server|null  $own  the server of an owner: then only their events, no webhook, no mention and no choice of servers
     * @return array<string, mixed> the columns
     */
    public static function read(Request $request, ?Rule $old, ?Server $own): array
    {
        $request->validate([
            'name' => ['required', 'string', 'max:60'], 'enabled' => ['required', 'boolean'],
            // All of them is a fine choice, and every extension may bring more.
            'events' => ['required', 'array', 'min:1', 'max:'.count(Events::all($own !== null))], 'events.*' => ['string', 'distinct', Must::in(Events::all($own !== null))],
            'channel' => ['nullable', 'string', self::ID], 'webhook' => ['nullable', 'string', 'max:300'], 'use_webhook' => ['required', 'boolean'],
            'mention' => ['nullable', 'string', 'regex:/^(everyone|[0-9A-HJKMNP-TV-Z]{26})$/D'],
            'quiet_from' => ['nullable', 'required_with:quiet_to', 'date_format:H:i'], 'quiet_to' => ['nullable', 'required_with:quiet_from', 'date_format:H:i'],
            'timezone' => ['required', 'string', 'timezone:all'], 'bundle' => ['required', 'boolean'], 'text' => ['nullable', 'string', 'max:500'],
            'scope' => ['nullable', 'array'], 'scope.servers' => ['array', 'max:200'], 'scope.servers.*' => ['string', 'max:20'],
            'scope.eggs' => ['array', 'max:200'], 'scope.eggs.*' => ['integer'], 'scope.nodes' => ['array', 'max:200'], 'scope.nodes.*' => ['integer'],
        ]);
        $webhook = $own === null && $request->boolean('use_webhook');
        $columns = [
            'name' => Text::label($request->string('name')->toString(), 60), 'enabled' => $request->boolean('enabled'),
            'events' => array_values(array_intersect(Events::all($own !== null), $request->array('events'))),
            'channel_id' => null, 'webhook' => null,
            'mention' => $own === null ? (string) $request->input('mention') : '',
            'quiet_from' => $request->input('quiet_from'), 'quiet_to' => $request->input('quiet_to'),
            'timezone' => $request->string('timezone')->toString(), 'bundle' => $request->boolean('bundle'),
            'text' => trim((string) $request->input('text')) === '' ? null : trim((string) $request->input('text')),
            'scope' => null,
        ];
        if ($webhook) {
            $address = trim((string) $request->input('webhook'));
            if ($address === '') {
                // Left empty: the one that is stored stays.
                $columns['webhook'] = $old?->webhook ?? throw Problem::of(422, 'webhook');
            } else {
                Api::webhookPath($address) !== null ?: throw Problem::of(422, 'webhook');
                $columns['webhook'] = Crypt::encryptString($address);
            }
        } else {
            $columns['channel_id'] = (string) $request->input('channel');
            $columns['channel_id'] !== '' ?: throw Problem::of(422, 'channel_there');
            if ($own === null && $columns['channel_id'] !== $old?->channel_id) {
                try {
                    $known = array_column(AdminController::there()['channels'], 'id');
                } catch (RuntimeException $trouble) {
                    throw Problem::from($trouble);
                }
                in_array($columns['channel_id'], $known, true) ?: throw Problem::of(422, 'channel_there');
            }
        }
        if ($own === null) {
            $scope = array_filter([
                'servers' => Server::query()->whereIn('uuidShort', $request->array('scope.servers'))->pluck('id')->all(),
                'eggs' => Egg::query()->whereIn('id', $request->array('scope.eggs'))->pluck('id')->all(),
                'nodes' => Node::query()->whereIn('id', $request->array('scope.nodes'))->pluck('id')->all(),
            ]);
            // Servers that were chosen and are gone must not turn "these" into "all".
            if ($scope === [] && array_filter([$request->array('scope.servers'), $request->array('scope.eggs'), $request->array('scope.nodes')]) !== []) {
                throw Problem::of(422, 'scope');
            }
            $columns['scope'] = $scope ?: null;
        }

        return $columns;
    }

    /** @return array<string, mixed> without the webhook's address: it holds a key */
    public static function show(Rule $rule): array
    {
        $scope = $rule->scope ?? [];
        $last = Entry::query()->where('rule_id', $rule->id)->where('state', '!=', 'waiting')->orderByDesc('id')->first();

        return [
            'id' => $rule->id, 'name' => $rule->name, 'enabled' => $rule->enabled, 'events' => $rule->events, 'channel' => $rule->channel_id,
            'use_webhook' => $rule->webhook !== null, 'mention' => $rule->mention, 'quiet_from' => $rule->quiet_from, 'quiet_to' => $rule->quiet_to,
            'timezone' => $rule->timezone, 'bundle' => $rule->bundle, 'text' => $rule->text,
            'scope' => [
                'servers' => Server::query()->whereIn('id', $scope['servers'] ?? [])->get(['uuidShort', 'name'])->map(fn (Server $one): array => ['id' => $one->uuidShort, 'name' => $one->name])->values(),
                'eggs' => $scope['eggs'] ?? [], 'nodes' => $scope['nodes'] ?? [],
            ],
            'problem' => $last?->state === 'failed' ? $last->reason : null,
        ];
    }

    /** What a message of this rule would look like, with made-up things. */
    public static function preview(Request $request, ?Server $own): string
    {
        $request->validate(['event' => ['required', 'string', Must::in(Events::all($own !== null))], 'text' => ['nullable', 'string', 'max:500'], 'mention' => ['nullable', 'string', 'max:26']]);
        $rule = new Rule(['server_id' => $own?->id, 'mention' => (string) $request->input('mention'), 'text' => $request->input('text'), 'bundle' => true]);
        $language = $own === null ? Bot::ownLanguage() : Bot::language($request->user()->language);

        return Tell::message($rule, collect([self::sample($request->string('event')->toString(), $own)]), $language);
    }

    public static function sample(string $event, ?Server $own): Entry
    {
        $server = $own ?? Server::query()->with(['node', 'egg'])->orderBy('id')->first();
        $about = in_array($event, Events::GROUPS['nodes'], true) || in_array($event, ['user_created', 'user_deleted', 'admin_login', 'twofa_off', 'ext_installed', 'ext_removed', 'alerts_paused'], true);
        $data = array_filter([
            'server' => $about ? null : ($server?->name ?? 'Survival'), 'uuid' => $about ? null : $server?->uuidShort,
            'node' => $server?->node?->name ?? 'Node 1', 'egg' => $about ? null : $server?->egg?->name, 'user' => 'alex',
            'detail' => ['disk_full' => '92 %', 'memory_full' => '97 %', 'backup_done' => 'Nightly', 'backup_failed' => 'Nightly', 'ext_installed' => 'Trash', 'ext_removed' => 'Trash', 'schedule_failed' => 'Restart at night'][$event] ?? null,
            'at' => time(),
        ]);

        return new Entry(['event' => $event, 'data' => $data]);
    }
}
