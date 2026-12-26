<?php

// Our addresses are only registered when one of them is asked. So they are asked here, through the web server of the panel as anybody would.

$good = $bad = 0;
$status = static function (string $method, string $path): int {
    $line = curl_init("http://127.0.0.1$path");
    curl_setopt_array($line, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_TIMEOUT => 30]);
    curl_exec($line);

    return (int) curl_getinfo($line, CURLINFO_RESPONSE_CODE);
};
$server = '00000000-0000-0000-0000-000000000000';
// Without a signature or a session the answer is a refusal, never "there is no such address".
foreach ([
    ['POST', '/extensions/zrzurbot/interactions', [401]],
    ['GET', '/extensions/zrzurbot/link', [200]],
    ['GET', '/api/client/extensions/zrzurbot', [401]],
    ['GET', '/api/admin/extensions/zrzurbot/state', [401, 403]],
    ['GET', "/api/client/servers/$server/extensions/zrzurbot/here", [401]],
] as [$method, $path, $fine]) {
    $got = $status($method, $path);
    in_array($got, $fine, true) ? $good++ : $bad++;
    in_array($got, $fine, true) || print "WRONG $method $path answered $got\n";
}
echo "$good fine, $bad wrong.\n";
exit($bad === 0 ? 0 : 1);
