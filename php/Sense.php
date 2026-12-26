<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** Once a minute: what the panel writes only into its activity log, what servers and nodes do, and then what is due is sent. */
final class Sense extends Command
{
    private const int SECONDS = 35;

    private const int MOST_SERVERS = 300;

    private const array ACTIVITY = [
        'server:backup.delete' => 'backup_deleted', 'admin:user.disable-2fa' => 'twofa_off', 'user:two-factor.delete' => 'twofa_off',
        'server:scanner.stop' => 'scanner_stopped', 'server:support.access' => 'support_asked',
        'server:alerts.paused' => 'alerts_paused', 'admin:alerts.paused' => 'alerts_paused',
    ];

    protected $signature = 'zrzurbot:events';

    protected $description = 'Tell Zrzur what happened on the panel.';

    /** @var \Illuminate\Support\Collection<string, \stdClass>|null what was seen last time, read once */
    private ?\Illuminate\Support\Collection $known = null;

    public function handle(): int
    {
        return Bot::together($this->go(...));
    }

    private function go(): int
    {
        $this->known = null;
        if (! Bot::speaks()) {
            return self::SUCCESS;
        }
        $rules = Rule::query()->where('enabled', true)->get();
        foreach ([fn () => $this->activity(), fn () => $this->nodes($rules->all()), fn () => $this->servers($rules->all()), Send::run(...), Entry::tidy(...)] as $work) {
            try {
                $work();
            } catch (Throwable $trouble) {
                report($trouble);
            }
        }

        return self::SUCCESS;
    }

    private function activity(): void
    {
        $newest = (int) DB::table('activity_logs')->max('id');
        $mark = $this->known()->get('activity')?->count;
        if ($mark !== null) {
            $found = DB::table('activity_logs')->where('id', '>', $mark)->where('id', '<=', $newest)->whereIn('event', array_keys(self::ACTIVITY))->orderBy('id')->limit(500)->get(['id', 'event', 'actor_type', 'actor_id', 'properties']);
            $server = (new Server)->getMorphClass();
            $person = (new User)->getMorphClass();
            $subjects = DB::table('activity_log_subjects')->whereIn('activity_log_id', $found->pluck('id'))->get()->groupBy('activity_log_id');
            foreach ($found as $entry) {
                rescue(function () use ($entry, $subjects, $server, $person): void {
                    $mine = $subjects->get($entry->id) ?? collect();
                    $about = $mine->firstWhere('subject_type', $person)?->subject_id ?? ($entry->actor_type === $person ? $entry->actor_id : null);
                    $properties = (array) json_decode((string) $entry->properties, true);
                    $detail = $properties['name'] ?? $properties['file'] ?? null;
                    Tell::that(self::ACTIVITY[$entry->event], Server::query()->find($mine->firstWhere('subject_type', $server)?->subject_id), [
                        'user' => User::query()->whereKey($about)->value('username'),
                        'detail' => is_string($detail) ? $detail : null,
                    ]);
                });
            }
            if ($found->count() === 500) {
                $newest = (int) $found->last()->id;
            }
        }
        $this->write('activity', ['count' => $newest]);
    }

    /** @param list<Rule> $rules */
    private function nodes(array $rules): void
    {
        if (! array_any($rules, fn (Rule $rule): bool => array_intersect($rule->events, ['node_offline', 'node_online']) !== [])) {
            return;
        }
        foreach (Node::query()->orderBy('id')->limit(100)->get() as $node) {
            try {
                Daemon::node($node)->systemInformation();
                $up = true;
            } catch (Throwable) {
                $up = false;
            }
            $seen = $this->seen("n$node->id");
            if ($up) {
                if ($seen->state === 'off') {
                    Tell::that('node_online', null, ['node' => $node->name, 'node_id' => $node->id]);
                }
                $this->keep("n$node->id", 'on', 0);
            } elseif ($seen->state === 'off') {
                continue;
            } elseif ($seen->count + 1 >= Watch::CHECKS_OFF) {
                Tell::that('node_offline', null, ['node' => $node->name, 'node_id' => $node->id]);
                $this->keep("n$node->id", 'off', 0);
            } else {
                $this->keep("n$node->id", $seen->state, $seen->count + 1);
            }
        }
    }

    /**
     * Only servers that a rule is about are asked, the longest unasked first.
     *
     * @param  list<Rule>  $rules
     */
    private function servers(array $rules): void
    {
        $wanting = array_values(array_filter($rules, fn (Rule $rule): bool => array_intersect($rule->events, Events::WATCHED) !== [] && ($rule->server_id === null || $rule->own_id !== null || Bot::ownersMay())));
        // Also for people who asked for private messages about their servers.
        if ($wanting === [] && ! Prefs::query()->whereNotNull('chosen_at')->exists()) {
            return;
        }
        $after = (int) ($this->known()->get('cursor')?->count ?? 0);
        $until = microtime(true) + self::SECONDS;
        $silent = [];
        $asked = 0;
        $last = 0;
        $all = Server::query()->with(['node', 'egg', 'allocation', 'transfer'])->where('id', '>', $after)->orderBy('id')->limit(2000)->get();
        foreach ($all as $server) {
            if ($asked >= self::MOST_SERVERS || microtime(true) > $until) {
                break;
            }
            $last = $server->id;
            if (! array_any($wanting, fn (Rule $rule): bool => $rule->covers($server->id, $server->egg_id, $server->node_id))) {
                continue;
            }
            $asked++;
            try {
                $this->server($server, Reading::of($server, true, $silent));
            } catch (Throwable $trouble) {
                report($trouble);
            }
        }
        // From the start again once all were seen.
        $done = $all->count() < 2000 && ($all->isEmpty() || $last === $all->last()->id);
        $this->write('cursor', ['count' => $done ? 0 : $last]);
    }

    private function server(Server $server, Reading $now): void
    {
        if ($now->state === 'busy' || $now->state === 'silent') {
            return;
        }
        $name = "s$server->id";
        $seen = $this->seen($name);
        $state = $seen->state;
        $count = 0;
        $disk = (bool) $seen->disk;
        $memory = (bool) $seen->memory;
        if ($now->state === 'running') {
            if ($state === 'off') {
                Tell::that('started', $server);
            }
            $state = 'on';
        } elseif ($now->state === 'offline') {
            if ($state === 'on') {
                if (Watch::wantedOff($server, now()->subMinutes(2))) {
                    Tell::that('stopped', $server);
                    $state = 'off';
                } elseif ($seen->count + 1 >= Watch::CHECKS_OFF) {
                    Tell::that('crashed', $server);
                    $state = 'off';
                } else {
                    $count = $seen->count + 1;
                }
            } else {
                $state = 'off';
            }
        }
        $full = $now->full($server);
        if ($full !== null) {
            if ($full >= Watch::DISK_FULL && ! $disk) {
                Tell::that('disk_full', $server, ['detail' => "$full %"]);
                $disk = true;
            } elseif ($full < Watch::DISK_FINE) {
                $disk = false;
            }
        }
        if ($server->memory > 0 && $now->state === 'running') {
            $used = (int) floor($now->memory / ($server->memory * 1048576) * 100);
            if ($used >= 95 && ! $memory) {
                Tell::that('memory_full', $server, ['detail' => "$used %"]);
                $memory = true;
            } elseif ($used < 85) {
                $memory = false;
            }
        }
        $this->write($name, ['state' => $state, 'count' => $count, 'disk' => $disk, 'memory' => $memory]);
    }

    /** @return \Illuminate\Support\Collection<string, \stdClass> */
    private function known(): \Illuminate\Support\Collection
    {
        return $this->known ??= DB::table('zrzurbot_seen')->get()->keyBy('name');
    }

    /** Written only when something is different. @param array<string, mixed> $values */
    private function write(string $name, array $values): void
    {
        $before = $this->known()->get($name);
        if ($before !== null && array_all($values, static fn (mixed $value, string $key): bool => $before->$key == $value)) {
            return;
        }
        DB::table('zrzurbot_seen')->upsert([['name' => $name] + $values], ['name'], array_keys($values));
    }

    private function seen(string $name): object
    {
        return $this->known()->get($name) ?? (object) ['state' => '', 'count' => 0, 'disk' => false, 'memory' => false];
    }

    private function keep(string $name, string $state, int $count): void
    {
        $this->write($name, compact('state', 'count'));
    }
}
