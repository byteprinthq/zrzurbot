<?php

// Many bots in one listener: php many.php [how many, 200]. Needs zrzur.php on 9177 and socket.php on 9178, and no other listener on this panel.
// Measures how long they take to connect, what the process needs, and how long a press takes while others are broken, flooding or silent.

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use ZrzurBot\Bot;
use ZrzurBot\Gateway;
use ZrzurBot\Link;
use ZrzurBot\Own;

require '/app/vendor/autoload.php';
require __DIR__.'/zrzur.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$many = (int) ($argv[1] ?? 200);
$dir = __DIR__;
$good = $bad = 0;
$is = function (string $name, bool $fine, mixed $got = null) use (&$good, &$bad): void {
    $fine ? $good++ : $bad++;
    if (! $fine) {
        echo "WRONG $name  ".mb_substr((string) json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 600)."\n";
    }
};
$until = function (callable $fine, float $seconds): bool {
    for ($end = microtime(true) + $seconds; microtime(true) < $end; usleep(50_000)) {
        if ($fine()) {
            return true;
        }
    }

    return false;
};
$id = fn (string $kind, int $i): string => '01'.$kind.str_pad((string) $i, 24 - strlen($kind), '0', STR_PAD_LEFT);
$survival = Server::query()->where('name', 'Survival')->firstOrFail();
$friend = User::query()->where('username', 'admin')->firstOrFail();
$clean = function (): void {
    DB::table('servers')->where('name', 'like', 'zbot many %')->delete();
    DB::table('allocations')->where('ip', '192.0.2.77')->delete();
};
$clean();
register_shutdown_function(function () use ($clean, $dir): void {
    Bot::settings()->set('own_bots', false);
    for ($i = 0; $i < 60 && Gateway::running(); $i++) {
        sleep(1);
    }
    $clean();
    ZrzurBot\AdminController::clear();
    foreach (['own_bots', 'own_most'] as $key) {
        Bot::forget($key);
    }
    array_map(unlink(...), [...glob("$dir/mute-*"), ...glob("$dir/send-*"), ...glob("$dir/bots.json")]);
});
Bot::settings()->setMany(['api' => 'http://127.0.0.1:9177', 'private_network' => true, 'own_bots' => true, 'own_most' => $many]);
DB::table('zrzurbot_people')->where('user_id', $friend->id)->update(['left_at' => null]);
Link::query()->where('user_id', $friend->id)->delete();
Link::query()->create(['user_id' => $friend->id, 'zrzur_id' => '01PERS0N0000000000000000AA', 'name' => 'pixel']);

$row = (array) DB::table('servers')->where('id', $survival->id)->first();
unset($row['id']);
DB::table('allocations')->insert(array_map(fn ($port) => ['node_id' => $survival->node_id, 'ip' => '192.0.2.77', 'port' => $port], range(20000, 19999 + $many)));
$places = DB::table('allocations')->where('ip', '192.0.2.77')->pluck('id')->all();
$bots = $rest = $rows = [];
for ($i = 0; $i < $many; $i++) {
    $uuid = (string) Illuminate\Support\Str::uuid();
    $rows[] = ['uuid' => $uuid, 'uuidShort' => substr($uuid, 0, 8), 'name' => sprintf('zbot many %03d', $i), 'allocation_id' => $places[$i], 'external_id' => null] + $row;
}
DB::table('servers')->insert($rows);
foreach (Server::query()->where('name', 'like', 'zbot many %')->orderBy('name')->get() as $i => $server) {
    $token = 'pretended_'.bin2hex(random_bytes(24));
    $bots[$token] = ['id' => $id('ZB0T', $i)];
    $rest[$token] = ['me' => ['_id' => $id('ZB0T', $i)], 'server' => ['_id' => $id('SERVER', $i), 'name' => "Chat $i", 'channels' => []]];
    Own::query()->create(['server_id' => $server->id, 'user_id' => $friend->id, 'api' => Bot::api(), 'app' => 'https://app.zrzur.test', 'token' => Crypt::encryptString($token), 'token_hash' => Own::hash($token), 'bot_id' => $id('ZB0T', $i),
        'name' => "Bot $i", 'avatar' => '', 'chat_id' => $id('SERVER', $i), 'chat_name' => "Chat $i", 'language' => 'en', 'mark' => '']);
}
file_put_contents("$dir/bots.json", json_encode($bots));
store(function (array &$all) use ($rest): void { $all = ['token' => 'none', 'me' => ['_id' => 'none'], 'server' => ['_id' => 'none', 'channels' => []], 'bots' => $rest, 'messages' => [], 'interactions' => [], 'log' => []]; });
$zrzur = fn (string $name): mixed => store(fn (array &$all): mixed => $all[$name] ?? null);
$listeners = listeners(...);
$memory = function (int $pid, string $what = 'VmRSS'): int {
    preg_match("/$what:\s+(\d+)/", (string) @file_get_contents("/proc/$pid/status"), $found);

    return (int) round(((int) ($found[1] ?? 0)) / 1024);
};
$cpu = function (int $pid): int {
    $parts = explode(' ', (string) @file_get_contents("/proc/$pid/stat"));

    return (int) ($parts[13] ?? 0) + (int) ($parts[14] ?? 0);
};
$open = fn (): int => Own::query()->get()->filter(fn (Own $own) => Gateway::listening($own))->count();
// Not the ids of the run before: a press seen in the last quarter of an hour is not answered again.
$asks = time() * 1000;
$press = function (int $i, string $name = 'help') use ($dir, $id, &$asks): string {
    $ask = '01ASK'.str_pad((string) ++$asks, 21, '0', STR_PAD_LEFT);
    store(function (array &$all) use ($ask): void { $all['interactions'][$ask] = ['token' => 'tok', 'status' => 'Deferred', 'updates' => false]; });
    file_put_contents("$dir/part", json_encode(['type' => 'InteractionCreate', 'interaction' => ['_id' => $ask, 'version' => 1, 'type' => 'Command', 'application_id' => $id('ZB0T', $i), 'server_id' => $id('SERVER', $i), 'channel_id' => '01R00M0000000000000000000A',
        'user' => ['_id' => '01PERS0N0000000000000000AA', 'username' => 'pixel'], 'command' => ['name' => $name], 'token' => 'tok', 'locale' => 'en']]));
    rename("$dir/part", "$dir/send-".$id('ZB0T', $i)."-$ask");

    return $ask;
};
$time = function (int $i, string $name = 'help') use ($press, $until): ?int {
    Illuminate\Support\Facades\RateLimiter::clear('zrzurbot:use:01PERS0N0000000000000000AA');
    $start = microtime(true);
    $ask = $press($i, $name);

    return $until(fn () => answered_at($ask) !== null, 5) ? (int) ((answered_at($ask) - $start) * 1000) : null;
};

echo "- $many bots\n";
$is('wanted without a bot of the panel', ZrzurBot\Work::listen());
exec('cd /app && nohup php artisan zrzurbot:listen >/dev/null 2>&1 &');
$start = microtime(true);
$is('all are connected', $until(fn () => $open() === $many, 120), $open());
printf("  all signed in after %.1f s\n", microtime(true) - $start);
$is('by one process', $until(fn () => count($listeners()) === 1, 60), $listeners());
$is('each has its commands', $until(fn () => count(array_filter($zrzur('bots'), fn ($one) => ($one['commands'] ?? []) !== [])) === $many, 90), count(array_filter($zrzur('bots'), fn ($one) => ($one['commands'] ?? []) !== [])));
printf("  and its commands after %.1f s\n", microtime(true) - $start);
sleep(3);
$pid = $listeners()[0] ?? 0;
$used = $cpu($pid);
sleep(20);
printf("  memory %d MB, at most %d MB; %.1f %% of one core at rest\n", $memory($pid), $memory($pid, 'VmHWM'), ($cpu($pid) - $used) / 20);
$times = array_map(fn ($i) => $time($i), [0, intdiv($many, 2), $many - 1]);
$is('the first, the middle and the last answer', ! in_array(null, $times, true), $times);
printf("  a press is answered after %s ms\n", implode(', ', $times));

echo "- one of them makes trouble\n";
$token = array_search(['id' => $id('ZB0T', 3)], $bots, true);
unset($bots[$token]);
file_put_contents("$dir/bots.json", json_encode($bots));
$third = Own::query()->where('bot_id', $id('ZB0T', 3))->firstOrFail();
// Another token was saved for it, and Zrzur does not take that one.
$third->update(['token' => Crypt::encryptString('pretended_unknown'), 'token_hash' => Own::hash('pretended_unknown')]);
$is('a refused token is written down', $until(fn () => $third->fresh()->problem === 'token', 60), $third->fresh()->problem);
$is('all others stay', $open() >= $many - 1 && ! in_array(null, [$time(2), $time(4)], true), $open());
$start = microtime(true);
$flood = array_map(fn () => $press(5), range(1, 200));
$times = array_map(fn ($i) => $time($i), [6, 7, 8, 9]);
$is('200 presses at one bot: the others still answer in time', ! in_array(null, $times, true) && max($times) < 3000, $times);
sleep(5);
$said = array_intersect_key($zrzur('callbacks') ?? [], array_flip($flood));
$is('nobody of the flood is left without an answer', count($said) === 200, count($said));
// What was not taken was told to wait, at once and at no cost: only the others are work.
$did = count(array_filter($said, static fn (array $one): bool => $one[0]['type'] !== 'Message'));
$spent = microtime(true) - $start;
// Twenty in ten seconds are taken from one bot; a slow machine needs longer than that to send all of them.
$is('and it is held back', $did <= 20 * (1 + (int) ceil($spent / 10)) && $did < 100, [$did, $spent]);
printf("  the others after %s ms, of the flood %d were taken in %.0f s\n", implode(', ', $times), $did, $spent);
touch("$dir/slow");
$press(10, 'server');
$press(10, 'server');
$press(10, 'server');
usleep(300_000);
$times = array_map(fn ($i) => $time($i), [11, 12, 13]);
unlink("$dir/slow");
$is('one whose answers take four seconds', ! in_array(null, $times, true) && max($times) < 3000, $times);
printf("  the others after %s ms\n", implode(', ', $times));

echo "- servers come and go\n";
// Somebody installing on the same panel makes it hand over, so another number is fine; two that stay are not.
$is('one listener stays', $until(fn () => count($listeners()) === 1, 60), $listeners());
$gone = Own::query()->where('bot_id', $id('ZB0T', 20))->with('server')->firstOrFail();
$gone->server->update(['status' => 'suspended']);
$is('a suspended server falls silent', $until(fn () => ! Gateway::listening($gone), 130));
$gone->server->update(['status' => null]);
$is('and comes back', $until(fn () => Gateway::listening($gone), 60));
DB::table('servers')->where('id', $gone->server_id)->delete();
$is('a deleted one takes its bot along', Own::query()->whereKey($gone->id)->doesntExist() && $until(fn () => $time(20) === null, 60));
Bot::settings()->set('own_bots', false);
$is('switched off: the listener ends', $until(fn () => ! Gateway::running(), 45));

printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
