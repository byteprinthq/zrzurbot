<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * @property int $id
 * @property int|null $server_id
 * @property int|null $user_id
 * @property int|null $own_id the server's own bot it goes through; null: the bot of the panel
 * @property string $name
 * @property bool $enabled
 * @property list<string> $events
 * @property array{servers?: list<int>, eggs?: list<int>, nodes?: list<int>}|null $scope
 * @property string|null $channel_id
 * @property string|null $webhook
 * @property string $mention
 * @property string|null $quiet_from
 * @property string|null $quiet_to
 * @property string $timezone
 * @property bool $bundle
 * @property string|null $text
 * @property-read Server|null $server
 */
final class Rule extends Model
{
    protected $table = 'zrzurbot_rules';

    protected $guarded = [];

    /** The panel's activity log is read from here on: not only from the first minute, and nothing from the time without rules. */
    protected static function booted(): void
    {
        self::saving(static function (self $rule): void {
            if ($rule->enabled && (! $rule->exists || $rule->isDirty('enabled')) && ! self::query()->where('enabled', true)->exists()) {
                DB::table('zrzurbot_seen')->upsert([['name' => 'activity', 'count' => (int) DB::table('activity_logs')->max('id')]], ['name'], ['count']);
            }
        });
    }

    protected $casts = ['server_id' => 'integer', 'user_id' => 'integer', 'own_id' => 'integer', 'enabled' => 'boolean', 'events' => 'array', 'scope' => 'array', 'bundle' => 'boolean'];

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** Which bot says it; null is the panel's first. A bot that is gone says nothing any more. */
    public function bot(): ?Own
    {
        return $this->own_id === null ? null : Own::query()->with('server')->find($this->own_id) ?? throw new Unusable('This bot is gone.');
    }

    /** The webhook holds its key, so it is stored encrypted and never given out again. */
    public function webhookAddress(): ?string
    {
        if ($this->webhook === null) {
            return null;
        }
        try {
            return Crypt::decryptString($this->webhook);
        } catch (Throwable) {
            return null;
        }
    }

    /** Whether this rule is about this server or node. Nothing chosen means all of them. */
    public function covers(?int $server, ?int $egg, ?int $node): bool
    {
        if ($this->server_id !== null) {
            return $server === $this->server_id;
        }
        $scope = $this->scope ?? [];
        $servers = $scope['servers'] ?? [];
        $eggs = $scope['eggs'] ?? [];
        $nodes = $scope['nodes'] ?? [];
        if ($servers === [] && $eggs === [] && $nodes === []) {
            return true;
        }
        // Something that is not about a server, such as a new account, is not narrowed by a choice of servers. A node is by a choice of nodes.
        if ($server === null) {
            return $node === null || $nodes === [] || in_array($node, $nodes, true);
        }

        return in_array($server, $servers, true) || in_array($egg, $eggs, true) || in_array($node, $nodes, true);
    }

    /** The end of the quiet hours when it is quiet at this moment, otherwise null. */
    public function quietUntil(\Carbon\CarbonImmutable $now): ?\Carbon\CarbonImmutable
    {
        if ($this->quiet_from === null || $this->quiet_to === null || $this->quiet_from === $this->quiet_to) {
            return null;
        }
        $here = $now->setTimezone(in_array($this->timezone, timezone_identifiers_list(), true) ? $this->timezone : 'UTC');
        $time = $here->format('H:i');
        $over = $this->quiet_from < $this->quiet_to;
        $quiet = $over ? $time >= $this->quiet_from && $time < $this->quiet_to : $time >= $this->quiet_from || $time < $this->quiet_to;
        if (! $quiet) {
            return null;
        }
        $end = $here->setTimeFromTimeString($this->quiet_to);

        return ($end <= $here ? $end->addDay() : $end)->setTimezone($now->getTimezone());
    }
}
