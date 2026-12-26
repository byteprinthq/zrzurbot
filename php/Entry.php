<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of the queue and log.
 *
 * @property int $id
 * @property string $kind message (to a rule), person or command
 * @property int|null $rule_id
 * @property int|null $server_id
 * @property int|null $user_id
 * @property int|null $own_id which bot was asked; null: the first
 * @property string $event
 * @property array<string, mixed>|null $data
 * @property string|null $who
 * @property string $state waiting, sent or failed
 * @property string|null $reason
 * @property int $tries
 * @property \Illuminate\Support\Carbon|null $due_at
 * @property \Illuminate\Support\Carbon|null $done_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
final class Entry extends Model
{
    public const null UPDATED_AT = null;

    public const int KEEP_DAYS = 14;

    public const int MOST = 5000;

    protected $table = 'zrzurbot_log';

    protected $guarded = [];

    protected $casts = ['rule_id' => 'integer', 'server_id' => 'integer', 'user_id' => 'integer', 'data' => 'array', 'tries' => 'integer', 'due_at' => 'datetime', 'done_at' => 'datetime', 'created_at' => 'datetime'];

    /** What was done with a command of the chat. */
    public static function command(string $command, string $who, ?int $server, ?string $reason = null): void
    {
        rescue(static fn () => self::query()->create([
            'kind' => 'command', 'own_id' => Bot::$own?->id, 'event' => mb_substr($command, 0, 40), 'who' => Text::label($who, 80), 'server_id' => $server,
            'state' => $reason === null ? 'sent' : 'failed', 'reason' => $reason === null ? null : mb_substr($reason, 0, 40), 'done_at' => now(),
        ]));
    }

    public static function tidy(): void
    {
        self::query()->where('state', '!=', 'waiting')->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        $last = self::query()->where('state', '!=', 'waiting')->orderByDesc('id')->skip(self::MOST)->value('id');
        if ($last !== null) {
            self::query()->where('state', '!=', 'waiting')->where('id', '<=', $last)->delete();
        }
    }
}
