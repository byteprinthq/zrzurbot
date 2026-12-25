<?php

declare(strict_types=1);

namespace ZrzurBot;

use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Throwable;

/** The whole panel in one card, for administrators: nodes, servers, memory and what is wrong right now. */
final class Health
{
    private const int NODES = 20;

    /** Seconds one node may take, and all of them together. */
    private const int EACH = 4;

    private const float ALL = 12;

    private const int WRONG = 12;

    /** @return array<string, mixed> */
    public static function card(Cards $cards): array
    {
        $until = microtime(true) + self::ALL;
        $nodes = Node::query()->withCount('servers')->orderBy('id')->limit(self::NODES)->get();
        $running = $memory = 0;
        $lines = $wrong = [];
        foreach ($nodes as $node) {
            $name = '**'.Text::name($node->name, 60).'**';
            if ($node->maintenance_mode) {
                $wrong[] = $cards->say('status_maintenance', ['node' => $name]);
            }
            $there = microtime(true) < $until ? self::ask($node) : null;
            if ($there === null) {
                $lines[] = "$name  ".$cards->say('state_silent');
                $wrong[] = $cards->say('status_silent', ['node' => $name, 'count' => $node->servers_count]);

                continue;
            }
            [$on, $used] = $there;
            $running += $on;
            $memory += $used;
            $lines[] = "$name  ".$cards->say('status_node', ['on' => $on, 'all' => $node->servers_count, 'memory' => Cards::size($used), 'of' => Cards::size($node->memory * 1048576)]);
            if ($node->memory > 0 && $used > $node->memory * 1048576 * 0.95) {
                $wrong[] = $cards->say('status_memory', ['node' => $name]);
            }
        }
        $more = Node::query()->count() - $nodes->count();
        if ($more > 0) {
            $lines[] = $cards->say('status_more', ['count' => $more]);
        }
        foreach (Server::query()->whereIn('status', [Server::STATUS_INSTALL_FAILED, Server::STATUS_REINSTALL_FAILED])->orderBy('name')->limit(5)->pluck('name') as $name) {
            $wrong[] = $cards->say('status_install', ['name' => Text::name($name)]);
        }
        $failed = Backup::query()->where('is_successful', false)->where('completed_at', '>', now()->subDay())->count();
        if ($failed > 0) {
            $wrong[] = $cards->say('status_backups', ['count' => $failed]);
        }
        $lost = Entry::query()->where('kind', '!=', 'command')->where('state', 'failed')->where('created_at', '>', now()->subDay())->count();
        if ($lost > 0) {
            $wrong[] = $cards->say('status_messages', ['count' => $lost]);
        }
        $total = Server::query()->count();
        $suspended = Server::query()->where('status', Server::STATUS_SUSPENDED)->count();
        $page = Cards::page($cards->say('status_title', ['name' => Text::title((string) config('app.name'))]), $lines === [] ? $cards->say('status_no_nodes') : Text::cut(implode("\n", $lines), 2500));
        // Calm when all is well, the colour of a warning when not.
        $page['colour'] = Cards::mood($wrong === []);
        $page['fields'] = [
            $cards->field('status_running', "$running / $total"), $cards->field('memory', Cards::size($memory)), $cards->field('status_suspended', (string) $suspended),
            ['inline' => false] + $cards->field('status_wrong', $wrong === [] ? $cards->say('status_fine') : Text::cut(implode("\n", array_slice($wrong, 0, self::WRONG)), 1000)),
        ];

        return Cards::message('', Cards::rows([$cards->button('q', 'refresh'), $cards->go(Bot::link('/admin'), 'open_panel')]), [$page]);
    }

    /** @return array{0: int, 1: int}|null how many servers run there and the memory they take; null when the node does not answer */
    private static function ask(Node $node): ?array
    {
        try {
            $all = DaemonConnection::forNode($node)->request('GET', '/api/servers', ['timeout' => self::EACH])->json();
        } catch (Throwable) {
            return null;
        }
        $on = $memory = 0;
        foreach (is_array($all) ? $all : [] as $one) {
            $now = is_array($one['utilization'] ?? null) ? $one['utilization'] : [];
            if (in_array($one['state'] ?? null, ['running', 'starting', 'stopping'], true)) {
                $on++;
                $memory += (int) ($now['memory_bytes'] ?? 0);
            }
        }

        return [$on, $memory];
    }
}
