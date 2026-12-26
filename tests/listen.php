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
// Other ids in every run: a press seen in the last quarter of an hour is not answered again.
$run = '01A'.substr(str_shuffle('BCDEFGHJKMNPQRSTVWXYZ'), 0, 2);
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
$listeners = listeners(...);
$start = fn () => exec('cd /app && nohup php artisan zrzurbot:listen >/dev/null 2>&1 &');

$part('nothing to do, nothing started');
ZrzurBot\Bot::settings()->set('token', '');
$is('without a token nothing is wanted', ! ZrzurBot\Work::listen() && ! ZrzurBot\Work::events() && ! ZrzurBot\Work::watch());
ZrzurBot\Bot::settings()->setSecret('token', $token);
$is('with a token the listener is wanted', ZrzurBot\Work::listen());

$part('over the socket');
$is('the servers come from the first answer', (ZrzurBot\Gateway::servers()[0]['name'] ?? null) === 'Pretended');
// Reading the servers above was a sign-in too.
$signed = fn (): int => strlen((string) @file_get_contents("$dir/signed"));
$before = $signed();
$began = microtime(true);
$start();
// How long PHP needs to start says something about the machine, not about the bot: it is written down, not judged.
$is('it signs in', $until(fn () => ZrzurBot\Gateway::running() && ZrzurBot\Gateway::listening(), 90));
$took = microtime(true) - $began;
// Fields 14 and 15 of the process, in hundredths of a second: what the start really costs, however busy the machine is.
$used = array_sum(array_slice(explode(' ', (string) preg_replace('/^.*\) /', '', (string) @file_get_contents('/proc/'.($listeners()[0] ?? 0).'/stat'))), 11, 2)) / 100;
printf("  signed in %.1f s after the start, %.1f s of processor time (usual: 3 on a panel with forty extensions, less than 1 with this one alone)\n", $took, $used);
$is('the start costs no more than three times the usual', $used > 0 && $used < 9, $used);
$is('running, so none is started', ZrzurBot\Gateway::running() && ! ZrzurBot\Work::listen());
$first = $listeners();
$start();
sleep(2);
// The second one starts, finds the lock taken and goes. It never signs in, however long its start takes.
$is('the second one goes', $until(fn () => $listeners() === $first, 90), [$first, $listeners()]);
$is('never two signed in', $signed() === $before + 1, [$before, $signed()]);
$id = $run.'000000000000000000001';
file_put_contents("$dir/send-1", json_encode(['type' => 'InteractionCreate', 'interaction' => ['_id' => $id, 'type' => 'Command', 'application_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA',
    'channel_id' => '01R00M0000000000000000000A', 'user' => ['_id' => '01PERS0N0000000000000000FF', 'username' => 'someone'], 'command' => ['name' => 'servers'], 'token' => 'tok']]));
$asked = microtime(true);
$is('a command is answered', $until(fn () => isset($zrzur('callbacks')[$id]), 8), $zrzur('callbacks'));
printf("  answered after %d ms\n", (int) ((microtime(true) - $asked) * 1000));
$is('it pings', $until(fn () => is_file("$dir/pings"), 30));

// What is due every minute is done by the listener itself: the scheduler starts nothing while it runs.
store(function (array &$all): void { $all['server']['channels'] = [['channel_type' => 'TextChannel', '_id' => '01R00M0000000000000000000A', 'name' => 'servers']]; });
$card = ZrzurBot\Post::query()->forceCreate(['server_id' => Pterodactyl\Models\Server::query()->where('name', 'Survival')->value('id'), 'channel_id' => '01R00M0000000000000000000A', 'card' => true, 'alerts' => []]);
$is('the listener writes a card by itself', $until(fn () => $card->fresh()->message_id !== null, 150), $card->fresh()->only(['problem', 'message_id']));
$card->delete();

if (($argv[1] ?? '') === 'deaf') {
    $part('a connection that died without a word');
    sleep(75);
    $is('one that answers stays', ZrzurBot\Gateway::listening() && count($listeners()) === 1, $listeners());
    $old = $listeners()[0] ?? 0;
    touch("$dir/deaf");
    $is('it is noticed', $until(fn () => ! ZrzurBot\Gateway::listening(), 110), $listeners());
    unlink("$dir/deaf");
    $is('and connected again', $until(fn () => ZrzurBot\Gateway::listening(), 60), $listeners());
    $is('by the same process', $listeners() === [$old], [$old, $listeners()]);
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
$ids = [$run.'000000000000000000002', $run.'000000000000000000003', $run.'000000000000000000004'];
$asked = microtime(true);
foreach ($ids as $one) {
    $press($one);
}
$answered = fn (array $ids): int => count(array_intersect_key($zrzur('callbacks') ?? [], array_flip($ids)));
$is('all three have their first answer before the first one is finished', $until(fn () => $answered($ids) === 3, 3), $zrzur('callbacks'));
printf("  first answers after %d ms\n", (int) ((microtime(true) - $asked) * 1000));
$finished = fn (): int => count(array_filter($ids, fn (string $one): bool => in_array("PATCH /interactions/$one/tok/original", $zrzur('log') ?? [], true)));
$is('and all three are finished side by side', $until(fn () => $finished() === 3, 12), $zrzur('log'));
printf("  all finished after %d ms\n", (int) ((microtime(true) - $asked) * 1000));
unlink("$dir/slow");
$press($run.'000000000000000000005');
$is('the listener still answers after that', $until(fn () => $answered([$run.'000000000000000000005']) === 1, 8));
$is('one listener, no leftovers', $until(fn () => count($listeners()) === 1, 10), $listeners());

$part('the word that a first answer arrived never comes');
file_put_contents("$dir/lost", '1');
$press($one = $run.'000000000000000000006');
$is('the answer is finished all the same', $until(fn () => in_array("PATCH /interactions/$one/tok/original", $zrzur('log') ?? [], true), 20), array_slice($zrzur('log') ?? [], -6));
unlink("$dir/lost");

$part('an update: the successor signs in before the old one ends');
$old = $listeners()[0] ?? 0;
$before = count($zrzur('log') ?? []);
touch('/app/extensions/zrzurbot/extension.json', time() + 7);
$sent = [];
$gone = 0;
for ($i = 0; $i < 90 && $gone < 6; $i++) {
    $sent[] = $id = $run.sprintf('0000000000000000%05d', 100 + $i);
    $press($id);
    usleep(1_200_000);
    $gone += ($listeners() !== [] && ! in_array($old, $listeners(), true)) ? 1 : 0;
    if ($i % 20 === 19) {
        Illuminate\Support\Facades\RateLimiter::clear('zrzurbot:use:01PERS0N0000000000000000FF');
    }
}
$is('another process has taken over', $listeners() !== [] && ! in_array($old, $listeners(), true), [$old, $listeners()]);
$is('every press during the change is answered', $until(fn () => $answered($sent) === count($sent), 10), [count($sent), $answered($sent)]);
// Both hear every press while they change over. Zrzur takes the first answer of one, and only that one goes on with the work.
$is('Zrzur took one answer to each', max(array_map(count(...), array_intersect_key($zrzur('callbacks') ?? [], array_flip($sent)))) === 1);
sleep(3);
$lines = array_count_values(array_slice($zrzur('log') ?? [], $before));
$done = array_intersect_key($lines, array_flip(array_map(fn (string $one): string => "PATCH /interactions/$one/tok/original", $sent)));
$is('and the work was done once for each', count($done) === count($sent) && max($done) === 1, [count($sent), $done]);
printf("  %d were offered a second answer\n", count(array_filter($lines, fn (int $n, string $line): bool => $n > 1 && str_ends_with($line, '/callback'), ARRAY_FILTER_USE_BOTH)));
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
    $id = $run.sprintf('0000000000000000%05d', 300 + $i);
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
$token = ZrzurBot\Bot::text('token');
ZrzurBot\Bot::settings()->set('token', '');
$is('without the token it ends by itself', $until(fn () => ! ZrzurBot\Gateway::running(), 40));

$again = function () use ($until, $token, $listeners): void {
    ZrzurBot\Bot::settings()->set('token', $token);
    Illuminate\Support\Facades\Cache::forget('zrzurbot:listen-wait');
    Illuminate\Support\Facades\Artisan::call('schedule:run');
    $until(fn () => ZrzurBot\Gateway::listening() && $listeners() !== [], 60);
};
$part('a web that does not share its storage with the listener');
$again();
$shared = storage_path();
@mkdir("$dir/other/framework", 0777, true);
app()->useStoragePath("$dir/other");
$is('a bot that runs reads as connected there too', ZrzurBot\Gateway::listening(), $listeners());
// Past the first looks of a new listener, so that only the change itself can tell it.
sleep(40);
ZrzurBot\Bot::settings()->set('token', '');
$is('and what is changed there reaches the listener', $until(fn () => $listeners() === [], 90), $listeners());
app()->useStoragePath($shared);

$part('the file that says something changed cannot be written');
$again();
sleep(40);
chmod(storage_path('framework/zrzurbot-changed'), 0444);
ZrzurBot\Bot::settings()->set('token', '');
$is('the listener still learns of it within half a minute', $until(fn () => $listeners() === [], 40), $listeners());
chmod(storage_path('framework/zrzurbot-changed'), 0666);
printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
