<?php

declare(strict_types=1);

namespace ZrzurBot;

use Pterodactyl\Services\Extensions\ExtensionRepository;

/** Everything the bot can tell about, in groups, and ready-made choices of them. */
final class Events
{
    public const array GROUPS = [
        'servers' => ['created', 'deleted', 'suspended', 'unsuspended', 'installed', 'install_failed', 'reinstalled', 'reinstall_failed', 'transferred', 'transfer_failed'],
        'health' => ['started', 'stopped', 'crashed', 'disk_full', 'memory_full'],
        'backups' => ['backup_done', 'backup_failed', 'backup_deleted'],
        'people' => ['user_created', 'user_deleted', 'admin_login', 'twofa_off', 'subuser_added', 'subuser_removed'],
        'nodes' => ['node_offline', 'node_online'],
        'panel' => ['ext_installed', 'ext_removed', 'schedule_failed'],
        'extensions' => ['scanner_stopped', 'support_asked', 'alerts_paused'],
    ];

    /** Only there while this extension is on. */
    private const array NEEDS = ['scanner_stopped' => 'scanner', 'support_asked' => 'support', 'alerts_paused' => 'alerts'];

    /** What the owner of one server may ask for, about that server. */
    public const array OWNER = [
        'suspended', 'unsuspended', 'installed', 'install_failed', 'reinstalled', 'reinstall_failed', 'transferred', 'transfer_failed',
        'started', 'stopped', 'crashed', 'disk_full', 'memory_full', 'backup_done', 'backup_failed', 'backup_deleted',
        'subuser_added', 'subuser_removed', 'schedule_failed', 'scanner_stopped', 'support_asked',
    ];

    public const array SETS = [
        'new_servers' => ['created', 'installed', 'install_failed', 'reinstalled', 'reinstall_failed', 'deleted'],
        'trouble' => ['crashed', 'install_failed', 'reinstall_failed', 'transfer_failed', 'backup_failed', 'disk_full', 'memory_full', 'schedule_failed', 'node_offline', 'node_online'],
        'team' => ['user_created', 'user_deleted', 'admin_login', 'twofa_off', 'subuser_added', 'subuser_removed', 'suspended', 'ext_installed', 'ext_removed', 'node_offline', 'node_online'],
    ];

    /** Looked at by asking the servers or the nodes once a minute. */
    public const array WATCHED = ['started', 'stopped', 'crashed', 'disk_full', 'memory_full'];

    /** @return array<string, list<string>> the groups with what there can be on this panel */
    public static function groups(bool $owner = false): array
    {
        $enabled = app(ExtensionRepository::class)->enabled();
        $groups = [];
        foreach (self::GROUPS as $group => $events) {
            $events = array_values(array_filter($events, static fn (string $event): bool => (! isset(self::NEEDS[$event]) || $enabled->has(self::NEEDS[$event]))
                && (! $owner || in_array($event, self::OWNER, true))));
            if ($events !== []) {
                $groups[$group] = $events;
            }
        }

        // What other extensions declare for the administrator, under "from extensions".
        if (! $owner) {
            foreach (Kinds::all() as $id => $kind) {
                if ($kind['event']) {
                    $groups['extensions'][] = $id;
                }
            }
        }

        return $groups;
    }

    /** @return array<string, string> the names of the events that other extensions declare */
    public static function names(string $language): array
    {
        $names = [];
        foreach (Kinds::all() as $id => $kind) {
            if ($kind['event']) {
                $names[$id] = Kinds::name($id, $language);
            }
        }

        return $names;
    }

    /** @return list<string> */
    public static function all(bool $owner = false): array
    {
        return array_merge(...array_values(self::groups($owner)));
    }
}
