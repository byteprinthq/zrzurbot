<?php

// What more.php and bots.php stand on: a panel with two more people, the pretended Zrzur, and short words for what somebody does in the chat or on
// the pages. It removes everything it made when the test ends, however it ends.

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use ZrzurBot\Answer;
use ZrzurBot\Bot;
use ZrzurBot\Commands;
use ZrzurBot\Entry;
use ZrzurBot\Gateway;
use ZrzurBot\Link;
use ZrzurBot\Neighbour;
use ZrzurBot\Own;
use ZrzurBot\Post;
use ZrzurBot\Rule;
use ZrzurBot\Text;

require '/app/vendor/autoload.php';
require __DIR__.'/zrzur.php';
$app = require '/app/bootstrap/app.php';
// As the listener has it.
$app->instance('request', Request::create('http://localhost'));
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
foreach ([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class] as $class) {
    $app->bind($class, fn () => new class { public function handle($r, $next) { return $next($r); } });
}

const API = 'http://127.0.0.1:9177';
const BOT = '01ZB0T000000000000000000AA';
const CHAT = '01SERVER0000000000000000AA';
const ROOM = '01R00M0000000000000000000A';
const ROLE = '01R0E00000000000000000000A';

$good = $bad = 0;
$is = function (string $name, bool $fine, mixed $got = null) use (&$good, &$bad): void {
    $fine ? $good++ : $bad++;
    if (! $fine) {
        echo "WRONG $name  ".mb_substr(is_string($got) ? $got : (string) json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 900)."\n";
    }
};
$part = fn (string $name) => print "- $name\n";
$zrzur = fn (string $key): mixed => store(fn (array &$all): mixed => $all[$key] ?? null);
$place = fn (string $id, string $room): array => ['_id' => $id, 'name' => 'Pixel Friends', 'channels' => [['channel_type' => 'TextChannel', '_id' => $room, 'name' => 'servers']], 'roles' => [ROLE => ['name' => 'Crew']]];
$token = 'pretended_'.bin2hex(random_bytes(24));
store(function (array &$all) use ($token, $place): void {
    $all = ['token' => $token, 'me' => ['_id' => BOT, 'username' => 'Gatekeeper', 'bot' => ['owner' => 'x']], 'server' => $place(CHAT, ROOM), 'messages' => [], 'interactions' => [], 'log' => []];
});

$admin = User::query()->where('username', 'admin')->firstOrFail();
$survival = Server::query()->where('name', 'Survival')->firstOrFail();
$lobby = Server::query()->where('name', 'Lobby')->firstOrFail();
$mine = $survival->uuidShort;
$drop = function () use ($admin): void {
    Server::query()->where('name', 'like', 'zbot many %')->pluck('id')->chunk(100)->each(fn ($ids) => DB::table('servers')->whereIn('id', $ids)->delete());
    User::query()->whereIn('username', ['zbothelper', 'zbotstranger'])->each(function (User $user) use ($admin): void { DB::table('servers')->where('owner_id', $user->id)->where('name', 'like', 'zbot many %')->delete(); DB::table('servers')->where('owner_id', $user->id)->update(['owner_id' => $admin->id]); $user->delete(); });
};
$drop();
$person = function (string $name) use ($admin): User {
    $new = $admin->replicate(['uuid']);
    $new->forceFill(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'username' => $name, 'email' => "$name@example.test", 'root_admin' => false, 'external_id' => null])->save();

    return $new;
};
$helper = $person('zbothelper');
$stranger = $person('zbotstranger');
$sub = $survival->subusers()->create(['user_id' => $helper->id, 'permissions' => ['websocket.connect']]);
$private = Bot::privateNetwork();
// Not what a run left behind that was cut off.
Bot::forget('own_bots', 'own_most');
$settings = ['api' => API, 'bot_id' => BOT, 'bot_name' => 'Gatekeeper', 'server_id' => CHAT, 'server_name' => 'Pixel Friends', 'app' => 'https://app.zrzur.test', 'private_network' => true];
Bot::settings()->setSecret('token', $token);
Bot::settings()->setMany($settings);
$A = '01PERS0N0000000000000000AA';
$H = '01PERS0N0000000000000000HH';
$S = '01PERS0N0000000000000000SS';
$N = '01PERS0N0000000000000000NN';
$links = Link::query()->whereIn('user_id', [$admin->id])->pluck('id')->all();
Link::query()->whereKey($links)->delete();
foreach ([[$A, $admin], [$H, $helper], [$S, $stranger]] as [$who, $user]) {
    DB::table('zrzurbot_people')->where('user_id', $user->id)->update(['left_at' => null]);
    Link::query()->create(['user_id' => $user->id, 'zrzur_id' => $who, 'name' => 'pixel']);
}
$was = array_intersect_key($survival->getAttributes(), array_flip(['name', 'owner_id', 'backup_limit', 'status']));
register_shutdown_function(function () use ($private, $drop, $was, $survival): void {
    DB::table('servers')->where('id', $survival->id)->update($was);
    foreach (Own::query()->get() as $own) {
        $own->away();
    }
    ZrzurBot\AdminController::clear();
    Bot::settings()->set('private_network', $private);
    Bot::forget('own_bots', 'own_most');
    $drop();
    DB::table('allocations')->where('ip', '192.0.2.77')->delete();
});

$firsts = $takes = [];
/** Somebody does something in the chat; with $own, in the chat of that bot. Gives what this person sees in the end. */
$chat = function (string $who, string $kind, array $what, array $more = [], ?Own $own = null) use ($is, &$firsts, &$takes): array {
    foreach (['use', 'act', 'words'] as $limit) {
        RateLimiter::clear("zrzurbot:$limit:$who");
    }
    $id = ulid();
    $key = bin2hex(random_bytes(16));
    $asked = array_filter($more + ['_id' => $id, 'version' => 1, 'application_id' => $own->bot_id ?? BOT, 'type' => $kind, 'token' => $key, 'user' => ['_id' => $who, 'username' => 'pixel'], 'member' => ['roles' => [ROLE]],
        'server_id' => $own->chat_id ?? CHAT, 'channel_id' => ROOM, 'locale' => 'en'] + $what, fn ($part) => $part !== null);
    store(function (array &$all) use ($id, $key): void { $all['interactions'][$id] = ['token' => $key, 'status' => 'Pending', 'updates' => false]; });
    $start = microtime(true);
    [$answer, $after] = Own::as($own, fn (): array => Answer::to($asked));
    $firsts[] = microtime(true) - $start;
    try {
        check_answer($answer, $kind);
    } catch (DomainException $why) {
        $is('answer Zrzur would take', false, [$why->getMessage(), $what, $answer]);
    }
    // What the listener would have sent before anything was read must be the same kind of answer.
    $first = Answer::first($asked);
    if ($first !== null && $after !== null) {
        $is('the first answer fits', $first['type'] === $answer['type'], [$first, $answer['type'], $what]);
    }
    if ($after === null) {
        return ['type' => $answer['type'], 'choices' => $answer['choices'] ?? null, 'modal' => $answer['modal'] ?? null] + ($answer['data'] ?? []);
    }
    store(function (array &$all) use ($id, $answer): void { $all['interactions'][$id]['updates'] = $answer['type'] === 'DeferredUpdate'; $all['interactions'][$id]['status'] = 'Deferred'; });
    Own::as($own, $after);
    $takes[$what['command']['name'] ?? explode(':', $what['component']['custom_id'] ?? $what['modal']['custom_id'] ?? '')[0]][] = microtime(true) - $start;
    $now = store(fn (array &$all) => $all['interactions'][$id]);

    return ['type' => $answer['type'], 'ephemeral' => $answer['data']['ephemeral'] ?? null, 'steps' => $now['steps'] ?? []] + ($now['message'] ?? []);
};
$command = fn (string $who, string $name, array $options = [], ?Own $own = null, array $more = []): array => $chat($who, 'Command', ['command' => ['name' => $name, 'options' => array_map(fn ($key, $value) => ['name' => $key, 'value' => $value], array_keys($options), $options)]], $more, $own);
$click = fn (string $who, string $id, array $values = [], ?Own $own = null, array $more = []): array => $chat($who, 'Component', ['component' => ['custom_id' => $id, 'values' => $values], 'message_ephemeral' => true], $more, $own);
$form = fn (string $who, string $id, array $fields, ?Own $own = null): array => $chat($who, 'ModalSubmit', ['modal' => ['custom_id' => $id, 'fields' => array_map(fn ($key, $value) => ['custom_id' => $key, 'value' => $value], array_keys($fields), $fields)], 'message_ephemeral' => true], [], $own);
$buttons = fn (array $message): array => array_map(fn ($one) => $one['custom_id'] ?? 'link', array_merge([], ...array_map(fn ($row) => $row['components'], $message['components'] ?? [])));
$choices = fn (array $message, int $row = 0): array => $message['components'][$row]['components'][0]['options'] ?? [];
$menu = function (array $message): array { foreach ($message['components'] ?? [] as $row) { if ($row['components'][0]['type'] === 'StringSelect') { return array_column($row['components'][0]['options'], 'value'); } } return []; };
$says = fn (array $message): string => ($message['content'] ?? '').json_encode($message['embeds'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$log = fn (string $event): ?ActivityLog => ActivityLog::query()->where('event', $event)->latest('id')->first();
$straight = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel): array {
    $request = Request::create($path, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $user && $app['auth']->guard('web')->setUser($user->fresh());
    $answer = $kernel->handle($request);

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
$allowed = fn (array $actions) => Bot::settings()->set('actions', $actions);
$power = function (Server $server, string $signal, string $state): void {
    app(Pterodactyl\Contracts\Servers\SendsServerPower::class);
    for ($i = 0; $i < 120 && ZrzurBot\Reading::of($server, true)->state !== $state; $i++) {
        $i % 20 === 0 && rescue(fn () => Pterodactyl\Facades\Daemon::server($server)->power($signal), report: false);
        usleep(500_000);
    }
};

$plus = function (string $letter, string $name) use ($place): array {
    $bot = '01ZB0T00000000000000000'.$letter.'0P';
    $made = ['token' => 'pretended_'.bin2hex(random_bytes(24)), 'bot' => $bot, 'chat' => '01SERVER00000000000000'.$letter.'0PP', 'room' => '01R00M00000000000000000'.$letter.'PP'];
    store(function (array &$all) use ($made, $name, $place): void { $all['bots'][$made['token']] = ['me' => ['_id' => $made['bot'], 'username' => $name, 'bot' => ['owner' => 'x']], 'server' => $place($made['chat'], $made['room'])]; });

    return $made;
};
