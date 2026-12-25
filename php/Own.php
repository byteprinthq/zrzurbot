<?php

declare(strict_types=1);

namespace ZrzurBot;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * The bot of one server, made by its own people in the developer portal of Zrzur. It knows this one server and nothing else.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property string $api the Zrzur the token was given for; it never goes to another one
 * @property string $app
 * @property string $token encrypted
 * @property string $token_hash
 * @property string $bot_id
 * @property string $name
 * @property string $avatar
 * @property string|null $chat_id the chat server it works in
 * @property string $chat_name
 * @property string $language
 * @property list<string>|null $channels
 * @property list<string>|null $roles
 * @property array<string, array{on?: bool, roles?: list<string>, channels?: list<string>}>|null $commands
 * @property string $mark
 * @property string|null $problem token (refused by Zrzur) or silent
 * @property-read Server|null $server
 */
final class Own extends Model
{
    /** How many there may be when the administrator says nothing, and the highest number he can choose. See the README for what one costs. */
    public const int MOST = 50;

    public const int LIMIT = 200;

    /** What it has of the commands: the list of servers makes no sense for one. */
    public const array COMMANDS = ['link', 'server', 'console', 'players', 'backup', 'schedule'];

    protected $table = 'zrzurbot_bots';

    protected $guarded = [];

    protected $hidden = ['token', 'token_hash'];

    protected $casts = ['server_id' => 'integer', 'user_id' => 'integer', 'channels' => 'array', 'roles' => 'array', 'commands' => 'array'];

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public static function allowed(): bool
    {
        return Bot::settings()->get('own_bots') !== false;
    }

    public static function most(): int
    {
        $most = Bot::settings()->get('own_most');

        return is_int($most) ? max(1, min(self::LIMIT, $most)) : self::MOST;
    }

    /** Whether this server may have one: the administrator's switch, and what Plans says. */
    public static function open(Server $server): bool
    {
        return self::allowed() && Allowed::open($server) && Allowed::limit($server, 'own_bot', true) === true;
    }

    public static function of(Server $server): ?self
    {
        return self::query()->where('server_id', $server->id)->first()?->setRelation('server', $server);
    }

    /** Whether it works now. A suspended server is silent in the chat too. */
    public function runs(): bool
    {
        return $this->server !== null && ! $this->server->isSuspended() && $this->api === Bot::api() && $this->problem !== 'token' && self::open($this->server);
    }

    /** The first ones made, up to the highest number: lowering it stops the newest. @return list<self> */
    public static function running(): array
    {
        if (! self::allowed()) {
            return [];
        }
        $all = self::query()->with('server')->whereHas('server', static fn (Builder $server) => $server->whereNull('status')->orWhere('status', '!=', Server::STATUS_SUSPENDED))
            ->orderBy('id')->limit(self::most())->get();

        $api = Bot::api();

        return array_values($all->filter(static fn (self $one): bool => $one->api === $api && $one->problem !== 'token' && Allowed::open($one->server)
            && Allowed::limit($one->server, 'own_bot', true) === true)->all());
    }

    /** Whether any server has one, as far as a quick look tells. */
    public static function any(): bool
    {
        return self::allowed() && self::query()->exists();
    }

    /** Whether this server's bot can write to its chat server. */
    public static function writes(Server $server): ?self
    {
        $own = self::of($server);

        return $own !== null && $own->chat_id !== null && $own->runs() ? $own : null;
    }

    public function secret(): string
    {
        try {
            return Crypt::decryptString($this->token);
        } catch (Throwable) {
            // Another key of the panel than when it was stored.
            return '';
        }
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash_hmac('sha256', $token, (string) config('app.key'));
    }

    /**
     * Everything in here is said and done by this bot.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function as(?self $own, Closure $work): mixed
    {
        $before = Bot::$own;
        Bot::$own = $own;
        try {
            return $work();
        } finally {
            Bot::$own = $before;
        }
    }

    /** Takes it out of the chat as well as it still can, and forgets it with its messages. */
    public function away(): void
    {
        self::as($this, static function (): void {
            if (Bot::ready() && Bot::$own?->problem === null && Bot::$own?->api === Bot::api()) {
                try {
                    $until = microtime(true) + 10;
                    foreach (Post::query()->where('own_id', Bot::$own->id)->whereNotNull('message_id')->get() as $post) {
                        microtime(true) < $until && AdminController::take($post);
                    }
                    Api::bot()->commands(Bot::text('bot_id'), Bot::text('server_id'), []);
                } catch (\RuntimeException) {
                    // Zrzur does not answer, or the token is no longer good. That keeps nobody from leaving.
                }
            }
        });
        Post::query()->where('own_id', $this->id)->delete();
        $rules = Rule::query()->where('own_id', $this->id)->pluck('id');
        Entry::query()->whereIn('rule_id', $rules)->where('state', 'waiting')->delete();
        Rule::query()->whereIn('id', $rules)->delete();
        $this->delete();
    }
}
