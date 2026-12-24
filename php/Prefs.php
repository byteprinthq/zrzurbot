<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Database\Eloquent\Model;

/**
 * What a person decided about the bot.
 *
 * @property int $user_id
 * @property \Illuminate\Support\Carbon|null $left_at they disconnected the bot: nothing through any connection until they connect it again
 * @property \Illuminate\Support\Carbon|null $chosen_at before this, nothing is sent and e-mail stays as it was
 * @property array<string, array{zrzur?: bool, mail?: bool}>|null $choices by "extension.kind"
 */
final class Prefs extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'zrzurbot_people';

    protected $primaryKey = 'user_id';

    protected $guarded = [];

    protected $casts = ['user_id' => 'integer', 'left_at' => 'datetime', 'chosen_at' => 'datetime', 'choices' => 'array'];

    public static function for(int $user): self
    {
        return self::query()->find($user) ?? new self(['user_id' => $user]);
    }

    /**
     * @param  array{on: bool, mail: bool}  $first  how the kind starts
     * @return array{0: bool, 1: bool} through Zrzur, by e-mail
     */
    public function choice(string $kind, array $first): array
    {
        $one = $this->choices[$kind] ?? [];

        return [(bool) ($one['zrzur'] ?? $first['on']), (bool) ($one['mail'] ?? $first['mail'])];
    }
}
