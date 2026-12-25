<?php

// Messages about what happens on the panel: rules, the queue, retries, the log and who may use the routes. See tests/run.sh.

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use ZrzurBot\AdminController;
use ZrzurBot\Bot;
use ZrzurBot\Entry;
use ZrzurBot\Events;
use ZrzurBot\Link;
use ZrzurBot\Rule;
use ZrzurBot\Send;
use ZrzurBot\Tell;

require '/app/vendor/autoload.php';
require __DIR__.'/zrzur.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
foreach ([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class] as $class) {
    $app->bind($class, fn () => new class { public function handle($r, $next) { return $next($r); } });
}
// Jobs would be done by the panel's own worker, which does not see this file's pretended Zrzur settings in time.
config(['queue.default' => 'null']);

const API = 'http://127.0.0.1:9177';
const BOT = '01ZB0T000000000000000000AA';
const CHAT = '01SERVER0000000000000000AA';
const ROOM = '01R00M0000000000000000000A';
const ROOM2 = '01R00M0000000000000000000B';
const CLOSED = '01R00M0000000000000000000C';
const HOOK = '01H00K0000000000000000000A';
const PERSON = '01PERS0N0000000000000000FF';

$good = $bad = 0;
$is = function (string $name, bool $fine, mixed $got = null) use (&$good, &$bad): void {
    $fine ? $good++ : $bad++;
    if (! $fine) {
        echo "WRONG $name  ".mb_substr(is_string($got) ? $got : (string) json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 700)."\n";
    }
};
$part = fn (string $name) => print "- $name\n";
$token = 'pretended_'.bin2hex(random_bytes(24));
$key = bin2hex(random_bytes(20));
store(function (array &$all) use ($token, $key): void {
    $all = [
        'token' => $token, 'me' => ['_id' => BOT, 'username' => 'Gatekeeper', 'bot' => ['owner' => '01WNER00000000000000000000']],
        'server' => ['_id' => CHAT, 'name' => 'Pixel Friends', 'owner' => '01WNER00000000000000000000', 'default_permissions' => (1 << 20) | (1 << 22), 'roles' => [], 'channels' => [
            ['channel_type' => 'TextChannel', '_id' => ROOM, 'name' => 'servers'], ['channel_type' => 'TextChannel', '_id' => ROOM2, 'name' => 'announcements', 'default_permissions' => ['a' => 0, 'd' => 1 << 22]],
            ['channel_type' => 'TextChannel', '_id' => CLOSED, 'name' => 'closed', 'closed' => true],
        ]],
        'hooks' => [HOOK => $key], 'messages' => [], 'interactions' => [], 'log' => [],
    ];
});
$zrzur = fn (string $name): mixed => store(fn (array &$all): mixed => $all[$name] ?? null);
$set = fn (string $name, mixed $value) => store(function (array &$all) use ($name, $value): void { $all[$name] = $value; });
$texts = fn (): array => array_values(array_map(fn (array $one): string => $one['content'] ?? '', (array) $zrzur('messages')));
$empty = function () use ($set): void { $set('messages', []); $set('hooked', []); $set('wrote', []); $set('once', []); Entry::query()->delete(); };

$admin = User::query()->where('username', 'admin')->firstOrFail();
$survival = Server::query()->with(['node', 'egg'])->where('name', 'Survival')->firstOrFail();
$lobby = Server::query()->with(['node', 'egg'])->where('name', 'Lobby')->firstOrFail();
$friend = $lobby->user;
User::query()->whereIn('username', ['zbothelper', 'zbotstranger'])->delete();
$person = function (string $name) use ($friend): User {
    $new = $friend->replicate(['uuid']);
    $new->forceFill(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'username' => $name, 'email' => "$name@example.test", 'root_admin' => false, 'external_id' => null])->save();

    return $new;
};
$helper = $person('zbothelper');
$stranger = $person('zbotstranger');
$sub = $lobby->subusers()->create(['user_id' => $helper->id, 'permissions' => ['websocket.connect']]);
$private = Bot::privateNetwork();

$straight = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel): array {
    $request = Request::create($path, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    Bot::settings()->all();
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $answer = $kernel->handle($request);
    config(['queue.default' => 'null']);

    return [$answer->getStatusCode(), json_decode((string) $answer->getContent(), true), (string) $answer->getContent()];
};
$ask = function (?User $user, string $method, string $path, array $body = []) use ($straight): array {
    $got = $straight($user, $method, $path, $body);
    // Another test on the same panel may hold every new account back for a moment (Pages, until a page is agreed to). That no is not from this extension.
    for ($i = 0; $i < 150 && $user !== null && $got[0] === 403 && $straight($user, 'GET', '/api/client')[0] === 403; $i++) {
        $i === 0 && print "  waiting: the panel holds all new accounts back\n";
        sleep(2);
        $got = $straight($user, $method, $path, $body);
    }

    return $got;
};
register_shutdown_function(function () use ($helper, $stranger, $sub, $private): void {
    AdminController::clear();
    ApiKey::query()->where('memo', 'zbot test')->delete();
    $sub->delete();
    $helper->delete();
    $stranger->delete();
    Bot::settings()->set('private_network', $private);
    @unlink(STORE);
});
AdminController::clear();
Bot::settings()->set('private_network', true);
$base = '/api/admin/extensions/zrzurbot';
$ask($admin, 'POST', "$base/bot", ['token' => $token, 'api' => API]);
$got = $ask($admin, 'POST', "$base/server", ['server' => CHAT]);
$is('set up', $got[0] === 200, $got[2]);

$rule = fn (array $more = []): array => $more + ['name' => 'All', 'enabled' => true, 'events' => ['created', 'suspended'], 'channel' => ROOM, 'webhook' => '', 'use_webhook' => false,
    'mention' => '', 'quiet_from' => null, 'quiet_to' => null, 'timezone' => 'UTC', 'bundle' => false, 'text' => null, 'scope' => ['servers' => [], 'eggs' => [], 'nodes' => []]];
$hook = API.'/webhooks/'.HOOK.'/'.$key;

$part('who may use the routes');
$routes = [['GET', '/rules'], ['POST', '/rules'], ['PUT', '/rules/1'], ['DELETE', '/rules/1'], ['POST', '/rules/1/test'], ['POST', '/preview'], ['GET', '/choices'], ['GET', '/log'], ['POST', '/log/1/again'], ['DELETE', '/log'], ['PUT', '/commandrules'], ['PUT', '/look']];
foreach ($routes as [$method, $path]) {
    $a = $ask(null, $method, "$base$path")[0];
    $b = $ask($friend, $method, "$base$path")[0];
    $is("$method $path refuses guest and others", $a === 401 && $b === 403, [$a, $b]);
}

$part('rules are checked');
$is('made', $ask($admin, 'POST', "$base/rules", $rule())[0] === 200);
foreach (['unknown event' => ['events' => ['nope']], 'no events' => ['events' => []], 'channel the bot does not see' => ['channel' => '01R00M0000000000000000000Z'],
    'another address' => ['use_webhook' => true, 'webhook' => 'https://example.com/webhooks/'.HOOK.'/'.$key], 'private address' => ['use_webhook' => true, 'webhook' => 'http://169.254.169.254/webhooks/'.HOOK.'/'.$key],
    'half quiet' => ['quiet_from' => '22:00'], 'bad mention' => ['mention' => 'here'], 'long text' => ['text' => str_repeat('a', 501)], 'servers that are gone' => ['scope' => ['servers' => ['nothing'], 'eggs' => [], 'nodes' => []]]] as $why => $change) {
    $got = $ask($admin, 'POST', "$base/rules", $rule($change));
    $is("refused: $why", $got[0] === 422, $got);
}
$got = $ask($admin, 'POST', "$base/rules", $rule(['name' => 'Hook', 'use_webhook' => true, 'webhook' => $hook, 'events' => ['backup_failed']]));
$is('webhook rule', $got[0] === 200 && ! str_contains($got[2], $key), $got[2]);
$is('webhook stored encrypted', ! str_contains((string) DB::table('zrzurbot_rules')->where('name', 'Hook')->value('webhook'), $key));
Rule::query()->delete();

$part('every event can be said, in seven languages');
foreach (Events::all() as $event) {
    foreach (Bot::LANGUAGES as $language) {
        $line = Tell::line($event, ['server' => 'S', 'node' => 'N', 'user' => 'U', 'detail' => 'D', 'at' => 1], null, $language, true);
        $name = Events::names($language)[$event] ?? Bot::say("evn_$event", $language);
        // A kind of another extension brings its own words, which this list does not fill; there only the raw keys would be wrong.
        [, $kind] = explode('.', $event, 2) + [1 => null];
        $kind === null
            ? $is("$event $language", ! str_contains($line, ':server') && ! str_contains($line, 'ev_') && ! str_contains($name, 'evn_') && ! str_contains($line, ':user') && ! str_contains($line, ':node'), [$line, $name])
            : $is("$event $language", $name !== $kind && ! str_contains($line, "{$kind}_text"), [$line, $name]);
    }
}
$is('names ping nobody', ! str_contains(Tell::line('created', ['server' => '@everyone <%01R0E00000000000000000000A>', 'at' => 1], null, 'en', true), '@everyone'));
$is('own text pings nobody', ! str_contains(Tell::line('created', ['server' => 'x', 'at' => 1], '@everyone {server}', 'en', true), '@everyone'));

$part('one event of each kind arrives');
$got = $ask($admin, 'POST', "$base/rules", $rule(['events' => Events::all(), 'name' => 'Everything']));
$is('a rule for everything', $got[0] === 200, $got[2]);
$arrived = [];
foreach (Events::all() as $event) {
    $empty();
    Tell::that($event, str_starts_with($event, 'node_') || str_starts_with($event, 'user_') ? null : $survival, ['user' => 'alex', 'node' => 'N1', 'detail' => 'D']);
    // The panel's own schedule sends too, and only one may at a time.
    $turn = Cache::lock('zrzurbot:send', 5);
    if (! $turn->get()) {
        echo "  the panel itself was sending: waited for it\n";
        $turn->block(90);
    }
    $turn->release();
    Send::run();
    $is("arrives: $event", count($texts()) === 1 && Entry::query()->where('state', 'sent')->count() === 1, [$texts(), Entry::query()->get()->toArray()]);
}

$part('the panel says it by itself');
foreach ([['provision', true, 'created'], ['suspend', true, 'suspended'], ['unsuspend', true, 'unsuspended'], ['install', true, 'installed'], ['install', false, 'install_failed'],
    ['reinstall', true, 'reinstalled'], ['reinstall', false, 'reinstall_failed'], ['transfer', true, 'transferred'], ['transfer', false, 'transfer_failed'], ['backup', true, 'backup_done'], ['backup', false, 'backup_failed']] as [$operation, $fine, $word]) {
    $empty();
    Event::dispatch(new OperationCompleted($survival->uuid, $operation, $fine, $survival->uuid));
    $is("operation $operation gives $word", Entry::query()->where('event', $word)->count() === 1, Entry::query()->pluck('event'));
}
$empty();
Artisan::call('zrzurbot:events');
$empty();
$account = $person('zbotnew');
$is('person created', Entry::query()->where('event', 'user_created')->count() === 1, Entry::query()->pluck('event'));
$account->delete();
$is('person deleted', Entry::query()->where('event', 'user_deleted')->count() === 1, Entry::query()->pluck('event'));
$empty();
$more = $survival->subusers()->create(['user_id' => $stranger->id, 'permissions' => ['websocket.connect']]);
$more->delete();
$is('helper added and removed', Entry::query()->whereIn('event', ['subuser_added', 'subuser_removed'])->count() === 2, Entry::query()->pluck('event'));
$empty();
Event::dispatch(new \Pterodactyl\Events\Auth\DirectLogin($admin, false));
Event::dispatch(new \Pterodactyl\Events\Auth\DirectLogin($friend, false));
$is('only administrators signing in', Entry::query()->where('event', 'admin_login')->count() === 1, Entry::query()->pluck('event'));
$empty();
\Pterodactyl\Facades\Activity::event('admin:user.disable-2fa')->actor($admin)->subject($friend)->log();
\Pterodactyl\Facades\Activity::event('server:backup.delete')->actor($admin)->subject($survival)->property('name', 'Nightly')->log();
Artisan::call('zrzurbot:events');
$is('read from the activity log', Entry::query()->whereIn('event', ['twofa_off', 'backup_deleted'])->count() === 2, Entry::query()->pluck('event'));
Artisan::call('zrzurbot:events');
$is('once only', Entry::query()->whereIn('event', ['twofa_off', 'backup_deleted'])->count() === 2);
$is('no address of anybody', array_filter($texts(), fn ($one) => str_contains($one, $friend->email)) === []);

$part('which servers');
Rule::query()->delete();
$ask($admin, 'POST', "$base/rules", $rule(['scope' => ['servers' => [$lobby->uuidShort], 'eggs' => [], 'nodes' => []]]));
$empty();
$is('not this one', Tell::that('created', $survival) === 0);
$is('this one', Tell::that('created', $lobby) === 1);
Rule::query()->delete();
$ask($admin, 'POST', "$base/rules", $rule(['scope' => ['servers' => [], 'eggs' => [$survival->egg_id], 'nodes' => []]]));
$is('by egg', Tell::that('created', $survival) === 1);
$is('disabled rules are quiet', (function () use ($survival): bool { Rule::query()->update(['enabled' => false]); return Tell::that('created', $survival) === 0; })());

$part('bundling, quiet hours, flood');
Rule::query()->delete();
$empty();
$ask($admin, 'POST', "$base/rules", $rule(['bundle' => true]));
for ($i = 0; $i < 500; $i++) {
    Tell::that('created', $survival);
}
Send::run();
$is('nothing before the minute is over', $texts() === []);
Entry::query()->update(['due_at' => now()->subSecond()]);
$start = microtime(true);
Send::run();
$took = microtime(true) - $start;
$is('500 events are one message', count($texts()) === 1 && mb_strlen($texts()[0]) <= 2000 && str_contains($texts()[0], '500'), [count($texts()), $texts()[0] ?? '']);
$is('all of them done', Entry::query()->where('state', 'sent')->count() === 500);
echo sprintf("  500 events sent in %d ms\n", $took * 1000);
Rule::query()->delete();
$empty();
$ask($admin, 'POST', "$base/rules", $rule());
for ($i = 0; $i < 500; $i++) {
    Tell::that('created', $survival);
}
Send::run();
// The panel's own minute may send a part in between, so a few messages, never hundreds.
$is('without bundling a flood is a few messages, not hundreds', count($texts()) <= 3 && Entry::query()->where('state', 'waiting')->count() === 0, count($texts()));
Rule::query()->delete();
$empty();
$from = now('UTC')->subHour()->format('H:i');
$to = now('UTC')->addHour()->format('H:i');
$ask($admin, 'POST', "$base/rules", $rule(['quiet_from' => $from, 'quiet_to' => $to]));
Tell::that('created', $survival);
Send::run();
$is('quiet hours hold it back', $texts() === [] && Entry::query()->first()?->due_at?->isFuture() === true);

$part('one failure never blocks the rest');
Rule::query()->delete();
$empty();
$ask($admin, 'POST', "$base/rules", $rule(['name' => 'Closed', 'channel' => CLOSED]));
$ask($admin, 'POST', "$base/rules", $rule(['name' => 'Fine']));
$ask($admin, 'POST', "$base/rules", $rule(['name' => 'Hook', 'use_webhook' => true, 'webhook' => $hook]));
Tell::that('created', $survival);
Send::run();
$is('channel and webhook still got it', count($texts()) === 1 && count((array) $zrzur('hooked')) === 1, [$texts(), $zrzur('hooked')]);
$is('the closed one says why', Entry::query()->where('state', 'failed')->value('reason') === 'forbidden');
$got = $ask($admin, 'GET', "$base/log", ['only' => 'failed']);
$is('log shows it', $got[1]['total'] === 1 && $got[1]['entries'][0]['rule'] === 'Closed', $got);
$is('try again', $ask($admin, 'POST', "$base/log/".$got[1]['entries'][0]['id'].'/again')[0] === 204 && Entry::query()->where('state', 'waiting')->count() === 1);

$part('Zrzur down for an hour, token revoked');
Rule::query()->where('name', '!=', 'Fine')->delete();
$empty();
$set('down', true);
Tell::that('created', $survival);
for ($minute = 0; $minute <= 60; $minute++) {
    \Carbon\Carbon::setTestNow(now()->startOfMinute()->addMinute());
    \Carbon\CarbonImmutable::setTestNow(\Carbon\Carbon::getTestNow()->toImmutable());
    Send::run();
}
$entry = Entry::query()->first();
$is('still waiting after an hour', $entry->state === 'waiting' && $entry->tries >= 5 && $entry->tries < Send::TRIES, $entry->toArray());
// The page says so itself, and nothing lands in the log (run.sh reads it).
foreach (['found', 'check'] as $route) {
    $got = $ask($admin, $route === 'found' ? 'GET' : 'POST', "$base/$route");
    $is("down: $route answers with a sentence", $got[0] === 422, $got);
}
$set('down', false);
Entry::query()->update(['due_at' => now()]);
Send::run();
$is('arrives when Zrzur is back', count($texts()) === 1 && Entry::query()->first()->state === 'sent', $texts());
\Carbon\Carbon::setTestNow();
\Carbon\CarbonImmutable::setTestNow();
$empty();
$set('token', 'another');
Tell::that('created', $survival);
Send::run();
$entry = Entry::query()->first();
$is('token revoked: kept, reason said', $entry->state === 'waiting' && $entry->reason === 'token', $entry->toArray());
for ($i = 0; $i < Send::TRIES; $i++) {
    Entry::query()->update(['due_at' => now()->subSecond()]);
    Send::run();
}
$is('given up in the end', Entry::query()->first()->state === 'failed');
$set('token', $token);
$empty();
$set('wrote', [ROOM => array_fill(0, 10, microtime(true))]);
Tell::that('created', $survival);
Send::run();
$entry = Entry::query()->first();
$is('429: waits, no try counted', $entry->state === 'waiting' && $entry->tries === 0 && $entry->due_at->isFuture(), $entry->toArray());

$part('test and preview');
$empty();
$id = Rule::query()->value('id');
$is('send a test', $ask($admin, 'POST', "$base/rules/$id/test")[0] === 200 && count($texts()) === 1, $texts());
$got = $ask($admin, 'POST', "$base/preview", ['event' => 'crashed', 'text' => '**{server}** on {node}', 'mention' => 'everyone']);
$is('preview', $got[0] === 200 && str_starts_with($got[1]['content'], '@everyone') && str_contains($got[1]['content'], '**'), $got[2]);

$part('owners of one server');
$own = "/api/client/servers/{$lobby->uuidShort}/extensions/zrzurbot/messages";
Rule::query()->delete();
$mine = fn (array $more = []): array => $rule($more + ['events' => ['crashed', 'started']]);
$got = $ask($friend, 'POST', $own, $mine());
$is('off at first', $got[0] === 403, $got);
$ask($admin, 'PUT', "$base/look", ['name' => '', 'colour' => '', 'language' => 'en', 'owners' => true, 'channels' => [ROOM, ROOM2]]);
$is('not without a chat account', $ask($friend, 'POST', $own, $mine())[0] === 403);
// run.php disconnects this person; connecting again takes that back.
ZrzurBot\Prefs::query()->whereKey($friend->id)->delete();
Link::query()->create(['user_id' => $friend->id, 'zrzur_id' => PERSON, 'name' => 'friend']);
\Illuminate\Support\Facades\Cache::forget('zrzurbot:writes:'.PERSON.':'.md5(ROOM.','.ROOM2));
$got = $ask($friend, 'GET', $own);
$is('only channels where they may write', array_column($got[1]['channels'] ?? [], 'id') === [ROOM], $got[2]);
$is('a channel they may not write to', $ask($friend, 'POST', $own, $mine(['channel' => ROOM2]))[0] === 403);
$is('an event that is not for owners', $ask($friend, 'POST', $own, $mine(['events' => ['user_created']]))[0] === 422);
$got = $ask($friend, 'POST', $own, $mine(['use_webhook' => true, 'webhook' => $hook, 'mention' => 'everyone']));
$is('no webhook and no mention for owners', $got[0] === 200 && Rule::query()->value('webhook') === null && Rule::query()->value('mention') === '' && Rule::query()->value('server_id') === $lobby->id, $got[2]);
$id = Rule::query()->value('id');
foreach ([['GET', $own], ['POST', $own], ['PUT', "$own/$id"], ['DELETE', "$own/$id"], ['POST', "$own/$id/test"], ['POST', "$own/preview"]] as [$method, $path]) {
    $a = $ask(null, $method, $path, $mine())[0];
    $b = $ask($stranger, $method, $path, $mine())[0];
    $c = $ask($helper, $method, $path, $mine())[0];
    $is("$method refuses guest, stranger, subuser without the right", $a === 401 && $b === 404 && $c === 403, [$path, $a, $b, $c]);
}
$sub->update(['permissions' => ['websocket.connect', 'ext.zrzurbot.messages']]);
$is('subuser with the right sees them', $ask($helper, 'GET', $own)[0] === 200);
$is('not the server of somebody else', $ask($friend, 'DELETE', "/api/client/servers/{$survival->uuidShort}/extensions/zrzurbot/messages/$id")[0] === 404);
$empty();
Tell::that('crashed', $lobby);
Tell::that('crashed', $survival);
Entry::query()->update(['due_at' => now()->subSecond()]);
Send::run();
$is('only about their own server', count($texts()) === 1 && str_contains($texts()[0], $lobby->name), $texts());
$ask($admin, 'PUT', "$base/look", ['name' => '', 'colour' => '', 'language' => 'en', 'owners' => true, 'channels' => [ROOM, ROOM2]]);
$writes = function (bool $may) use ($set): void {
    $set('server', (function () use ($may): array { $there = store(fn (array &$all): array => $all['server']); $there['default_permissions'] = $may ? (1 << 20) | (1 << 22) : 1 << 20; return $there; })());
    \Illuminate\Support\Facades\Cache::forget('zrzurbot:writes:'.PERSON.':'.md5(ROOM.','.ROOM2));
};
$say = function () use ($lobby, $empty): void { $empty(); Tell::that('crashed', $lobby); Entry::query()->update(['due_at' => now()->subSecond()]); Send::run(); };
$writes(false);
$say();
$is('who may no longer write there says nothing through the bot either', $texts() === [] && Entry::query()->first()->reason === 'off', $texts());
$writes(true);
store(function (array &$all): void { $all['fail'] = [['on' => 'GET /servers', 'times' => 9, 'status' => 503, 'body' => []]]; });
$say();
$is('Zrzur cannot tell: nothing is lost', count($texts()) === 1, [$texts(), Entry::query()->get()->toArray()]);
store(function (array &$all): void { $all['fail'] = []; });
$writes(true);
$ask($admin, 'PUT', "$base/look", ['name' => '', 'colour' => '', 'language' => 'en', 'owners' => true, 'channels' => [ROOM2]]);
$say();
$is('a channel taken back stops it', $texts() === [] && Entry::query()->first()->reason === 'off', $texts());

$part('commands off');
$ask($admin, 'PUT', "$base/commandrules", ['rules' => array_combine(Bot::COMMANDS, array_map(fn ($one) => ['on' => $one !== 'console', 'roles' => [], 'channels' => []], Bot::COMMANDS))]);
$is('console is not registered', ! in_array('console', array_column((array) $zrzur('commands'), 'name'), true) && in_array('server', array_column((array) $zrzur('commands'), 'name'), true), $zrzur('commands'));
$is('nor allowed', ! in_array('command', Bot::actions(), true));

$part('the first minute of the first rule');
Rule::query()->delete();
$empty();
DB::table('zrzurbot_seen')->where('name', 'activity')->delete();
Rule::query()->create(['name' => 'First', 'enabled' => true, 'events' => ['backup_deleted'], 'channel_id' => ROOM, 'bundle' => false, 'timezone' => 'UTC']);
\Pterodactyl\Facades\Activity::event('server:backup.delete')->actor($admin)->subject($survival)->property('name', 'Right away')->log();
Artisan::call('zrzurbot:events');
$is('what happens before the first run is told', Entry::query()->where('event', 'backup_deleted')->count() === 1, Entry::query()->pluck('event'));


$part('a rule that was off');
$empty();
$first = Rule::query()->firstOrFail();
$first->update(['enabled' => false]);
$ask($admin, 'GET', "$base/rules");
\Pterodactyl\Facades\Activity::event('server:backup.delete')->actor($admin)->subject($survival)->property('name', 'While off')->log();
$first->fresh()->update(['enabled' => true]);
\Pterodactyl\Facades\Activity::event('server:backup.delete')->actor($admin)->subject($survival)->property('name', 'While on')->log();
Artisan::call('zrzurbot:events');
$told = Entry::query()->where('event', 'backup_deleted')->pluck('data')->map(fn ($data) => json_encode($data))->implode(' ');
$is('nothing from the time it was off', ! str_contains($told, 'While off'), $told);
$is('but what came after', str_contains($told, 'While on'), $told);

printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
