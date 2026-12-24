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

    private const array COLOURS = ['running' => '#3FB27F', 'starting' => '#E0A03A', 'stopping' => '#E0A03A', 'offline' => '#E05A5A', 'busy' => '#8A8FA3', 'silent' => '#8A8FA3'];

    public function __construct(private string $language) {}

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
        return ['content' => $text, 'embeds' => $embeds, 'components' => $components];
    }

    /** @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>} the card of one server with the buttons this person may use */
    public function server(User $user, Server $server, Reading $now, string $note = ''): array
    {
        $id = $server->uuidShort;
        $first = $second = [];
        $signals = ['offline' => ['start'], 'running' => ['restart', 'stop'], 'starting' => ['stop'], 'stopping' => ['kill']][$now->state] ?? [];
        foreach ($signals as $signal) {
            if (People::may($user, $server, $signal)) {
                $first[] = $this->button("a:$signal:$id", $signal, ['start' => 'Success', 'restart' => 'Primary'][$signal] ?? 'Danger');
            }
        }
        if ($now->state !== 'busy' && $now->state !== 'silent') {
            if (People::may($user, $server, 'console')) {
                $second[] = $this->button("o:$id", 'console');
            }
            if ($now->state === 'running' && Players::knows($server) && People::may($user, $server, 'players')) {
                $second[] = $this->button("p:$id", 'players');
            }
            if ($server->backup_limit > 0 && People::may($user, $server, 'backup')) {
                $second[] = $this->button("b:$id", 'backup');
            }
            if (People::may($user, $server, 'schedule') && $server->schedules()->exists()) {
                $second[] = $this->button("s:$id", 'schedules');
            }
        }
        $second[] = $this->button("c:$id", 'refresh');

        return self::message($note, self::rows($first, $second, [$this->open($server)]), [$this->embed($server, $now, true, Players::knows($server) && $now->state === 'running' && People::may($user, $server, 'players') ? Players::of($server) : null)]);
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

        return ['title' => Text::title($server->name), 'colour' => Bot::cardColour() ?: self::COLOURS[$now->state], 'fields' => $fields];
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
            $options[] = ['label' => Text::label($server->name), 'value' => $server->uuidShort, 'description' => $this->say("state_$state")];
        }
        $turn = $pages > 1 ? [
            ['disabled' => $page <= 1] + $this->button('l:'.max(1, $page - 1), 'before'),
            ['disabled' => $page >= $pages] + $this->button('l:'.min($pages, $page + 1).':', 'next'),
        ] : [];
        $embed = ['title' => $this->say('your_servers'), 'description' => implode("\n", $lines)];
        if ($pages > 1) {
            $embed['footer'] = ['text' => $this->say('page', ['page' => $page, 'pages' => $pages])];
        }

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
     * @param  list<string>  $lines
     * @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>}
     */
    public function console(User $user, Server $server, array $lines, string $note = ''): array
    {
        $id = $server->uuidShort;
        $block = Text::block($lines);
        $row = [$this->button("o:$id", 'refresh')];
        if (People::may($user, $server, 'command')) {
            array_unshift($row, $this->button("m:$id", 'write', 'Primary'));
        }
        $row[] = $this->button("c:$id", 'back');

        return self::message($note, self::rows($row), [['title' => $this->say('console_of', ['name' => Text::title($server->name)]), 'description' => $block === '' ? $this->say('console_empty') : $block]]);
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
     * @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>}
     */
    public function players(Server $server, ?array $players): array
    {
        $text = match (true) {
            $players === null => $this->say('players_unknown'),
            $players['online'] === 0 => $this->say('players_none'),
            default => $this->say('players_count', ['count' => $players['online'], 'most' => $players['most']]).($players['names'] === [] ? '' : "\n".implode(', ', array_map(Text::name(...), $players['names']))),
        };

        return self::message('', self::rows([$this->button("p:$server->uuidShort", 'refresh'), $this->button("c:$server->uuidShort", 'back')]), [['title' => $this->say('players_of', ['name' => Text::title($server->name)]), 'description' => $text]]);
    }

    /**
     * @param  iterable<Schedule>  $schedules
     * @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>}
     */
    public function schedules(Server $server, iterable $schedules): array
    {
        $options = [];
        foreach ($schedules as $schedule) {
            $options[] = ['label' => Text::label($schedule->name), 'value' => $schedule->hashid, 'description' => $this->say('schedule_tasks', ['count' => $schedule->tasks->count()])];
        }
        $back = $this->button("c:$server->uuidShort", 'back');
        if ($options === []) {
            return self::message($this->say('schedules_none'), self::rows([$back]));
        }

        return self::message($this->say('schedules_choose', ['name' => Text::name($server->name)]), self::rows([['type' => 'StringSelect', 'custom_id' => "sr:$server->uuidShort", 'placeholder' => $this->say('schedules'), 'options' => $options]], [$back]));
    }

    /** @return array{content: string, embeds: list<array<string, mixed>>, components: list<array<string, mixed>>} */
    public function askSchedule(Server $server, Schedule $schedule): array
    {
        return self::message(
            $this->say('ask_schedule', ['schedule' => Text::name($schedule->name), 'name' => Text::name($server->name)]),
            self::rows([$this->button("sy:$server->uuidShort:$schedule->hashid", 'run', 'Danger'), $this->button("c:$server->uuidShort", 'cancel')]),
        );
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
    private function field(string $word, string $value): array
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
