<?php

// While nothing happens: what is asked of the database each minute. With zrzur.php on 9177.

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ZrzurBot\Bot;
use ZrzurBot\Gateway;
use ZrzurBot\Rule;

require '/app/vendor/autoload.php';
require __DIR__.'/zrzur.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$good = $bad = 0;
$is = function (string $name, bool $fine, mixed $got = null) use (&$good, &$bad): void {
    $fine ? $good++ : $bad++;
    if (! $fine) {
        echo "WRONG $name  ".mb_substr((string) json_encode($got, JSON_UNESCAPED_SLASHES), 0, 900)."\n";
    }
};
$asked = [];
$counting = false;
$app['events']->listen(QueryExecuted::class, function (QueryExecuted $query) use (&$asked, &$counting): void {
    $counting && $asked[] = $query->sql;
});
/** @return list<string> the queries of one thing */
$queries = function (Closure $work) use (&$asked, &$counting): array {
    [$asked, $counting] = [[], true];
    $work();
    $counting = false;

    return $asked;
};
$due = function (string $command) use ($app): bool {
    foreach ($app->make(Schedule::class)->events() as $event) {
        if (str_contains((string) $event->command, $command)) {
            return $event->filtersPass($app);
        }
    }

    return false;
};

ZrzurBot\AdminController::clear();
Cache::forget('zrzurbot:idle');
Artisan::call('schedule:list');

// Nothing set up: found out once, then not asked again until something is written.
$due('zrzurbot:events');
$got = $queries(function () use ($due): void {
    foreach (['zrzurbot:events', 'zrzurbot:watch', 'zrzurbot:listen'] as $command) {
        $due($command);
    }
});
$is('with no bot set up nothing is asked', $got === [], $got);

$token = 'pretended_'.bin2hex(random_bytes(12));
$private = Bot::privateNetwork();
Bot::settings()->setSecret('token', $token);
Bot::settings()->setMany(['api' => 'http://127.0.0.1:9177', 'private_network' => true, 'bot_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA']);
store(function (array &$all) use ($token): void {
    $all = ['token' => $token, 'me' => ['_id' => '01ZB0T000000000000000000AA'], 'server' => ['_id' => '01SERVER0000000000000000AA', 'channels' => []], 'messages' => [], 'interactions' => [], 'log' => []];
});
$rule = Rule::create(['name' => 'idle', 'enabled' => true, 'events' => ['crashed', 'node_offline'], 'channel_id' => '01R00M0000000000000000000A', 'timezone' => 'UTC']);
$is('what was written is seen at once', $due('zrzurbot:listen') || Gateway::running());

// A listener runs: the scheduler asks nothing, the listener does what is due.
$lock = fopen(storage_path('framework/zrzurbot-listen.lock'), 'c');
$mine = flock($lock, LOCK_EX | LOCK_NB);
$said = [];
$got = $queries(function () use ($due, &$said): void {
    foreach (['zrzurbot:events', 'zrzurbot:watch', 'zrzurbot:listen'] as $command) {
        $said[$command] = $due($command);
    }
});
$is('while a listener runs the scheduler starts nothing', ! in_array(true, $said, true), $said);
$is('and asks nothing', $got === [], $got);
$mine && flock($lock, LOCK_UN);
fclose($lock);

$settings = fn (array $got): array => array_values(array_filter($got, static fn (string $sql): bool => str_starts_with($sql, 'select * from `extension_settings`')));
Artisan::call('zrzurbot:events');
$got = $queries(fn () => Artisan::call('zrzurbot:events'));
$is('nothing changed, nothing written down', array_filter($got, static fn (string $sql): bool => str_starts_with($sql, 'insert into `zrzurbot_seen`')) === [], $got);
$is('the settings are read once for what happened', count($settings($got)) <= 1, count($settings($got)));
$got = $queries(fn () => Artisan::call('zrzurbot:watch'));
$is('and once for the cards', count($settings($got)) <= 2, count($settings($got)));
$survey = new ReflectionMethod(Gateway::class, 'survey');
$got = $queries(fn () => $survey->invoke(null, false, false));
$is('and once when the listener looks around', count($settings($got)) <= 1 && count($got) <= 10, $got);

$mark = ZrzurBot\Mark::read();
DB::table('extension_settings')->where('extension', 'somebodyelse')->delete();
$is('another extension writing is none of its business', ZrzurBot\Mark::read() === $mark);
Bot::settings()->set('language', 'de');
$is('its own setting is seen', ZrzurBot\Mark::read() !== $mark);

$rule->delete();
ZrzurBot\AdminController::clear();
Bot::settings()->set('private_network', $private);
printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
