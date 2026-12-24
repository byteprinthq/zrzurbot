<?php

// For looking at the pages by hand: fills the pretended Zrzur with a chat server and prints nothing secret.
//   php look.php              a fresh Zrzur; the token stands in /tmp/zbot-token
//   php look.php ping         what Zrzur does when the address is saved in its portal
//   php look.php say <who> <command> [option=value …]   a command in the chat, with the answer as it would arrive

require __DIR__.'/zrzur.php';
const SECRET = 'zrzur_sign_f27c5773e21ddeceaeb5e956dc45c16451f737addd5c0e4472f61060bca9b030';
const BOT = '01ZB0T000000000000000000AA';
const CHAT = '01SERVER0000000000000000AA';
const ROOM = '01R00M0000000000000000000A';

$send = function (array $asked): array {
    $body = json_encode($asked + ['_id' => ulid(), 'version' => 1, 'application_id' => BOT]);
    $time = time();
    $line = curl_init('http://127.0.0.1/extensions/zrzurbot/interactions');
    curl_setopt_array($line, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-Zrzur-Timestamp: $time", 'X-Zrzur-Signature: v1='.hash_hmac('sha256', "v1:$time:$body", SECRET)]]);
    $text = (string) curl_exec($line);

    return [curl_getinfo($line, CURLINFO_RESPONSE_CODE), json_decode($text, true)];
};
if (($argv[1] ?? '') === 'ping') {
    echo json_encode($send(['type' => 'Ping'])), "\n";
} elseif (($argv[1] ?? '') === 'say') {
    $id = ulid();
    $key = bin2hex(random_bytes(16));
    store(function (array &$all) use ($id, $key): void { $all['interactions'][$id] = ['token' => $key, 'status' => 'Deferred', 'updates' => false]; });
    $options = array_map(function (string $pair): array { [$name, $value] = explode('=', $pair, 2); return ['name' => $name, 'type' => $value === 'yes' ? 'Boolean' : 'String', 'value' => $value === 'yes' ? true : $value]; }, array_slice($argv, 4));
    $got = $send(['_id' => $id, 'type' => 'Command', 'token' => $key, 'user' => ['_id' => '01PERS0N'.strtoupper(substr(md5($argv[2]), 0, 18)), 'username' => $argv[2]], 'member' => ['roles' => []], 'server_id' => CHAT, 'channel_id' => ROOM, 'locale' => 'en', 'command' => ['name' => $argv[3], 'options' => $options]]);
    sleep(3);
    echo json_encode(store(fn (array &$all) => $all['interactions'][$id]['message'] ?? null) ?? $got[1]['data'] ?? $got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
} else {
    $token = 'pretended_'.bin2hex(random_bytes(24));
    file_put_contents('/tmp/zbot-token', $token);
    store(function (array &$all) use ($token): void {
        $all = ['token' => $token, 'me' => ['_id' => BOT, 'username' => 'Gatekeeper', 'bot' => ['owner' => ulid()]], 'server' => ['_id' => CHAT, 'name' => 'Pixel Friends',
            'channels' => [['channel_type' => 'TextChannel', '_id' => ROOM, 'name' => 'servers'], ['channel_type' => 'TextChannel', '_id' => '01R00M0000000000000000000B', 'name' => 'status'], ['channel_type' => 'TextChannel', '_id' => '01R00M0000000000000000000C', 'name' => 'team', 'closed' => true]],
            'roles' => ['01R0E00000000000000000000A' => ['name' => 'Crew'], '01R0E00000000000000000000B' => ['name' => 'Builders']]]];
    });
}
