<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule as Must;
use Pterodactyl\Models\Server;
use RuntimeException;

/** The administrator's own messages with buttons. */
final class NoteController
{
    public function index(Request $request): JsonResponse
    {
        $all = Note::mine()->orderBy('id')->get();
        [$commands, $notes] = $all->partition(static fn (Note $note): bool => $note->command !== null);
        $games = Server::query()->whereIn('uuidShort', $all->flatMap(static fn (Note $note): array => array_column(array_filter($note->buttons, static fn (array $one): bool => $one['kind'] === 'server'), 'value'))->unique())->pluck('name', 'uuidShort');

        $one = static fn (Note $note): array => ['id' => $note->id, 'channel' => $note->channel_id, 'title' => $note->title, 'text' => (string) $note->text, 'colour' => $note->colour, 'image' => (string) $note->image,
                'buttons' => array_map(static fn (array $one): array => $one + ['name' => $one['kind'] === 'server' ? $games[$one['value']] ?? null : null], $note->buttons), 'roles' => $note->roles, 'shown' => $note->message_id !== null, 'problem' => $note->problem,
            'command' => $note->command ?? '', 'about' => $note->about, 'public' => $note->public, 'channels' => $note->channels ?? []];

        return new JsonResponse([
            'most' => Note::MOST, 'buttons' => Note::BUTTONS, 'colour' => Bot::cardColour() ?: Cards::COLOUR, 'name' => Bot::shownName() ?: Bot::text('bot_name'), 'avatar' => Bot::text('avatar') ?: null,
            // Only what there is something behind; with the word each has when it is given none.
            'kinds' => array_combine($kinds = self::kinds(), array_map(static fn (string $kind): string => Note::word($kind, Bot::ownLanguage()), $kinds)),
            'products' => Shopping::there() ? array_map(static fn (array $one): array => ['id' => (string) $one['id'], 'name' => (string) $one['name']], Shopping::products($request->user())) : [],
            'most_commands' => Note::COMMANDS, 'notes' => $notes->map($one)->values(), 'commands' => $commands->map($one)->values(),
        ]);
    }

    /** @return list<string> */
    private static function kinds(): array
    {
        return array_values(array_filter(array_keys(Note::KINDS), static fn (string $kind): bool => match ($kind) {
            'tickets' => Tickets::there(), 'shop', 'wallet', 'orders', 'product' => Shopping::there(), default => true,
        }));
    }

    public function store(Request $request): JsonResponse
    {
        $given = $this->given($request, []);
        $command = $given['command'] !== null;
        if (($command ? Note::commands() : Note::placed())->count() >= ($command ? Note::COMMANDS : Note::MOST)) {
            throw Problem::of(422, $command ? 'commands_full' : 'notes_full');
        }
        $note = Note::query()->create($given + ['own_id' => Bot::$own?->id]);
        $command ? (new AdminController)->renew() : $note->show();

        return $this->index($request);
    }

    public function update(Request $request, int $note): JsonResponse
    {
        $found = $this->find($note);
        $given = $this->given($request, $found->roles, $found);
        if ($found->command !== null) {
            $found->update($given);
            (new AdminController)->renew();

            return $this->index($request);
        }
        if ($given['channel_id'] !== $found->channel_id) {
            $found->take();
            $found->message_id = null;
        }
        $found->fill($given)->save();
        // One that somebody deleted from the channel comes back with "Post again" only.
        $found->problem === 'gone' || $found->show();

        return $this->index($request);
    }

    public function again(Request $request, int $note): JsonResponse
    {
        $found = $this->find($note);
        if ($found->command === null && $found->problem !== null) {
            $found->fill($found->problem === 'gone' ? ['message_id' => null] : [])->show();
        }

        return $this->index($request);
    }

    public function destroy(Request $request, int $note): JsonResponse
    {
        $found = $this->find($note);
        $found->take();
        $found->delete();
        $found->command === null || (new AdminController)->renew();

        return $this->index($request);
    }

    private function find(int $note): Note
    {
        Bot::ready() || throw Problem::of(409, 'token_first');

        return Note::mine()->find($note) ?? throw Problem::of(404, 'gone');
    }

    /**
     * @param  list<string>  $known  roles that were chosen before; one that is gone since does not keep the rest from being saved
     * @return array<string, mixed>
     */
    private function given(Request $request, array $known, ?Note $found = null): array
    {
        Bot::ready() || throw Problem::of(409, 'token_first');
        $id = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D';
        // A command stays a command, and a message in a channel a message.
        $asked = ltrim(trim((string) ($request->validate(['command' => ['nullable', 'string', 'max:33']])['command'] ?? '')), '/');
        $own = $found === null ? $asked !== '' : $found->command !== null;
        $request->validate([
            'about' => ['nullable', 'string', 'max:100'], 'public' => ['sometimes', 'boolean'], 'channels' => ['sometimes', 'array', 'max:50'], 'channels.*' => ['string', $id],
            'channel' => [$own ? 'nullable' : 'required', 'string', $id], 'title' => ['nullable', 'string', 'max:200'], 'text' => ['nullable', 'string', 'max:4000'],
            'colour' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/D'], 'image' => ['nullable', 'string', 'max:2000'],
            'roles' => ['present', 'array', 'max:25'], 'roles.*' => ['string', $id],
            'buttons' => ['present', 'array', 'list', 'max:'.Note::BUTTONS], 'buttons.*' => ['array'], 'buttons.*.kind' => ['required', 'string', Must::in(self::kinds())],
            'buttons.*.label' => ['nullable', 'string', 'max:80'], 'buttons.*.style' => ['required', 'string', Must::in(Note::STYLES)], 'buttons.*.value' => ['nullable', 'string', 'max:1800'],
        ]);
        $image = trim($request->string('image')->toString());
        if ($image !== '' && ! self::web($image)) {
            throw Problem::of(422, 'note_image');
        }
        $channel = $own ? '' : $request->string('channel')->toString();
        if ($own) {
            Access::isName($asked) || throw Problem::of(422, 'command_name');
            $taken = Note::commands()->where('command', $asked)->when($found !== null, static fn ($some) => $some->whereKeyNot($found->id))->exists();
            ($taken || in_array($asked, [...Bot::COMMANDS, 'unlink', ...Access::names()], true)) && throw Problem::of(422, 'command_twice');
        }
        $buttons = [];
        foreach ($request->array('buttons') as $one) {
            $kind = $one['kind'];
            $value = trim((string) ($one['value'] ?? ''));
            match ($kind) {
                'server' => Server::query()->where('uuidShort', $value)->exists() || throw Problem::of(422, 'game_server'),
                'url' => (self::web($value) && mb_strlen($value) <= 500) || throw Problem::of(422, 'note_url'),
                'product' => in_array($value, array_map(static fn (array $one): string => (string) $one['id'], Shopping::products($request->user())), true) || throw Problem::of(422, 'gone'),
                'text' => trim(Text::quiet($value)) !== '' || throw Problem::of(422, 'note_text'),
                default => true,
            };
            $this->works($kind, $channel);
            $buttons[] = ['kind' => $kind, 'label' => self::line((string) ($one['label'] ?? ''), 80), 'style' => $one['style'], 'value' => in_array($kind, ['server', 'url', 'role', 'product'], true) ? $value : ($kind === 'text' ? Text::quiet($value) : '')];
        }
        $given = ['channel_id' => $channel, 'title' => self::line($request->string('title')->toString(), 200), 'text' => trim(Text::quiet($request->string('text')->toString())), 'image' => $image, 'colour' => $request->string('colour')->toString(),
            'buttons' => $buttons, 'roles' => array_values(array_unique($request->array('roles'))),
            'command' => $own ? $asked : null, 'about' => self::line($request->string('about')->toString(), 100), 'public' => $own && $request->boolean('public'), 'channels' => $own ? array_values(array_unique($request->array('channels'))) : null];
        if ($given['title'] === '' && $given['text'] === '' && $image === '') {
            throw Problem::of(422, 'note_empty');
        }
        try {
            $there = AdminController::there();
        } catch (RuntimeException $problem) {
            throw Problem::from($problem);
        }
        $own || in_array($channel, array_column($there['channels'], 'id'), true) || throw Problem::of(422, 'channel_there');
        $givable = array_column(array_filter($there['roles'], static fn (array $one): bool => $one['givable']), 'id');
        foreach ($buttons as $one) {
            $one['kind'] !== 'role' || in_array($one['value'], $givable, true) || throw Problem::of(422, 'role_power');
        }
        array_diff($given['roles'], array_column($there['roles'], 'id'), $known) === [] || throw Problem::of(422, 'role_there');

        return $given;
    }

    /** One line, or nothing. */
    private static function line(string $text, int $most): string
    {
        return trim(Text::quiet($text)) === '' ? '' : Text::label($text, $most);
    }

    /** A button nobody could use is a dead end: its command must be on, and its limits must take in this channel. */
    private function works(string $kind, string $channel): void
    {
        $command = Note::KINDS[$kind];
        if ($command === null) {
            return;
        }
        $rule = Bot::commandRule($command);
        $rule['on'] || throw Problem::of(422, 'note_off');
        foreach ([$rule['channels'], Bot::many('channels')] as $only) {
            $channel === '' || $only === [] || in_array($channel, $only, true) || throw Problem::of(422, 'note_channel');
        }
    }

    private static function web(string $address): bool
    {
        return preg_match('~^https?://[^\s/][^\s]*$~iD', $address) === 1 && filter_var($address, FILTER_VALIDATE_URL) !== false;
    }
}
