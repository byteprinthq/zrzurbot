<?php

declare(strict_types=1);

namespace ZrzurBot;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Pterodactyl\Models\Server;

/** Something happened: every rule that wants to hear it gets a line in the queue. And how a line reads. */
final class Tell
{
    public const int LONGEST = 1900;

    public const int LINES = 20;

    /** @param array{node?: ?string, node_id?: ?int, user?: ?string, detail?: ?string, words?: array<string, string>, url?: ?string} $with */
    public static function that(string $event, ?Server $server = null, array $with = []): int
    {
        if (! Bot::speaks()) {
            return 0;
        }
        if ($server !== null) {
            self::owner($event, $server);
        }
        $node = $server?->node_id ?? ($with['node_id'] ?? null);
        $rules = Rule::query()->where('enabled', true)->get()->filter(fn (Rule $rule): bool => in_array($event, $rule->events, true)
            && self::may($rule, $event)
            && $rule->covers($server?->id, $server?->egg_id, $node));
        if ($rules->isEmpty()) {
            return 0;
        }
        $data = array_filter([
            'server' => $server?->name, 'uuid' => $server?->uuidShort, 'node' => $with['node'] ?? $server?->node?->name,
            'egg' => $server?->egg?->name, 'user' => $with['user'] ?? null, 'detail' => $with['detail'] ?? null, 'words' => $with['words'] ?? null, 'url' => $with['url'] ?? null, 'at' => time(),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
        $now = CarbonImmutable::now();
        $soonest = null;
        foreach ($rules as $rule) {
            $due = $rule->quietUntil($now) ?? ($rule->bundle ? self::together($rule, $now) : $now);
            $soonest = $soonest === null || $due < $soonest ? $due : $soonest;
            Entry::query()->create(['kind' => 'message', 'rule_id' => $rule->id, 'server_id' => $server?->id, 'event' => $event, 'data' => $data, 'due_at' => $due]);
        }
        rescue(static fn () => Deliver::dispatch()->delay($soonest));

        return $rules->count();
    }

    /** @return list<int> further bots that can write */
    private static function more(): array
    {
        return Own::more()->whereNotNull('chat_id')->get()->filter(static fn (Own $one): bool => $one->runs())->modelKeys();
    }

    private static function may(Rule $rule, string $event): bool
    {
        if ($rule->server_id === null) {
            return $rule->own_id === null ? Bot::ready() : in_array($rule->own_id, self::more(), true);
        }

        return in_array($event, Events::OWNER, true) && ($rule->own_id === null ? Bot::ready() && Bot::ownersMay() : Own::allowed());
    }

    /** The panel's own events that the owner of a server may get privately (zrzur.json). */
    private const array OWN = [
        'installed' => 'server_installed', 'suspended' => 'server_suspended', 'crashed' => 'server_crashed', 'schedule_failed' => 'schedule_failed',
        'backup_done' => 'backup_done', 'backup_failed' => 'backup_failed', 'subuser_added' => 'subuser_added',
    ];

    private static function owner(string $event, Server $server): void
    {
        if (isset(self::OWN[$event]) && $server->user !== null) {
            rescue(static fn () => Hand::person(Bot::ID, $server->user, self::OWN[$event], ['server' => $server->name], Bot::link("/server/$server->uuidShort")));
        }
    }

    /** What happens within one minute goes out as one message. */
    private static function together(Rule $rule, CarbonImmutable $now): CarbonImmutable
    {
        $waiting = Entry::query()->where('rule_id', $rule->id)->where('state', 'waiting')->where('tries', 0)->whereBetween('due_at', [$now, $now->addSeconds(60)])->min('due_at');

        return $waiting === null ? $now->addSeconds(60) : CarbonImmutable::parse($waiting);
    }

    /** The message about one or many things, ready for Zrzur. @param Collection<int, Entry> $entries */
    public static function message(Rule $rule, Collection $entries, string $language): string
    {
        $mention = match (true) {
            $rule->mention === 'everyone' && $rule->server_id === null => "@everyone\n",
            Bot::isId($rule->mention) && $rule->server_id === null => "<%$rule->mention>\n",
            default => '',
        };
        if ($entries->count() === 1) {
            $entry = $entries->first();

            return Text::cut($mention.self::line($entry->event, $entry->data ?? [], $rule->text, $language, true), 2000);
        }
        $text = $mention.Bot::say('ev_bundle', $language, ['count' => $entries->count()]);
        $shown = 0;
        foreach ($entries as $entry) {
            $line = "\n- ".self::line($entry->event, $entry->data ?? [], $rule->text, $language, false);
            if ($shown === self::LINES || mb_strlen($text.$line) > self::LONGEST) {
                break;
            }
            $text .= $line;
            $shown++;
        }
        if ($shown < $entries->count()) {
            $text .= "\n".Bot::say('ev_more', $language, ['count' => $entries->count() - $shown]);
        }

        return $text;
    }

    /** @param array<string, mixed> $data */
    public static function line(string $event, array $data, ?string $own, string $language, bool $alone): string
    {
        $link = isset($data['uuid']) && $event !== 'deleted' ? Bot::link("/server/{$data['uuid']}") : '';
        [$extension, $kind] = explode('.', $event, 2) + [1 => null];
        if ($kind !== null) {
            $link = (string) ($data['url'] ?? $link);
            $data['detail'] ??= implode(', ', array_slice($data['words'] ?? [], 0, 3));
        }
        $values = [
            'event' => $kind === null ? Bot::say("evn_$event", $language) : Kinds::say($extension, $kind, $language),
            'server' => Text::name((string) ($data['server'] ?? '')),
            'node' => Text::name((string) ($data['node'] ?? '')),
            'egg' => Text::name((string) ($data['egg'] ?? '')),
            'user' => Text::name((string) ($data['user'] ?? '')),
            'detail' => Text::name((string) ($data['detail'] ?? ''), 120),
            'time' => '<t:'.(int) ($data['at'] ?? time()).':t>',
            'link' => $link,
        ];
        foreach (['server', 'node', 'egg', 'user', 'detail'] as $key) {
            if (($data[$key] ?? '') === '') {
                $values[$key] = '';
            }
        }
        if ($own !== null && trim($own) !== '') {
            // What a person wrote pings nobody: only the choice "mention" does.
            $own = Text::quiet($own);
            $text = (string) preg_replace_callback('/\{(event|server|node|egg|user|detail|time|link)\}/', static fn (array $found): string => $values[$found[1]], $own);

            return $alone ? Text::cut($text, 1900) : Text::cut(str_replace("\n", ' ', $text), 300);
        }
        if ($kind !== null) {
            $text = Kinds::say($extension, "{$kind}_text", $language, array_map(static fn (string $value): string => Text::name($value, 120), $data['words'] ?? []));

            return $alone ? Text::cut($link === '' ? $text : "$text\n$link", 1900) : Text::cut(str_replace("\n", ' ', $text), 300);
        }
        $text = Bot::say("ev_$event", $language, array_map(static fn (string $value): string => $value === '' ? '?' : $value, array_intersect_key($values, array_flip(['server', 'node', 'user', 'detail']))));
        if (($data['detail'] ?? '') !== '' && ! str_contains(Bot::say("ev_$event", 'en', []), ':detail')) {
            $text .= ' ('.$values['detail'].')';
        }

        return $alone && $link !== '' ? "$text\n[".Bot::say('ev_open', $language).']('.$link.')' : $text;
    }
}
