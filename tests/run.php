<?php

// The whole extension on a real panel against the pretended Zrzur (zrzur.php), with requests signed exactly like the real one signs them.
// See tests/run.sh. It makes two people of its own and removes them; the bot is disconnected before and after.

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Contracts\Backups\DeletesBackups;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use ZrzurBot\AdminController;
use ZrzurBot\Bot;
use ZrzurBot\Link;
use ZrzurBot\Post;
use ZrzurBot\Watch;

require '/app/vendor/autoload.php';
require __DIR__.'/zrzur.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
foreach ([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class] as $class) {
    $app->bind($class, fn () => new class { public function handle($r, $next) { return $next($r); } });
}

const API = 'http://127.0.0.1:9177';
const HERE = 'http://127.0.0.1/extensions/zrzurbot/interactions';
const SECRET = 'zrzur_sign_f27c5773e21ddeceaeb5e956dc45c16451f737addd5c0e4472f61060bca9b030';
const BOT = '01ZB0T000000000000000000AA';
const CHAT = '01SERVER0000000000000000AA';
const ROOM = '01R00M0000000000000000000A';
const ROOM2 = '01R00M0000000000000000000B';
const CLOSED = '01R00M0000000000000000000C';
const ROLE = '01R0E00000000000000000000A';

$good = $bad = 0;
$is = function (string $name, bool $fine, mixed $got = null) use (&$good, &$bad): void {
    $fine ? $good++ : $bad++;
    if (! $fine) {
        echo "WRONG $name  ".mb_substr(is_string($got) ? $got : (string) json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 700)."\n";
    }
};
$part = function (string $name): void {
    echo "- $name\n";
};
// The token is made here, for the pretended Zrzur only.
$token = 'pretended_'.bin2hex(random_bytes(24));
$fresh = fn () => store(function (array &$all) use ($token): void {
    $all = [
        'token' => $token, 'me' => ['_id' => BOT, 'username' => 'Gatekeeper', 'bot' => ['owner' => '01WNER00000000000000000000']],
        'server' => ['_id' => CHAT, 'name' => 'Pixel Friends', 'channels' => [
            ['channel_type' => 'TextChannel', '_id' => ROOM, 'name' => 'servers'], ['channel_type' => 'TextChannel', '_id' => ROOM2, 'name' => 'status'],
            ['channel_type' => 'TextChannel', '_id' => CLOSED, 'name' => 'closed', 'closed' => true], ['channel_type' => 'VoiceChannel', '_id' => ulid(), 'name' => 'talk'],
        ], 'roles' => [ROLE => ['name' => 'Crew'], '01R0E00000000000000000000B' => ['name' => 'Guests']]],
        'messages' => [], 'interactions' => [], 'log' => [],
    ];
});
$fresh();
$zrzur = fn (string $key): mixed => store(fn (array &$all): mixed => $all[$key] ?? null);

$admin = User::query()->where('username', 'admin')->firstOrFail();
$friend = User::query()->where('username', 'friend')->first() ?? User::query()->whereKey(Server::query()->where('owner_id', '!=', $admin->id)->value('owner_id'))->firstOrFail();
$survival = Server::query()->where('name', 'Survival')->firstOrFail();
$lobby = Server::query()->where('name', 'Lobby')->firstOrFail();
User::query()->whereIn('username', ['zbothelper', 'zbotstranger'])->delete();
$person = function (string $name) use ($friend): User {
    $new = $friend->replicate(['uuid']);
    $new->forceFill(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'username' => $name, 'email' => "$name@example.test", 'root_admin' => false, 'external_id' => null])->save();

    return $new;
};
$helper = $person('zbothelper');
$stranger = $person('zbotstranger');
$sub = $survival->subusers()->create(['user_id' => $helper->id, 'permissions' => ['websocket.connect', 'control.start']]);

$ask = function (?User $user, string $method, string $path, array $body = [], bool $key = false) use ($app, $kernel): array {
    $request = Request::create($path, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    // Other processes wrote settings in between.
    ZrzurBot\Bot::settings()->all();
    if ($key) {
        $request->headers->set('Authorization', 'Bearer '.(function () use ($user): string { $made = $user->createToken('zbot test', []); return $made->accessToken->identifier.$made->plainTextToken; })());
    }
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user && ! $key) {
        $user = $user->fresh();
        $app['auth']->guard('web')->setUser($user);
    }
    $answer = $kernel->handle($request);

    return [$answer->getStatusCode(), json_decode((string) $answer->getContent(), true), (string) $answer->getContent()];
};
$base = '/api/admin/extensions/zrzurbot';
$own = '/api/client/extensions/zrzurbot';

/** One request the way Zrzur sends it. */
$post = function (string $body, ?int $time = null, ?string $sign = null, array $more = []): array {
    $time ??= time();
    $sign ??= 'v1='.hash_hmac('sha256', "v1:$time:$body", SECRET);
    $line = curl_init(HERE);
    curl_setopt_array($line, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-Zrzur-Timestamp: $time", "X-Zrzur-Signature: $sign", 'X-Zrzur-Delivery: '.ulid(), 'Expect:', ...$more]]);
    $start = microtime(true);
    $text = (string) curl_exec($line);

    // Late is the machine's doing and is said; no answer at all is a fault.
    if (curl_errno($line) !== 0) {
        echo '  NEVER answered: '.curl_error($line)."\n";
    }

    return [curl_getinfo($line, CURLINFO_RESPONSE_CODE), json_decode($text, true), microtime(true) - $start];
};
// The https way starts the whole panel for each request, so on a machine with more to do than cores it is late: that is said, and only a calm one is judged.
$slowest = $calm = 0.0;
$over = 0;
$said = $done = null;
$cores = max(1, (int) shell_exec('nproc'));
/** Somebody does something in the chat. Gives what this person sees in the end. */
$chat = function (string $who, string $kind, array $what, array $more = []) use ($post, $is, $cores, &$slowest, &$calm, &$over, &$said): array {
    RateLimiter::clear("zrzurbot:use:$who");
    $id = ulid();
    $key = bin2hex(random_bytes(16));
    $asked = $more + ['_id' => $id, 'version' => 1, 'application_id' => BOT, 'type' => $kind, 'token' => $key, 'user' => ['_id' => $who, 'username' => 'pixel'], 'member' => ['roles' => [ROLE]], 'server_id' => CHAT, 'channel_id' => ROOM, 'locale' => 'en'] + $what;
    $asked = array_filter($asked, fn ($part) => $part !== null);
    store(function (array &$all) use ($id, $key): void { $all['interactions'][$id] = ['token' => $key, 'status' => 'Pending', 'updates' => false]; });
    [$status, $answer, $took] = $post(json_encode($asked));
    $said = [$kind, $what, $status, $answer];
    $over += $took > 3 ? 1 : 0;
    if ($took > 2) {
        printf("  slow: %s %s %d ms, load %s\n", $kind, json_encode($what), $took * 1000, implode(' ', sys_getloadavg() ?: []));
    }
    $slowest = max($slowest, $took);
    $calm = (sys_getloadavg()[0] ?? 0) <= $cores ? max($calm, $took) : $calm;
    if ($status !== 200) {
        return ['type' => "HTTP $status"];
    }
    try {
        check_answer($answer, $kind);
    } catch (DomainException $why) {
        $is('answer Zrzur would take', false, [$why->getMessage(), $what]);
    }
    if (! str_starts_with($answer['type'], 'Deferred')) {
        store(function (array &$all) use ($id, $answer): void { $all['interactions'][$id] = ['status' => 'Responded', 'message' => $answer['data'] ?? []] + $all['interactions'][$id]; });

        return ['type' => $answer['type'], 'choices' => $answer['choices'] ?? null, 'modal' => $answer['modal'] ?? null] + ($answer['data'] ?? []);
    }
    store(function (array &$all) use ($id, $answer): void { $all['interactions'][$id]['updates'] = $answer['type'] === 'DeferredUpdate'; $all['interactions'][$id]['status'] = 'Deferred'; });
    // Wait until nothing more comes: starting and stopping show their steps.
    $rounds = preg_match('/^(y:[srk]|a:start)/', $what['component']['custom_id'] ?? '') === 1 ? 66 : (($what['command']['name'] ?? '') === 'backup' && ($what['command']['options'][1] ?? null) !== null ? 40 : 2);
    $last = $still = 0;
    for ($i = 0; $i < 130 && $still < $rounds; $i++) {
        usleep(150_000);
        $now = store(fn (array &$all) => $all['interactions'][$id]);
        $steps = count($now['steps'] ?? []);
        $still = $steps > 0 && $steps === $last ? $still + 1 : 0;
        $last = $steps;
    }
    $now ??= [];

    return ['type' => $answer['type'], 'ephemeral' => $answer['data']['ephemeral'] ?? null, 'steps' => $now['steps'] ?? []] + ($now['message'] ?? []);
};
$command = fn (string $who, string $name, array $options = [], array $more = []): array => $chat($who, 'Command', ['command' => ['name' => $name, 'options' => array_map(fn ($key, $value) => ['name' => $key, 'type' => is_bool($value) ? 'Boolean' : 'String', 'value' => $value], array_keys($options), $options)]], $more);
$click = fn (string $who, string $id, array $values = [], array $more = []): array => $chat($who, 'Component', ['component' => ['custom_id' => $id, 'values' => $values], 'message_id' => ulid()], $more + ['message_ephemeral' => true]);
$type = fn (string $who, string $name, string $focused, array $options): array => $chat($who, 'Autocomplete', ['command' => ['name' => $name, 'focused' => $focused, 'options' => array_map(fn ($key, $value) => ['name' => $key, 'type' => 'String', 'value' => $value], array_keys($options), $options)]])['choices'] ?? [];
$buttons = fn (array $message): array => array_merge(...array_map(fn ($row) => array_map(fn ($one) => $one['custom_id'] ?? 'link', $row['components']), $message['components'] ?? []) ?: [[]]);
$says = fn (array $message): string => json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$log = fn (string $event): ?ActivityLog => ActivityLog::query()->where('event', $event)->latest('id')->first();
$power = function (Server $server, string $signal, string $until): void {
    // A node on a busy computer can refuse a moment.
    for ($try = 1; ; $try++) {
        try {
            app(\Pterodactyl\Contracts\Servers\SendsServerPower::class)->send($server, $signal);
            break;
        } catch (\Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException $trouble) {
            if ($try === 5) {
                throw $trouble;
            }
            sleep(10);
        }
    }
    for ($i = 0; $i < 40; $i++) {
        usleep(500_000);
        Cache::forget("resources:$server->uuid");
        if (app(\Pterodactyl\Contracts\Servers\ReadsServerState::class)->read($server)->state === $until) {
            return;
        }
    }
    echo "! $server->name did not become $until\n";
};
$A = '01PERS0N0000000000000000AA';
$F = '01PERS0N0000000000000000FF';
$H = '01PERS0N0000000000000000HH';
$S = '01PERS0N0000000000000000SS';
$two = config('pterodactyl.auth.2fa_required');
$private = ZrzurBot\Bot::privateNetwork();
$asWas = array_intersect_key($survival->getAttributes(), array_flip(['name', 'status', 'backup_limit']));
register_shutdown_function(function () use ($helper, $stranger, $sub, $private, $survival, $asWas, &$said, &$done): void {
    // Also when a part broke off in the middle: the other files look for it by its name.
    DB::table('servers')->where('id', $survival->id)->update($asWas);
    if ($done === null) {
        echo 'BROKE OFF, the last answer was: '.mb_substr((string) json_encode($said, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 1500)."\n";
    }
    ZrzurBot\AdminController::clear();
    ApiKey::query()->where('memo', 'zbot test')->delete();
    $sub->delete();
    $helper->delete();
    $stranger->delete();
    ZrzurBot\Bot::settings()->set('private_network', $private);
    @unlink(STORE);
});
ZrzurBot\AdminController::clear();

$link = function (string $who, User $user) use ($command, $ask, $own, $is): array {
    $got = $command($who, 'link');
    preg_match('/\*\*(\d{6})\*\*/', $got['content'] ?? '', $number);
    preg_match('/\/extensions\/zrzurbot\/link#code=(\w{48})$/', $got['components'][0]['components'][0]['url'] ?? '', $code);
    $is('link is private', ($got['ephemeral'] ?? null) === true && $number && $code, $got);

    return [$code[1] ?? '', $number[1] ?? ''];
};
$clear = fn () => store(function (array &$all): void { $all['wrote'] = []; });
$messages = fn (): array => array_values($zrzur('messages') ?? []);
$give = ['server' => '7884b7d9', 'channel' => ROOM2, 'card' => true, 'address' => false, 'alerts' => ['down', 'backup', 'disk']];
// Tickets are there with the extension Support only.
$more = app(\Pterodactyl\Services\Extensions\ExtensionRepository::class)->enabled()->has('support') ? ['tickets'] : [];
$more = [...(ZrzurBot\Shopping::there() ? ZrzurBot\Shopping::COMMANDS : []), ...$more];
// Every part stands alone: "run.php 3" makes the connected bot and the four people itself. Without a number all parts run.
$which = (int) ($argv[1] ?? 0);
$ready = function () use ($ask, $admin, $friend, $helper, $stranger, $token, $base, $own, $link, $is, $power, $survival, $A, $F, $H, $S): void {
    if (Link::query()->count() !== 4) {
        ZrzurBot\Bot::settings()->set('private_network', true);
        foreach ([['bot', ['token' => $token, 'api' => API]], ['server', ['server' => CHAT]], ['secret', ['secret' => SECRET]]] as [$path, $body]) {
            $is("ready: $path", ($got = $ask($admin, 'POST', "$base/$path", $body))[0] === 200, $got);
        }
        foreach ([[$A, $admin], [$F, $friend], [$H, $helper], [$S, $stranger]] as [$who, $user]) {
            [$code, $number] = $link($who, $user);
            // The part before may have used up the tries of this minute.
            RateLimiter::clear('zrzurbot-link'.sha1((string) $user->id));
            $is("ready: $user->username", ($got = $ask($user, 'POST', "$own/link", ['code' => $code, 'number' => $number]))[0] === 200, $got);
        }
    }
    Cache::forget("resources:$survival->uuid");
    app(\Pterodactyl\Contracts\Servers\ReadsServerState::class)->read($survival)->state === 'running' || $power($survival, 'start', 'running');
};

if (in_array($which, [0, 1], true)) {
    $part('who may use the routes');
    $routes = [['GET', '/state'], ['POST', '/bot'], ['POST', '/server'], ['POST', '/secret'], ['POST', '/check'], ['POST', '/commands'], ['DELETE', '/bot'], ['PUT', '/limits'], ['GET', '/places'], ['GET', '/servers'], ['GET', '/links'], ['DELETE', '/links/1'], ['GET', '/posts'], ['POST', '/posts'], ['PUT', '/posts/1'], ['POST', '/posts/1/again'], ['DELETE', '/posts/1']];
    foreach ($routes as [$method, $path]) {
        $is("person $method $path", ($got = $ask($friend, $method, $base.$path))[0] === 403, $got[0]);
        $is("nobody $method $path", in_array(($got = $ask(null, $method, $base.$path))[0], [401, 403], true), $got[0]);
    }
    foreach ([['GET', '/'], ['POST', '/look'], ['POST', '/link'], ['DELETE', '/link']] as [$method, $path]) {
        $is("nobody own $method $path", ($got = $ask(null, $method, $own.$path))[0] === 401, $got[0]);
        $is("api key $method $path", ($got = $ask($friend, $method, $own.$path, key: true))[0] === 403, $got[0]);
    }

    $part('setting it up');
    ZrzurBot\Bot::settings()->set('private_network', false);
    $is('private address refused', ($got = $ask($admin, 'POST', "$base/bot", ['token' => $token, 'api' => API]))[0] === 422, $got);
    $is('private https refused', ($got = $ask($admin, 'POST', "$base/bot", ['token' => $token, 'api' => 'https://127.0.0.1:9177']))[0] === 422, $got);
    $is('metadata refused', ($got = $ask($admin, 'POST', "$base/bot", ['token' => $token, 'api' => 'https://169.254.169.254']))[0] === 422, $got);
    $is('unknown word', Artisan::call('zrzurbot:network', ['which' => 'x']) === 2);
    Artisan::call('zrzurbot:network', ['which' => 'private']);
    $is('public http stays refused', ($got = $ask($admin, 'POST', "$base/bot", ['token' => $token, 'api' => 'http://1.1.1.1']))[0] === 422, $got);
    foreach (['short' => 'x', 'line break' => $token."\nx: y", 'array' => ['x']] as $name => $wrong) {
        $is("token $name", ($got = $ask($admin, 'POST', "$base/bot", ['token' => $wrong, 'api' => API]))[0] === 422, $got);
    }
    $is('wrong token', ($got = $ask($admin, 'POST', "$base/bot", ['token' => str_repeat('x', 40), 'api' => API]))[0] === 422 && str_contains($got[2], 'does not know this token'), $got);
    $is('server before bot', ($got = $ask($admin, 'POST', "$base/server", ['server' => CHAT]))[0] === 409, $got);
    $is('places before bot', $ask($admin, 'GET', "$base/places")[0] === 409);
    $got = $ask($admin, 'POST', "$base/bot", ['token' => $token, 'api' => API.'/']);
    $is('bot', $got[0] === 200 && $got[1]['bot']['name'] === 'Gatekeeper' && $got[1]['server'] === null, $got);
    $is('invite', $got[1]['invite'] === 'https://app.zrzur.test/bot/'.BOT.'?permissions='.(1048576 + 2097152 + 4194304 + 67108864 + 268435456), $got[1]['invite']);
    $is('token never comes back', ! str_contains($got[2], $token));
    $is('token is encrypted', ! str_contains((string) json_encode(DB::table('extension_settings')->where('extension', 'zrzurbot')->get()), $token));
    $is('server wrong', $ask($admin, 'POST', "$base/server", ['server' => 'hello'])[0] === 422);
    $is('server not there', ($got = $ask($admin, 'POST', "$base/server", ['server' => ulid()]))[0] === 422 && str_contains($got[2], 'invite link'), $got);
    $got = $ask($admin, 'POST', "$base/server", ['server' => 'https://app.zrzur.test/server/'.CHAT.'/channel/'.ROOM]);
    $is('server by address', $got[0] === 200 && $got[1]['server'] === ['id' => CHAT, 'name' => 'Pixel Friends'] && $got[1]['commands'] === true, $got);
    $is('commands arrived', count($zrzur('commands')) === 10 + count($more), array_column($zrzur('commands') ?? [], 'name'));
    $is('seven languages', count($zrzur('commands')[0]['description_localizations']) === 6);
    $is('secret wrong', $ask($admin, 'POST', "$base/secret", ['secret' => 'zrzur_sign_xyz'])[0] === 422);
    $ping = fn (array $more = []): string => json_encode($more + ['type' => 'Ping', '_id' => ulid(), 'application_id' => BOT, 'version' => 1]);
    $is('no secret, no answer', $post($ping())[0] === 401);
    $got = $ask($admin, 'POST', "$base/secret", ['secret' => ' '.SECRET.' ']);
    $is('secret', $got[0] === 200 && $got[1]['secret'] === true && $got[1]['ping'] === null && ! str_contains($got[2], SECRET), $got);

    $part('signature, time and copies');
    $is('test with a wrong signature', $post($ping(), sign: 'v1='.str_repeat('0', 64))[0] === 401);
    $got = $post($ping());
    $is('test', $got[0] === 200 && $got[1] === ['type' => 'Pong'], $got);
    $is('connected', $ask($admin, 'GET', "$base/state")[1]['ping'] !== null);
    $is('old', $post($ping(), time() - 310)[0] === 401);
    $is('from the future', $post($ping(), time() + 310)[0] === 401);
    $is('no headers', $post($ping(), sign: '')[0] === 401);
    $once = $ping();
    $is('first time', $post($once)[0] === 200);
    $is('a copy', $post($once)[0] === 409);
    $is('a copy signed again', $post($once, time() - 5)[0] === 409);
    // Installing any extension empties the panel's cache. The memory of requests must not lie there.
    Cache::forget('zrzurbot:seen:'.json_decode($once)->_id);
    $is('remembered outside the cache', DB::table('zrzurbot_requests')->where('id', json_decode($once)->_id)->value('until') > time() + 2 * ZrzurBot\Signature::TOLERANCE && $post($once)[0] === 409);
    $is('not json', $post('hello')[0] === 400);
    $is('no id', $post('{"type":"Ping"}')[0] === 400);
    $is('id is a list', $post('{"type":"Ping","_id":["x"]}')[0] === 400);
    $is('other bot', $post($ping(['application_id' => ulid()]))[0] === 400 && $ask($admin, 'GET', "$base/state")[1]['other_bot'] === true);
    $is('right bot again', $post($ping())[0] === 200 && $ask($admin, 'GET', "$base/state")[1]['other_bot'] === false);
    $is('too large', $post(str_repeat('x', 600_000))[0] === 413);

    $part('connecting people');
    $got = $command($A, 'servers');
    $is('not linked', ($got['ephemeral'] ?? null) === true && str_contains($got['content'], '/link'), $got);
    $is('no suggestions either', $type($A, 'server', 'server', ['server' => '']) === []);
    [$old] = $link($A, $admin);
    [$code, $number] = $link($A, $admin);
    $is('the older link is over', $ask($admin, 'POST', "$own/look", ['code' => $old])[0] === 404);
    $door = curl_init('http://127.0.0.1/extensions/zrzurbot/link');
    curl_setopt_array($door, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
    $page = (string) curl_exec($door);
    preg_match('/<script>(.*)<\/script>/s', $page, $script);
    $is('the way to the panel runs only its own lines', curl_getinfo($door, CURLINFO_RESPONSE_CODE) === 200 && str_contains($page, "script-src 'sha256-".base64_encode(hash('sha256', $script[1] ?? '', true))."'") && str_contains(strtolower($page), 'referrer-policy: no-referrer'), $page);
    $is('no code', $ask($admin, 'POST', "$own/look", ['code' => 'x'])[0] === 404);
    $got = $ask($admin, 'POST', "$own/look", ['code' => $code]);
    $is('whose link', array_intersect_key($got[1], ['name' => 1, 'id' => 1, 'known' => 1]) === ['name' => 'pixel', 'id' => $A, 'known' => false], $got);
    $is('number not given away', ! str_contains($got[2], $number));
    // Ten tries a minute for each account, and what ran just before counts too: these start anew.
    RateLimiter::clear('zrzurbot-link'.sha1((string) $admin->id));
    foreach (['', '12345', 'abcdef', 123456] as $wrong) {
        $is('number form', $ask($admin, 'POST', "$own/link", ['code' => $code, 'number' => $wrong])[0] === 422);
    }
    $other = $number === '111111' ? '222222' : '111111';
    $is('wrong number', $ask($admin, 'POST', "$own/link", ['code' => $code, 'number' => $other])[0] === 422);
    $is('wrong number twice', $ask($admin, 'POST', "$own/link", ['code' => $code, 'number' => $other])[0] === 422);
    $is('wrong number three times', ($got = $ask($admin, 'POST', "$own/link", ['code' => $code, 'number' => $other]))[0] === 422, $got);
    $is('then it is over', $ask($admin, 'POST', "$own/link", ['code' => $code, 'number' => $number])[0] === 404 && Link::query()->count() === 0);
    RateLimiter::clear(sha1($admin->id));
    // Not the whole cache: the queue of the panel lies in the same place.
    foreach (['use', 'act', 'words'] as $kind) {
        RateLimiter::clear("zrzurbot:$kind:$A");
    }
    [$code, $number] = $link($A, $admin);
    $got = $ask($admin, 'POST', "$own/link", ['code' => $code, 'number' => $number]);
    $is('linked', $got[0] === 200 && $got[1]['link']['name'] === 'pixel', $got);
    $got = $ask($stranger, 'POST', "$own/link", ['code' => $code, 'number' => $number]);
    $is('link once only', $got[0] === 404, $got);
    $entry = $log('user:zrzur.link');
    $is('link in the activity', $entry?->actor_id === $admin->id && ($entry->properties['name'] ?? null) === '@pixel', $entry);
    $is('link again says so', str_contains($command($A, 'link')['content'], 'admin'));
    foreach ([[$F, $friend], [$H, $helper], [$S, $stranger]] as [$who, $user]) {
        [$code, $number] = $link($who, $user);
        if ($user->id === $friend->id) {
            RateLimiter::clear('zrzurbot-link'.sha1((string) $admin->id));
            $is('panel account twice', $ask($admin, 'POST', "$own/link", ['code' => $code, 'number' => $number])[0] === 409);
        }
        $is('linked '.$user->username, $ask($user, 'POST', "$own/link", ['code' => $code, 'number' => $number])[0] === 200);
    }
}

if (in_array($which, [0, 2], true)) {
    $ready();
    $part('servers');
    $got = $command($A, 'servers');
    $is('list', $got['type'] === 'DeferredMessage' && $got['ephemeral'] === true && str_contains($says($got), 'Survival') && ($got['components'][0]['components'][0]['custom_id'] ?? '') === 'open', $got);
    $got = $command($F, 'servers');
    $is('only the own', str_contains($says($got), 'Lobby') && ! str_contains($says($got), 'Survival'), $got);
    $got = $command($H, 'servers');
    $is('subuser list', str_contains($says($got), 'Survival') && ! str_contains($says($got), 'Creative'), $got);
    $is('nothing', str_contains($command($S, 'servers')['content'], 'no servers'));
    $got = $command($A, 'servers', ['show' => true]);
    $is('for everybody without a menu', $got['ephemeral'] === false && $got['components'] === [], $got);
    $got = $command($A, 'servers', more: ['locale' => 'ar']);
    $is('arabic', str_contains($says($got), 'خوادمك'), $got);
    $got = $command($A, 'servers', more: ['locale' => 'zh-Hans-CN']);
    $is('chinese', str_contains($says($got), '你的服务器'), $got);
    $is('choices', count($type($A, 'server', 'server', ['server' => ''])) === Server::query()->count());
    // The panel may hold more servers than ours: every one offered has the word, and ours is there.
    $found = $type($A, 'server', 'server', ['server' => 'surv']);
    $is('choices search', in_array('7884b7d9', array_column($found, 'value'), true) && array_filter($found, fn ($one) => ! str_contains(strtolower($one['name']), 'surv')) === [], $found);
    $is('choices percent', $type($A, 'server', 'server', ['server' => '%']) === []);
    $is('choices of a stranger', $type($S, 'server', 'server', ['server' => '']) === []);
    $is('choices need the right', $type($H, 'backup', 'server', ['server' => '']) === []);

    $power($survival, 'start', 'running');
    $got = $command($A, 'server', ['server' => '7884b7d9']);
    $is('card', array_diff(['a:restart:7884b7d9', 'a:stop:7884b7d9', 'n:7884b7d9', 'c:7884b7d9', 'link'], $buttons($got)) === [] && ! in_array('a:start:7884b7d9', $buttons($got), true), $got);
    $is('card by name', str_contains($says($command($A, 'server', ['server' => 'Survival'])), '7884b7d9'));
    $is('players on the card', str_contains($says($got), 'Players'), $got);
    $got = $command($H, 'server', ['server' => '7884b7d9']);
    $is('card of a subuser', $buttons($got) === ['n:7884b7d9', 'c:7884b7d9', 'link', 'l:1'], $buttons($got));
    foreach (['c95c0d3a', 'Lobby', '', 'nothing', str_repeat('x', 200), "' or 1=1"] as $which) {
        $is("not the server of a subuser: $which", str_contains($command($H, 'server', ['server' => $which])['content'], 'no such server'));
    }
    $got = $command($A, 'server', ['server' => '7884b7d9', 'show' => true]);
    $is('public card', $got['ephemeral'] === false && $buttons($got) === ['g:7884b7d9'], $got);
    $where = $survival->allocation->alias.':'.$survival->allocation->port;
    $is('public card keeps the address to itself', ! str_contains($says($got), '"Address"') && ! str_contains($says($got), $where), $got);
    $is('private card shows it', str_contains($says($command($A, 'server', ['server' => '7884b7d9'])), $where));
    Bot::settings()->set('show_address', true);
    $is('unless the owner wants it', str_contains($says($command($A, 'server', ['server' => '7884b7d9', 'show' => true])), $where));
    Bot::forget('show_address');
    $is('colour and word say the state', preg_match('/^#[0-9A-F]{6}$/', $got['embeds'][0]['colour'] ?? '') === 1 && preg_match('/[\x{26AA}\x{1F534}-\x{1F7EB}]/u', $says($got).$says($command($A, 'servers'))) === 0, $got);
    $got = $click($F, 'g:7884b7d9', more: ['message_ephemeral' => false]);
    $is('public button, private no', $got['type'] === 'DeferredMessage' && $got['ephemeral'] === true, $got);
    $got = $click($A, 'g:7884b7d9', more: ['message_ephemeral' => false]);
    $is('public button, private card', $got['type'] === 'DeferredMessage' && $got['ephemeral'] === true && in_array('a:stop:7884b7d9', $buttons($got), true), $got);
    $is('choose from the menu', $click($A, 'open', ['7884b7d9'])['type'] === 'DeferredUpdate');

    $part('rights are asked live');
    $sub->update(['permissions' => ['websocket.connect']]);
    $is('right taken away', str_contains($click($H, 'a:start:7884b7d9')['content'], 'may not'));
    $sub->delete();
    $is('subuser removed', str_contains($click($H, 'c:7884b7d9')['content'], 'no such server'));
    $sub = $survival->subusers()->create(['user_id' => $helper->id, 'permissions' => ['websocket.connect']]);
    $survival->update(['status' => 'suspended']);
    $got = $command($A, 'server', ['server' => '7884b7d9']);
    $is('suspended', str_contains($says($got), 'Not available') && $buttons($got) === ['c:7884b7d9', 'link', 'l:1'], $got);
    $is('suspended, no command', str_contains($command($A, 'console', ['server' => '7884b7d9', 'command' => 'list'])['content'], 'not available'));
    $survival->update(['status' => null]);
    $before = $survival->name;
    $survival->update(['name' => '@everyone **<@01PERS0N0000000000000000AA>** :01PERS0N0000000000000000AA:']);
    $got = $command($A, 'servers');
    $is('names ping nobody', preg_match('/@everyone|<@|:[0-9A-Z]{26}:/u', $got['embeds'][0]['description']) === 0, $got['embeds'][0]['description']);
    $got = $command($A, 'server', ['server' => '7884b7d9']);
    $is('nor on the card', preg_match('/@everyone|<@/', $got['embeds'][0]['title']) === 0, $got['embeds'][0]['title']);
    $survival->update(['name' => $before]);
    config(['pterodactyl.auth.2fa_required' => 2]);
    $is('two-factor rule', ZrzurBot\People::needsTwoFactor($stranger->fresh()) === ! $stranger->use_totp);
    config(['pterodactyl.auth.2fa_required' => 1]);
    $is('two-factor only for administrators', ZrzurBot\People::needsTwoFactor($stranger->fresh()) === false && ZrzurBot\People::needsTwoFactor($admin->fresh()) === ! $admin->fresh()->use_totp);
    config(['pterodactyl.auth.2fa_required' => $two]);
}

if (in_array($which, [0, 3], true)) {
    $ready();
    $part('doing something');
    $got = $click($A, 'a:stop:7884b7d9');
    $is('asks first', $got['type'] === 'DeferredUpdate' && $buttons($got) === ['y:stop:7884b7d9', 'c:7884b7d9'] && str_contains($got['content'], 'Survival'), $got);
    $before = ActivityLog::query()->max('id');
    foreach (['y:stop:7884b7d9', 'y:restart:7884b7d9', 'y:kill:7884b7d9', 'a:stop:7884b7d9', 'm:7884b7d9', 'b:7884b7d9', 's:7884b7d9', 'sy:7884b7d9:x', 'y:start:c95c0d3a'] as $id) {
        $got = $click($H, $id);
        $is("subuser may not $id", (($got['followup'] ?? false) === true || (in_array($got['type'], ['Message', 'DeferredMessage'], true) && $got['ephemeral'] === true)) && preg_match('/may not|no such/', $got['content']) === 1, $got);
    }
    $is('kill is off', str_contains($click($A, 'y:kill:7884b7d9')['content'], 'may not'));
    foreach (['y:reboot:7884b7d9', 'y', 'zz:1', '', 'a:start', str_repeat(':', 50)] as $id) {
        $got = $click($A, $id);
        $is("nonsense '$id'", (($got['followup'] ?? false) === true || (in_array($got['type'], ['Message', 'DeferredMessage'], true) && $got['ephemeral'] === true)), $got);
    }
    $is('nothing happened', ActivityLog::query()->where('id', '>', $before)->where('event', 'like', 'server:%')->where('properties', 'like', '%By Zrzur%')->count() === 0);
    $got = $click($A, 'y:stop:7884b7d9');
    $is('stopped', $got['type'] === 'DeferredUpdate' && in_array('a:start:7884b7d9', $buttons($got), true) && str_contains($got['content'], 'told to stop'), $got);
    $entry = $log('server:power.stop');
    $is('activity says who and by Zrzur', $entry->actor_id === $admin->id && ($entry->properties['by'] ?? null) === 'Zrzur' && str_contains($entry->properties['useragent'] ?? '', '@pixel'), $entry);
    $got = $command($A, 'console', ['server' => '7884b7d9', 'command' => 'list']);
    $is('command to a server that is off', preg_match('/offline|did not work/', $got['content']) === 1, $got);
    $got = $click($H, 'a:start:7884b7d9');
    $is('subuser may start', in_array('n:7884b7d9', $buttons($got), true) && str_contains($got['content'], 'told to start'), $got);
    $is('activity of the subuser', $log('server:power.start')->actor_id === $helper->id);
    $got = $click($A, 'y:restart:7884b7d9');
    // On a busy computer it is still starting when the message is written for the last time.
    $is('restarted', in_array('n:7884b7d9', $buttons($got), true) && str_contains($got['content'], 'told to restart'), array_map(fn ($step) => ($step['embeds'][0]['fields'][0]['value'] ?? '').implode(' ', $buttons($step)), $got['steps']));

    $got = $command($A, 'console', ['server' => '7884b7d9', 'command' => 'say hello @everyone']);
    $is('command', str_contains($got['content'], 'say hello') && ! str_contains($says($got), '@everyone') && in_array('m:7884b7d9', $buttons($got), true), $got);
    $is('command in the activity', ($log('server:console.command')->properties['command'] ?? null) === 'say hello @everyone');
    $got = $command($H, 'console', ['server' => '7884b7d9']);
    $is('subuser reads', $got['type'] === 'DeferredMessage' && ! in_array('m:7884b7d9', $buttons($got), true), $got);
    $is('subuser does not write', str_contains($command($H, 'console', ['server' => '7884b7d9', 'command' => 'op me'])['content'], 'may not'));
    $got = $click($A, 'm:7884b7d9');
    $is('form', $got['type'] === 'Modal' && $got['modal']['custom_id'] === 'mf:7884b7d9', $got);
    $form = fn (string $who, string $text): array => $chat($who, 'ModalSubmit', ['modal' => ['custom_id' => 'mf:7884b7d9', 'fields' => [['custom_id' => 'command', 'value' => $text]]], 'message_ephemeral' => true]);
    $is('form sent', str_contains($form($A, "list\nstop")['content'], 'list stop'));
    $is('form of a subuser', str_contains($form($H, 'stop')['content'], 'may not'));
    $got = $command($A, 'console', ['server' => '7884b7d9', 'command' => 'say refuse-me']);
    $is('refused text still gets an answer', str_contains($got['content'], 'does not show'), $got);

    $got = $command($A, 'players', ['server' => '7884b7d9']);
    $is('players', str_contains($says($got), '**2** of 20\nAlma, Benno'), $got);

    $limit = $survival->backup_limit;
    // The panel allows two backups in ten minutes, and the test before this one may have made them.
    // It answers in its own process, so its limit stays: what was made before is dated an hour back.
    Backup::withTrashed()->where('server_id', $survival->id)->update(['created_at' => now()->subHour()]);
    $survival->update(['backup_limit' => 0]);
    $is('no backups allowed', str_contains($command($A, 'backup', ['server' => '7884b7d9', 'name' => 'x'])['content'], 'may not have backups'));
    $survival->update(['backup_limit' => $survival->backups()->count() + 1]);
    $got = $command($A, 'backup', ['server' => '7884b7d9', 'name' => 'Before the *event*']);
    $is('backup', str_contains($got['content'], 'is done') && str_contains($got['steps'][0]['content'] ?? '', 'is being made'), $got);
    $made = Backup::query()->where('server_id', $survival->id)->latest('id')->first();
    $is('backup name', $made?->name === 'Before the *event*' && $log('server:backup.start')->properties['by'] === 'Zrzur', $made?->name);
    $got = $command($A, 'backup', ['server' => '7884b7d9', 'name' => 'One more']);
    $is('too many backups', preg_match('/is reached \(\d+\)|several backups/', $got['content']) === 1, $got);
    $survival->update(['backup_limit' => $limit]);
    $made?->refresh();
    $made?->completed_at !== null && rescue(fn () => app(DeletesBackups::class)->delete($made));
    Backup::query()->whereKey($made?->id)->forceDelete();

    $schedule = Schedule::query()->create(['server_id' => $survival->id, 'name' => 'Nightly @everyone', 'cron_day_of_week' => '*', 'cron_month' => '*', 'cron_day_of_month' => '*', 'cron_hour' => '4', 'cron_minute' => '0', 'is_active' => false, 'is_processing' => false, 'only_when_online' => false, 'next_run_at' => now()->addDay()]);
    $is('schedule choices', array_column($type($A, 'schedule', 'schedule', ['server' => '7884b7d9', 'schedule' => 'night']), 'value') === [$schedule->hashid]);
    $got = $command($A, 'schedule', ['server' => '7884b7d9']);
    $is('schedules to choose', $buttons($got) === ['sr:7884b7d9', 'c:7884b7d9'], $got);
    $got = $click($A, 'sr:7884b7d9', [$schedule->hashid]);
    $is('schedule asks first', $buttons($got) === ["sy:7884b7d9:$schedule->hashid", "st:7884b7d9:$schedule->hashid:1", 's:7884b7d9', 'c:7884b7d9'] && ! str_contains($got['content'], '@everyone'), $got);
    $is('schedule without tasks', str_contains($click($A, "sy:7884b7d9:$schedule->hashid")['content'], 'cannot run now'));
    $schedule->tasks()->create(['sequence_id' => 1, 'action' => 'command', 'payload' => 'say from the schedule', 'time_offset' => 0, 'is_queued' => false, 'continue_on_failure' => false]);
    RateLimiter::clear("zrzurbot:act:$A");
    $got = $click($A, "sy:7884b7d9:$schedule->hashid");
    $is('schedule runs', str_contains($got['content'], 'is running now'), $got);
    $is('schedule of another server', str_contains($click($A, "sy:c95c0d3a:$schedule->hashid")['content'], 'does not exist'));
    $schedule->tasks()->delete();
    $schedule->delete();

    $part('limits');
    RateLimiter::clear("zrzurbot:act:$A");
    // Nine were done already: on a busy machine twelve real ones take longer than the minute.
    for ($i = 0; $i < 9; $i++) {
        RateLimiter::hit("zrzurbot:act:$A", 600);
    }
    $many = [];
    for ($i = 0; $i < 2; $i++) {
        $many[] = ($answer = $form($A, 'list'))['content'] ?? $says($answer);
    }
    RateLimiter::clear("zrzurbot:act:$A");
    $is('ten actions a minute', str_contains($many[1], 'at once') && ! str_contains($many[0], 'at once'), $many);
    RateLimiter::clear("zrzurbot:act:$A");
    $set = fn (array $more): array => $ask($admin, 'PUT', "$base/limits", $more + ['channels' => [], 'roles' => [], 'actions' => ['start', 'stop', 'restart', 'console', 'command', 'players', 'backup', 'schedule'], 'language' => 'en', 'address' => false]);
    foreach ([['address' => 'maybe'], ['channels' => ['x']], ['channels' => 'x'], ['roles' => [['x']]], ['actions' => ['format']]] as $wrong) {
        $is('limits '.json_encode($wrong), $set($wrong)[0] === 422);
    }
    $is('channel limit', $set(['channels' => [ROOM2]])[0] === 200);
    $is('not in this channel', str_contains($command($A, 'servers')['content'], 'this channel'));
    $is('nor link', str_contains($command($S, 'link')['content'], 'this channel'));
    $is('in the other', $command($A, 'servers', more: ['channel_id' => ROOM2])['type'] === 'DeferredMessage');
    $set(['roles' => [ROLE]]);
    $is('role', $command($A, 'servers')['type'] === 'DeferredMessage');
    $is('without the role', str_contains($command($A, 'servers', more: ['member' => ['roles' => []]])['content'], 'Your role'));
    $is('without the member', str_contains($command($A, 'servers', more: ['member' => null])['content'], 'Your role'));
    $set([]);
    // Limits of single commands count for what lies behind their buttons too.
    $rules = fn (array $some): array => $ask($admin, 'PUT', "$base/commandrules", ['rules' => $some + array_fill_keys(ZrzurBot\Bot::COMMANDS, ['on' => true, 'roles' => [], 'channels' => []])]);
    $rules(['schedule' => ['on' => true, 'roles' => [], 'channels' => [ROOM2]], 'console' => ['on' => true, 'roles' => [], 'channels' => [ROOM2]], 'servers' => ['on' => false, 'roles' => [], 'channels' => []]]);
    foreach (['s:7884b7d9', 'sr:7884b7d9', 'sy:7884b7d9:x'] as $button) {
        $is("limit of a command, button $button", str_contains($click($A, $button, ['x'])['content'] ?? '', 'this channel'));
    }
    $is('limit of a command, the form', str_contains($form($A, 'list')['content'] ?? '', 'this channel'));
    $got = $chat($A, 'Component', ['component' => ['custom_id' => 'z:servers', 'values' => []]], ['server_id' => null, 'member' => null]);
    $is('a command switched off, in the private menu', str_contains($got['content'] ?? '', 'switched off'), $got);
    $rules([]);
    $got = $set(['actions' => ['start']]);
    $is('fewer commands', array_column($zrzur('commands'), 'name') === ['help', 'link', 'unlink', 'servers', 'server', 'status', ...$more] && $got[1]['commands'] === true, array_column($zrzur('commands'), 'name'));
    $got = $command($A, 'server', ['server' => '7884b7d9']);
    $is('fewer buttons', array_values(array_diff($buttons($got), ['n:7884b7d9'])) === ['c:7884b7d9', 'link', 'l:1'], $buttons($got));
    $is('old button', str_contains($click($A, 'y:stop:7884b7d9')['content'], 'may not'));
    $is('old command', str_contains($command($A, 'console', ['server' => '7884b7d9'])['content'], 'may not'));
    $set([]);
    $is('direct message', str_contains($command($A, 'servers', more: ['server_id' => null])['content'], 'chat server'));
    $is('other server', str_contains($command($A, 'servers', more: ['server_id' => ulid()])['content'], 'chat server'));
    $is('other server, no words', $chat($A, 'Autocomplete', ['command' => ['name' => 'server', 'focused' => 'server', 'options' => []]], ['server_id' => ulid()])['choices'] === []);
}

if (in_array($which, [0, 4], true)) {
    $ready();
    $part('cards in channels');
    foreach ([['server' => 'x'], ['channel' => ulid()], ['channel' => 'x'], ['card' => false, 'alerts' => []], ['alerts' => ['fire']], ['card' => 'maybe']] as $wrong) {
        $is('post '.json_encode($wrong), $ask($admin, 'POST', "$base/posts", $wrong + $give)[0] === 422);
    }
    $got = $ask($admin, 'POST', "$base/posts", $give);
    $is('posted', $got[0] === 200 && $got[1][0]['problem'] === null && count($messages()) === 1, $got);
    $is('twice', $ask($admin, 'POST', "$base/posts", $give)[0] === 409);
    $one = Post::query()->firstOrFail();
    $disk0 = $survival->disk;
    $card = $messages()[0];
    $is('the card', $card['channel'] === ROOM2 && $card['flags'] === 1 && $buttons($card) === ['g:7884b7d9'] && ! str_contains($says($card), '"Address"'), $card);
    $watch = function () use ($clear): void { $clear(); Artisan::call('zrzurbot:watch'); };
    $watch();
    $watch();
    $is('quiet while calm', $messages()[0]['edits'] === 0, $messages()[0]['edits']);
    $one->fresh()->update(['shown_at' => now()->subMinutes(6), 'shown' => 'other']);
    $watch();
    $is('new numbers after a while', $messages()[0]['edits'] === 1);
    $power($survival, 'stop', 'offline');
    $watch();
    // The panel's own minute may have shown "stopping" in between.
    $is('a new state at once', in_array($messages()[0]['edits'], [2, 3], true) && str_contains($says($messages()[0]), 'Offline'), $messages()[0]);
    $watch();
    $watch();
    $is('stopped on purpose, no message', count($messages()) === 1, $messages());
    $got = $ask($admin, 'PUT', "$base/posts/$one->id", ['card' => true, 'address' => true, 'alerts' => ['down', 'backup', 'disk']]);
    $is('address on', str_contains($says($messages()[0]), 'Address'), $got);
    $power($survival, 'start', 'running');
    $watch();
    $is('up again is no news then', count($messages()) === 1);
    // Wings starts a crashed server again by itself, but not when it crashes a second time within a minute.
    $crash = fn () => app(\Pterodactyl\Contracts\Servers\SendsServerCommands::class)->send($survival, 'crash');
    $crash();
    for ($i = 0; $i < 30 && ($i < 4 || ZrzurBot\Reading::of($survival, true)->state !== 'running'); $i++) {
        sleep(1);
    }
    // The panel looks by itself at every full minute, and that would count as one of the two looks here.
    while ((int) date('s') < 8 || (int) date('s') > 40) {
        sleep(1);
    }
    $crash();
    sleep(4);
    Cache::forget("resources:$survival->uuid");
    $state = ZrzurBot\Reading::of($survival, true)->state;
    if ($state === 'offline') {
        $unseen = fn () => $one->fresh()->update(['off_count' => 0, 'off_since' => null]);
        // The scheduler and a listener that has just begun come seconds after each other.
        Cache::forget('zrzurbot:looked');
        $unseen();
        ZrzurBot\Work::round();
        ZrzurBot\Work::round();
        $is('two looks seconds apart count once', count($messages()) === 1 && $one->fresh()->off_count === 1, [count($messages()), $one->fresh()->off_count]);
        // From here the looks are counted: none has happened, and for a while none happens by itself.
        Cache::put('zrzurbot:looked', true, 60);
        $unseen();
        $watch();
        $is('one check is not enough', count($messages()) === 1);
        $watch();
        $is('down', count($messages()) === 2 && str_contains($says($messages()[1]), 'went offline'), $messages());
        $watch();
        $is('down only once', count($messages()) === 2);
    } else {
        echo "! the server came back by itself after the crash ($state): the message about a crash is only checked in steps below\n";
    }
    $power($survival, 'start', 'running');
    $watch();
    $state === 'offline' && $is('up', count($messages()) === 3 && str_contains($says($messages()[2]), 'online again'), $messages());
    $count = count($messages());
    Backup::query()->create(['server_id' => $survival->id, 'uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Broken `one`', 'ignored_files' => [], 'disk' => 'wings', 'is_successful' => false, 'completed_at' => now()->addSecond()]);
    $watch();
    $watch();
    $is('failed backup, once', count($messages()) === $count + 1 && str_contains($says(array_slice($messages(), -1)[0]), 'failed'), $messages());
    Backup::query()->where('name', 'Broken `one`')->forceDelete();
    // Zrzur does not answer for a while: what there was to say is said later, and once.
    $broken = fn (string $name, int $in) => Backup::query()->create(['server_id' => $survival->id, 'uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => $name, 'ignored_files' => [], 'disk' => 'wings', 'is_successful' => false, 'completed_at' => now()->addSeconds($in)]);
    $count = count($messages());
    $broken('Broken two', 2);
    $survival->update(['disk' => 1]);
    $one->fresh()->update(['told_disk' => false]);
    store(function (array &$all): void { $all['fail'] = [['on' => 'POST /channels', 'times' => 2, 'status' => 503, 'body' => []]]; });
    $watch();
    $is('Zrzur is away: nothing arrives', count($messages()) === $count && $one->fresh()->problem !== null, $messages());
    $one->fresh()->update(['retry_at' => now()->subSecond()]);
    $watch();
    $watch();
    $late = implode("\n", array_map($says, array_slice($messages(), $count)));
    $is('said when it is back, once', substr_count($late, 'Broken two') === 1, $late);
    $is('the disk too', substr_count($late, '%') === ((int) ZrzurBot\Reading::of($survival, true)->full($survival->fresh()) >= 90 ? 1 : 0), $late);
    $is('and all is well again', $one->fresh()->problem === null, $one->fresh()->toArray());
    $survival->update(['disk' => $disk0]);
    $one->fresh()->update(['told_disk' => false]);
    $count = count($messages());
    Backup::query()->where('name', 'Broken two')->forceDelete();
    $disk = $survival->disk;
    $survival->update(['disk' => 1]);
    $watch();
    $watch();
    $full = ZrzurBot\Reading::of($survival, true)->full($survival->fresh());
    $full >= 90 ? $is('disk full, once', count($messages()) === $count + 1, $messages()) : print("! the disk of the test server is empty ($full %), only checked in steps\n");
    $survival->update(['disk' => $disk]);

    store(function (array &$all): void { foreach ($all['messages'] as $id => $message) if ($message['edits'] > 0) unset($all['messages'][$id]); });
    $one->fresh()->update(['shown' => 'other', 'shown_at' => null]);
    $watch();
    $is('deleted message is noticed', $ask($admin, 'GET', "$base/posts")[1][0]['problem'] === 'gone');
    $count = count($messages());
    $watch();
    $is('and not written again by itself', count($messages()) === $count);
    $broken('Broken three', 3);
    $watch();
    $is('the messages go on without the card', count($messages()) === $count + 1 && str_contains($says(array_slice($messages(), -1)[0]), 'Broken three'), $messages());
    Backup::query()->where('name', 'Broken three')->forceDelete();
    $count = count($messages());
    $clear();
    $got = $ask($admin, 'POST', "$base/posts/$one->id/again");
    $is('but on request', $got[1][0]['problem'] === null && count($messages()) === $count + 1, $got);
    $got = $ask($admin, 'POST', "$base/posts", ['channel' => CLOSED] + $give);
    $is('no right to write', array_column($got[1], 'problem') === [null, 'forbidden'], $got);
    $asks = count($zrzur('log'));
    $watch();
    $is('waits before it tries again', count(array_filter(array_slice($zrzur('log'), $asks), fn ($line) => str_contains($line, CLOSED))) === 0);
    store(function (array &$all): void { $all['fail'] = [['on' => 'PATCH /channels', 'times' => 1, 'status' => 429, 'body' => ['retry_after' => 60_000]]]; });
    $one->fresh()->update(['shown' => 'other', 'shown_at' => null]);
    $watch();
    $is('told to wait', $one->fresh()->problem === null && $one->fresh()->shown === 'other');
    $watch();
    $is('and goes on', $one->fresh()->shown !== 'other');
    $is('remove', $ask($admin, 'DELETE', "$base/posts/$one->id")[0] === 204 && ! isset($zrzur('messages')[$one->message_id]));
    foreach ([['PUT', "/posts/$one->id", ['card' => true, 'address' => false, 'alerts' => []]], ['POST', "/posts/$one->id/again", []], ['DELETE', "/posts/$one->id", []], ['DELETE', '/links/999999', []]] as [$method, $path, $body]) {
        $is("gone $method $path", $ask($admin, $method, $base.$path, $body)[0] === 404);
    }

    $part('the steps of the messages');
    $state = new Post(['off_count' => 0, 'told_down' => false, 'told_disk' => false, 'alerts' => []]);
    $no = fn (): bool => false;
    $steps = function (array $states, ?callable $wanted = null) use ($state, $no): array {
        return array_map(fn (string $one): ?string => Watch::upOrDown($state, $one, $wanted ?? $no), $states);
    };
    $is('crash and back', $steps(['running', 'offline', 'starting', 'running', 'offline', 'offline', 'offline', 'starting', 'running', 'running']) === [null, null, null, null, null, 'news_down', null, null, 'news_up', null]);
    $is('node silent', $steps(['silent', 'silent', 'silent', 'silent', 'running']) === [null, null, 'news_silent', null, 'news_up']);
    $is('stopped by somebody', $steps(['offline', 'offline', 'offline', 'running'], fn () => true) === [null, null, null, null]);
    $state->off_count = -1;
    $is('was off from the start', $steps(['offline', 'offline', 'silent', 'silent', 'silent', 'running', 'offline', 'offline']) === [null, null, null, null, null, null, null, 'news_down']);
    $is('disk', array_map(fn (?int $full): bool => Watch::diskFull($state, $full), [50, 89, 90, 95, 85, 91, 79, 90, null]) === [false, false, true, false, false, false, false, true, false]);
}

if (in_array($which, [0, 5], true)) {
    $ready();
    $part('leaving');
    $got = $click($S, 'u');
    $is('unlink in the chat', $got['type'] === 'DeferredUpdate' && ! Link::query()->where('zrzur_id', $S)->exists(), $got);
    $is('activity of that', $log('user:zrzur.unlink')?->actor_id === $stranger->id && ($log('user:zrzur.unlink')->properties['by'] ?? null) === 'Zrzur');
    $is('unlink asks', $buttons($command($A, 'unlink')) === ['u', 'x'] && $click($A, 'x')['content'] === 'Nothing was changed.');
    $is('unlink in the panel', $ask($friend, 'DELETE', "$own/link")[0] === 204 && str_contains($command($F, 'servers')['content'], '/link'));
    $got = $ask($admin, 'GET', "$base/links");
    $is('list of people', $got[1]['total'] === 2 && $got[1]['links'][0]['user'] === 'zbothelper', $got);
    $is('unlink by the administrator', $ask($admin, 'DELETE', "$base/links/".$got[1]['links'][0]['id'])[0] === 204 && str_contains($command($H, 'servers')['content'], '/link'));
    store(function (array &$all): void { $all['out'] = true; });
    $is('bot thrown out', $ask($admin, 'POST', "$base/check")[0] === 422);
    store(function (array &$all): void { $all['out'] = false; });
    // The bot was deleted on Zrzur, or its token replaced: the saved one is refused.
    store(function (array &$all): void {
        $all['token'] = 'another_'.$all['token'];
    });
    foreach ([['POST', '/check'], ['GET', '/found']] as [$method, $route]) {
        $is("deleted bot, said so by $route", ($got = $ask($admin, $method, $base.$route))[0] === 422 && str_contains($got[2], 'This bot is gone'), $got);
    }
    store(function (array &$all) use ($token): void {
        $all['token'] = $token;
    });
    $is('check', $ask($admin, 'POST', "$base/check")[0] === 200 && $ask($admin, 'POST', "$base/commands")[0] === 200);
    $is('another bot forgets the server', (function () use ($ask, $admin, $base, $token): bool {
        store(function (array &$all): void { $all['me']['_id'] = ulid(); });
        $got = $ask($admin, 'POST', "$base/bot", ['token' => $token, 'api' => API]);

        return $got[1]['server'] === null && $got[1]['secret'] === false && Post::query()->count() === 0 && Link::query()->count() === 1;
    })());
    store(function (array &$all): void { $all['me']['_id'] = BOT; });
    $ask($admin, 'POST', "$base/bot", ['token' => $token, 'api' => API]);
    $ask($admin, 'POST', "$base/server", ['server' => CHAT]);
    $clear();
    $ask($admin, 'POST', "$base/posts", $give);
    $is('one card', count(array_filter($messages(), fn ($one) => $buttons($one) !== [])) === 1);
    AdminController::leave();
    $is('switched off, nothing dead stays in the chat', $zrzur('commands') === [] && array_filter($messages(), fn ($one) => $buttons($one) !== []) === [] && Post::query()->count() === 1 && Link::query()->count() === 1);
    Artisan::call('zrzurbot:watch');
    $is('switched on again it comes back', count($zrzur('commands') ?? []) > 5 && count(array_filter($messages(), fn ($one) => $buttons($one) !== [])) === 1, $messages());
    $is('disconnect', $ask($admin, 'DELETE', "$base/bot")[0] === 204 && $zrzur('commands') === [] && array_filter($messages(), fn ($one) => $buttons($one) !== []) === [] && Link::query()->count() === 0 && Post::query()->count() === 0, $messages());
    $kept = DB::table('extension_settings')->where('extension', 'zrzurbot')->pluck('key')->all();
    // Whether servers may have a bot of their own is the administrator's word and has nothing to do with the panel's bot.
    $is('nothing kept', array_diff($kept, ['private_network', 'own_bots', 'own_most']) === [], $kept);
}

$is('Zrzur would have taken everything', ($zrzur('wrong') ?? []) === [], $zrzur('wrong'));
$is('first answer within two seconds while the machine is not overloaded', $calm < 2, $calm);

$done = true;
printf("  %d answers over https came after more than the three seconds of Zrzur\n", $over);
printf("%d fine, %d wrong. Slowest first answer: %d ms, while not overloaded %d ms\n", $good, $bad, $slowest * 1000, $calm * 1000);
exit($bad ? 1 : 0);
