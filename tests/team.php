<?php

// Several bots of the panel in one listener: each answers in its own language, can be switched off, and does not need the first. With socket.php and zrzur.php.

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
register_shutdown_function(function () use ($dir): void {
    Own::more()->get()->each(fn (Own $own) => $own->away());
    ZrzurBot\AdminController::clear();
    for ($i = 0; $i < 60 && Gateway::running(); $i++) {
        sleep(1);
    }
    array_map(unlink(...), [...glob("$dir/send-*"), ...glob("$dir/bots.json")]);
});
$bots = $rest = [];
foreach (['' => 'en', 'German' => 'de', 'Arabic' => 'ar'] as $label => $language) {
    $i = count($bots);
    $token = 'pretended_'.bin2hex(random_bytes(24));
    $bots[$token] = ['id' => $id('ZB0T', $i)];
    $rest[$token] = ['me' => ['_id' => $id('ZB0T', $i)], 'server' => ['_id' => $id('SERVER', $i), 'name' => "Chat $i", 'channels' => []]];
    if ($label === '') {
        Bot::settings()->setMany(['api' => 'http://127.0.0.1:9177', 'private_network' => true, 'bot_id' => $id('ZB0T', $i), 'server_id' => $id('SERVER', $i)]);
        Bot::settings()->setSecret('token', $token);
    } else {
        Own::query()->create(['server_id' => null, 'user_id' => $friend->id, 'api' => Bot::api(), 'app' => 'https://app.zrzur.test', 'token' => Crypt::encryptString($token), 'token_hash' => Own::hash($token), 'bot_id' => $id('ZB0T', $i),
            'name' => $label, 'label' => $label, 'avatar' => '', 'chat_id' => $id('SERVER', $i), 'chat_name' => "Chat $i", 'language' => $language, 'mark' => '', 'enabled' => true, 'settings' => ['fixed' => true]]);
    }
}
file_put_contents("$dir/bots.json", json_encode($bots));
store(function (array &$all) use ($rest): void { $all = ['token' => 'none', 'me' => ['_id' => 'none'], 'server' => ['_id' => 'none', 'channels' => []], 'bots' => $rest, 'messages' => [], 'interactions' => [], 'log' => []]; });
$zrzur = fn (string $name): mixed => store(fn (array &$all): mixed => $all[$name] ?? null);
$old = Link::query()->where('user_id', $friend->id)->get()->map->getAttributes()->all();
Link::query()->where('user_id', $friend->id)->delete();
DB::table('zrzurbot_people')->where('user_id', $friend->id)->update(['left_at' => null]);
Link::query()->create(['user_id' => $friend->id, 'zrzur_id' => '01PERS0N0000000000000000AA', 'name' => 'pixel']);

$asks = time() * 1000;
/** Presses /servers there; what the person reads, and after how long the first answer left. */
$say = function (int $i, string $name = 'servers') use ($dir, $id, &$asks, $until): ?array {
    Illuminate\Support\Facades\RateLimiter::clear('zrzurbot:use:01PERS0N0000000000000000AA');
    $ask = '01ASK'.str_pad((string) ++$asks, 21, '0', STR_PAD_LEFT);
    store(function (array &$all) use ($ask): void { $all['interactions'][$ask] = ['token' => 'tok', 'status' => 'Deferred', 'updates' => false]; });
    file_put_contents("$dir/part", json_encode(['type' => 'InteractionCreate', 'interaction' => ['_id' => $ask, 'version' => 1, 'type' => 'Command', 'application_id' => $id('ZB0T', $i), 'server_id' => $id('SERVER', $i), 'channel_id' => '01R00M0000000000000000000A',
        'user' => ['_id' => '01PERS0N0000000000000000AA', 'username' => 'pixel'], 'command' => ['name' => $name], 'token' => 'tok', 'locale' => 'en']]));
    $start = microtime(true);
    rename("$dir/part", "$dir/send-".$id('ZB0T', $i)."-$ask");
    $done = $until(fn () => ($got = store(fn (array &$all) => $all['interactions'][$ask])) && isset($got['message']), 12);
    $got = store(fn (array &$all) => $all['interactions'][$ask]);

    $done || print json_encode($got)."\n";

    return $done ? [json_encode($got['message'], JSON_UNESCAPED_UNICODE), (int) (((answered_at($ask) ?? INF) - $start) * 1000)] : null;
};
$german = Own::more()->where('label', 'German')->firstOrFail();
$arabic = Own::more()->where('label', 'Arabic')->firstOrFail();

echo "- three bots, three languages, one process\n";
exec('cd /app && nohup php artisan zrzurbot:listen >/dev/null 2>&1 &');
$is('all are connected', $until(fn () => Gateway::listening(null) && Gateway::listening($german) && Gateway::listening($arabic), 60));
$is('by one process', count(listeners()) === 1, listeners());
foreach (['Your servers', 'Deine Server', 'خوادمك'] as $i => $words) {
    $got = $say($i);
    $is("the $i. answers in its language", $got !== null && str_contains($got[0], $words) && $got[1] < 2000, $got);
    $got !== null && printf("  first answer after %d ms\n", $got[1]);
}
$commands = fn (int $i): array => array_values($zrzur('bots'))[$i]['commands'] ?? [];
$is('each registers its commands by itself', $until(fn () => $commands(1) !== [] && $commands(2) !== [], 90), [count($commands(1)), count($commands(2))]);
$is('in its language', preg_match('/\p{Arabic}/u', $commands(2)[0]['description'] ?? '') === 1 && ! isset($commands(1)[0]['description_localizations']), $commands(2)[0] ?? null);

echo "- one is switched off, and on again\n";
$german->update(['enabled' => false]);
$is('its connection ends', $until(fn () => ! Gateway::listening($german->fresh()), 60));
$is('the others go on', $say(0) !== null && $say(2) !== null);
$german->update(['enabled' => true, 'mark' => '']);
$is('and comes back', $until(fn () => Gateway::listening($german->fresh()), 60) && $say(1) !== null);

echo "- without the first\n";
ZrzurBot\AdminController::clear();
$is('the first is gone', $until(fn () => ! Gateway::listening(null), 60));
$is('the others stay', $say(1) !== null && $say(2) !== null && count(listeners()) === 1);
Own::more()->get()->each(fn (Own $own) => $own->away());
$is('without any the listener ends', $until(fn () => ! Gateway::running(), 60));
Link::query()->where('user_id', $friend->id)->delete();
$old === [] || DB::table('zrzurbot_links')->insert($old);

printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
