<?php

// Several bots of one panel, against the pretended Zrzur: adding, choosing and copying them, a language for each, their own commands, limits, cards,
// messages and log, and that nothing of one is seen or changed through another. See tests/run.sh.

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use ZrzurBot\Bot;
use ZrzurBot\Commands;
use ZrzurBot\Entry;
use ZrzurBot\Gateway;
use ZrzurBot\Link;
use ZrzurBot\Note;
use ZrzurBot\Own;
use ZrzurBot\Post;
use ZrzurBot\Rule;
use ZrzurBot\Send;
use ZrzurBot\Work;

require __DIR__.'/stage.php';

$base = '/api/admin/extensions/zrzurbot';
$slack = function () use ($admin): void {
    foreach (['bots'] as $kind) {
        foreach ([$admin->id, sha1((string) $admin->id)] as $who) {
            RateLimiter::clear("zrzurbot-$kind$who");
            RateLimiter::clear(md5("zrzurbot-$kind$who"));
        }
    }
};
/** Asks about one bot; null: the first. */
$of = fn (?Own $bot, string $method, string $path, array $body = []): array => $ask($admin, $method, $base.$path.($bot === null ? '' : "?bot=$bot->id"), $body);
$its = fn (array $made): array => array_column(store(fn (array &$all) => $all['bots'][$made['token']]['commands'] ?? []), null, 'name');

$part('adding one');
$is('only the first', count($got = $ask($admin, 'GET', "$base/bots")[1]['bots']) === 1 && $got[0]['id'] === null, $got);
$is('nobody else', $ask($helper, 'GET', "$base/bots")[0] === 403 && $ask($helper, 'POST', "$base/bots", ['token' => str_repeat('a', 30)])[0] === 403 && $ask(null, 'GET', "$base/bots")[0] >= 401);
foreach (['', 'x', str_repeat('a', 301), 'abc def ghi jkl mno pqr', ['x'], 'pretended_unknown_to_zrzur_at_all', null] as $wrong) {
    $slack();
    $is('no token '.json_encode($wrong), $ask($admin, 'POST', "$base/bots", ['token' => $wrong])[0] === 422);
}
$slack();
$is("not the first bot again", ($got = $ask($admin, 'POST', "$base/bots", ['token' => $token]))[0] === 422 && str_contains($got[2], 'already'), $got);
$made = $plus('3', 'Pförtner');
$got = $ask($admin, 'POST', "$base/bots", ['token' => $made['token'], 'label' => "  German\u{202E} team "]);
$german = Own::more()->first();
$is('added', $got[0] === 200 && $german !== null && $got[1]['which'] === $german->id && $got[1]['bot']['name'] === 'Pförtner', $got);
$is('its name here is plain', $german->label === 'German team', $german->label);
$is('the token is in no answer', ! str_contains($got[2], $made['token']) && ! str_contains($ask($admin, 'GET', "$base/bots")[2].$of($german, 'GET', '/state')[2], $made['token']));
$is('and encrypted in the table', ! str_contains((string) json_encode(DB::table('zrzurbot_bots')->get()), $made['token']) && Crypt::decryptString($german->token) === $made['token']);
$slack();
$is('not twice', ($got = $ask($admin, 'POST', "$base/bots", ['token' => $made['token']]))[0] === 422 && str_contains($got[2], 'already'), $got);
$again = 'pretended_'.bin2hex(random_bytes(24));
store(function (array &$all) use ($made, $again): void { $all['bots'][$again] = $all['bots'][$made['token']]; });
$is('nor with a new token of it', $ask($admin, 'POST', "$base/bots", ['token' => $again])[0] === 422 && Own::more()->count() === 1);
$is('nor as the first', $of(null, 'POST', '/bot', ['token' => $made['token'], 'api' => API])[0] === 422 && Bot::text('bot_id') === BOT);
$at = fn ($server, string $path = ''): string => "/api/client/servers/$server->uuidShort/extensions/zrzurbot$path";
$is("nor as a server's own", $ask($admin, 'POST', $at($survival, '/own/token'), ['token' => $made['token']])[0] === 422 && Own::query()->whereNotNull('server_id')->count() === 0);
$is('a bot that is not there is never the first one', $ask($admin, 'GET', "$base/state?bot=999999")[0] === 404 && $ask($admin, 'GET', "$base/state?bot=x")[0] === 404 && $ask($admin, 'GET', "$base/state?bot[]=1")[0] === 404 && $ask($admin, 'GET', "$base/state?bot=")[0] === 404);

$part('its chat server and commands');
$is('one it is not in', $of($german, 'POST', '/server', ['server' => CHAT])[0] === 422);
$got = $of($german, 'POST', '/server', ['server' => $made['chat']]);
$is('its chat server', $got[0] === 200 && $got[1]['server']['id'] === $made['chat'], $got);
$is('the first has kept its own', Bot::text('server_id') === CHAT && Bot::text('token') === $token);
$is('all commands of the panel', array_key_exists('servers', $its($made)) && array_key_exists('status', $its($made)), array_keys($its($made)));
$german->refresh();
$is('they are known to be there', $of($german, 'GET', '/state')[1]['commands'] === true);

$part('a language for each');
$look = ['name' => 'Tor', 'colour' => '#336699', 'language' => 'de', 'fixed' => true, 'owners' => false, 'channels' => []];
$got = $of($german, 'PUT', '/look', $look);
$is('German for everybody', $got[0] === 200 && $got[1]['language'] === 'de' && $got[1]['fixed'] === true, $got);
$is('and its first message is offered in German', $of($german->fresh(), 'GET', '/home')[1]['begin']['text'] === trans('ext-zrzurbot::ui.begin_text', [], 'de') && trans('ext-zrzurbot::ui.begin_text', [], 'de') !== trans('ext-zrzurbot::ui.begin_text', [], 'en'));
$german->refresh();
$is('the first is as it was', $of(null, 'GET', '/state')[1]['fixed'] === false && Bot::shownName() === '' && Bot::cardColour() === '');
$got = $command($A, 'servers', [], $german);
$is('an English person hears German', str_contains($says($got), 'Deine Server'), $got);
$got = $command($S, 'help', [], $german, ['locale' => 'ar']);
$is('and an Arabic one', preg_match('/\p{Arabic}/u', $says($got)) === 0 && preg_match('/\b(dein|du|mit)\b/iu', $says($got)) === 1, $got);
$is('the first answers in theirs', preg_match('/\p{Arabic}/u', $says($command($S, 'help', [], null, ['locale' => 'ar']))) === 1);
$commands = $its($made);
$is('its commands are in German only', array_all($commands, fn ($one) => ! array_key_exists('description_localizations', $one)) && preg_match('/[äöüß]|Server/u', json_encode(array_column($commands, 'description'), JSON_UNESCAPED_UNICODE)) === 1, array_column($commands, 'description'));
$is('those of the first in all', count(Own::as(null, Commands::all(...))[0]['description_localizations'] ?? []) >= 5);
foreach (['language' => 'xx', 'fixed' => 'maybe', 'colour' => 'red'] as $key => $wrong) {
    $is("look: $key", $of($german, 'PUT', '/look', [$key => $wrong] + $look)[0] === 422);
}

$part('limits and rules of each');
$got = $of($german, 'PUT', '/limits', ['channels' => [$made['room']], 'roles' => [], 'actions' => ['start'], 'address' => false]);
$is('limits', $got[0] === 200 && $got[1]['limits']['actions'] === ['start'], $got);
$german->refresh();
$is('not for the first', $of(null, 'GET', '/state')[1]['limits']['channels'] === [] && in_array('stop', Bot::actions(), true));
$is('not in another channel', ! str_contains($says($command($A, 'servers', [], $german)), 'Deine Server') && str_contains($says($command($A, 'servers', [], $german, ['channel_id' => $made['room']])), 'Deine Server'));
$is('what it may not do', ! in_array('y:stop:'.$mine, $buttons($command($A, 'server', ['server' => $mine], $german, ['channel_id' => $made['room']])), true));
$is('a forged press neither', ($got = $click($A, "y:stop:$mine", [], $german, ['channel_id' => $made['room']])) && ! str_contains((string) json_encode($got['components'] ?? []), "a:stop:$mine"), $got);
$is('not from the chat server of the first', ! str_contains($says($command($A, 'servers', [], $german, ['server_id' => CHAT, 'channel_id' => $made['room']])), 'Deine Server'));
$is('nor the first from there', ! str_contains($says($command($A, 'servers', [], null, ['server_id' => $made['chat']])), 'Your servers'));
$rules = array_fill_keys(Bot::COMMANDS, ['on' => true, 'roles' => [], 'channels' => []]);
$got = $of($german, 'PUT', '/commandrules', ['rules' => ['console' => ['on' => false, 'roles' => [], 'channels' => []]] + $rules]);
$is('no console here', $got[0] === 200 && ! isset($its($made)['console']) && Bot::commandRule('console')['on'], $got);
$of($german, 'PUT', '/limits', ['channels' => [], 'roles' => [], 'actions' => ['start', 'stop'], 'address' => false]);

$part('cards and messages of each');
$card = ['server' => $lobby->uuidShort, 'card' => true, 'address' => false, 'every' => 5, 'alerts' => []];
$got = $of($german, 'POST', '/posts', ['channel' => $made['room']] + $card);
$post = Post::query()->where('own_id', $german->id)->first();
$is('a card', in_array($got[0], [200, 201], true) && $post?->message_id !== null, $got);
($zrzur('wrong') ?? []) === [] || print json_encode($zrzur('wrong'))."\n";
$is('not where it cannot see', $of($german, 'POST', '/posts', ['channel' => ROOM] + $card)[0] === 422);
$is('the first does not list it', $of(null, 'GET', '/posts')[1] === []);
foreach ([['PUT', "/posts/$post?->id", $card], ['POST', "/posts/$post?->id/again", []], ['DELETE', "/posts/$post?->id", []]] as [$method, $path, $body]) {
    $is("nor change it: $method", $of(null, $method, $path, $body)[0] === 404);
}
$says_there = store(fn (array &$all) => $all['messages'][$post->message_id] ?? null);
$is('in its colour', strtoupper($says_there['embeds'][0]['colour'] ?? '') === '#336699', $says_there);
$rule = ['name' => 'Trouble', 'enabled' => true, 'events' => ['created'], 'channel' => $made['room'], 'use_webhook' => false, 'webhook' => '', 'mention' => '', 'quiet_from' => null, 'quiet_to' => null, 'timezone' => 'UTC', 'bundle' => false, 'text' => null, 'scope' => ['servers' => [], 'eggs' => [], 'nodes' => []]];
$got = $of($german, 'POST', '/rules', $rule);
$kept = Rule::query()->where('own_id', $german->id)->first();
$is('a message rule', $got[0] < 300 && $kept !== null, $got);
$is('only on its own list', $of(null, 'GET', '/rules')[1] === [] && count($of($german, 'GET', '/rules')[1]) === 1);
$is('nobody takes it from there', $of(null, 'DELETE', "/rules/$kept?->id")[0] === 404 && $of(null, 'PUT', "/rules/$kept?->id", $rule)[0] === 404 && $of(null, 'POST', "/rules/$kept?->id/test")[0] === 404);
$before = count($zrzur('messages'));
$got = $of($german, 'POST', "/rules/$kept?->id/test");
Send::run();
$new = array_slice($zrzur('messages'), $before);
$is('it writes through its bot', $got[0] < 300 && count($new) === 1 && end($new)['channel'] === $made['room'], [$got, $new]);

$part('messages with buttons');
$german->refresh();
$note = fn (array $more = []): array => $more + ['channel' => $made['room'], 'title' => 'Willkommen', 'text' => "Hallo **alle** @everyone\nzweite Zeile", 'colour' => '', 'image' => 'https://example.test/bild.png', 'roles' => [], 'buttons' => [
    ['kind' => 'servers', 'label' => '', 'style' => 'Primary', 'value' => ''], ['kind' => 'server', 'label' => 'Survival', 'style' => 'Success', 'value' => $mine], ['kind' => 'link', 'label' => '', 'style' => 'Secondary', 'value' => ''],
    ['kind' => 'help', 'label' => '', 'style' => 'Secondary', 'value' => ''], ['kind' => 'status', 'label' => '', 'style' => 'Secondary', 'value' => ''], ['kind' => 'text', 'label' => 'Regeln', 'style' => 'Danger', 'value' => "Sei nett.\n@everyone"],
    ['kind' => 'url', 'label' => 'Seite', 'style' => 'Primary', 'value' => 'https://example.test/x']]];
$got = $of($german, 'POST', '/notes', $note());
$one = Note::query()->where('own_id', $german->id)->first();
$is('written', $got[0] === 200 && $one?->message_id !== null && $one->problem === null && $got[1]['notes'][0]['shown'] === true, $got);
$there = fn (?string $id = null): ?array => store(fn (array &$all) => $all['messages'][$id ?? $one->message_id] ?? null);
$is('in its colour, with the picture, calling nobody', ($got = $there()) && strtoupper($got['embeds'][0]['colour']) === '#336699' && $got['embeds'][0]['image_url'] === 'https://example.test/bild.png' && ! str_contains($got['embeds'][0]['description'], '@everyone') && $got['channel'] === $made['room'], $got);
$is('two rows, the names in German', array_map(fn ($row) => count($row['components']), $got['components']) === [5, 2] && $got['components'][0]['components'][0]['label'] === 'Meine Server' && $got['components'][1]['components'][1]['url'] === 'https://example.test/x', $got['components']);
$room = ['channel_id' => $made['room'], 'message_ephemeral' => false];
$press = fn (string $who, int $at, array $more = [], ?Own $bot = null): array => $click($who, "f:$one->id:$at", [], $bot ?? $german, $more + $room);
$is('my servers', ($got = $press($A, 0)) && str_contains($says($got), 'Deine Server') && $got['type'] === 'DeferredMessage' && $got['ephemeral'] === true, $got);
$is('one server', str_contains($says($got = $press($A, 1)), 'Survival') && $buttons($got) !== [], $got);
$is('with the rights of who presses', ! str_contains($says($got = $press($N, 1)), 'Survival') && $buttons($got) === ['li'], $got);
$is('somebody of another server neither', ! str_contains($says($got = $press($S, 1)), 'cpu') && ! array_filter($buttons($got), fn ($id) => str_starts_with($id, 'a:')), $got);
$is('connecting', str_contains((string) json_encode($press($N, 2)['components'] ?? []), 'link#code='));
$is('help', str_contains($says($press($A, 3)), '/server'));
$is('the state of the panel is for administrators', ! str_contains($says($press($S, 4)), 'Survival') && $says($press($S, 4)) !== $says($press($A, 4)));
$got = $press($N, 5);
$is('its own answer, to one person only', $got['type'] === 'Message' && $got['ephemeral'] === true && str_starts_with($got['content'], 'Sei nett.') && ! str_contains($got['content'], '@everyone'), $got);
foreach (["f:$one->id:6", "f:$one->id:7", "f:$one->id:-1", "f:$one->id:", "f:$one->id", 'f:', 'f:0:0', "f:$one->id:0x", 'f:999999:0', "f: $one->id:0", "f:$one->id:0:1"] as $id) {
    $got = $click($N, $id, [], $german, $room);
    $is("forged $id", $id === "f:$one->id:0:1" || (str_contains($got['content'], 'Bot') && $got['type'] === 'Message'), $got);
}
$got = $chat($N, 'Component', ['component' => ['custom_id' => "f:$one->id:5", 'values' => []], 'message_ephemeral' => false], ['channel_id' => ROOM], null);
$is('nor through the first', ! str_contains($got['content'], 'nett'), $got);
$is('nor in another channel', ! str_contains($press($N, 5, ['channel_id' => ROOM])['content'], 'nett'));
$is('nor in private', ! str_contains($press($N, 5, ['server_id' => null])['content'], 'nett'));
$is('the first neither lists nor changes it', $of(null, 'GET', '/notes')[1]['notes'] === [] && $of(null, 'PUT', "/notes/$one->id", $note())[0] === 404 && $of(null, 'DELETE', "/notes/$one->id")[0] === 404 && $of(null, 'POST', "/notes/$one->id/again")[0] === 404);
$is('for administrators only', $ask($helper, 'GET', "$base/notes?bot=$german->id")[0] === 403 && $ask($helper, 'POST', "$base/notes?bot=$german->id", $note())[0] === 403);
$got = $of($german, 'PUT', "/notes/$one->id", $note(['roles' => [ROLE], 'title' => 'Neu']));
$is('changed in its place', $got[0] === 200 && $there()['embeds'][0]['title'] === 'Neu' && $there()['edits'] === 1 && count($got[1]['notes']) === 1, $got);
$is('a role it needs', str_contains($press($N, 5, ['member' => ['roles' => []]])['content'], 'Rolle') && str_contains($press($N, 5)['content'], 'nett'));
foreach ([['channel' => ROOM], ['channel' => 'x'], ['title' => str_repeat('a', 201)], ['text' => str_repeat('a', 4001)], ['title' => '', 'text' => '', 'image' => ''], ['colour' => 'red'], ['image' => 'javascript:alert(1)'], ['image' => 'file:///etc/passwd'], ['image' => 'https://'], ['roles' => ['01R0E0000000000000000000ZZ']], ['roles' => 'x'],
    ['buttons' => array_fill(0, 11, ['kind' => 'help', 'label' => '', 'style' => 'Primary', 'value' => ''])], ['buttons' => [['kind' => 'console', 'label' => '', 'style' => 'Primary', 'value' => '']]], ['buttons' => [['kind' => 'help', 'label' => '', 'style' => 'Link', 'value' => '']]],
    ['buttons' => [['kind' => 'server', 'label' => '', 'style' => 'Primary', 'value' => 'nothere1']]], ['buttons' => [['kind' => 'text', 'label' => '', 'style' => 'Primary', 'value' => ' ']]], ['buttons' => [['kind' => 'url', 'label' => '', 'style' => 'Primary', 'value' => 'javascript:alert(1)']]],
    ['buttons' => [['kind' => ['help'], 'label' => '', 'style' => 'Primary', 'value' => '']]], ['buttons' => ['x']], ['buttons' => ['a' => ['kind' => 'help', 'label' => '', 'style' => 'Primary', 'value' => '']]]] as $wrong) {
    $is('refused '.mb_substr((string) json_encode($wrong), 0, 90), $of($german, 'POST', '/notes', $note($wrong))[0] === 422 && Note::query()->count() === 1);
}
$of($german, 'PUT', '/commandrules', ['rules' => ['status' => ['on' => false, 'roles' => [], 'channels' => []], 'console' => ['on' => false, 'roles' => [], 'channels' => []]] + $rules]);
$is('no button for a command that is off', ($got = $of($german->fresh(), 'POST', '/notes', $note()))[0] === 422, $got);
$is('and one that is there already says so', str_contains($press($A, 4, [], $german->fresh())['content'], 'aus'), $press($A, 4, [], $german->fresh()));
$of($german->fresh(), 'PUT', '/commandrules', ['rules' => ['console' => ['on' => false, 'roles' => [], 'channels' => []]] + $rules]);
$of($german->fresh(), 'PUT', '/limits', ['channels' => ['01R00M0000000000000000000Z'], 'roles' => [], 'actions' => ['start', 'stop'], 'address' => false]);
$is('nor where the commands may not be used', $of($german->fresh(), 'POST', '/notes', $note())[0] === 422);
$of($german->fresh(), 'PUT', '/limits', ['channels' => [], 'roles' => [], 'actions' => ['start', 'stop'], 'address' => false]);
$german->refresh();
store(function (array &$all) use ($one): void { unset($all['messages'][$one->message_id]); });
$got = $of($german, 'PUT', "/notes/$one->id", $note());
$is('somebody deleted it in the chat', $got[1]['notes'][0]['problem'] === 'gone', $got);
Artisan::call('zrzurbot:watch');
$is('it does not come back by itself', $one->fresh()->problem === 'gone');
$got = $of($german, 'POST', "/notes/$one->id/again");
$one->refresh();
$is('but when it is asked for', $got[1]['notes'][0]['problem'] === null && $there() !== null, $got);

// A message still to be written is a reason to look around, also where no card stands.
Artisan::call('zrzurbot:watch');
DB::beginTransaction();
Post::query()->delete();
$is('nothing waits, nobody looks', ! Work::watch());
$one->update(['message_id' => null, 'problem' => null, 'retry_at' => null]);
$is('a message waits without a card', Work::watch());
$one->update(['problem' => 'gone']);
$is('not for one somebody deleted', ! Work::watch());
DB::rollBack();
$one->refresh();
// Updated, taken back and updated again within the hour: what the version before had tried does not hold this one up.
$was = Bot::text('commands');
Cache::put('zrzurbot:commands-try', true, 3600);
foreach (['as the version before had them', 'and once more'] as $when) {
    Bot::settings()->set('commands', 'before');
    Artisan::call('zrzurbot:watch');
    $is("commands read again, $when", Bot::text('commands') === $was, Bot::text('commands'));
}
// byp remove: the listener that still runs finds its extension gone. Its tables are gone too, so it must not ask them.
$folder = config('extensions.directory');
config(['extensions.directory' => '/tmp/nothing-installed']);
// The requests behind a page know no language of their own: a no is still in the one of the person who reads it.
$spoken = $admin->language;
DB::table('users')->where('id', $admin->id)->update(['language' => 'de']);
$got = $ask($admin, 'GET', "$base/state?bot=999999");
$is('a no in German for a German', str_contains((string) json_encode($got[1], JSON_UNESCAPED_UNICODE), trans('ext-zrzurbot::ui.no_gone', [], 'de')), $got[1]);
DB::table('users')->where('id', $admin->id)->update(['language' => $spoken]);
DB::enableQueryLog();
DB::flushQueryLog();
$seen = (new ReflectionMethod(Gateway::class, 'survey'))->invoke(null, false, false);
$is('a removed one tells its listener to end, without asking its tables', $seen['on'] === false && ! str_contains((string) json_encode(DB::getQueryLog()), 'zrzurbot_'), DB::getQueryLog());
DB::disableQueryLog();
config(['extensions.directory' => $folder]);

$part('a button that gives a role');
$fan = '01R0E00000000000000000000F';
$boss = '01R0E00000000000000000000B';
$bots_own = '01R0E00000000000000000000C';
$set = fn (string $token, callable $change) => store(function (array &$all) use ($token, $change): void { $change($all['bots'][$token]); });
$set($made['token'], function (array &$bot) use ($fan, $boss, $bots_own): void {
    $bot['server']['roles'] += [$fan => ['name' => 'Fan', 'permissions' => ['a' => 1 << 22, 'd' => 0]], $boss => ['name' => 'Boss', 'permissions' => ['a' => 1 << 46, 'd' => 0]], $bots_own => ['name' => 'Bot', 'permissions' => ['a' => 0, 'd' => 0], 'owner' => $bot['me']['_id']]];
});
$gives = fn (string $role): array => $note(['buttons' => [['kind' => 'role', 'label' => 'Fan', 'style' => 'Success', 'value' => $role]]]);
$places = array_column($of($german, 'GET', '/places')[1]['roles'], 'givable', 'id');
$is('which roles a button may give', $places[$fan] === true && $places[$boss] === false && $places[$bots_own] === false, $places);
foreach ([$boss, $bots_own, '01R0E0000000000000000000ZZ', ''] as $wrong) {
    $is("not $wrong", $of($german, 'PUT', "/notes/$one->id", $gives($wrong))[0] === 422);
}
$is('saved', ($got = $of($german, 'PUT', "/notes/$one->id", $gives($fan)))[0] === 200, $got);
$worn = fn (): array => $zrzur('member_roles')[$N] ?? [];
store(function (array &$all) use ($N): void { $all['member_roles'][$N] = [ROLE]; });
$is('the bot may not', str_contains($says($got = $press($N, 0)), 'zuzuweisen') && $worn() === [ROLE], $got);
$set($made['token'], function (array &$bot): void { $bot['assign'] = true; });
$is('given, beside what they have', str_contains($says($got = $press($N, 0)), '**Fan**') && $worn() === [ROLE, $fan], [$got, $worn()]);
$is('and taken back', str_contains($says($got = $press($N, 0)), 'nicht mehr') && $worn() === [ROLE], [$got, $worn()]);
$set($made['token'], function (array &$bot) use ($fan): void { $bot['server']['roles'][$fan]['permissions']['a'] = 1 << 7; });
$is('not once it may remove people', str_contains($says($got = $press($N, 0)), 'Team') && $worn() === [ROLE], [$got, $worn()]);
$of($german, 'PUT', "/notes/$one->id", $note());

$part('known by signing in, without the number');
final class PretendedSignin
{
    /** @var array<int, string> */
    public static array $links = [];

    public static function of(Pterodactyl\Models\User $user): ?array
    {
        return isset(self::$links[$user->id]) ? ['id' => self::$links[$user->id], 'name' => 'pixel'] : null;
    }

    public static function user(string $zrzur): ?Pterodactyl\Models\User
    {
        // As if the sign-in was linked after the code was made: the chat did not know them yet.
        return null;
    }

    public static function way(): ?array
    {
        return ['slug' => 'zrzur', 'label' => 'Sign in with Zrzur'];
    }
}
app()->instance('zrzurbot.signin', PretendedSignin::class);
$own = '/api/client/extensions/zrzurbot';
Link::query()->where('user_id', $helper->id)->delete();
$code = function (?Own $bot = null) use ($command, $N, $made): string {
    $got = $command($N, 'link', [], $bot, $bot === null ? [] : ['channel_id' => $made['room']]);

    return preg_match('/link#code=(\w{48})/', (string) json_encode($got['components'] ?? [], JSON_UNESCAPED_SLASHES), $found) === 1 ? $found[1] : '';
};
$key = $code($german);
$got = $ask($helper, 'POST', "$own/look", ['code' => $key]);
$is('not known yet, but there is a way', $got[1]['known'] === false && $got[1]['signin'] === 'Sign in with Zrzur', $got);
for ($i = 0; $i < 5; $i++) {
    $is('no number is no yes', $ask($helper, 'POST', "$own/link", $i % 2 ? ['code' => $key] : ['code' => $key, 'number' => ''])[0] === 422);
}
$is('and the link is not used up by that', $ask($helper, 'POST', "$own/look", ['code' => $key])[0] === 200);
PretendedSignin::$links = [$helper->id => '01PERS0N0000000000000000XX'];
$is('somebody who signs in with another account', $ask($helper, 'POST', "$own/look", ['code' => $key])[1]['known'] === false && $ask($helper, 'POST', "$own/link", ['code' => $key])[0] === 409);
PretendedSignin::$links = [$helper->id => $N];
$got = $ask($helper, 'POST', "$own/look", ['code' => $key]);
$is('known', $got[1]['known'] === true && $got[1]['signin'] === null, $got);
$is('only this person', $ask($stranger, 'POST', "$own/look", ['code' => $key])[1]['known'] === false);
$got = $ask($helper, 'POST', "$own/link", ['code' => $key]);
$is('connected without the number', $got[0] === 200 && Link::query()->where('user_id', $helper->id)->value('zrzur_id') === $N, $got);
$is('the code is used up', $ask($helper, 'POST', "$own/look", ['code' => $key])[0] === 404);
$is('not signed in', $ask(null, 'POST', "$own/link", ['code' => $key])[0] >= 401);
Link::query()->where('user_id', $helper->id)->delete();
Link::query()->create(['user_id' => $helper->id, 'zrzur_id' => $H, 'name' => 'pixel']);
app()->forgetInstance('zrzurbot.signin');

$part('taking over from another');
$other = $plus('4', 'Portier');
$slack();
$french = Own::query()->find($ask($admin, 'POST', "$base/bots", ['token' => $other['token'], 'label' => 'French'])[1]['which']);
$of($french, 'POST', '/server', ['server' => $other['chat']]);
$of($german, 'PUT', '/limits', ['channels' => [$made['room']], 'roles' => [ROLE], 'actions' => ['start'], 'address' => true]);
$got = $ask($admin, 'POST', "$base/bots/$french->id/copy", ['from' => $german->id]);
$is('language, look and actions', $got[0] === 200 && $got[1]['language'] === 'de' && $got[1]['fixed'] && $got[1]['limits']['actions'] === ['start'] && $got[1]['look']['colour'] === '#336699', $got);
$is('no channels or roles of another chat server', $got[1]['limits']['channels'] === [] && $got[1]['limits']['roles'] === [], $got);
$is('its commands too', $got[1]['command_rules']['console']['on'] === false && ! isset($its($other)['console']));
$is('its own chat server and token stay', $got[1]['server']['id'] === $other['chat'] && Crypt::decryptString($french->fresh()->token) === $other['token'] && $french->fresh()->bot_id === $other['bot']);
$is('from the first', ($got = $ask($admin, 'POST', "$base/bots/$french->id/copy", ['from' => null]))[0] === 200 && $got[1]['fixed'] === false && isset($its($other)['console']), $got);
foreach ([$french->id, 999999, 'x'] as $wrong) {
    $is('not from '.json_encode($wrong), $ask($admin, 'POST', "$base/bots/$french->id/copy", ['from' => $wrong])[0] >= 404);
}
$survivor = $plus('5', 'Survivor');
$ask($admin, 'POST', $at($survival, '/own/token'), ['token' => $survivor['token']]);
$small = Own::of($survival);
$is("a server's own bot is none of these", $small !== null && $ask($admin, 'GET', "$base/state?bot=$small->id")[0] === 404 && $ask($admin, 'PUT', "$base/bots/$small->id", ['label' => 'x', 'enabled' => false])[0] === 404
    && $ask($admin, 'POST', "$base/bots/$french->id/copy", ['from' => $small->id])[0] === 404 && $ask($admin, 'POST', "$base/bots/$small->id/copy", ['from' => null])[0] === 404 && count($ask($admin, 'GET', "$base/bots")[1]['bots']) === 3);
$small?->away();

$part('on and off, another token');
$is('running', count(Own::running()) === 2);
$got = $ask($admin, 'PUT', "$base/bots/$german->id", ['label' => 'Deutsch', 'enabled' => false]);
$is('its message left the chat', $there() === null && $one->fresh()->message_id === null);
$is('off', $got[0] === 200 && $got[1]['bots'][1]['state'] === 'off' && $its($made) === [] && count(Own::running()) === 1, $got);
$is('what is set stays', $german->fresh()->label === 'Deutsch' && Post::query()->where('own_id', $german->id)->exists() && $german->fresh()->language === 'de');
$ask($admin, 'PUT', "$base/bots/$german->id", ['label' => 'Deutsch', 'enabled' => true]);
$is('on again', count(Own::running()) === 2 && $german->fresh()->mark === '');
// Zrzur takes ten messages in ten seconds, and this test has just written many.
sleep(11);
Artisan::call('zrzurbot:watch');
$one->refresh();
$is('and its message is back', $one->message_id !== null && $there() !== null, $one->toArray());
$post->refresh();
$is('a token of another bot', ($got = $of($german->fresh(), 'POST', '/bot', ['token' => $survivor['token']]))[0] === 422 && str_contains($got[2], 'another bot'), $got);
$got = $of($german->fresh(), 'POST', '/bot', ['token' => $again, 'api' => 'http://127.0.0.1:9999']);
$is('a new one of the same, at the same Zrzur', $got[0] === 200 && Crypt::decryptString($german->fresh()->token) === $again && $german->fresh()->api === API && $german->fresh()->chat_id === $made['chat'], $got);
foreach (['secret', 'portal', 'owners', 'own', 'links'] as $path) {
    $was = Bot::settings()->all();
    $of($german->fresh(), 'PUT', "/$path", []);
}
$is('what belongs to the first is not changed through it', $of($german->fresh(), 'PUT', '/look', ['owners' => true, 'channels' => [$made['room']]] + $look)[0] === 200 && ! Bot::ownersMay(), Bot::ownersMay());

$part('no more than there may be');
$rows = [];
for ($i = Own::more()->count(); $i < Own::MORE; $i++) {
    $rows[] = ['bot_id' => sprintf('01ZB0TMANY000000000000%04d', $i), 'token' => Crypt::encryptString("none$i"), 'token_hash' => Own::hash("none$i"), 'api' => API, 'app' => '', 'name' => "Many $i", 'avatar' => '', 'label' => '', 'enabled' => false, 'language' => 'en', 'chat_name' => '', 'mark' => '', 'created_at' => now(), 'updated_at' => now()];
}
DB::table('zrzurbot_bots')->insert($rows);
$slack();
$is('full', ($got = $ask($admin, 'POST', "$base/bots", ['token' => $plus('6', 'Late')['token']]))[0] === 422 && str_contains($got[2], 'as many bots'), $got);
$is("server bots are counted apart", $of(null, 'GET', '/state')[1]['own_bots']['count'] === 0);
DB::table('zrzurbot_bots')->whereIn('token_hash', array_column($rows, 'token_hash'))->delete();

$part('taking one away');
$messages = count($zrzur('messages'));
$links = Link::query()->count();
// Its connection is in trouble at that moment, as when the listener could not reach Zrzur a second ago: writing works all the same.
Own::query()->whereKey($french->id)->update(['problem' => 'silent']);
$from = microtime(true);
$got = $of($french->fresh(), 'DELETE', '/bot');
$answered = microtime(true) - $from;
$row = Own::query()->find($french->id);
$left = array_keys($its($other));
// Two things on their own, each with its times: a wrong one names its cause.
$puts = fn (): array => array_map(fn (array $one): string => sprintf('%+.3f s: %d commands', $one[0] - $from, $one[2]), array_values(array_filter($zrzur('puts') ?? [], fn (array $one): bool => $one[1] === $french->bot_id)));
$is('taken away', $got[0] === 204, $got);
$is('its row is gone', $row === null, ['answered after' => $answered, 'row' => $row?->only(['id', 'enabled', 'problem', 'updated_at']), 'commands' => $puts()]);
$is('its commands are gone', $left === [], ['answered after' => $answered, 'left' => $left, 'commands' => $puts(), 'last requests' => array_slice($zrzur('log') ?? [], -12)]);
sleep(2);
$is('and stay gone', $its($other) === [], ['commands' => $puts()]);
$is('the others stay, and the people', Bot::ready() && Own::query()->find($german->id) !== null && Link::query()->count() === $links);
// The first is disconnected: the others go on.
$got = $of(null, 'DELETE', '/bot');
$is('without the first', $got[0] === 204 && ! Bot::ready() && count(Own::running()) === 1 && Link::query()->count() === $links && Rule::query()->whereKey($kept->id)->exists(), $got);
$is('it still answers', str_contains($says($command($A, 'servers', [], $german->fresh(), ['channel_id' => $made['room']])), 'Deine Server'));
$is('and one can come back to the first', array_column($ask($admin, 'GET', "$base/bots")[1]['bots'], 'id') === [null, $german->id]);
$got = $of($german->fresh(), 'DELETE', '/bot');
$is('the last', $got[0] === 204 && Own::query()->count() === 0 && ! isset($zrzur('messages')[$post->message_id]) && ! Rule::query()->whereKey($kept->id)->exists(), $got);
$is('and its message', $there() === null && Note::query()->count() === 0);
$is('nothing left', $ask($admin, 'GET', "$base/bots")[1]['bots'] === []);
$sub->delete();

$is('Zrzur would have taken everything', ($zrzur('wrong') ?? []) === [], $zrzur('wrong'));
printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
