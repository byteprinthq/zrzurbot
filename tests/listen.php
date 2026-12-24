<?php

// The bot's own connection: one listener, never two, back after it dies, nothing without a token. With socket.php and zrzur.php.

use Illuminate\Contracts\Http\Kernel;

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


$dir = __DIR__;
$part = fn (string $name) => print "- $name\n";
$until = function (callable $fine, int $seconds): bool {
    $end = microtime(true) + $seconds;
    do {
        if ($fine()) {
            return true;
        }
        usleep(250_000);
    } while (microtime(true) < $end);

    return false;
};
$listeners = fn (): array => array_values(array_filter(array_map(intval(...), explode("\n", (string) shell_exec("ps -o pid,args | grep 'artisan zrzurbot:listen' | grep -v -e grep -e ' sh -c'"))), static fn (int $pid): bool => $pid > 0));
$start = fn () => exec('cd /app && nohup php artisan zrzurbot:listen >/dev/null 2>&1 &');

$part('nothing to do, nothing started');
ZrzurBot\Bot::settings()->set('token', '');
$is('without a token nothing is wanted', ! ZrzurBot\Work::listen() && ! ZrzurBot\Work::events() && ! ZrzurBot\Work::watch());
ZrzurBot\Bot::settings()->setSecret('token', $token);
$is('with a token the listener is wanted', ZrzurBot\Work::listen());

$part('over the socket');
$is('the servers come from the first answer', (ZrzurBot\Gateway::servers()[0]['name'] ?? null) === 'Pretended');
$start();
$is('it signs in', $until(fn () => ZrzurBot\Gateway::listening(), 30));
$is('running, so none is started', ZrzurBot\Gateway::running() && ! ZrzurBot\Work::listen());
$start();
sleep(8);
$is('never two', count($listeners()) === 1, $listeners());
$id = '01ASK000000000000000000001';
file_put_contents("$dir/send-1", json_encode(['type' => 'InteractionCreate', 'interaction' => ['_id' => $id, 'type' => 'Command', 'application_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA',
    'channel_id' => '01R00M0000000000000000000A', 'user' => ['_id' => '01PERS0N0000000000000000FF', 'username' => 'someone'], 'command' => ['name' => 'servers'], 'token' => 'tok']]));
$asked = microtime(true);
$is('a command is answered', $until(fn () => isset($zrzur('callbacks')[$id]), 8), $zrzur('callbacks'));
printf("  answered after %d ms\n", (int) ((microtime(true) - $asked) * 1000));
$is('it pings', $until(fn () => is_file("$dir/pings"), 30));

if (($argv[1] ?? '') === 'deaf') {
    $part('a connection that died without a word');
    sleep(75);
    $is('one that answers stays', ZrzurBot\Gateway::listening() && count($listeners()) === 1, $listeners());
    $old = $listeners()[0] ?? 0;
    touch("$dir/deaf");
    $is('it is noticed', $until(fn () => ! in_array($old, $listeners(), true), 110), $listeners());
    unlink("$dir/deaf");
    ZrzurBot\Bot::settings()->set('token', '');
    printf("%d fine, %d wrong.\n", $good, $bad);
    exit($bad ? 1 : 0);
}

$part('three press at once while the rest of each answer takes four seconds');
$friend = Pterodactyl\Models\User::query()->where('username', 'friend')->firstOrFail();
ZrzurBot\Prefs::query()->whereKey($friend->id)->delete();
ZrzurBot\Link::query()->updateOrCreate(['user_id' => $friend->id], ['zrzur_id' => '01PERS0N0000000000000000FF', 'name' => 'friend']);
$press = function (string $id) use ($dir): void {
    file_put_contents("$dir/$id.tmp", json_encode(['type' => 'InteractionCreate', 'interaction' => ['_id' => $id, 'type' => 'Command', 'application_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA',
        'channel_id' => '01R00M0000000000000000000A', 'user' => ['_id' => '01PERS0N0000000000000000FF', 'username' => 'friend'], 'command' => ['name' => 'servers'], 'token' => 'tok']]));
    rename("$dir/$id.tmp", "$dir/send-$id");
};
file_put_contents("$dir/slow", '1');
$ids = ['01ASK000000000000000000002', '01ASK000000000000000000003', '01ASK000000000000000000004'];
$asked = microtime(true);
foreach ($ids as $one) {
    $press($one);
}
$answered = fn (array $ids): int => count(array_intersect_key($zrzur('callbacks') ?? [], array_flip($ids)));
$is('all three have their first answer before the first one is finished', $until(fn () => $answered($ids) === 3, 3), $zrzur('callbacks'));
printf("  first answers after %d ms\n", (int) ((microtime(true) - $asked) * 1000));
$finished = fn (): int => count(array_filter($zrzur('log') ?? [], fn (string $line): bool => str_starts_with($line, 'PATCH /interactions/') && str_ends_with($line, '/original')));
$is('and all three are finished side by side', $until(fn () => $finished() >= 3, 12), $zrzur('log'));
printf("  all finished after %d ms\n", (int) ((microtime(true) - $asked) * 1000));
unlink("$dir/slow");
$press('01ASK000000000000000000005');
$is('the listener still answers after that', $until(fn () => $answered(['01ASK000000000000000000005']) === 1, 8));
$is('one listener, no leftovers', $until(fn () => count($listeners()) === 1, 10), $listeners());

$part('an update: the successor signs in before the old one ends');
$old = $listeners()[0] ?? 0;
$before = count($zrzur('log') ?? []);
touch('/app/extensions/zrzurbot/extension.json', time() + 7);
$sent = [];
$gone = 0;
for ($i = 0; $i < 90 && $gone < 6; $i++) {
    $sent[] = $id = sprintf('01ASK0000000000000000%05d', 100 + $i);
    $press($id);
    usleep(1_200_000);
    $gone += ($listeners() !== [] && ! in_array($old, $listeners(), true)) ? 1 : 0;
    if ($i % 20 === 19) {
        Illuminate\Support\Facades\RateLimiter::clear('zrzurbot:use:01PERS0N0000000000000000FF');
    }
}
$is('another process has taken over', $listeners() !== [] && ! in_array($old, $listeners(), true), [$old, $listeners()]);
$is('every press during the change is answered', $until(fn () => $answered($sent) === count($sent), 10), [count($sent), $answered($sent)]);
$twice = array_filter(array_count_values(array_slice($zrzur('log') ?? [], $before)), fn (int $n, string $line): bool => $n > 1 && str_ends_with($line, '/callback'), ARRAY_FILTER_USE_BOTH);
$is('and none twice', $twice === [], $twice);
printf("  %d presses across the change, %d answered\n", count($sent), $answered($sent));
$is('one again', $until(fn () => count($listeners()) === 1, 60), $listeners());

$part('a busy machine');
$cores = max(2, (int) shell_exec('nproc'));
for ($i = 0; $i < 2 * $cores; $i++) {
    exec("nohup timeout 45 php -r 'while (true) {}' >/dev/null 2>&1 &");
}
sleep(2);
ZrzurBot\Prefs::query()->whereKey($friend->id)->delete();
$times = [];
for ($i = 0; $i < 10; $i++) {
    Illuminate\Support\Facades\RateLimiter::clear('zrzurbot:use:01PERS0N0000000000000000FF');
    $id = sprintf('01ASK0000000000000000%05d', 300 + $i);
    $asked = microtime(true);
    $press($id);
    $until(fn () => $answered([$id]) === 1, 10);
    $times[] = (int) ((microtime(true) - $asked) * 1000);
    usleep(300_000);
}
$is('every first answer inside the three seconds Zrzur waits, with every core busy twice', max($times) < 3000, $times);
printf("  %d cores, %d busy programs: first answers %s ms, slowest %d\n", $cores, 2 * $cores, implode(' ', $times), max($times));
exec("pkill -f 'while \\(true\\)'");

$part('killed, then back');
$old = $listeners()[0] ?? 0;
posix_kill($old, 9);
$is('the lock is free at once', $until(fn () => ! ZrzurBot\Gateway::running(), 5));
Illuminate\Support\Facades\Cache::forget('zrzurbot:listening');
$is('and it is wanted again', ZrzurBot\Work::listen());
Illuminate\Support\Facades\Artisan::call('schedule:run');
$is('the scheduler brings it back', $until(fn () => ZrzurBot\Gateway::listening() && ($listeners()[0] ?? $old) !== $old, 40), $listeners());
$new = $listeners()[0] ?? 0;
$memory = function (int $pid): string {
    preg_match('/VmRSS:\s+(\d+)/', (string) @file_get_contents("/proc/$pid/status"), $found);

    return isset($found[1]) ? round($found[1] / 1024).' MB' : '?';
};
$first = $memory($new);
sleep((int) (getenv('WATCH_SECONDS') ?: 60));
// Somebody installing on the same panel meanwhile makes it hand over: then the successor is measured.
if (! in_array($new, $listeners(), true)) {
    echo "  (handed over meanwhile)\n";
    $new = $listeners()[0] ?? 0;
}
printf("  memory %s after the start, %s after %d s more\n", $first, $memory($new), (int) (getenv('WATCH_SECONDS') ?: 60));
ZrzurBot\Bot::settings()->set('token', '');
$is('without the token it ends by itself', $until(fn () => ! ZrzurBot\Gateway::running(), 40));
printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
