<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Server;

/**
 * @property int $id
 * @property int $server_id
 * @property int|null $own_id the server's own bot it goes through; null: the bot of the panel
 * @property string $channel_id
 * @property bool $card
 * @property bool $address
 * @property int|null $every minutes between new numbers on a card
 * @property list<string> $alerts
 * @property string|null $message_id
 * @property string|null $state
 * @property string|null $shown
 * @property \Illuminate\Support\Carbon|null $shown_at
 * @property int $off_count
 * @property \Illuminate\Support\Carbon|null $off_since
 * @property bool $told_down
 * @property bool $told_disk
 * @property \Illuminate\Support\Carbon|null $backups_after
 * @property string|null $problem
 * @property \Illuminate\Support\Carbon|null $retry_at
 * @property-read Server|null $server
 */
final class Post extends Model
{
    public const array ALERTS = ['down', 'backup', 'disk'];

    protected $table = 'zrzurbot_posts';

    protected $guarded = [];

    protected $casts = [
        'server_id' => 'integer', 'own_id' => 'integer', 'card' => 'boolean', 'address' => 'boolean', 'every' => 'integer', 'alerts' => 'array', 'shown_at' => 'datetime', 'off_count' => 'integer',
        'off_since' => 'datetime', 'told_down' => 'boolean', 'told_disk' => 'boolean', 'backups_after' => 'datetime', 'retry_at' => 'datetime',
    ];

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
