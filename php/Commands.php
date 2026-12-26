<?php

declare(strict_types=1);

namespace ZrzurBot;

/** The commands as Zrzur wants them. Names are the same everywhere, so that people can tell each other; the explanations come in seven languages. */
final class Commands
{
    /** @return list<array<string, mixed>> only what the owner allows */
    public static function all(): array
    {
        // The bot of one server knows which one is meant.
        $server = Bot::single() ? [] : [['type' => 'String', 'name' => 'server', 'required' => true, 'autocomplete' => true, 'max_length' => 200] + self::text('o_server')];
        $show = static fn (string $command): array => Bot::commandRule($command)['share'] ? [['type' => 'Boolean', 'name' => 'show'] + self::text('o_show')] : [];
        $commands = [
            ['name' => 'help'] + self::text('c_help'),
            ['name' => 'link'] + self::text('c_link'),
            ['name' => 'unlink'] + self::text('c_unlink'),
            ...(Bot::single() ? [] : [['name' => 'servers', 'options' => $show('servers')] + self::text('c_servers')]),
            ['name' => 'server', 'options' => [...$server, ...$show('server')]] + self::text('c_server'),
        ];
        $commands = array_values(array_filter($commands, static fn (array $one): bool => $one['name'] === 'unlink' || Bot::commandRule($one['name'])['on']));
        $may = Bot::actions();
        if (array_intersect(['console', 'command'], $may) !== []) {
            $write = in_array('command', $may, true) ? [['type' => 'String', 'name' => 'command', 'max_length' => 500] + self::text('o_command')] : [];
            $commands[] = ['name' => 'console', 'options' => [...$server, ...$write]] + self::text('c_console');
        }
        if (in_array('players', $may, true)) {
            $commands[] = ['name' => 'players', 'options' => $server] + self::text('c_players');
        }
        if (array_intersect(['backup', 'restore'], $may) !== []) {
            $commands[] = ['name' => 'backup', 'options' => [...$server, ['type' => 'String', 'name' => 'name', 'max_length' => 100] + self::text('o_name')]] + self::text('c_backup');
        }
        if (in_array('schedule', $may, true)) {
            $commands[] = ['name' => 'schedule', 'options' => [...$server, ['type' => 'String', 'name' => 'schedule', 'autocomplete' => true, 'max_length' => 200] + self::text('o_schedule')]] + self::text('c_schedule');
        }
        if (! Bot::single()) {
            if (Bot::commandRule('status')['on']) {
                $commands[] = ['name' => 'status'] + self::text('c_status');
            }
            foreach (Shopping::there() ? Shopping::COMMANDS : [] as $one) {
                if (Bot::commandRule($one)['on']) {
                    $commands[] = ['name' => $one] + ($one === 'customer' ? ['options' => [['type' => 'User', 'name' => 'person', 'required' => true] + self::text('o_person')]] : []) + self::text("c_$one");
                }
            }
            if (Bot::commandRule('tickets')['on'] && Tickets::there()) {
                $commands[] = ['name' => 'tickets'] + self::text('c_tickets');
            }
        }

        // Under the names, and with the words, the administrator gave them.
        foreach ($commands as &$command) {
            $rule = in_array($command['name'], Bot::COMMANDS, true) ? Bot::commandRule($command['name']) : Access::RULE;
            if ($rule['about'] !== '') {
                unset($command['description_localizations']);
                $command['description'] = $rule['about'];
            }
            $command['name'] = $rule['name'] ?: $command['name'];
        }
        unset($command);
        foreach (Bot::single() ? [] : Note::commands()->orderBy('id')->get() as $note) {
            $commands[] = ['name' => $note->command, 'description' => $note->about ?: Text::label($note->title ?: (string) $note->text, 100)];
        }

        return $commands;
    }

    public static function register(): void
    {
        Api::bot()->commands(Bot::text('bot_id'), Bot::text('server_id'), self::all());
        if (Bot::single()) {
            Bot::$own->update(['mark' => self::mark()]);

            return;
        }
        Bot::settings()->setMany(['commands' => self::mark(), 'commands_at' => time()]);
    }

    /** Changes when the commands do. */
    public static function mark(): string
    {
        return hash('sha256', Bot::text('server_id').json_encode(self::all()));
    }

    /** @return array{description: string, description_localizations?: array<string, string>} */
    private static function text(string $key): array
    {
        if (Bot::fixed()) {
            return ['description' => Text::cut(Bot::say($key, Bot::ownLanguage()), 100)];
        }
        $others = [];
        foreach (array_slice(Bot::LANGUAGES, 1) as $language) {
            $others[$language] = Text::cut(Bot::say($key, $language), 100);
        }

        return ['description' => Text::cut(Bot::say($key, 'en'), 100), 'description_localizations' => $others];
    }
}
