<?php

// Commands with their own names and rules, commands of the administrator's own, and the page "Who may do what where": it must say what the chat does.

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use ZrzurBot\Access;
use ZrzurBot\Answer;
use ZrzurBot\Bot;
use ZrzurBot\Link;
use ZrzurBot\Note;

require __DIR__.'/stage.php';

$base = '/api/admin/extensions/zrzurbot';
const ROOM2 = '01R00M0000000000000000000B';
const FAN = '01R0E00000000000000000000F';
store(function (array &$all): void {
    $all['server']['channels'][] = ['channel_type' => 'TextChannel', '_id' => ROOM2, 'name' => 'lounge'];
    $all['server']['roles'][FAN] = ['name' => 'Fan'];
});
$plain = array_fill_keys(Bot::COMMANDS, ['on' => true, 'roles' => [], 'channels' => []]);
$save = fn (array $some = []): array => $ask($admin, 'PUT', "$base/commandrules", ['rules' => array_replace_recursive($plain, $some)]);
$there = fn (): array => array_column($zrzur('commands') ?? [], null, 'name');
$slow = fn () => RateLimiter::clear("zrzurbot:use:$A");

$part('another name');
$is('saved', ($got = $save(['servers' => ['name' => '/Meine-Server'], 'console' => ['name' => 'خوادم']]))[0] === 422, $got);
$is('saved in small letters', ($got = $save(['servers' => ['name' => 'meine-server', 'about' => 'All of mine'], 'console' => ['name' => 'لوحة']]))[0] === 200, $got);
$is('Zrzur knows it by that', isset($there()['meine-server'], $there()['لوحة']) && ! isset($there()['servers']), array_keys($there()));
$is('with its own words', $there()['meine-server']['description'] === 'All of mine' && ! isset($there()['meine-server']['description_localizations']));
$is('it works', str_contains($says($got = $command($A, 'meine-server')), 'Your servers'), $got);
$is('suggestions too', ($got = $chat($A, 'Autocomplete', ['command' => ['name' => 'لوحة', 'focused' => 'server', 'options' => [['name' => 'server', 'value' => 'Surv']]]]))['type'] === 'AutocompleteResult' && $got['choices'] !== [], $got);
$is('help says the new name', str_contains($says($got = $command($A, 'help')), '/meine-server') && ! str_contains($says($got), '/servers'), $got);
$is('and so do other texts', str_contains(Bot::say('hello', 'en', ['panel' => 'x']), '/meine-server') && str_contains(Bot::say('hello', 'ar', ['panel' => 'x']), '/meine-server'));
foreach (['with space', 'UPPER', 'a/b', str_repeat('a', 33), "a\nb", '<@everyone>', 'link', 'unlink', 'لوحة '.'x'] as $wrong) {
    $is("not $wrong", ($got = $save(['servers' => ['name' => $wrong]]))[0] === 422, $got);
}
$is('two may change places', $save(['servers' => ['name' => 'server'], 'server' => ['name' => 'servers']])[0] === 200 && str_contains($says($got = $command($A, 'server')), 'Your servers'), $got ?? null);
$is('back to the first names', $save()[0] === 200 && isset($there()['servers']) && isset($there()['servers']['description_localizations']));

$part('who');
$save(['servers' => ['people' => [$A], 'roles' => [FAN]]]);
$is('a chosen person', str_contains($says($command($A, 'servers')), 'Your servers'));
$is('another one not', str_contains($says($got = $command($H, 'servers')), 'Your role'), $got);
$is('with the role they may', str_contains($says($command($H, 'servers', [], null, ['member' => ['roles' => [FAN]]])), 'Your servers'));
$save(['servers' => ['people' => [$H]]]);
$is('people alone are a limit too', str_contains($says($command($A, 'servers')), 'Your role'));
$is('also behind a button', str_contains($says($click($A, 'l:1')), 'Your role'));

$part('where');
$save(['servers' => ['closed' => [ROOM]]]);
$is('a closed channel', str_contains($says($command($A, 'servers')), 'this channel'));
$is('the others stay open', str_contains($says($command($A, 'servers', [], null, ['channel_id' => ROOM2])), 'Your servers'));
$save(['servers' => ['closed' => [ROOM], 'channels' => [ROOM]]]);
$is('closed is stronger', str_contains($says($command($A, 'servers')), 'this channel'));
$save(['servers' => ['private' => false]]);
$home = ['server_id' => null, 'member' => null, 'channel_id' => null];
$is('not in the private chat', str_contains($says($got = $click($A, 'z:servers', [], null, $home)), 'private chat'), $got);
$is('but in a channel', str_contains($says($command($A, 'servers')), 'Your servers'));

$part('how');
$save(['servers' => ['share' => false]]);
$is('nobody can show it to all', ! isset($there()['servers']['options']) || $there()['servers']['options'] === [], $there()['servers'] ?? null);
$is('not with an old list of commands either', ($got = $command($A, 'servers', ['show' => true]))['ephemeral'] === true, $got);
$save(['servers' => ['wait' => 60]]);
RateLimiter::clear("zrzurbot:wait:0:servers:$A");
$slow();
$is('the first use', str_contains($says($command($A, 'servers')), 'Your servers'));
$is('the second waits', preg_match('/wait \d+ more seconds/', $says($got = $command($A, 'servers'))) === 1, $got);
$is('for this person alone', ! str_contains($says($command($H, 'servers')), 'more seconds'));
$is('and this command alone', ! str_contains($says($command($A, 'help')), 'more seconds'));
RateLimiter::clear("zrzurbot:wait:0:servers:$A");
foreach ([['wait' => -1], ['wait' => 3601], ['wait' => 'x'], ['people' => ['x']], ['people' => 'x'], ['closed' => ['1']], ['about' => str_repeat('a', 101)], ['private' => 'maybe']] as $wrong) {
    $is('refused '.json_encode($wrong), $save(['servers' => $wrong])[0] === 422);
}
$save(['help' => ['about' => 'Hi @everyone <@01PERS0N0000000000000000AA>']]);
$is('its words mention nobody', ! str_contains($there()['help']['description'], '@everyone') && ! str_contains($there()['help']['description'], '<@'), $there()['help']);
$is('nor in the list of help', ! str_contains($says($got = $command($A, 'help')), '@everyone') && ! str_contains($says($got), '<@'), $got);

$part('a command of the administrator\'s own');
$save(['link' => ['name' => 'verbinden']]);
$note = ['channel' => null, 'title' => 'Our rules', 'text' => 'Be **kind** @everyone', 'colour' => '#336699', 'image' => '', 'roles' => [], 'about' => 'What counts here', 'public' => false, 'channels' => [], 'command' => 'rules',
    'buttons' => [['kind' => 'text', 'label' => 'More', 'style' => 'Primary', 'value' => 'Ask the crew'], ['kind' => 'servers', 'label' => '', 'style' => 'Secondary', 'value' => '']]];
foreach (['help', 'unlink', 'verbinden', 'Rules', 'my rules', str_repeat('a', 33)] as $wrong) {
    $is("not called $wrong", ($got = $ask($admin, 'POST', "$base/notes", ['command' => $wrong] + $note))[0] === 422, $got);
}
foreach ([$helper, null] as $who) {
    $is('only an administrator', in_array($ask($who, 'POST', "$base/notes", $note)[0], [401, 403], true));
}
$sent = count($zrzur('messages') ?? []);
$got = $ask($admin, 'POST', "$base/notes", $note);
$own = Note::commands()->first();
$is('made', $got[0] === 200 && count($got[1]['commands']) === 1 && $got[1]['notes'] === [] && $own?->command === 'rules', $got);
$is('in no channel', count($zrzur('messages') ?? []) === $sent && $own->message_id === null);
$is('Zrzur has it', ($there()['rules']['description'] ?? null) === 'What counts here', $there()['rules'] ?? null);
$is('not twice', $ask($admin, 'POST', "$base/notes", $note)[0] === 422);
$is('nor another command by that name', $save(['help' => ['name' => 'rules']])[0] === 422);
Artisan::call('zrzurbot:watch');
$is('looking after messages leaves it alone', $own->fresh()->message_id === null && $own->fresh()->problem === null && count($zrzur('messages') ?? []) === $sent);
$got = $command($A, 'rules');
$is('it answers', $got['ephemeral'] === true && $got['embeds'][0]['title'] === 'Our rules' && ! str_contains($says($got), '@everyone') && count($buttons($got)) === 2, $got);
$is('somebody without an account too', str_contains($says($command($N, 'rules')), 'Our rules'));
$is('its buttons work anywhere', str_contains($says($click($A, "f:$own->id:0", [], null, ['channel_id' => ROOM2])), 'Ask the crew') && str_contains($says($click($A, "f:$own->id:1")), 'Your servers'));
$is('help names it', str_contains($says($command($A, 'help')), '**/rules**  What counts here'));
$got = $ask($admin, 'PUT', "$base/notes/$own->id", ['command' => 'regeln', 'channels' => [ROOM2], 'roles' => [FAN], 'public' => true] + $note);
$is('changed', $got[0] === 200 && isset($there()['regeln']) && ! isset($there()['rules']), $got);
$fan = ['member' => ['roles' => [FAN]]];
$is('not in another channel', str_contains($says($command($A, 'regeln', [], null, $fan)), 'this channel'));
$is('not without the role', str_contains($says($command($A, 'regeln', [], null, ['channel_id' => ROOM2])), 'Your role'));
$is('nor its buttons', str_contains($says($click($A, "f:$own->id:0", [], null, ['channel_id' => ROOM2])), 'Your role') && str_contains($says($click($A, "f:$own->id:0", [], null, $fan)), 'this channel'));
/** As the listener does it: "working on it" for this person first, then the rest. */
$whole = function (string $name, array $more) use ($A): array {
    $id = '01ASK'.strtoupper(substr(bin2hex(random_bytes(12)), 0, 21));
    $asked = $more + ['_id' => $id, 'version' => 1, 'type' => 'Command', 'application_id' => BOT, 'server_id' => CHAT, 'channel_id' => ROOM2, 'user' => ['_id' => $A, 'username' => 'pixel'], 'command' => ['name' => $name, 'options' => []], 'token' => 'tok', 'locale' => 'en'];
    store(function (array &$all) use ($id): void { $all['interactions'][$id] = ['token' => 'tok', 'status' => 'Deferred', 'updates' => false]; });
    Answer::rest($asked, Answer::first($asked));

    return store(fn (array &$all) => $all['interactions'][$id]);
};
$got = $whole('regeln', $fan);
$is('for everybody, as a message of its own', ($got['message']['followup'] ?? false) && $got['message']['ephemeral'] === false && ($got['dropped'] ?? false), $got);
$got = $whole('regeln', []);
$is('a no stays between two', ! isset($got['message']['followup']) && ! isset($got['dropped']) && str_contains($got['message']['content'] ?? '', 'Your role'), $got);
store(function (array &$all): void { $all['fail'][] = ['on' => 'POST /interactions', 'times' => 1, 'status' => 403, 'body' => ['type' => 'MissingPermission']]; });
$got = $whole('regeln', $fan);
$is('where it may not write it says so to the person', ! isset($got['dropped']) && ($got['message']['content'] ?? '') !== '', $got);
$is('nothing Zrzur would refuse', ($zrzur('wrong') ?? []) === [], $zrzur('wrong'));

$part('who may do what where');
$rules = array_replace_recursive($plain, ['servers' => ['closed' => [ROOM]], 'console' => ['roles' => [FAN]], 'backup' => ['people' => [$H]], 'schedule' => ['on' => false], 'server' => ['private' => false], 'players' => ['channels' => [ROOM2]]]);
$look = fn (array $as = [], ?int $person = null, ?array $draft = null): array => $ask($admin, 'POST', "$base/access", ['rules' => $draft ?? $rules, 'as' => $as, 'person' => $person]);
$got = $look();
$rows = array_column($got[1]['rows'] ?? [], 'no', 'channel');
$is('a row for each channel and the private chat', $got[0] === 200 && array_keys($rows) === ['', ROOM, ROOM2], $got);
$is('as the rules say', $rows[ROOM]['servers'] === 'not_here' && $rows[ROOM2]['servers'] === null && $rows[ROOM]['console'] === 'not_your_role' && $rows[ROOM2]['schedule'] === 'off' && $rows['']['server'] === 'not_private' && $rows[ROOM]['players'] === 'not_here' && $rows[ROOM2]['regeln'] === 'not_your_role', $rows);
$is('what only the administrators may do is not open to nobody in particular', $rows[ROOM]['status'] === 'only_admin' && $rows['']['status'] === 'only_admin', $rows);
$is('nothing was saved by looking', Bot::commandRule('schedule')['on'] === true);
$is('with a role', array_column($look([FAN])[1]['rows'], 'no', 'channel')[ROOM]['console'] === null);
$linked = Link::query()->where('zrzur_id', $H)->value('id');
$got = $look([], $linked);
$is('as a person', $got[0] === 200 && ($row = array_column($got[1]['rows'], 'no', 'channel')[ROOM])['backup'] === null && $row['status'] === 'only_admin', $got);
$is('somebody who is gone', $look([], 999_999_999)[0] === 404);
$is('only an administrator', $ask($helper, 'POST', "$base/access", ['rules' => $rules, 'as' => []])[0] === 403);
// The page and the chat must agree, for every command and channel.
$ask($admin, 'PUT', "$base/commandrules", ['rules' => $rules]);
$words = ['off' => 'switched off', 'not_here' => 'this channel', 'not_your_role' => 'Your role', 'not_private' => 'private chat'];
foreach ([[], [FAN]] as $as) {
    foreach ($look($as)[1]['rows'] as $row) {
        foreach ($row['channel'] === null ? [] : $row['no'] as $name => $no) {
            $slow();
            $heard = $says($command($A, $name, in_array($name, ['server', 'console', 'players', 'backup', 'schedule'], true) ? ['server' => $mine] : [], null, ['channel_id' => $row['channel'], 'member' => ['roles' => $as]]));
            // Here the administrator presses: what is only for them, and for the team they belong to, has to answer.
            $no = in_array($no, ['only_admin', 'only_team'], true) ? null : $no;
            $said = array_find_key($words, fn (string $word): bool => str_contains($heard, $word));
            $is("$name in $row[channel] with ".count($as).' roles', $said === $no, [$no, $heard]);
        }
    }
}

$part('gone again');
$is('removed', $ask($admin, 'DELETE', "$base/notes/$own->id")[0] === 200 && ! isset($there()['regeln']) && Note::commands()->count() === 0);
$is('it says nothing any more', ! str_contains($says($command($A, 'regeln', [], null, ['channel_id' => ROOM2] + $fan)), 'Our rules'));
$is('broken settings are none', Access::rule(['on' => 1, 'roles' => 'x', 'wait' => 'y', 'name' => []]) === Access::RULE);

printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
