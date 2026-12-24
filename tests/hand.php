<?php

// Private messages and the hand-over of other extensions, with the bot's own zrzur.json as the example and a stand-in for Sign-in.

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Notification;
use Pterodactyl\Models\User;
use ZrzurBot\Entry;
use ZrzurBot\Hand;
use ZrzurBot\Letter;
use ZrzurBot\Link;
use ZrzurBot\LinkController;
use ZrzurBot\Prefs;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use ZrzurBot\Send;
use ZrzurBot\Who;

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
$app->instance('request', Illuminate\Http\Request::create((string) config('app.url')));
$good = $bad = 0;
$is = function (string $name, bool $fine, mixed $got = null) use (&$good, &$bad): void {
    $fine ? $good++ : $bad++;
    if (! $fine) {
        echo "WRONG $name  ".(json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '')."\n";
    }
};
$token = 'pretended_'.bin2hex(random_bytes(24));
store(function (array &$all) use ($token): void {
    $all = ['token' => $token, 'me' => ['_id' => '01ZB0T000000000000000000AA'], 'server' => ['_id' => '01SERVER0000000000000000AA', 'channels' => []], 'messages' => [], 'interactions' => [], 'log' => []];
});
$zrzur = fn (string $name): mixed => store(fn (array &$all): mixed => $all[$name] ?? null);
$private = ZrzurBot\Bot::privateNetwork();
foreach (['token' => $token, 'api' => API, 'bot_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA', 'private_network' => true] as $key => $value) {
    $key === 'token' ? ZrzurBot\Bot::settings()->setSecret($key, $value) : ZrzurBot\Bot::settings()->set($key, $value);
}
register_shutdown_function(function () use ($private): void {
    ZrzurBot\AdminController::clear();
    ZrzurBot\Bot::settings()->set('private_network', $private);
});

final class FakeSignin
{
    /** @var array<int, string> user id to Zrzur id */
    public static array $links = [];

    public static function of(User $user): ?array
    {
        return isset(self::$links[$user->id]) ? ['id' => self::$links[$user->id], 'name' => 'through-signin'] : null;
    }

    public static function user(string $zrzur): ?User
    {
        $id = array_search($zrzur, self::$links, true);

        return $id === false ? null : User::query()->find($id);
    }
}
app()->instance('zrzurbot.signin', FakeSignin::class);
Notification::fake();

$person = User::query()->where('username', 'friend')->first() ?? User::query()->where('root_admin', false)->firstOrFail();
$byBot = '01ZB0T0000000000000000B0TA';
$bySignin = '01ZB0T0000000000000000S1GN';
$clean = function () use ($person): void {
    Link::query()->where('user_id', $person->id)->delete();
    Prefs::query()->whereKey($person->id)->delete();
    Entry::query()->where('kind', 'person')->delete();
};
$choose = fn (array $choices = []) => Prefs::query()->updateOrCreate(['user_id' => $person->id], ['chosen_at' => now(), 'choices' => $choices]);
$hand = fn (): bool => Hand::person('zrzurbot', $person, 'backup_failed', ['server' => 'Survival @everyone'], url('/server/abc'), [['label' => 'x', 'url' => 'https://elsewhere.example']]);
$queued = fn (): int => Entry::query()->where('kind', 'person')->count();

echo "- who is who, four ways, with both disconnections\n";
foreach ([[false, false], [true, false], [false, true], [true, true]] as [$bot, $signin]) {
    $name = 'bot '.($bot ? 'yes' : 'no').', sign-in '.($signin ? 'yes' : 'no');
    $connect = function () use ($clean, $person, $bot, $signin, $byBot, $bySignin): void {
        $clean();
        FakeSignin::$links = $signin ? [$person->id => $bySignin] : [];
        $bot && Link::query()->create(['user_id' => $person->id, 'zrzur_id' => $byBot, 'name' => 'by-bot']);
    };
    $connect();
    $want = $bot ? $byBot : ($signin ? $bySignin : null);
    $is("$name: connection", Who::of($person)?->zrzur_id === $want, Who::of($person)?->zrzur_id);
    $is("$name: found from the chat", ($want === null || Who::zrzur($want)?->user_id === $person->id) && ($bot || Who::zrzur($byBot) === null));
    $is("$name: before a choice nothing is swallowed", $hand() === false && $queued() === 0);
    $choose();
    $is("$name: after a choice", $hand() === ($want !== null) && $queued() === ($want !== null ? 1 : 0), $queued());
    // Disconnecting in the bot holds, also while they still sign in with Zrzur.
    if ($want !== null) {
        LinkController::end(Who::of($person));
        Entry::query()->where('kind', 'person')->delete();
        $is("$name: disconnected in the bot", Who::of($person) === null && Who::zrzur($bySignin) === null && Who::zrzur($byBot) === null && $hand() === false && $queued() === 0);
    }
    // Disconnecting in Sign-in ends what was read through it.
    $connect();
    FakeSignin::$links = [];
    $is("$name: disconnected in Sign-in", Who::of($person)?->zrzur_id === ($bot ? $byBot : null) && Who::zrzur($bySignin) === null);
}

echo "- private messages\n";
$clean();
FakeSignin::$links = [];
Link::query()->create(['user_id' => $person->id, 'zrzur_id' => $byBot, 'name' => 'by-bot']);
$choose(['zrzurbot.backup_failed' => ['zrzur' => false, 'mail' => false]]);
$is('neither: nothing is sent and the caller keeps quiet', $hand() === true && $queued() === 0);
$choose(['zrzurbot.backup_failed' => ['zrzur' => false, 'mail' => true]]);
$is('e-mail only: the caller mails', $hand() === false && $queued() === 0);
$choose(['zrzurbot.backup_failed' => ['zrzur' => true, 'mail' => true]]);
$is('both: queued and the caller mails', $hand() === false && $queued() === 1);
Entry::query()->where('kind', 'person')->delete();
$choose();
$is('Zrzur only', $hand() === true && $queued() === 1);
$is('unknown kind', Hand::person('zrzurbot', $person, 'nothing_like_it', []) === false);
$before = count($zrzur('messages'));
Send::run();
$sent = $zrzur('messages');
$last = end($sent);
$is('the message arrives', count($sent) === $before + 1 && str_contains($last['content'], 'Survival') && ! str_contains($last['content'], ' @everyone'), $last);
$is('only pages of this panel become buttons', ! str_contains(json_encode($last), 'elsewhere.example') && str_contains(json_encode($last, JSON_UNESCAPED_SLASHES), url('/server/abc')));
$is('noted as sent', Entry::query()->where('kind', 'person')->value('state') === 'sent');
$is('and no e-mail', Notification::sent($person, Letter::class)->count() === 0);
$clean();
Link::query()->create(['user_id' => $person->id, 'zrzur_id' => $byBot, 'name' => 'by-bot']);
$choose();
$hand();
Link::query()->where('user_id', $person->id)->delete();
Send::run();
$is('the letter goes out', Notification::sent($person, Letter::class)->count() === 1);
$is('when Zrzur cannot deliver, the e-mail takes over', Entry::query()->where('kind', 'person')->value('reason') === 'unlinked');
$clean();

// A kind only administrators may be told ("only": "admins"), put into our own file for the length of this test.
$file = '/app/extensions/zrzurbot/zrzur.json';
$original = file_get_contents($file);
$was = (bool) $person->root_admin;
register_shutdown_function(function () use ($file, $original, $person, $was): void {
    file_put_contents($file, $original);
    $person->forceFill(['root_admin' => $was])->save();
});
$declared = json_decode($original, true);
$declared['kinds'][] = ['id' => 'team_only', 'group' => 'other', 'for' => ['person'], 'on' => true, 'mail' => true, 'only' => 'admins'];
file_put_contents($file, json_encode($declared));
touch($file, time() + 5);
clearstatcache();
$page = function (string $method, array $body = []) use (&$person): string {
    $request = Illuminate\Http\Request::create('/api/client/extensions/zrzurbot/notify', $method, $body);
    $account = $person->fresh();
    $request->setUserResolver(fn () => $account);
    $controller = app(ZrzurBot\NotifyController::class);

    return (string) ($method === 'GET' ? $controller->show($request) : $controller->save($request))->getContent();
};
$told = fn (): bool => Hand::person('zrzurbot', $person->fresh(), 'team_only', []);
Link::query()->create(['user_id' => $person->id, 'zrzur_id' => $byBot, 'name' => 'by-bot']);
$choose();
$person->forceFill(['root_admin' => false])->save();
$is('normal account: not on the page', ! str_contains($page('GET'), 'team_only'));
$page('PUT', ['choices' => ['zrzurbot.team_only' => ['zrzur' => true, 'mail' => true]]]);
$is('normal account: cannot choose it', ! isset((Prefs::for($person->id)->choices ?? [])['zrzurbot.team_only']));
$is('normal account: not handed over', $told() === false && $queued() === 0);
$person->forceFill(['root_admin' => true])->save();
$is('administrator: on the page', str_contains($page('GET'), 'team_only'));
$choose();
$is('administrator: queued', $told() === false && $queued() === 1);
$person->forceFill(['root_admin' => false])->save();
$before = count($zrzur('messages'));
$letters = Notification::sent($person, Letter::class)->count();
Send::run();
$entry = Entry::query()->where('kind', 'person')->first();
$is('right taken away: not sent, no e-mail', count($zrzur('messages')) === $before && Notification::sent($person, Letter::class)->count() === $letters && $entry->reason === 'right', $entry->toArray());
$is('right taken away: gone from the page', ! str_contains($page('GET'), 'team_only'));
$clean();

// The start menu of the private chat: buttons and lists only, built from what the person may see at that moment.
$other = User::query()->create(['uuid' => (string) Illuminate\Support\Str::uuid(), 'username' => 'zbot-menu', 'email' => 'zbot-menu@example.test', 'name_first' => 'Menu', 'name_last' => 'Test', 'password' => bcrypt(Illuminate\Support\Str::random(40)), 'language' => 'en', 'root_admin' => false]);
$server = Server::query()->where('owner_id', '!=', $person->id)->whereDoesntHave('subusers', fn ($q) => $q->where('user_id', $person->id))->firstOrFail();
$sub = Subuser::query()->create(['user_id' => $person->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', 'control.start']]);
register_shutdown_function(function () use ($sub, $other): void {
    $sub->delete();
    Link::query()->where('user_id', $other->id)->delete();
    $other->delete();
});
$stranger = '01ZB0T00000000000000000000';
$second = '01ZB0T0000000000000000000K';
$press = function (string $who, string $id, array $values = []): string {
    Illuminate\Support\Facades\RateLimiter::clear("zrzurbot:use:$who");
    try {
        $answer = (new ZrzurBot\Conversation(['_id' => strtoupper(substr(bin2hex(random_bytes(13)), 0, 26)), 'type' => 'Component', 'user' => ['_id' => $who, 'username' => 'presser'], 'message_ephemeral' => true,
            'component' => ['custom_id' => $id, 'values' => $values]]))->answer();
    } catch (ZrzurBot\Refused $no) {
        return "refused $no->word";
    }
    if ($answer instanceof ZrzurBot\Later) {
        return 'later';
    }

    return json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};
Link::query()->create(['user_id' => $person->id, 'zrzur_id' => $byBot, 'name' => 'by-bot']);
$choose();
foreach (['z:home', 'z:notices', 'z:account', 'z:prefs:1', 'z:servers', "c:$server->uuidShort"] as $id) {
    $is("a stranger gets nothing from $id", $press($stranger, $id) === 'refused not_linked', $press($stranger, $id));
}
$got = $press($byBot, 'z:home');
$is('the menu: servers, notifications, account', str_contains($got, 'z:servers') && str_contains($got, 'z:prefs:1') && str_contains($got, 'z:account') && ! str_contains($got, 'z:notices'), $got);
Hand::person('zrzurbot', $person, 'backup_failed', ['server' => 'Notice-server'], url("/server/$server->uuidShort"));
$is('a notice brings its entry', str_contains($press($byBot, 'z:home'), 'z:notices'));
$is('the last notices', str_contains($press($byBot, 'z:notices'), 'Notice-server'), $press($byBot, 'z:notices'));
Send::run();
$sent = $zrzur('messages');
$is('a message carries the menu button', str_contains(json_encode(end($sent)), 'z:home'), end($sent));
$is('their servers', $press($byBot, 'z:servers') === 'later' && $press($byBot, "c:$server->uuidShort") === 'later', $press($byBot, "c:$server->uuidShort"));
$sub->delete();
$is('right taken away: the old server button', $press($byBot, "c:$server->uuidShort") === 'refused no_server', $press($byBot, "c:$server->uuidShort"));
$is('right taken away: an old stop button', $press($byBot, "y:stop:$server->uuidShort") === 'refused no_server');
$is('right taken away: the notice about it', ! str_contains($press($byBot, 'z:notices'), 'Notice-server'), $press($byBot, 'z:notices'));
Link::query()->create(['user_id' => $other->id, 'zrzur_id' => $second, 'name' => 'second']);
$is('somebody else on an old message: not the server', $press($second, "c:$server->uuidShort") === 'refused no_server');
$is('somebody else on an old message: own notices only', ! str_contains($press($second, 'z:notices'), 'Notice-server'));
$got = $press($second, 'z:home');
$is('nothing but what exists for them', ! str_contains($got, 'z:servers') && ! str_contains($got, 'z:notices') && str_contains($got, 'z:account'), $got);
$list = $press($byBot, 'z:prefs:1');
// More than 25 kinds come in pages.
for ($page = 2; $page <= 8 && str_contains($list, 'z:prefs:'.$page.':'); $page++) {
    $list .= $press($byBot, "z:prefs:$page:");
}
$is('the list of kinds', str_contains($list, 'zrzurbot.backup_failed') && ! str_contains($list, 'team_only'), $list);
$got = $press($byBot, 'z:kind', ['zrzurbot.backup_failed']);
$is('one kind with its switches', str_contains($got, 'z:set:zrzurbot.backup_failed:zrzur') && ! str_contains($got, ':mail'), $got);
$press($byBot, 'z:set:zrzurbot.backup_failed:zrzur');
$is('switched off from the chat', Prefs::for($person->id)->choices['zrzurbot.backup_failed']['zrzur'] === false, Prefs::for($person->id)->choices);
$press($byBot, 'z:set:zrzurbot.backup_failed:mail');
$is('no e-mail switch where there is no e-mail', Prefs::for($person->id)->choices['zrzurbot.backup_failed']['mail'] === false);
$press($byBot, 'z:set:zrzurbot.team_only:zrzur');
$is('a team kind cannot be chosen from the chat', ! isset(Prefs::for($person->id)->choices['zrzurbot.team_only']));
$before = count($zrzur('messages'));
$write = fn (string $channel, string $author) => ZrzurBot\Gateway::wrote(['type' => 'Message', '_id' => '01M0000000000000000000000A', 'channel' => $channel, 'author' => $author, 'content' => 'hi']);
Illuminate\Support\Facades\Cache::forget('zrzurbot:menu:01DM000000000000000000000A');
$write('01DM000000000000000000000A', $byBot);
$write('01DM000000000000000000000A', $byBot);
$sent = $zrzur('messages');
$is('writing to the bot brings the menu, once in five seconds', count($sent) === $before + 1 && str_contains(json_encode(end($sent)), 'z:account'), end($sent));
$write('01R00M0000000000000000000A', $byBot);
$write('01DM000000000000000000000B', '01ZB0T000000000000000000AA');
$is('nothing in channels, nothing to itself', count($zrzur('messages')) === $before + 1);
$is('leaving asks first', str_contains($press($byBot, 'z:leave'), '"u"'));
echo "- connecting by the Start link: yes in Zrzur, then yes in the panel\n";
foreach ([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class] as $class) {
    $app->bind($class, fn () => new class { public function handle($r, $next) { return $next($r); } });
}
$web = function (User $user, string $method, string $path, array $body = []) use ($app, $kernel): array {
    $request = Illuminate\Http\Request::create("/api/client/extensions/zrzurbot$path", $method, [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($user->fresh());
    $answer = $kernel->handle($request);

    return [$answer->getStatusCode(), (array) json_decode((string) $answer->getContent(), true), (string) $answer->getContent()];
};
$start = function (string $who, string $type, array $more): string {
    Illuminate\Support\Facades\RateLimiter::clear("zrzurbot:use:$who");
    try {
        return (string) json_encode((new ZrzurBot\Conversation(['_id' => strtoupper(substr(bin2hex(random_bytes(13)), 0, 26)), 'type' => $type, 'user' => ['_id' => $who, 'username' => "u$who"]] + $more))->answer(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (ZrzurBot\Refused $no) {
        return "refused $no->word";
    }
};
$clean();
FakeSignin::$links = [];
$other = User::query()->where('username', 'admin')->firstOrFail();
$thief = '01ZB0T0000000000000000TH1F';
$code = ZrzurBot\Codes::start($person->id);
$is('Start asks which account', str_contains($start($thief, 'Start', ['start' => ['payload' => $code]]), "cs:$code"));
$got = $start($thief, 'Component', ['component' => ['custom_id' => "cs:$code"]]);
$is('yes in Zrzur connects nothing yet', Link::query()->where('user_id', $person->id)->count() === 0 && ZrzurBot\Who::zrzur($thief) === null, $got);
$is('the panel page asks, with who it is', ($web($person, 'GET', '/notify')[1]['offer']['id'] ?? null) === $thief);
$is('nobody else is asked', ($web($other, 'GET', '/notify')[1]['offer'] ?? null) === null);
$is('another panel user cannot confirm', $web($other, 'POST', '/start/yes', ['id' => $thief])[0] === 409 && Link::query()->where('zrzur_id', $thief)->count() === 0);
$start($byBot, 'Component', ['component' => ['custom_id' => "cs:$code"]]);
$is('the right account afterwards takes the place', ($web($person, 'GET', '/notify')[1]['offer']['id'] ?? null) === $byBot);
$is('a yes for what is no longer shown is refused', $web($person, 'POST', '/start/yes', ['id' => $thief])[0] === 409 && Link::query()->where('user_id', $person->id)->count() === 0);
$got = $web($person, 'POST', '/start/yes', ['id' => $byBot]);
$is('confirmed: connected', $got[0] === 200 && $got[1]['connected'] === true && $got[1]['offer'] === null && Link::query()->where('user_id', $person->id)->value('zrzur_id') === $byBot, $got[2]);
$is('and the link is used up', $start($thief, 'Component', ['component' => ['custom_id' => "cs:$code"]]) === 'refused start_over');
$clean();
$code = ZrzurBot\Codes::start($person->id);
$start($thief, 'Component', ['component' => ['custom_id' => "cs:$code"]]);
$is('no: nothing connected, the question gone', $web($person, 'POST', '/start/no')[1]['offer'] === null && Link::query()->where('user_id', $person->id)->count() === 0);
$is('and the link is burnt', $start($byBot, 'Component', ['component' => ['custom_id' => "cs:$code"]]) === 'refused start_over');
$code = ZrzurBot\Codes::start($person->id);
$start($thief, 'Component', ['component' => ['custom_id' => "cs:$code"]]);
// What ten minutes do: the code is gone, and the offer with it.
Illuminate\Support\Facades\Cache::forget('zrzurbot:start:'.hash('sha256', $code));
$is('an ended offer is not shown and cannot be confirmed', ($web($person, 'GET', '/notify')[1]['offer'] ?? null) === null && $web($person, 'POST', '/start/yes', ['id' => $thief])[0] === 409);
FakeSignin::$links = [$person->id => $bySignin];
$code = ZrzurBot\Codes::start($person->id);
$is('signs in with another account: refused at Start', str_contains($start($thief, 'Start', ['start' => ['payload' => $code]]), 'another Zrzur account'));
$is('and at yes', $start($thief, 'Component', ['component' => ['custom_id' => "cs:$code"]]) === 'refused start_other');
FakeSignin::$links = [];
$start($thief, 'Component', ['component' => ['custom_id' => "cs:$code"]]);
FakeSignin::$links = [$person->id => $bySignin];
$got = $web($person, 'POST', '/start/yes', ['id' => $thief]);
$is('and in the panel', $got[0] === 409 && str_contains($got[2], 'another Zrzur account') && Link::query()->where('user_id', $person->id)->count() === 0, $got[2]);
FakeSignin::$links = [];
$clean();

echo "- a refused message, and the test that clears the warning\n";
Link::query()->create(['user_id' => $person->id, 'zrzur_id' => $byBot, 'name' => 'by-bot']);
Entry::query()->create(['kind' => 'person', 'user_id' => $person->id, 'event' => 'zrzurbot.backup_failed', 'state' => 'failed', 'reason' => 'closed']);
$is('the warning shows', ($web($person, 'GET', '/notify')[1]['closed'] ?? null) === true);
$before = count($zrzur('messages'));
$got = $web($person, 'POST', '/test');
$is('a test goes out and the warning is gone', $got[0] === 200 && $got[1]['closed'] === false && count($zrzur('messages')) === $before + 1, $got[2]);

$clean();
printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
