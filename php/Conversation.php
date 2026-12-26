<?php

declare(strict_types=1);

namespace ZrzurBot;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** One command, click, form or half-typed word from the chat, and the answer to it. */
final class Conversation
{
    /** Uses a minute for each person: everything, and what changes a server. */
    private const int MOST = 30;

    private const int MOST_ACTS = 10;

    private const int MOST_WORDS = 120;

    /** What the bot offers to do to a player, as the extension Players calls it. */
    public const array MODERATE = ['kick', 'ban', 'unban', 'allow', 'disallow', 'op', 'deop'];

    /** Asked about once more before it is done. */
    private const array ASKED = ['ban', 'op'];

    /** Seconds in which the same thing about the same server is done once, whoever presses. */
    private const int JUST = 4;

    public Cards $cards;

    /** The server this is about, once it is known: the way back when something does not work. */
    private ?Server $about = null;

    private string $language;

    private readonly string $zrzur;

    /** @param array<mixed> $asked the interaction as it came, with a signature that was right */
    public function __construct(private array $asked)
    {
        $this->language = Bot::fixed() ? Bot::ownLanguage() : Bot::language(is_string($asked['locale'] ?? null) ? $asked['locale'] : null);
        $this->cards = new Cards($this->language);
        $this->zrzur = is_string($asked['user']['_id'] ?? null) ? $asked['user']['_id'] : '';
    }

    /** @return array<string, mixed>|Later */
    public function answer(): array|Later
    {
        $type = $this->asked['type'] ?? null;
        // Everything below knows the commands by their first names.
        $first = array_search($this->asked['command']['name'] ?? null, Access::names(), true);
        if ($first !== false) {
            $this->asked['command']['name'] = $first;
        }
        if ($type === 'Autocomplete') {
            return ['type' => 'AutocompleteResult', 'choices' => $this->choices()];
        }
        // In the private chat there is no server: the person is who pressed, and everything is asked of the panel for them.
        $pressed = (string) ($this->asked['component']['custom_id'] ?? '');
        $private = $this->inPrivate();
        // The bot of one server has no private chat: its server is where it was invited to.
        if (! Bot::isId($this->zrzur) || ($private ? Bot::single() : ($this->asked['server_id'] ?? null) !== Bot::text('server_id'))) {
            throw new Refused('elsewhere');
        }
        if (Bot::$own?->runs() === false) {
            throw new Refused('off');
        }
        if (! RateLimiter::attempt("zrzurbot:use:$this->zrzur", self::MOST, static fn () => true)) {
            throw new Refused('slow');
        }

        try {
            if ($private) {
                // One language in the private chat: the panel account's, as the menu and the notices have it, not the app's.
                if (! Bot::fixed() && ($person = People::linked($this->zrzur)?->user) !== null) {
                    $this->language = Bot::language($person->language);
                    $this->cards = new Cards($this->language);
                }

                return match (true) {
                    $type === 'Start' => $this->start(),
                    str_starts_with($pressed, 'cs:') => $this->agreed(substr($pressed, 3)),
                    str_starts_with($pressed, 'h:') || str_starts_with((string) ($this->asked['modal']['custom_id'] ?? ''), 'ht:') => $this->hand(),
                    str_starts_with($pressed, 'z:') => $this->menu($pressed),
                    $type === 'Component' => $this->click(),
                    $type === 'ModalSubmit' => $this->submitted(),
                    default => throw new Refused('unknown'),
                };
            }
            // Buttons of another extension stand under tickets, and those are the panel's bot's alone.
            $theirs = ! Bot::single() && (str_starts_with($pressed, 'h:support:') || str_starts_with((string) ($this->asked['modal']['custom_id'] ?? ''), 'ht:support:'));
            if ($theirs) {
                $this->here('tickets');
            }
            if ($type === 'Component' && str_starts_with($pressed, 'f:')) {
                $said = $this->noteButton($pressed);
                if ($said instanceof Later) {
                    return $said;
                }
                if ($said !== null) {
                    return $this->private(Cards::message($said));
                }
                $type = $this->asked['type'];
            }
            $answer = $theirs ? $this->hand() : match ($type) {
                'Command' => $this->command(),
                'Component' => $this->click(),
                'ModalSubmit' => $this->submitted(),
                default => throw new Refused('unknown'),
            };
        } catch (Refused $no) {
            $this->noteDown($no->word);
            throw $no;
        }
        $this->noteDown();

        return $answer;
    }

    /**
     * A button under a message the administrator wrote. It either says something, or becomes what a command or another button would have been, with
     * all the same limits: a message gives nobody a right.
     */
    private function noteButton(string $id): string|Later|null
    {
        [, $note, $at] = explode(':', $id) + [1 => '', 2 => ''];
        $found = ctype_digit($note) ? Note::mine()->find((int) $note) : null;
        $button = ctype_digit($at) ? $found?->buttons[(int) $at] ?? null : null;
        if ($found === null || $button === null || ($found->command === null && $found->channel_id !== ($this->asked['channel_id'] ?? null))) {
            throw new Refused('unknown');
        }
        if ($found->command !== null) {
            $this->allowed($found->rule());
        } elseif ($found->roles !== [] && array_intersect($found->roles, (array) ($this->asked['member']['roles'] ?? [])) === []) {
            throw new Refused('not_your_role');
        }
        if ($button['kind'] === 'text') {
            return $button['value'];
        }
        if ($button['kind'] === 'role') {
            return $this->later(function () use ($button): array {
                [$wears, $name] = Roles::turn($this->zrzur, $button['value']);

                return Cards::message($this->cards->say($wears ? 'role_on' : 'role_off', ['name' => $name]));
            });
        }
        $as = match ($button['kind']) {
            'servers' => 'l:1', 'server' => "c:{$button['value']}", 'shop' => 'bs', 'wallet' => 'bw', 'orders' => 'bo', 'product' => "bs:p:{$button['value']}", 'link' => 'li', 'status' => 'q', 'tickets' => 't', 'help' => '', default => throw new Refused('unknown'),
        };
        $this->asked = $as === '' ? ['type' => 'Command', 'command' => ['name' => 'help', 'options' => []], 'component' => null] + $this->asked : ['component' => ['custom_id' => $as, 'values' => []]] + $this->asked;

        return null;
    }

    private function inPrivate(): bool
    {
        return ($this->asked['server_id'] ?? null) === null && in_array($this->asked['type'] ?? null, ['Start', 'Component', 'ModalSubmit'], true);
    }

    /** @return array<string, mixed>|Later the start menu and its screens */
    private function menu(string $id): array|Later
    {
        [, $screen, $first, $second] = explode(':', $id) + [1 => '', 2 => '', 3 => ''];
        $link = $this->who();
        $menu = Menu::for($link->user);
        if ($screen === 'servers') {
            $this->here('servers');

            return $this->servers($link->user, 1, false);
        }
        if ($screen === 'leave') {
            return $this->unlink();
        }
        $chosen = $this->asked['component']['values'][0] ?? '';

        return $this->change(match ($screen) {
            'home' => $menu->home(),
            'notices' => $menu->notices(),
            'tickets' => $menu->tickets(),
            'account' => $menu->account(),
            'prefs' => $menu->prefs((int) $first),
            'kind' => $menu->kind(is_string($chosen) ? $chosen : ''),
            'set' => $menu->set($first, $second),
            default => throw new Refused('unknown'),
        });
    }

    /** Somebody pressed Start in their private chat with the bot, perhaps coming from the panel's button. */
    private function start(): array
    {
        $code = $this->asked['start']['payload'] ?? null;
        $user = is_string($code) ? User::query()->find(Codes::started($code) ?? 0) : null;
        if ($user === null) {
            $known = People::linked($this->zrzur)?->user;

            return $known === null
                ? $this->tell(is_string($code) ? 'start_over' : 'start_hello', ['panel' => Text::name((string) config('app.name'))])
                : $this->private(Menu::for($known)->home());
        }

        if (Who::signsInAsAnother($user, $this->zrzur)) {
            return $this->tell('start_other');
        }

        // A link somebody else sent must not connect the wrong person: it says which account, and waits for a yes.
        return $this->private(Cards::message(
            $this->cards->say('start_ask', ['name' => Text::name($user->username), 'panel' => Text::name((string) config('app.name'))]),
            Cards::rows([$this->cards->button("cs:$code", 'yes', 'Success')]),
        ));
    }

    /**
     * Yes in Zrzur connects nothing yet. Whoever holds the link gets here; only the person signed in to the panel can finish it, seeing
     * which account of Zrzur asks.
     *
     * @return array<string, mixed>
     */
    private function agreed(string $code): array
    {
        $user = User::query()->find(Codes::started($code) ?? 0) ?? throw new Refused('start_over');
        $other = Link::query()->where('zrzur_id', $this->zrzur)->first();
        if ($other !== null && $other->user_id !== $user->id) {
            throw new Refused('start_taken');
        }
        if (Who::signsInAsAnother($user, $this->zrzur)) {
            throw new Refused('start_other');
        }
        $picture = (string) ($this->asked['user']['avatar']['_id'] ?? '');
        $files = $picture === '' ? null : rescue(static fn () => Api::bot()->node()['features']['autumn']['url'] ?? null, null, false);
        Codes::offer($user->id, ['id' => $this->zrzur, 'name' => $this->name(), 'code' => $code,
            'avatar' => is_string($files) ? rtrim($files, '/').'/avatars/'.rawurlencode($picture) : null]);

        return $this->change(Cards::message($this->cards->say('start_confirm', ['panel' => Text::name((string) config('app.name'))])));
    }

    /** A button of another extension, or the text form it asked for: it says what happens, with the rights of who pressed, checked there. */
    private function hand(): array
    {
        $form = ($this->asked['type'] ?? null) === 'ModalSubmit';
        $id = (string) ($form ? $this->asked['modal']['custom_id'] ?? '' : $this->asked['component']['custom_id'] ?? '');
        [, $extension, $action, $data, $then] = explode(':', $id) + [1 => '', 2 => '', 3 => '', 4 => ''];
        $user = $this->who()->user;
        $class = Kinds::handler($extension) ?? throw new Refused('unknown');
        if ($then === '?') {
            return $this->private(Cards::message($this->cards->say('sure'), Cards::rows([$this->cards->button("h:$extension:$action:$data", 'yes', 'Danger')])));
        }
        $language = Bot::language($user->language);
        if ($then === 't') {
            $label = Text::cut(Kinds::say($extension, "action.$action", $language), 45);

            return ['type' => 'Modal', 'modal' => ['custom_id' => "ht:$extension:$action:$data", 'title' => $label, 'components' => [
                ['type' => 'Field', 'label' => $label, 'component' => ['type' => 'TextInput', 'custom_id' => 'text', 'style' => 'Paragraph', 'max_length' => 4000]],
            ]]];
        }
        $text = null;
        foreach ($form ? (array) ($this->asked['modal']['fields'] ?? []) : [] as $field) {
            if (($field['custom_id'] ?? null) === 'text' && is_string($field['value'] ?? null)) {
                $text = mb_substr(mb_scrub($field['value']), 0, 4000);
            }
        }
        $said = (string) ($text === null ? $class::zrzur($user, $action, $data, $language) : $class::zrzur($user, $action, $data, $language, $text));
        Entry::command("$extension.$action", $user->username, null);

        return $this->private(Cards::message(Text::cut(Text::quiet($said), 2000)));
    }

    /** The command behind a click, for the limits of commands and for the log. */
    private const array CLICKS = ['l' => 'servers', 'open' => 'server', 'c' => 'server', 'g' => 'server', 'a' => 'server', 'y' => 'server', 'o' => 'console', 'm' => 'console', 'p' => 'players', 'b' => 'backup', 's' => 'schedule', 'sr' => 'schedule', 'sy' => 'schedule', 'z' => 'menu',
        'n' => 'server', 'st' => 'schedule', 'k' => 'backup', 'kb' => 'backup', 'kr' => 'backup', 'kx' => 'backup', 'w' => 'players', 'wd' => 'players', 'wy' => 'players', 'wm' => 'players', 'wf' => 'players',
        'e' => 'server', 'er' => 'server', 'v' => 'server', 't' => 'tickets', 'tk' => 'tickets', 'tc' => 'tickets', 'q' => 'status', 'li' => 'link', 'h' => 'tickets', 'ht' => 'tickets', 'mf' => 'console'] + Shopping::CLICKS;

    /** Where the menu of a server's card leads, and the command whose limits hold there. */
    private const array PLACES = ['console' => 'console', 'players' => 'players', 'backups' => 'backup', 'schedules' => 'schedule', 'rules' => 'server', 'game' => 'server'];

    /** What the log of the panel's page shows: who asked for what, and why not. */
    private function noteDown(?string $reason = null): void
    {
        $type = $this->asked['type'] ?? null;
        if ($type === 'Command') {
            $word = (string) ($this->asked['command']['name'] ?? '');
            $server = $this->option('server');
        } else {
            $parts = explode(':', (string) ($this->asked['component']['custom_id'] ?? $this->asked['modal']['custom_id'] ?? ''));
            // Looking again is not worth a line; doing something is.
            if ($reason === null && ! ($type === 'ModalSubmit' || in_array($parts[0], ['y', 'b', 'sy', 'st', 'kb', 'kx', 'wy', 'er'], true) || ($parts[0] === 'wd' && ! in_array($parts[2] ?? '', self::ASKED, true)) || ($parts[0] === 'a' && ($parts[1] ?? '') === 'start'))) {
                return;
            }
            $signal = in_array($parts[0], ['a', 'y'], true);
            $word = in_array($parts[0], ['wd', 'wy'], true) ? 'player-'.Text::cut((string) ($parts[2] ?? ''), 10) : ($signal ? (string) ($parts[1] ?? '') : (self::CLICKS[$parts[0]] ?? $parts[0]));
            $server = $parts[$signal ? 2 : 1] ?? '';
        }
        $link = People::linked($this->zrzur);
        $found = is_string($server) && $server !== '' && $link?->user !== null ? People::server($link->user, $server) : null;
        Entry::command($word, $link?->user?->username ?? $this->name(), $found?->id, $reason);
    }

    /**
     * A private message to this person.
     *
     * @param  array<string, string|int>  $names
     * @return array<string, mixed>
     */
    public function tell(string $word, array $names = []): array
    {
        if (($this->asked['type'] ?? null) === 'Autocomplete') {
            return ['type' => 'AutocompleteResult', 'choices' => []];
        }

        return $this->private(Cards::message($this->cards->say($word, $names), $word === 'not_linked' && Bot::commandRule('link')['on'] ? Cards::rows([$this->cards->button('li', 'link_now', 'Primary')]) : []));
    }

    /**
     * What stands in place of an answer that did not work out, with the way back when it is known.
     *
     * @param  array<string, string|int>  $names
     * @return array<string, mixed>
     */
    public function sorry(string $word, array $names = []): array
    {
        return Cards::message($this->cards->say($word, $names), $this->about === null ? [] : Cards::rows([$this->cards->button("c:{$this->about->uuidShort}", 'back')]));
    }

    /** @return array<string, mixed>|Later */
    private function command(): array|Later
    {
        $name = $this->asked['command']['name'] ?? null;
        // Whoever wants to be forgotten always can, wherever they ask.
        if ($name === 'unlink') {
            return $this->unlink();
        }
        $own = Bot::single() || in_array($name, Bot::COMMANDS, true) ? null : Note::commands()->where('command', (string) $name)->first();
        if ($own !== null) {
            $this->allowed($own->rule());

            return ['type' => 'Message', 'data' => $own->message() + ($own->public ? [] : ['ephemeral' => true])];
        }
        $this->here((string) $name);
        $wait = in_array($name, Bot::COMMANDS, true) ? Bot::commandRule($name)['wait'] : 0;
        if ($wait > 0 && ! RateLimiter::attempt($key = 'zrzurbot:wait:'.(Bot::$own->id ?? 0).":$name:$this->zrzur", 1, static fn () => true, $wait)) {
            throw new Refused('wait', ['seconds' => max(1, RateLimiter::availableIn($key))]);
        }
        if ($name === 'link') {
            return $this->link();
        }
        if ($name === 'help') {
            return $this->help();
        }
        $link = $this->who();
        $user = $link->user;
        $show = $this->option('show') === true && (! in_array($name, Bot::COMMANDS, true) || Bot::commandRule($name)['share']);
        if ($name === 'servers') {
            return $this->servers($user, 1, $show);
        }
        if (Bot::single() && in_array($name, ['status', 'tickets', ...Shopping::COMMANDS], true)) {
            throw new Refused('unknown');
        }
        if (in_array($name, Shopping::COMMANDS, true)) {
            $asked = $name === 'customer' ? (string) $this->option('person') : '';

            return $this->later(fn (): array => $this->shopping($user)->open($name, $asked === '' ? null : People::linked($asked)?->user));
        }
        if ($name === 'status') {
            return $this->status($user);
        }
        if ($name === 'tickets') {
            return $this->tickets($user);
        }
        $server = $this->server($user, ! Bot::single() ? (string) $this->option('server') : (string) Bot::$own->server?->uuidShort);

        return match ($name) {
            'server' => $show ? $this->later(fn (): array => $this->cards->shared($server, Reading::of($server), Bot::showsAddress()), false) : $this->card($link, $server),
            'console' => $this->console($link, $server, $this->text($this->option('command'))),
            'players' => $this->players($user, $server),
            'backup' => ($called = $this->text($this->option('name'))) === null ? $this->backups($user, $server) : $this->backup($link, $server, $called),
            'schedule' => $this->schedule($user, $server, $this->text($this->option('schedule'))),
            default => throw new Refused('unknown'),
        };
    }

    /** @return array<string, mixed>|Later */
    private function click(): array|Later
    {
        $id = $this->asked['component']['custom_id'] ?? '';
        $parts = explode(':', is_string($id) ? $id : '');
        $chosen = $this->asked['component']['values'][0] ?? '';
        $chosen = is_string($chosen) ? $chosen : '';
        if ($parts[0] === 'u') {
            return $this->forget();
        }
        if ($parts[0] === 'x') {
            return $this->change(Cards::message($this->cards->say('nothing_done')));
        }
        $this->here($parts[0] === 'n' ? self::PLACES[$chosen] ?? 'server' : self::CLICKS[$parts[0]] ?? '');
        if ($parts[0] === 'li') {
            return $this->link();
        }
        $link = $this->who();
        $user = $link->user;
        if ($parts[0] === 'l') {
            return $this->servers($user, (int) ($parts[1] ?? 1), false);
        }
        if ($parts[0] === 'q') {
            return $this->status($user);
        }
        if (isset(Shopping::CLICKS[$parts[0]])) {
            if (Bot::single()) {
                throw new Refused('unknown');
            }
            if (Shopping::form($id)) {
                return $this->shopping($user)->ask($id, $chosen);
            }
            $this->often();

            return $this->later(fn (): array => $this->shopping($user)->press($id, $chosen));
        }
        if (in_array($parts[0], ['t', 'tk', 'tc'], true)) {
            return $this->tickets($user, $parts[0] === 'tk' ? $chosen : (string) ($parts[1] ?? ''));
        }
        $signal = $parts[1] ?? '';
        $which = match ($parts[0]) {
            'open' => $chosen,
            'a', 'y' => $parts[2] ?? '',
            default => $parts[1] ?? '',
        };
        $server = $this->server($user, $which);
        $page = max(1, (int) ($parts[2] ?? 1));

        return match ($parts[0]) {
            'n' => match ($chosen) {
                'console' => $this->console($link, $server, null),
                'players' => $this->players($user, $server),
                'backups' => $this->backups($user, $server),
                'schedules' => $this->schedule($user, $server, null),
                'rules' => $this->rules($link, $server),
                'game' => $this->game($user, $server),
                default => throw new Refused('unknown'),
            },
            'k' => $this->backups($user, $server, $page),
            'kb' => $this->backupPlus($link, $server),
            'kr' => $this->askRestore($user, $server, $chosen),
            'kx' => $this->restore($link, $server, $parts[2] ?? ''),
            'w' => $this->player($user, $server, $chosen),
            'wd' => $this->moderate($link, $server, $signalled = $parts[2] ?? '', $parts[3] ?? '', in_array($signalled, self::ASKED, true)),
            'wy' => $this->moderate($link, $server, $parts[2] ?? '', $parts[3] ?? '', false),
            'wm' => $this->playerForm($user, $server),
            'st' => $this->turn($link, $server, $parts[2] ?? '', ($parts[3] ?? '') === '1'),
            'e' => $this->rules($link, $server),
            'er' => $this->rules($link, $server, $chosen),
            'v' => $this->game($user, $server),
            'open', 'c', 'g' => $this->card($link, $server),
            'a' => $signal === 'start' ? $this->power($link, $server, $signal) : $this->sure($user, $server, $signal),
            'y' => $this->power($link, $server, $signal),
            'o' => $this->console($link, $server, null, $page),
            'm' => $this->form($user, $server),
            'p' => $this->players($user, $server),
            'b' => $this->backup($link, $server, null),
            's' => $this->schedule($user, $server, null),
            'sr' => $this->schedule($user, $server, $chosen),
            'sy' => $this->run($link, $server, $parts[2] ?? ''),
            default => throw new Refused('unknown'),
        };
    }

    /** @return array<string, mixed>|Later */
    private function submitted(): array|Later
    {
        $parts = explode(':', (string) ($this->asked['modal']['custom_id'] ?? ''));
        $this->here(self::CLICKS[$parts[0]] ?? '');
        $link = $this->who();
        if (isset(Shopping::CLICKS[$parts[0]]) && ! Bot::single()) {
            $said = [];
            foreach ((array) ($this->asked['modal']['fields'] ?? []) as $field) {
                if (is_array($field) && is_string($field['custom_id'] ?? null)) {
                    $said[$field['custom_id']] = $this->text($field['value'] ?? null);
                }
            }
            $this->often();
            $id = (string) $this->asked['modal']['custom_id'];

            // The number of this press: sent twice by a cut connection, it still counts once.
            return $this->later(fn (): array => $this->shopping($link->user)->sent($id, $said, (string) ($this->asked['_id'] ?? throw new Refused('unknown'))));
        }
        if (! in_array($parts[0], ['mf', 'wf'], true)) {
            throw new Refused('unknown');
        }
        $server = $this->server($link->user, $parts[1] ?? '');
        $said = [];
        foreach ((array) ($this->asked['modal']['fields'] ?? []) as $field) {
            if (is_array($field) && is_string($field['custom_id'] ?? null)) {
                $said[$field['custom_id']] = $this->text($field['value'] ?? ($field['values'][0] ?? null));
            }
        }
        if ($parts[0] === 'wf') {
            $action = (string) ($said['action'] ?? '');

            return $this->moderate($link, $server, $action, (string) ($said['player'] ?? ''), in_array($action, self::ASKED, true));
        }

        return $this->console($link, $server, $said['command'] ?? throw new Refused('nothing_said'));
    }

    /** @return list<array{name: string, value: string}> */
    private function choices(): array
    {
        if (($this->asked['server_id'] ?? null) !== Bot::text('server_id') || ! RateLimiter::attempt("zrzurbot:words:$this->zrzur", self::MOST_WORDS, static fn () => true)) {
            return [];
        }
        try {
            $this->here();
            $user = $this->who(false)->user;
        } catch (Refused) {
            return [];
        }
        $focused = $this->asked['command']['focused'] ?? '';
        $typed = (string) preg_replace('/^.*\(([0-9a-f]{8})\)$/su', '$1', trim((string) $this->option((string) $focused)));
        if ($focused === 'server') {
            $needs = ['console' => 'console', 'backup' => 'backups', 'schedule' => 'schedule'][$this->asked['command']['name'] ?? ''] ?? 'view';

            return People::servers($user, Text::cut($typed, 100))->limit(60)->get()
                ->filter(fn (Server $server): bool => People::may($user, $server, $needs))->take(25)
                ->map(fn (Server $server): array => ['name' => Text::label($server->name, 80)." ($server->uuidShort)", 'value' => $server->uuidShort])->values()->all();
        }
        if ($focused === 'schedule') {
            $server = People::server($user, ! Bot::single() ? (string) $this->option('server') : (string) Bot::$own->server?->uuidShort);
            if ($server === null || ! People::may($user, $server, 'schedule')) {
                return [];
            }

            return $server->schedules()->orderBy('name')->get()->filter(fn (Schedule $one): bool => $typed === '' || mb_stripos($one->name, $typed) !== false)->take(25)
                ->map(fn (Schedule $one): array => ['name' => Text::label($one->name, 100), 'value' => $one->hashid])->values()->all();
        }

        return [];
    }

    /** @return array<string, mixed> */
    private function link(): array
    {
        $link = People::linked($this->zrzur);
        if ($link !== null) {
            return $this->tell('linked_already', ['name' => Text::name((string) $link->user?->username)]);
        }
        $code = Codes::make($this->zrzur, $this->name(), (string) $this->asked['_id'], (string) ($this->asked['token'] ?? ''));

        return $this->private(Cards::message(
            $this->cards->say('link_text', ['number' => $code['number'], 'minutes' => Codes::MINUTES]),
            Cards::rows([$this->cards->go(Bot::link('/extensions/zrzurbot/link#code='.$code['code']), 'link_open')]),
        ));
    }

    /**
     * What this person can do here: every command they may use, on at least one server and in this channel.
     *
     * @return array<string, mixed>|Later
     */
    private function help(): array|Later
    {
        $user = People::linked($this->zrzur)?->user;
        if ($user === null || People::needsTwoFactor($user)) {
            return $this->private(Cards::message($this->cards->say($user === null ? 'help_start' : 'two_factor', $user === null ? ['panel' => Text::name((string) config('app.name'))] : []),
                Cards::rows([$user === null && Bot::commandRule('link')['on'] ? $this->cards->button('li', 'link_now', 'Primary') : $this->cards->go(Bot::link('/'), 'open_panel')])));
        }

        return $this->later(function () use ($user): array {
            $servers = People::servers($user)->limit(25)->get();
            $any = static fn (string ...$actions): bool => $servers->contains(static fn (Server $server): bool => array_any($actions, static fn (string $action): bool => People::may($user, $server, $action)));
            $can = [
                'servers' => ! Bot::single() && $servers->isNotEmpty(), 'server' => $servers->isNotEmpty(), 'console' => $any('console', 'command'), 'players' => $any('players'),
                'backup' => $any('backups', 'backup'), 'schedule' => $any('schedule'), 'status' => ! Bot::single() && $user->root_admin, 'tickets' => ! Bot::single() && Tickets::there(),
            ] + (Bot::single() ? [] : Shopping::commands($user));
            $lines = [];
            foreach (array_keys(array_filter($can)) as $command) {
                try {
                    $this->here($command);
                } catch (Refused) {
                    continue;
                }
                $rule = Bot::commandRule($command);
                $lines[] = '**/'.($rule['name'] ?: $command).'**  '.($rule['about'] !== '' ? Text::quiet($rule['about']) : $this->cards->say("c_$command"));
            }
            foreach (Bot::single() ? [] : Note::commands()->orderBy('id')->get() as $note) {
                if (Access::no($note->rule(), (array) ($this->asked['member']['roles'] ?? []), $this->zrzur, $this->inPrivate() ? null : (string) ($this->asked['channel_id'] ?? '')) === null) {
                    $lines[] = "**/$note->command**  ".Text::quiet($note->about ?: Text::label($note->title ?: (string) $note->text, 100));
                }
            }
            $lines[] = '**/unlink**  '.$this->cards->say('c_unlink');
            $buttons = $servers->isEmpty() ? [] : [! Bot::single() ? $this->cards->button('l:1', 'your_servers', 'Primary') : $this->cards->button("c:{$servers[0]->uuidShort}", 'manage', 'Primary')];

            return Cards::message($servers->isEmpty() ? $this->cards->say(! Bot::single() ? 'no_servers' : 'not_yours') : '', Cards::rows([...$buttons, $this->cards->go(Bot::link('/'), 'open_panel')]),
                [Cards::page($this->cards->say('help_title', ['name' => Text::title($user->username)]), implode("\n", $lines), $this->cards->say('help_foot'))]);
        });
    }

    /** The whole panel, for administrators. */
    private function status(User $user): Later
    {
        if (Bot::single()) {
            throw new Refused('unknown');
        }
        if (! $user->root_admin) {
            throw new Refused('only_admin');
        }

        return $this->later(fn (): array => Health::card($this->cards));
    }

    private function shopping(User $user): Shopping
    {
        return new Shopping($this->cards, $user, $this->zrzur, $this->language);
    }

    /** Nobody asks the shop without end. */
    private function often(): void
    {
        if (! RateLimiter::attempt("zrzurbot:shop:$this->zrzur", 40, static fn () => true)) {
            throw new Refused('slow');
        }
    }

    private function tickets(User $user, string $which = ''): Later
    {
        if (Bot::single() || ($which !== '' && ! \Illuminate\Support\Str::isUuid($which))) {
            throw new Refused('unknown');
        }

        return $this->later(fn (): array => $which === '' ? Tickets::list($this->cards, $user, $this->language) : Tickets::one($this->cards, $user, $which, $this->language));
    }

    /** One of this person's servers, asked anew. */
    private function server(User $user, string $which): Server
    {
        return $this->about = People::server($user, $which) ?? throw new Refused(! Bot::single() ? 'no_server' : 'not_yours');
    }

    /**
     * The same thing about the same server once at a time, and not again right after: two people pressed, or one pressed twice.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function once(Server $server, string $what, Closure $work): mixed
    {
        $key = "zrzurbot:just:$server->uuid:".hash('xxh128', $what);
        if (! Cache::add($key, true, self::JUST)) {
            throw new Refused('just');
        }
        try {
            return $work();
        } catch (\Throwable $trouble) {
            // It did not happen, so it may be tried again at once.
            Cache::forget($key);
            throw $trouble;
        }
    }

    /** @return array<string, mixed> */
    private function unlink(): array
    {
        if (People::linked($this->zrzur) === null) {
            return $this->tell('not_linked_yet');
        }

        return $this->private(Cards::message($this->cards->say('unlink_ask'), Cards::rows([$this->cards->button('u', 'unlink', 'Danger'), $this->cards->button('x', 'cancel')])));
    }

    /** @return array<string, mixed> */
    private function forget(): array
    {
        $link = People::linked($this->zrzur);
        if ($link !== null) {
            $end = static fn () => LinkController::end($link);
            $link->user === null ? $end() : Byline::as($link->user, '@'.$link->name, $end);
        }

        return $this->change(Cards::message($this->cards->say('unlinked')));
    }

    private function servers(User $user, int $page, bool $show): Later
    {
        $all = People::servers($user)->count();
        if ($all === 0) {
            throw new Refused('no_servers');
        }
        $pages = (int) ceil($all / Cards::PAGE);
        $page = max(1, min($pages, $page));

        return $this->later(function () use ($user, $page, $pages, $show): array {
            $servers = People::servers($user)->forPage($page, Cards::PAGE)->get();
            $silent = $states = [];
            foreach ($servers as $server) {
                $states[$server->id] = Reading::of($server, silent: $silent);
            }
            $list = $this->cards->list($servers, $states, $page, $pages);

            return $show ? Cards::plain($list) : $list;
        }, ! $show);
    }

    private function card(Link $link, Server $server): Later
    {
        return $this->later(fn (): array => $this->cards->server($link->user, $server, Reading::of($server, true)));
    }

    /** @return array<string, mixed> */
    private function sure(User $user, Server $server, string $signal): array
    {
        if (! in_array($signal, ['stop', 'restart', 'kill'], true) || ! People::may($user, $server, $signal)) {
            throw new Refused('no_right');
        }

        return $this->change($this->cards->ask($server, $signal));
    }

    private function power(Link $link, Server $server, string $signal): Later
    {
        if (! in_array($signal, ['start', 'stop', 'restart', 'kill'], true)) {
            throw new Refused('unknown');
        }
        $this->allow($link->user, $server, $signal);

        return $this->later(function (Closure $show) use ($link, $server, $signal): array {
            // An old message still has its old buttons.
            $before = Reading::of($server, true);
            if (($signal === 'start' && in_array($before->state, ['running', 'starting'], true)) || ($signal !== 'start' && $signal !== 'restart' && $before->state === 'offline')) {
                return $this->cards->server($link->user, $server, $before, $this->cards->say($signal === 'start' ? 'already_on' : 'already_off'));
            }
            $this->once($server, $signal, fn () => Act::power($link, $server, $signal));
            $note = $this->cards->say("did_$signal");
            $aim = in_array($signal, ['start', 'restart'], true) ? 'running' : 'offline';
            // Show each step, for a few seconds. Afterwards there is the button to look again.
            $last = '';
            $now = null;
            for ($i = 0; $i < 6; $i++) {
                usleep(1_500_000);
                $now = Reading::of($server, true);
                if ($now->state === $aim && ($signal !== 'restart' || $i > 0)) {
                    break;
                }
                if ($now->state !== $last && $i < 5) {
                    $show($this->cards->server($link->user, $server, $now, $note));
                    $last = $now->state;
                }
            }

            return $this->cards->server($link->user, $server, $now, $note);
        });
    }

    private function console(Link $link, Server $server, ?string $command, int $page = 1): Later
    {
        $reads = People::may($link->user, $server, 'console');
        if ($command !== null) {
            $this->allow($link->user, $server, 'command');
        } elseif (! $reads) {
            throw new Refused('no_right');
        }

        return $this->later(function () use ($link, $server, $command, $reads, $page): array {
            $note = '';
            if ($command !== null) {
                Act::command($link, $server, $command);
                $note = $this->cards->say('did_command', ['command' => Text::name($command, 200)]);
                if (! $reads) {
                    return Cards::message($note);
                }
                usleep(1_200_000);
            }

            return $this->cards->console($link->user, $server, Act::lines($link, $server), $note, $page);
        });
    }

    /** @return array<string, mixed> */
    private function form(User $user, Server $server): array
    {
        if (! People::may($user, $server, 'command')) {
            throw new Refused('no_right');
        }

        return $this->cards->form($server);
    }

    private function players(User $user, Server $server): Later
    {
        if (! People::may($user, $server, 'players')) {
            throw new Refused('no_right');
        }

        return $this->later(fn (): array => $this->playersNow($user, $server));
    }

    /** @return array<string, mixed> */
    private function playersNow(User $user, Server $server, string $note = ''): array
    {
        return $this->cards->players($server, Players::of($server, true), $this->moderates($user, $server), $note);
    }

    /** @return list<string> what this person may do to a player of this server now */
    private function moderates(User $user, Server $server): array
    {
        return People::may($user, $server, 'moderate') ? Neighbour::moderates($user, $server, Reading::of($server)->state) : [];
    }

    private function player(User $user, Server $server, string $name): Later
    {
        $name = self::known($name);

        return $this->later(fn (): array => $this->cards->player($server, $name, array_values(array_diff($this->moderates($user, $server), ['unban'])) ?: throw new Refused('no_right')));
    }

    /** @return array<string, mixed> */
    private function playerForm(User $user, Server $server): array
    {
        return $this->cards->playerForm($server, $this->moderates($user, $server) ?: throw new Refused('no_right'));
    }

    /** Kick, ban and the rest, by the extension Players: it knows the game, asks its own rights and writes its own log. */
    private function moderate(Link $link, Server $server, string $action, string $name, bool $ask): Later
    {
        $name = self::known($name);
        if (! in_array($action, self::MODERATE, true)) {
            throw new Refused('unknown');
        }
        $ask || $this->allow($link->user, $server, 'moderate');

        return $this->later(function () use ($link, $server, $action, $name, $ask): array {
            in_array($action, $this->moderates($link->user, $server), true) ?: throw new Refused('no_right');
            if ($ask) {
                return $this->cards->askPlayer($server, $action, $name);
            }
            $did = $this->once($server, "$action:$name", fn (): array => Act::there($link, $server, 'moderate', fn (User $user): array => Neighbour::ask('players', \Players\DoingController::class, '__invoke',
                $user, $server, $this->language, ['action' => $action, 'name' => $name])));
            $word = ($did['ok'] ?? null) === false ? 'player_not' : (($did['ok'] ?? null) === true ? "did_player_$action" : 'player_unsure');

            return $this->playersNow($link->user, $server, $this->cards->say($word, ['player' => Text::name($name)]));
        });
    }

    /** A name as games have it. It goes into a command line, so nothing else gets through. */
    private static function known(string $name): string
    {
        $name = trim($name);

        return preg_match('/^[\p{L}\p{N}_.\-*]{1,32}(?: [\p{L}\p{N}_.\-*]{1,31})?$/uD', $name) === 1 && mb_strlen($name) <= 32 ? $name : throw new Refused('player_name_no');
    }

    private function backups(User $user, Server $server, int $page = 1): Later
    {
        if (! People::may($user, $server, 'backups')) {
            // Somebody may make them without seeing them.
            throw new Refused('no_right');
        }
        if ((int) $server->backup_limit === 0 && ! Neighbour::backups()) {
            throw new Refused('backups_none');
        }

        return $this->later(fn (): array => $this->backupsNow($user, $server, $page));
    }

    /** @return array<string, mixed> */
    private function backupsNow(User $user, Server $server, int $page = 1, string $note = ''): array
    {
        [$all, $plus] = Store::list($user, $server, $this->language);
        $may = [
            'panel' => $server->backup_limit > 0 && People::may($user, $server, 'backup'),
            'plus' => $plus['make'] && in_array('backup', Bot::actions(), true) ? Neighbour::name('backups-plus') : null,
            'restore' => in_array('restore', Bot::actions(), true) && (People::may($user, $server, 'restore') || $plus['restore']),
        ];

        return $this->cards->backups($server, $all, $may, $page, $note);
    }

    private function askRestore(User $user, Server $server, string $ref): Later
    {
        People::may($user, $server, 'restore') ?: throw new Refused('no_right');

        return $this->later(fn (): array => $this->cards->askRestore($server, Store::find($user, $server, $this->language, $ref)));
    }

    private function restore(Link $link, Server $server, string $ref): Later
    {
        $this->allow($link->user, $server, 'restore');

        return $this->later(function (Closure $show) use ($link, $server, $ref): array {
            $backup = Store::find($link->user, $server, $this->language, $ref);
            $this->once($server, 'restore', fn () => Store::restore($link, $server, $this->language, $ref));
            $names = ['backup' => Text::name($backup['name'])];
            $show(Cards::message($this->cards->say('restoring', $names), Cards::rows([$this->cards->button("k:$server->uuidShort", 'refresh')])));
            $done = $this->until(static fn (): ?bool => Store::restored($server, $ref));

            return $this->cards->server($link->user, $server->refresh(), Reading::of($server, true), $this->cards->say($done === true ? 'did_restore' : 'restoring', $names));
        });
    }

    /** Asks every two seconds whether something long is over; after half a minute the person looks again themselves. */
    private function until(Closure $over): ?bool
    {
        for ($i = 0; $i < 13; $i++) {
            sleep(2);
            $said = $over();
            if ($said !== null) {
                return $said;
            }
        }

        return null;
    }

    private function rules(Link $link, Server $server, string $chosen = ''): Later
    {
        $user = $link->user;
        $chosen === '' ? null : $this->allow($user, $server, 'alerts');
        (People::may($user, $server, 'alerts') && Neighbour::switches($user, $server)) ?: throw new Refused('no_right');
        if ($chosen !== '' && preg_match('/^[am]\d{1,18}:[01]$/D', $chosen) !== 1) {
            throw new Refused('unknown');
        }

        return $this->later(function () use ($link, $user, $server, $chosen): array {
            $note = '';
            if ($chosen !== '') {
                [$ref, $on] = explode(':', $chosen);
                Act::there($link, $server, 'alerts', fn (User $user) => Neighbour::turn($user, $server, $this->language, $ref, $on === '1'));
                $note = $this->cards->say($on === '1' ? 'did_on' : 'did_off');
            }

            return $this->cards->rules($server, Neighbour::rules($user, $server, $this->language), $note);
        });
    }

    private function game(User $user, Server $server): Later
    {
        return $this->later(fn (): array => $this->cards->game($server, Neighbour::game($user, $server, $this->language)));
    }

    private function backupPlus(Link $link, Server $server): Later
    {
        in_array('backup', Bot::actions(), true) ?: throw new Refused('no_right');
        $this->allow($link->user, $server, 'backups');

        return $this->later(function () use ($link, $server): array {
            $this->once($server, 'backup', fn () => Act::there($link, $server, 'backups', fn (User $user): array => Neighbour::ask('backups-plus', \Backups\ServerController::class, 'make', $user, $server, $this->language)));

            return $this->backupsNow($link->user, $server, 1, $this->cards->say('did_backup_plus', ['name' => Text::name(Neighbour::name('backups-plus'))]));
        });
    }

    private function backup(Link $link, Server $server, ?string $name): Later
    {
        $this->allow($link->user, $server, 'backup');

        return $this->later(function (Closure $show) use ($link, $server, $name): array {
            $made = $this->once($server, 'backup', fn () => Act::backup($link, $server, $name));
            $names = ['name' => Text::name($made->name)];
            $sees = People::may($link->user, $server, 'backups');
            $card = fn (string $word): array => $sees ? $this->backupsNow($link->user, $server, 1, $this->cards->say($word, $names))
                : $this->cards->server($link->user, $server, Reading::of($server), $this->cards->say($word, $names));
            $show($card('did_backup'));
            $done = $this->until(static function () use ($made): ?bool {
                $now = $made->fresh();

                return $now === null ? false : ($now->completed_at === null ? null : $now->is_successful);
            });

            return $card($done === null ? 'did_backup' : ($done ? 'backup_ready' : 'backup_broken'));
        });
    }

    /** @return array<string, mixed> */
    private function schedule(User $user, Server $server, ?string $which): array
    {
        if (! People::may($user, $server, 'schedule')) {
            throw new Refused('no_right');
        }
        $message = $which === null
            ? $this->cards->schedules($server, $server->schedules()->orderBy('name')->limit(25)->get())
            : $this->cards->askSchedule($server, $this->find($server, $which));

        return $this->change($message);
    }

    private function run(Link $link, Server $server, string $which): Later
    {
        $this->allow($link->user, $server, 'schedule');
        $schedule = $this->find($server, $which);

        return $this->later(function () use ($link, $server, $schedule): array {
            $this->once($server, "run:$schedule->id", fn () => Act::schedule($link, $server, $schedule));

            return $this->cards->server($link->user, $server, Reading::of($server), $this->cards->say('did_schedule', ['schedule' => Text::name($schedule->name)]));
        });
    }

    private function turn(Link $link, Server $server, string $which, bool $on): Later
    {
        $this->allow($link->user, $server, 'schedule');
        $schedule = $this->find($server, $which);

        return $this->later(function () use ($link, $server, $schedule, $on): array {
            Act::turn($link, $server, $schedule, $on);

            return $this->cards->schedules($server, $server->schedules()->orderBy('name')->limit(25)->get());
        });
    }

    private function find(Server $server, string $which): Schedule
    {
        $id = app('hashids')->decode($which)[0] ?? 0;

        return $server->schedules()->whereKey($id)->first() ?? $server->schedules()->where('name', $which)->first() ?? throw new Refused('schedule_gone');
    }

    /** The limits the owner of the panel set for the chat: channels and roles. */
    private function here(string $command = ''): void
    {
        $this->allowed(in_array($command, Bot::COMMANDS, true) ? Bot::commandRule($command) : null);
    }

    /** @param array<string, mixed>|null $rule */
    private function allowed(?array $rule): void
    {
        // The private chat has no channel to limit. A limit to roles still counts: the roles are asked of the chat server.
        $private = $this->inPrivate();
        $needs = Bot::many('roles') !== [] || ($rule['roles'] ?? []) !== [];
        $roles = $private ? ($needs ? $this->rolesThere() : []) : array_values(array_filter((array) ($this->asked['member']['roles'] ?? []), is_string(...)));
        $no = Access::no($rule, $roles, $this->zrzur, $private ? null : (string) ($this->asked['channel_id'] ?? ''));
        if ($no !== null) {
            throw new Refused($no);
        }
    }

    /** @return list<string> what this person wears on the chat server; nothing for somebody who is not on it */
    private function rolesThere(): array
    {
        try {
            return array_values(array_filter((array) (Api::bot()->member(Bot::text('server_id'), $this->zrzur)['roles'] ?? []), is_string(...)));
        } catch (ApiProblem) {
            return [];
        }
    }

    /** The person of the panel behind this person in the chat, looked up now. */
    private function who(bool $note = true): Link
    {
        $link = People::linked($this->zrzur);
        if ($link?->user === null) {
            throw new Refused('not_linked');
        }
        if (People::needsTwoFactor($link->user)) {
            throw new Refused('two_factor');
        }
        if ($note && ($link->used_at === null || $link->used_at->lt(now()->subMinutes(5)) || $link->name !== $this->name())) {
            $link->update(['used_at' => now(), 'name' => $this->name()]);
        }

        return $link;
    }

    /** The right, and not too often. */
    private function allow(User $user, Server $server, string $action): void
    {
        if (! People::may($user, $server, $action)) {
            throw new Refused('no_right');
        }
        if (! RateLimiter::attempt("zrzurbot:act:$this->zrzur", self::MOST_ACTS, static fn () => true)) {
            throw new Refused('slow');
        }
    }

    private function name(): string
    {
        return Text::label((string) ($this->asked['user']['username'] ?? ''), 60);
    }

    private function option(string $name): mixed
    {
        foreach ((array) ($this->asked['command']['options'] ?? []) as $option) {
            if (is_array($option) && ($option['name'] ?? null) === $name && is_scalar($option['value'] ?? null)) {
                return $option['value'];
            }
        }

        return null;
    }

    /** One line without control characters, or null for nothing. */
    private function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($value))) : '';

        return $value === '' ? null : mb_substr($value, 0, 500);
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function private(array $message): array
    {
        return ['type' => 'Message', 'data' => $message + ['ephemeral' => true]];
    }

    /**
     * A click in a private message changes that message. A click in a message for everybody gets a private answer and leaves the message alone.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function change(array $message): array
    {
        return $this->own() ? ['type' => 'UpdateMessage', 'data' => $message] : $this->private($message);
    }

    /** @param Closure(Closure): array<string, mixed> $work */
    private function later(Closure $work, bool $private = true): Later
    {
        return new Later($this->own() ? ['type' => 'DeferredUpdate'] : ['type' => 'DeferredMessage', 'data' => ['ephemeral' => $private]], $work);
    }

    private function own(): bool
    {
        return ($this->asked['message_ephemeral'] ?? false) === true;
    }
}
