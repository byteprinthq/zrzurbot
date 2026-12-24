<?php

// Where the time of a first answer goes on the address path, with every core kept busy twice: bench.php. Run on a test panel only.

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use ZrzurBot\Answer;
use ZrzurBot\Bot;
use ZrzurBot\Link;

require '/app/vendor/autoload.php';
$began = microtime(true);
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$boot = (microtime(true) - $began) * 1000;

$private = Bot::privateNetwork();
$secret = 'zrzur_sign_'.bin2hex(random_bytes(32));
foreach (['bot_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA', 'api' => 'http://127.0.0.1:9', 'private_network' => true] as $key => $value) {
    Bot::settings()->set($key, $value);
}
Bot::settings()->setSecret('secret', $secret);
Bot::settings()->setSecret('token', 'pretended');
$friend = Pterodactyl\Models\User::query()->where('username', 'friend')->firstOrFail();
Link::query()->updateOrCreate(['user_id' => $friend->id], ['zrzur_id' => '01PERS0N0000000000000000FF', 'name' => 'friend']);
register_shutdown_function(function () use ($private): void {
    ZrzurBot\AdminController::clear();
    Bot::settings()->set('private_network', $private);
    exec("pkill -f 'while \\(true\\)'");
});

$ask = fn (): array => ['_id' => strtoupper(substr(bin2hex(random_bytes(13)), 0, 26)), 'type' => 'Command', 'application_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA',
    'channel_id' => '01R00M0000000000000000000A', 'user' => ['_id' => '01PERS0N0000000000000000FF', 'username' => 'friend'], 'command' => ['name' => 'servers'], 'token' => 'tok', 'member' => ['roles' => []]];
$post = function (array $asked, bool $signed) use ($secret): array {
    $body = (string) json_encode($asked);
    $time = time();
    $line = curl_init('http://127.0.0.1/extensions/zrzurbot/interactions');
    curl_setopt_array($line, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-Zrzur-Timestamp: $time", 'X-Zrzur-Signature: v1='.($signed ? hash_hmac('sha256', "v1:$time:$body", $secret) : 'no'), 'Expect:']]);
    $answer = (string) curl_exec($line);

    return [curl_getinfo($line, CURLINFO_RESPONSE_CODE), curl_getinfo($line, CURLINFO_TOTAL_TIME) * 1000, $answer];
};
$row = function (string $name, array $times): void {
    sort($times);
    printf("  %-58s median %5d ms, slowest %5d ms\n", $name, $times[intdiv(count($times), 2)], max($times));
};
$status = 0;
$run = function (string $title) use ($ask, $post, $row, &$status): array {
    echo "$title\n";
    $refused = $good = $work = [];
    $said = [];
    for ($i = 0; $i < 10; $i++) {
        [, $refused[]] = $post($ask(), false);
        [$status, $good[], $answer] = $post($ask(), true);
        $said[$status.' '.mb_substr($answer, 0, 60)] = true;
        $from = microtime(true);
        Answer::to($ask());
        $work[] = (microtime(true) - $from) * 1000;
        Illuminate\Support\Facades\RateLimiter::clear('zrzurbot:use:01PERS0N0000000000000000FF');
        usleep(300_000);
    }
    $row('boot of the panel and the signature (a refused request)', $refused);
    $row('the first answer, as Zrzur gets it', $good);
    $row('who pressed, rights and database (now behind the answer)', $work);
    echo '  answered: '.implode(' | ', array_keys($said))."\n";

    return $good;
};

printf("boot of a new program: %d ms\n", $boot);
$run('quiet:');
$cores = max(2, (int) shell_exec('nproc'));
for ($i = 0; $i < 2 * $cores; $i++) {
    exec("nohup timeout 90 php -r 'while (true) {}' >/dev/null 2>&1 &");
}
sleep(2);
$good = $run(sprintf('%d cores, %d programs busy:', $cores, 2 * $cores));
echo max($good) < 3000 && $status === 200 ? "every first answer inside Zrzur's 3 s\n" : "WRONG a first answer took longer than Zrzur's 3 s\n";
