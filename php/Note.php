<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * A message the administrator wrote for a channel, with buttons of its own.
 *
 * @property int $id
 * @property int|null $own_id the further bot it goes through; null: the first
 * @property string $channel_id empty for the answer of a command
 * @property string|null $command the command it answers, instead of standing in a channel
 * @property string $about what the list of commands says about it
 * @property bool $public whether everybody in the channel sees the answer
 * @property list<string>|null $channels where the command works; empty: everywhere
 * @property string|null $message_id null: not in the channel now
 * @property string $title
 * @property string|null $text
 * @property string $colour
 * @property string|null $image
 * @property list<array{kind: string, label: string, style: string, value: string}> $buttons
 * @property list<string> $roles who may press; empty: everybody
 * @property string|null $problem gone, forbidden or other
 * @property \Illuminate\Support\Carbon|null $retry_at
 */
final class Note extends Model
{
    /** For each bot. */
    public const int MOST = 50;

    /** Two rows of five. */
    public const int BUTTONS = 10;

    /** Commands of the administrator's own. */
    public const int COMMANDS = 25;

    /** What a button does, with the command whose switch and limits hold for it; null: it needs none. */
    public const array KINDS = ['servers' => 'servers', 'server' => 'server', 'link' => 'link', 'status' => 'status', 'tickets' => 'tickets', 'help' => 'help', 'shop' => 'shop', 'wallet' => 'wallet', 'orders' => 'orders', 'product' => 'shop', 'role' => null, 'text' => null, 'url' => null];

    public const array STYLES = ['Primary', 'Secondary', 'Success', 'Danger'];

    /** Words of the chat for a button without a label. */
    private const array WORDS = ['servers' => 'menu_servers', 'server' => 'manage', 'link' => 'link_now', 'status' => 'note_status', 'tickets' => 'menu_tickets', 'help' => 'note_help', 'shop' => 'shop_shop', 'wallet' => 'shop_wallet', 'orders' => 'shop_orders', 'product' => 'shop_order', 'role' => 'note_role', 'text' => 'note_more', 'url' => 'note_open'];

    protected $table = 'zrzurbot_notes';

    protected $guarded = [];

    protected $casts = ['own_id' => 'integer', 'buttons' => 'array', 'roles' => 'array', 'channels' => 'array', 'public' => 'boolean', 'retry_at' => 'datetime'];

    /** Those of the bot that is meant now. @return Builder<self> */
    public static function mine(): Builder
    {
        return self::query()->where('own_id', Bot::$own?->id);
    }

    /** Those that stand in a channel. @return Builder<self> */
    public static function placed(): Builder
    {
        return self::mine()->whereNull('command');
    }

    /** Those that answer a command. @return Builder<self> */
    public static function commands(): Builder
    {
        return self::mine()->whereNotNull('command');
    }

    /** @return array<string, mixed> the same as a command of the bot has */
    public function rule(): array
    {
        return Access::rule(['roles' => $this->roles, 'channels' => $this->channels ?? []]);
    }

    /** What a button is called when the administrator gave it no name. */
    public static function word(string $kind, string $language): string
    {
        return Text::cut(Bot::say(self::WORDS[$kind], $language), 80);
    }

    /** @return array<string, mixed> */
    public function message(): array
    {
        $embed = array_filter(['title' => $this->title, 'description' => (string) $this->text, 'image_url' => (string) $this->image], static fn (string $part): bool => $part !== '');
        $buttons = [];
        $shop = Shopping::there();
        foreach ($this->buttons as $at => $one) {
            // Without Shop its buttons would lead nowhere. They come back with it.
            if (! $shop && Shopping::sells($one['kind'])) {
                continue;
            }
            $label = $one['label'] !== '' ? $one['label'] : self::word($one['kind'], Bot::ownLanguage());
            $buttons[] = ['type' => 'Button', 'label' => $label] + ($one['kind'] === 'url' ? ['style' => 'Link', 'url' => $one['value']] : ['style' => $one['style'], 'custom_id' => "f:$this->id:$at"]);
        }

        return ['embeds' => $embed === [] ? [] : [$embed + ['colour' => $this->colour ?: (Bot::cardColour() ?: Cards::COLOUR)]], 'components' => Cards::rows(...array_chunk($buttons, 5))];
    }

    /** Puts it into the channel, or brings what stands there up to date. A message somebody deleted stays deleted until it is asked for. */
    public function show(): void
    {
        try {
            if ($this->message_id === null) {
                $this->message_id = Api::bot()->send($this->channel_id, $this->message());
            } else {
                Api::bot()->edit($this->channel_id, $this->message_id, $this->message());
            }
            $this->fill(['problem' => null, 'retry_at' => null])->save();
        } catch (ApiProblem $problem) {
            // Too fast is over in a moment, a no is not.
            $this->fill(['retry_at' => now()->addSeconds($problem->status === 429 ? max(5, (int) ceil($problem->wait / 1000)) : 600), 'problem' => match ($problem->status) {
                404 => 'gone', 403 => 'forbidden', default => 'other',
            }])->save();
        } catch (RuntimeException) {
            $this->fill(['problem' => 'other', 'retry_at' => now()->addMinutes(10)])->save();
        }
    }

    public function take(float $until = 0.0): void
    {
        $this->message_id === null || Api::bot()->gone($this->channel_id, $this->message_id, $until);
    }

    /** Written anew where they stand, when the look of the bot has changed. */
    public static function again(): void
    {
        $until = microtime(true) + 10;
        foreach (self::placed()->whereNotNull('message_id')->whereNull('problem')->orderBy('id')->get() as $note) {
            // The rest follows with the next look around, see catchUp().
            microtime(true) < $until ? $note->show() : $note->update(['problem' => 'other', 'retry_at' => now()]);
        }
    }

    /** What could not be written yet, or left the channel while the bot was switched off. */
    public static function catchUp(): void
    {
        foreach (self::waiting(self::placed())->orderBy('id')->limit(10)->get() as $note) {
            $note->show();
        }
    }

    /** Is there one, of any bot that runs, for catchUp() to write now? */
    public static function due(): bool
    {
        return self::waiting(self::query()->whereNull('command'))
            ->where(static fn ($any) => $any->whereNull('own_id')->orWhereIn('own_id', Own::query()->where('enabled', true)->select('id')))->exists();
    }

    /** @param Builder<self> $notes @return Builder<self> */
    private static function waiting(Builder $notes): Builder
    {
        return $notes->where(static fn ($any) => $any->whereNull('message_id')->orWhere('problem', 'other'))
            ->where(static fn ($any) => $any->whereNull('problem')->orWhere(static fn ($again) => $again->where('problem', '!=', 'gone')->where('retry_at', '<=', now())));
    }
}
