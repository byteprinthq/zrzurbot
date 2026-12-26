<?php

declare(strict_types=1);

namespace ZrzurBot;

use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** The messages of the bot: text, card and buttons in the form Zrzur takes. */
final readonly class Cards
{
    public const int PAGE = 10;

    /** The violet of the bot's own picture, for everything that is not about a state. */
    public const string COLOUR = '#7C6CF0';

    private const array COLOURS = ['running' => '#3FB27F', 'starting' => '#E0A03A', 'stopping' => '#E0A03A', 'offline' => '#E05A5A', 'busy' => '#8A8FA3', 'silent' => '#8A8FA3'];

    public function __construct(private string $language) {}

    /** The colour of a card about more than one server: calm, or that of something to look at. */
    public static function mood(bool $fine): string
    {
        return $fine ? self::COLOURS['running'] : self::COLOURS['starting'];
    }

    /** @param array<string, string|int> $names */
    public function say(string $key, array $names = []): string
    {
        return Bot::say($key, $this->language, $names);
    }

    /**
     * @param  list<array<string, mixed>>  $components
     * @param  list<array<string, mixed>>  $embeds
     * @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>}
     */
    public static function message(string $text = '', array $components = [], array $embeds = []): array
    {
        // Words of the administrator's own may be longer than the place they stand in.
        foreach ($embeds as &$embed) {
            foreach (['title' => 256, 'description' => 4000] as $part => $most) {
                if (isset($embed[$part])) {
                    $embed[$part] = Text::cut($embed[$part], $most);
                }
            }
        }

        return ['content' => Text::cut($text, 2000), 'embeds' => $embeds, 'components' => $components];
    }

    /** @return array{text: string}|null what stands under a card: its own word, then the line of the owner */
    private static function foot(string $own = ''): ?array
    {
        $all = implode("\n", array_filter([$own, Bot::foot()], static fn (string $one): bool => $one !== ''));

        return $all === '' ? null : ['text' => $all];
    }

    /**
     * A card that says something without a state of its own.
     *
     * @return array<string, mixed>
     */
    public static function page(string $title, string $text, string $foot = ''): array
    {
        return array_filter(['title' => $title, 'description' => $text, 'colour' => Bot::cardColour() ?: self::COLOUR, 'footer' => self::foot($foot)], static fn (mixed $part): bool => $part !== null && $part !== '');
    }

    /** @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>} the card of one server: what it does now, and everything this person may do with it */
    public function server(User $user, Server $server, Reading $now, string $note = ''): array
    {
        $id = $server->uuidShort;
        $power = $menu = [];
        $signals = ['offline' => ['start'], 'running' => ['restart', 'stop'], 'starting' => ['stop'], 'stopping' => ['kill']][$now->state] ?? [];
        foreach ($signals as $signal) {
            if (People::may($user, $server, $signal)) {
                $power[] = $this->button("a:$signal:$id", $signal, ['start' => 'Success', 'restart' => 'Primary'][$signal] ?? 'Danger');
            }
        }
        foreach ($now->state === 'busy' ? [] : $this->places($user, $server, $now) as $place => $word) {
            $menu[] = ['label' => Text::cut($this->say($word), 80), 'value' => $place, 'description' => Text::cut($this->say("about_$place"), 100)];
        }
        $last = [$this->button("c:$id", 'refresh'), $this->open($server)];
        if (! Bot::single()) {
            $last[] = $this->button('l:1', 'your_servers');
        }

        return self::message($note, self::rows($power, $menu === [] ? [] : [['type' => 'StringSelect', 'custom_id' => "n:$id", 'placeholder' => $this->say('choose_place'), 'options' => $menu]], $last),
            [$this->embed($server, $now, true, Players::knows($server) && $now->state === 'running' && People::may($user, $server, 'players') ? Players::of($server) : null)]);
    }

    /** @return array<string, string> where one can go from the card of a server, and the word for it */
    private function places(User $user, Server $server, Reading $now): array
    {
        $silent = $now->state === 'silent';

        return array_filter([
            'console' => ! $silent && People::may($user, $server, 'console') ? 'console' : null,
            'players' => ! $silent && People::may($user, $server, 'players') && Players::knows($server) ? 'players' : null,
            'backups' => People::may($user, $server, 'backups') && ($server->backup_limit > 0 || Neighbour::backups()) ? 'backups' : null,
            'schedules' => People::may($user, $server, 'schedule') && $server->schedules()->exists() ? 'schedules' : null,
            'rules' => People::may($user, $server, 'alerts') && Neighbour::switches($user, $server) ? 'rules' : null,
            'game' => ! $silent && Neighbour::games() && ($user->can('ext.eggs.view', $server) || $user->can('ext.versions.view', $server)) ? 'game' : null,
        ]);
    }

    /** @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>} the same for everybody to see: one button, which answers in private */
    public function shared(Server $server, Reading $now, bool $address): array
    {
        $players = $now->state === 'running' && in_array('players', Bot::actions(), true) ? Players::of($server) : null;

        return self::message('', self::rows([$this->button("g:$server->uuidShort", 'manage', 'Primary')]), [$this->embed($server, $now, $address, $players)]);
    }

    /**
     * @param  array{online: int, most: int, names: list<string>}|null  $players
     * @return array<string, mixed>
     */
    private function embed(Server $server, Reading $now, bool $address, ?array $players): array
    {
        $fields = [$this->field('state', $this->say("state_$now->state"))];
        if ($address && $server->allocation !== null) {
            $fields[] = $this->field('address', '`'.str_replace('`', '', Text::label($server->allocation->alias.':'.$server->allocation->port)).'`');
        }
        if ($players !== null) {
            $fields[] = $this->field('players', $players['online'].' / '.$players['most']);
        }
        if (in_array($now->state, ['running', 'starting', 'stopping'], true)) {
            // Zrzur counts on by itself, in the language and time zone of each reader.
            if ($now->uptime > 0) {
                $fields[] = $this->field('since', '<t:'.(intdiv(time() - intdiv($now->uptime, 1000), 60) * 60).':R>');
            }
            $fields[] = $this->field('cpu', self::cpu($now->cpu).' %'.($server->cpu > 0 ? " / $server->cpu %" : ''));
            $fields[] = $this->field('memory', self::size($now->memory).($server->memory > 0 ? ' / '.self::size($server->memory * 1048576) : ''));
        }
        if ($now->state !== 'busy' && $now->state !== 'silent') {
            $fields[] = $this->field('disk', self::size($now->disk).($server->disk > 0 ? ' / '.self::size($server->disk * 1048576) : ''));
        }

        return array_filter(['title' => Text::title($server->name), 'colour' => Bot::cardColour() ?: self::COLOURS[$now->state], 'fields' => $fields, 'footer' => self::foot()]);
    }

    /**
     * @param  iterable<Server>  $servers
     * @param  array<int, Reading>  $states
     * @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>}
     */
    public function list(iterable $servers, array $states, int $page, int $pages): array
    {
        $lines = $options = [];
        foreach ($servers as $server) {
            $state = $states[$server->id]->state;
            $lines[] = '**'.Text::name($server->name).'**  '.$this->say("state_$state");
            $options[] = ['label' => Text::label($server->name), 'value' => $server->uuidShort, 'description' => Text::cut($this->say("state_$state"), 100)];
        }
        $turn = $pages > 1 ? [
            ['disabled' => $page <= 1] + $this->button('l:'.max(1, $page - 1), 'before'),
            ['disabled' => $page >= $pages] + $this->button('l:'.min($pages, $page + 1).':', 'next'),
        ] : [];
        $embed = self::page($this->say('your_servers'), implode("\n", $lines), $pages > 1 ? $this->say('page', ['page' => $page, 'pages' => $pages]) : '');

        return self::message('', self::rows([['type' => 'StringSelect', 'custom_id' => 'open', 'placeholder' => $this->say('choose_server'), 'options' => $options]], $turn), [$embed]);
    }

    /**
     * The same list for everybody: without a menu, because everybody has other servers.
     *
     * @param  array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>}  $list
     * @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>}
     */
    public static function plain(array $list): array
    {
        return ['components' => []] + $list;
    }

    /** @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>} */
    public function ask(Server $server, string $signal): array
    {
        $id = $server->uuidShort;

        return self::message($this->say("ask_$signal", ['name' => Text::name($server->name)]), self::rows([$this->button("y:$signal:$id", $signal, 'Danger'), $this->button("c:$id", 'cancel')]));
    }

    /**
     * The console, the newest lines first; further back page by page.
     *
     * @param  list<string>  $lines
     * @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>}
     */
    public function console(User $user, Server $server, array $lines, string $note = '', int $page = 1): array
    {
        $parts = Text::parts($lines);
        $page = max(1, min(count($parts), $page));
        $block = $parts === [] ? '' : Text::block($parts[$page - 1], 3900);
        $id = $server->uuidShort;
        $turn = [];
        if (count($parts) > 1) {
            $turn = [
                ['disabled' => $page >= count($parts)] + $this->button("o:$id:".min(count($parts), $page + 1).':', 'older'),
                ['disabled' => $page <= 1] + $this->button("o:$id:".max(1, $page - 1), 'newer'),
            ];
        }
        $row = [$this->button("o:$id", 'refresh')];
        if (People::may($user, $server, 'command')) {
            array_unshift($row, $this->button("m:$id", 'write', 'Primary'));
        }
        $row[] = $this->button("c:$id", 'back');

        return self::message($note, self::rows($row, $turn), [self::page($this->say('console_of', ['name' => Text::title($server->name)]), $block === '' ? $this->say('console_empty') : $block,
            count($parts) > 1 ? $this->say('page', ['page' => $page, 'pages' => count($parts)]) : '')]);
    }

    /** @return array<string, mixed> a form for one command */
    public function form(Server $server): array
    {
        return ['type' => 'Modal', 'modal' => [
            'custom_id' => "mf:$server->uuidShort",
            'title' => Text::cut($this->say('write_title'), 45),
            'components' => [['type' => 'Field', 'label' => Text::cut(Text::label($server->name), 45), 'component' => ['type' => 'TextInput', 'custom_id' => 'command', 'style' => 'Short', 'max_length' => 500, 'placeholder' => Text::cut($this->say('write_example'), 100)]]],
        ]];
    }

    /**
     * @param  array{online: int, most: int, names: list<string>}|null  $players
     * @param  list<string>  $may  what this person may do to one of them
     * @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>}
     */
    public function players(Server $server, ?array $players, array $may = [], string $note = ''): array
    {
        $id = $server->uuidShort;
        $text = match (true) {
            $players === null => $this->say('players_unknown'),
            $players['online'] === 0 => $this->say('players_none'),
            default => $this->say('players_count', ['count' => $players['online'], 'most' => $players['most']]).($players['names'] === [] ? '' : "\n".implode(', ', array_map(Text::name(...), $players['names']))),
        };
        $names = $may === [] ? [] : array_slice($players['names'] ?? [], 0, 25);
        $select = $names === [] ? [] : [['type' => 'StringSelect', 'custom_id' => "w:$id", 'placeholder' => $this->say('player_choose'),
            'options' => array_map(static fn (string $name): array => ['label' => $name, 'value' => $name], $names)]];
        $row = [$this->button("p:$id", 'refresh'), $this->button("c:$id", 'back')];
        if ($may !== []) {
            array_unshift($row, $this->button("wm:$id", 'player_other', 'Primary'));
        }

        return self::message($note, self::rows($select, $row), [self::page($this->say('players_of', ['name' => Text::title($server->name)]), $text)]);
    }

    /**
     * @param  list<string>  $may
     * @return array<string, mixed> one player, with what this person may do
     */
    public function player(Server $server, string $name, array $may): array
    {
        $buttons = array_map(fn (string $action): array => $this->button("wd:$server->uuidShort:$action:$name", "player_$action", in_array($action, ['ban', 'kick'], true) ? 'Danger' : 'Secondary'), $may);

        return self::message($this->say('player_what', ['player' => Text::name($name), 'name' => Text::name($server->name)]), self::rows(...[...array_chunk($buttons, 4), [$this->button("p:$server->uuidShort", 'players_back')]]));
    }

    /** @return array<string, mixed> */
    public function askPlayer(Server $server, string $action, string $name): array
    {
        return self::message($this->say("ask_player_$action", ['player' => Text::name($name), 'name' => Text::name($server->name)]),
            self::rows([$this->button("wy:$server->uuidShort:$action:$name", "player_$action", 'Danger'), $this->button("p:$server->uuidShort", 'cancel')]));
    }

    /**
     * @param  list<string>  $may
     * @return array<string, mixed> a form for somebody who is not in the list
     */
    public function playerForm(Server $server, array $may): array
    {
        return ['type' => 'Modal', 'modal' => ['custom_id' => "wf:$server->uuidShort", 'title' => Text::cut($this->say('player_other'), 45), 'components' => [
            ['type' => 'Field', 'label' => Text::cut($this->say('player_name'), 45), 'component' => ['type' => 'TextInput', 'custom_id' => 'player', 'style' => 'Short', 'max_length' => 32]],
            ['type' => 'Field', 'label' => Text::cut($this->say('player_do'), 45), 'component' => ['type' => 'RadioGroup', 'custom_id' => 'action', 'required' => true,
                'options' => array_map(fn (string $action): array => ['label' => Text::cut($this->say("player_$action"), 100), 'value' => $action], array_slice($may, 0, 10))]],
        ]]];
    }

    /**
     * @param  iterable<Schedule>  $schedules
     * @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>}
     */
    public function schedules(Server $server, iterable $schedules): array
    {
        $options = $lines = [];
        foreach ($schedules as $schedule) {
            $state = $this->say($schedule->is_active ? 'is_on' : 'is_off');
            $lines[] = '**'.Text::name($schedule->name)."**  $state".($schedule->is_active && $schedule->next_run_at !== null ? '  <t:'.$schedule->next_run_at->getTimestamp().':R>' : '');
            $options[] = ['label' => Text::label($schedule->name), 'value' => $schedule->hashid, 'description' => Text::cut($state.', '.$this->say('schedule_tasks', ['count' => $schedule->tasks->count()]), 100)];
        }
        $back = $this->button("c:$server->uuidShort", 'back');
        if ($options === []) {
            return self::message($this->say('schedules_none'), self::rows([$back]));
        }

        return self::message('', self::rows([['type' => 'StringSelect', 'custom_id' => "sr:$server->uuidShort", 'placeholder' => $this->say('schedules_choose'), 'options' => $options]], [$back]),
            [self::page($this->say('schedules_of', ['name' => Text::title($server->name)]), Text::cut(implode("\n", $lines), 4000))]);
    }

    /** @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>} */
    public function askSchedule(Server $server, Schedule $schedule, string $note = ''): array
    {
        $id = "$server->uuidShort:$schedule->hashid";

        return self::message(
            $note !== '' ? $note : $this->say('ask_schedule', ['schedule' => Text::name($schedule->name), 'name' => Text::name($server->name)]),
            self::rows([
                $this->button("sy:$id", 'run', 'Primary'), $schedule->is_active ? $this->button("st:$id:0", 'switch_off') : $this->button("st:$id:1", 'switch_on', 'Success'),
                $this->button("s:$server->uuidShort", 'schedules_back'), $this->button("c:$server->uuidShort", 'cancel'),
            ]),
        );
    }

    /**
     * @param  list<array{ref: string, name: string, at: int, size: int, state: string}>  $backups
     * @param  array{panel: bool, plus: string|null, restore: bool}  $may
     * @return array<string, mixed>
     */
    public function backups(Server $server, array $backups, array $may, int $page = 1, string $note = ''): array
    {
        $id = $server->uuidShort;
        $pages = max(1, (int) ceil(count($backups) / self::PAGE));
        $page = max(1, min($pages, $page));
        $lines = $options = [];
        foreach (array_slice($backups, ($page - 1) * self::PAGE, self::PAGE) as $one) {
            $about = $one['state'] === 'done' ? self::size($one['size']) : $this->say("backup_$one[state]");
            $lines[] = '**'.Text::name($one['name'], 60)."**  $about".($one['at'] > 0 ? "  <t:$one[at]:f>" : '');
            if ($one['state'] === 'done') {
                $options[] = ['label' => Text::label($one['name']), 'value' => $one['ref'], 'description' => Text::cut(gmdate('Y-m-d H:i', $one['at'])." UTC, $about", 100)];
            }
        }
        $make = [];
        if ($may['panel']) {
            $make[] = $this->button("b:$id", 'backup', 'Primary');
        }
        if ($may['plus'] !== null) {
            $make[] = ['type' => 'Button', 'style' => $make === [] ? 'Primary' : 'Secondary', 'label' => Text::cut($this->say('backup_with', ['name' => $may['plus']]), 80), 'custom_id' => "kb:$id"];
        }
        $turn = $pages > 1 ? [['disabled' => $page <= 1] + $this->button("k:$id:".max(1, $page - 1), 'before'), ['disabled' => $page >= $pages] + $this->button("k:$id:".min($pages, $page + 1).':', 'next')] : [];

        return self::message($note, self::rows(
            $options === [] || ! $may['restore'] ? [] : [['type' => 'StringSelect', 'custom_id' => "kr:$id", 'placeholder' => $this->say('backups_choose'), 'options' => $options]],
            $turn, [...$make, $this->button("k:$id", 'refresh'), $this->button("c:$id", 'back')],
        ), [self::page($this->say('backups_of', ['name' => Text::title($server->name)]), $lines === [] ? $this->say('backups_empty') : implode("\n", $lines), $pages > 1 ? $this->say('page', ['page' => $page, 'pages' => $pages]) : '')]);
    }

    /**
     * @param  array{ref: string, name: string, at: int, size: int, state: string}  $backup
     * @return array<string, mixed>
     */
    public function askRestore(Server $server, array $backup): array
    {
        $id = $server->uuidShort;

        return self::message($this->say($backup['ref'][0] === 'p' ? 'ask_restore' : 'ask_restore_plus', ['backup' => Text::name($backup['name']), 'name' => Text::name($server->name), 'time' => "<t:$backup[at]:f>"]),
            self::rows([$this->button("kx:$id:$backup[ref]", 'restore', 'Danger'), $this->button("k:$id", 'cancel')]));
    }

    /**
     * Rules of Alerts and Automation: choosing one switches it.
     *
     * @param  list<array{ref: string, name: string, on: bool, from: string}>  $rules
     * @return array<string, mixed>
     */
    public function rules(Server $server, array $rules, string $note = ''): array
    {
        $lines = $options = [];
        foreach ($rules as $rule) {
            $lines[] = '**'.Text::name($rule['name'], 80).'**  '.$this->say($rule['on'] ? 'is_on' : 'is_off');
            // The state that is wanted goes along: pressed twice, it is still the same.
            $options[] = ['label' => $rule['name'], 'value' => $rule['ref'].':'.($rule['on'] ? 0 : 1), 'description' => Text::cut($this->say($rule['on'] ? 'switch_off' : 'switch_on').', '.$this->say("from_$rule[from]"), 100)];
        }
        $row = [$this->button("e:$server->uuidShort", 'refresh'), $this->button("c:$server->uuidShort", 'back')];

        return self::message($note, self::rows($options === [] ? [] : [['type' => 'StringSelect', 'custom_id' => "er:$server->uuidShort", 'placeholder' => $this->say('rules_choose'), 'options' => $options]], $row),
            [self::page($this->say('rules_of', ['name' => Text::title($server->name)]), $lines === [] ? $this->say('rules_empty') : Text::cut(implode("\n", $lines), 4000))]);
    }

    /**
     * @param  array{game: string, version: string|null, kept: list<array{name: string, at: int, size: int}>}  $game
     * @return array<string, mixed>
     */
    public function game(Server $server, array $game): array
    {
        $embed = self::page($this->say('game_of', ['name' => Text::title($server->name)]), $game['kept'] === [] ? '' : '**'.$this->say('game_kept')."**\n".implode("\n", array_map(
            static fn (array $one): string => Text::name($one['name']).'  '.self::size($one['size']).($one['at'] > 0 ? "  <t:$one[at]:d>" : ''), $game['kept'])));
        $embed['fields'] = [$this->field('game_now', Text::name($game['game']))];
        if ($game['version'] !== null) {
            $embed['fields'][] = $this->field('game_version', Text::name($game['version']));
        }

        return self::message('', self::rows([$this->button("v:$server->uuidShort", 'refresh'), $this->button("c:$server->uuidShort", 'back')]), [$embed]);
    }

    /** @return array<string, mixed> */
    public function button(string $id, string $word, string $style = 'Secondary'): array
    {
        return ['type' => 'Button', 'style' => $style, 'label' => Text::cut($this->say($word), 80), 'custom_id' => $id];
    }

    /** @return array<string, mixed> */
    private function open(Server $server): array
    {
        return $this->go(Bot::link("/server/$server->uuidShort"), 'open_panel');
    }

    /** @return array<string, mixed> */
    public function go(string $address, string $word): array
    {
        return ['type' => 'Button', 'style' => 'Link', 'label' => Text::cut($this->say($word), 80), 'url' => $address];
    }

    /** @return array{name: string, value: string, inline: bool} */
    public function field(string $word, string $value): array
    {
        return ['name' => $this->say($word), 'value' => $value, 'inline' => true];
    }

    /**
     * @param  list<array<string, mixed>>  ...$rows
     * @return list<array<string, mixed>>
     */
    public static function rows(array ...$rows): array
    {
        return array_map(fn (array $row): array => ['type' => 'ActionRow', 'components' => $row], array_values(array_filter($rows)));
    }

    private static function cpu(float $value): string
    {
        return $value >= 10 ? (string) round($value) : (string) round($value, 1);
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1073741824 ? round($bytes / 1073741824, 1).' GiB' : round($bytes / 1048576).' MiB';
    }
}
