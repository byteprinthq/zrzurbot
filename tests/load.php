<?php

// First answers while the panel is in trouble: php load.php [seconds of full processor load, 0]. Needs zrzur.php on 9177 and socket.php on 9178.
// Zrzur waits three seconds. Nothing on the panel may make the first answer late: no table that is locked, no work that is still going on, no load.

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
$many = 12;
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

$waits = function (string $name, array $bots, int $gap = 100_000, string $command = 'help') use ($press, $until, $dir, $is): array {
    $asked = [];
    foreach ($bots as $i) {
        Illuminate\Support\Facades\RateLimiter::clear('zrzurbot:use:01PERS0N0000000000000000AA');
        $at = microtime(true);
        $asked[$press($i, $command)] = $at;
        usleep($gap);
    }
    $acks = function () use ($dir, $asked): array {
        $times = [];
        foreach (@file("$dir/acks") ?: [] as $line) {
            [$id, $at, $type] = explode(' ', trim($line));
            isset($asked[$id]) && ! isset($times[$id]) && $times[$id] = [(int) (($at - $asked[$id]) * 1000), $type];
        }

        return $times;
    };
    $until(fn () => count($acks()) === count($asked), 8);
    $times = $acks();
    $ms = array_column($times, 0);
    sort($ms);
    $is("$name: every first answer within a second", count($times) === count($asked) && max($ms ?: [0]) < 1000, [count($asked), $ms]);
    printf("  %s: %d of %d, middle %d ms, slowest %d ms\n", $name, count($ms), count($asked), $ms[intdiv(count($ms), 2)] ?? -1, $ms === [] ? -1 : max($ms));

    return $times;
};
// Holds the tables of this extension for some seconds, as a long migration or backup of the database would.
$hold = function (int $seconds): void {
    exec('nohup timeout '.($seconds + 5)." php -r '".'require "/app/vendor/autoload.php"; $app = require "/app/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); DB::unprepared("LOCK TABLES zrzurbot_bots WRITE, zrzurbot_people WRITE, zrzurbot_log WRITE"); sleep('.$seconds.');'."' >/dev/null 2>&1 &");
    sleep(2);
};

exec('cd /app && nohup php artisan zrzurbot:listen >/dev/null 2>&1 &');
$is('all are connected', $until(fn () => $open() === $many, 60), $open());
sleep(8);
echo "- calm\n";
$waits('calm', range(0, 11));

echo "- the work behind three other bots takes long\n";
touch("$dir/slow");
foreach ([0, 0, 0, 1, 1, 1, 2, 2, 2] as $i) {
    $press($i, 'server');
}
usleep(700_000);
$waits('others', [3, 4, 5, 6, 7, 8]);
$waits('the busy ones themselves', [0, 1, 2]);
unlink("$dir/slow");
sleep(6);

echo "- the database does not answer for half a minute\n";
$hold(30);
$times = $waits('locked tables', [...range(0, 11), ...range(0, 11)], 1_000_000);
$shown = array_count_values(array_column($times, 1));
echo '  answered with ', json_encode($shown), "\n";
sleep(12);
$is('and the work is done afterwards', $until(fn () => count(array_filter(array_keys($times), fn ($id) => ($zrzur('interactions')[$id]['message'] ?? null) !== null)) === count($times), 40), count(array_filter(array_keys($times), fn ($id) => ($zrzur('interactions')[$id]['message'] ?? null) !== null)));

if (($seconds = (int) ($argv[1] ?? 0)) > 0) {
    echo "- every core busy three times\n";
    $cores = max(2, (int) shell_exec('nproc'));
    for ($i = 0; $i < 3 * $cores; $i++) {
        exec("nohup timeout $seconds php -r 'while (true) {}' >/dev/null 2>&1 &");
    }
    sleep(3);
    $waits("$cores cores", [...range(0, 11), ...range(0, 11)], 300_000);
}
Bot::settings()->set('own_bots', false);
$is('switched off: the listener ends', $until(fn () => ! Gateway::running(), 60));
printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
