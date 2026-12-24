<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\User;

/**
 * @property int $id
 * @property int $user_id
 * @property string $zrzur_id
 * @property string $name
 * @property \Illuminate\Support\Carbon|null $used_at
 * @property-read User|null $user
 */
final class Link extends Model
{
    protected $table = 'zrzurbot_links';

    protected $guarded = [];

    protected $casts = ['user_id' => 'integer', 'used_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
