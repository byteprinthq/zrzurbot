<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Http\Server\ServerStateConflictException;
use Pterodactyl\Models\Server;

/** How a server is right now. */
final readonly class Reading
{
    /** @param string $state running, starting, stopping, offline, busy (suspended, installing, moving …) or silent (the node does not answer) */
    public function __construct(public string $state, public float $cpu = 0, public int $memory = 0, public int $disk = 0, public int $uptime = 0) {}

    /** @param array<int, true> $silent nodes that did not answer a moment ago: they are not asked for every server */
    public static function of(Server $server, bool $fresh = false, array &$silent = []): self
    {
        try {
            $server->validateCurrentState();
        } catch (ServerStateConflictException) {
            return new self('busy');
        }
        if (isset($silent[$server->node_id])) {
            return new self('silent');
        }
        if ($fresh) {
            // The panel keeps the last answer for 20 seconds, which is too long right after a button.
            Cache::forget("resources:$server->uuid");
        }
        try {
            $now = app(ReadsServerState::class)->read($server);
        } catch (DaemonConnectionException) {
            $silent[$server->node_id] = true;

            return new self('silent');
        }
        $state = in_array($now->state, ['running', 'starting', 'stopping'], true) ? $now->state : 'offline';

        return new self($state, (float) $now->cpuAbsolute, $now->memoryBytes, $now->diskBytes, $now->uptime);
    }

    /** How full the disk is in percent; null when the server has no limit. */
    public function full(Server $server): ?int
    {
        return $server->disk > 0 ? (int) floor($this->disk / ($server->disk * 1024 * 1024) * 100) : null;
    }
}
