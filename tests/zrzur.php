<?php

// A pretended Zrzur for the tests: the part of its REST API the bot uses, with its rules, on this machine only.
//   PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:9177 zrzur.php
// Everything it knows stands in /tmp/zbot-zrzur.json. Never use it for anything but tests.

require __DIR__.'/check.php';

const STORE = '/tmp/zbot-zrzur.json';

/** Read, change, write back: one at a time. */
function store(callable $change): mixed
{
    $file = fopen(STORE, 'c+');
    flock($file, LOCK_EX);
    $all = json_decode((string) stream_get_contents($file), true) ?: [];
    try {
        return $change($all);
    } finally {
        ftruncate($file, 0);
        rewind($file);
        fwrite($file, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        fflush($file);
        flock($file, LOCK_UN);
    }
}

/** The listeners that run. What one starts beside itself for a moment carries its name too, and is none. @return list<int> */
function listeners(): array
{
    $all = [];
    foreach (explode("\n", (string) shell_exec("ps -o pid,ppid,args | grep 'artisan zrzurbot:listen' | grep -v -e grep -e ' sh -c'")) as $line) {
        if (sscanf($line, '%d %d', $pid, $parent) === 2) {
            $all[$pid] = $parent;
        }
    }

    return array_keys(array_filter($all, static fn (int $parent): bool => ! isset($all[$parent])));
}

/** When the first answer to this one reached Zrzur, or null. */
function answered_at(string $id): ?float
{
    foreach (@file(__DIR__.'/acks') ?: [] as $line) {
        if (str_starts_with($line, "$id ")) {
            return (float) explode(' ', $line)[1];
        }
    }

    return null;
}

function ulid(): string
{
    $letters = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $id = '01';
    for ($i = 0; $i < 24; $i++) {
        $id .= $letters[random_int(0, 31)];
    }

    return $id;
}

if (PHP_SAPI !== 'cli-server') {
    return;
}

$method = $_SERVER['REQUEST_METHOD'];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// listen.php makes finishing an answer slow, as a node that takes its time would.
if ($_SERVER['REQUEST_METHOD'] === 'PATCH' && str_ends_with($path, '/original') && is_file(__DIR__.'/slow')) {
    sleep(4);
}
$body = json_decode((string) file_get_contents('php://input'), true) ?? [];
// When each first answer arrived, noted before anything waits here: load.php reads it.
if (preg_match('~^/interactions/(\w+)/[^/]+/callback$~', $path, $m)) {
    file_put_contents(__DIR__.'/acks', $m[1].' '.$_SERVER['REQUEST_TIME_FLOAT'].' '.($body['type'] ?? '?')."\n", FILE_APPEND | LOCK_EX);
}
$token = $_SERVER['HTTP_X_BOT_TOKEN'] ?? '';
header('Content-Type: application/json');

[$status, $answer] = store(function (array &$all) use ($method, $path, $body, $token): array {
    $all['log'][] = "$method $path";
    $no = fn (int $status, string $type, string $error = ''): array => [$status, ['type' => $type, 'location' => 'pretended', 'error' => $error]];
    foreach ($all['fail'] ?? [] as $at => $fail) {
        if (str_starts_with("$method $path", $fail['on'])) {
            $fail['times']--;
            if ($fail['times'] < 1) {
                unset($all['fail'][$at]);
            } else {
                $all['fail'][$at] = $fail;
            }

            return [$fail['status'], $fail['body']];
        }
    }
    if ($path === '/') {
        return [200, ['zrzur' => 'pretended', 'app' => 'https://app.zrzur.test', 'features' => [], 'ws' => 'ws://127.0.0.1:9178']];
    }
    // Everything of Zrzur is away.
    if ($all['down'] ?? false) {
        return [503, ['type' => 'InternalError']];
    }
    // A webhook carries its key in the path.
    if (preg_match('~^/webhooks/(\w+)/([\w-]+)$~', $path, $m) && $method === 'POST') {
        if (($all['hooks'][$m[1]] ?? null) !== $m[2]) {
            return $no(404, 'NotFound');
        }
        $all['hooked'][] = $body;

        return [204, null];
    }
    // The key of an interaction is in its path; no token is needed there.
    if (preg_match('~^/interactions/(\w+)/(\w+)/callback$~', $path, $m) && $method === 'POST') {
        // Zrzur takes one first answer and refuses every other one.
        if (isset($all['callbacks'][$m[1]])) {
            return $no(409, 'InteractionAlreadyAcknowledged');
        }
        $all['callbacks'][$m[1]][] = $body;
        // One the test did not announce exists from now on, as it does in the real one.
        $all['interactions'][$m[1]] ??= ['token' => $m[2], 'status' => 'Deferred', 'updates' => ($body['type'] ?? '') === 'DeferredUpdate'];

        return [204, null];
    }
    if (preg_match('~^/interactions/(\w+)/(\w+)/followups$~', $path, $m) && $method === 'POST') {
        $asked = &$all['interactions'][$m[1]];
        if (($asked['token'] ?? null) !== $m[2] || $asked['status'] === 'Pending') {
            return $no(400, 'InvalidOperation');
        }
        try {
            check_message($body, false);
        } catch (DomainException $why) {
            $all['wrong'][] = $why->getMessage();
        }
        $asked['message'] = $body + ['followup' => true];
        $asked['steps'][] = $body;

        return [200, ['id' => '01F0LL0W000000000000000000', 'ephemeral' => $body['ephemeral'] ?? false]];
    }
    if (preg_match('~^/interactions/(\w+)/(\w+)/original$~', $path, $m) && $method === 'DELETE') {
        $asked = &$all['interactions'][$m[1]];
        if (($asked['token'] ?? null) !== $m[2] || $asked['status'] === 'Pending') {
            return $no(404, 'UnknownMessage');
        }
        $asked['dropped'] = true;

        return [204, null];
    }
    if (preg_match('~^/interactions/(\w+)/(\w+)/original$~', $path, $m) && $method === 'PATCH') {
        $asked = &$all['interactions'][$m[1]];
        if (($asked['token'] ?? null) !== $m[2]) {
            return $no(404, 'NotFound');
        }
        if ($asked['status'] === 'Pending') {
            return $no(400, 'InvalidOperation');
        }
        try {
            check_message($body, $asked['status'] === 'Deferred' && ! $asked['updates']);
        } catch (DomainException $why) {
            $all['wrong'][] = $why->getMessage();

            return $no(400, 'FailedValidation', $why->getMessage());
        }
        // The real one refuses known fraud addresses.
        if (str_contains((string) json_encode($body['embeds'] ?? []), 'refuse-me')) {
            return $no(400, 'BlockedLink');
        }
        $asked['status'] = 'Responded';
        $asked['message'] = array_merge($asked['message'] ?? [], $body);
        $asked['steps'][] = $body;

        return [204, null];
    }
    // More bots than one: each token has its own bot, chat server and commands.
    if (isset($all['bots'][$token])) {
        $here = &$all['bots'][$token];
    } elseif ($token === $all['token']) {
        $here = &$all;
    } else {
        return $no(401, 'InvalidSession');
    }
    if ($path === '/users/@me') {
        return [200, $here['me']];
    }
    if (preg_match('~^/users/(\w+)/dm$~', $path, $m)) {
        return in_array($m[1], $all['nodm'] ?? [], true) ? [400, ['type' => 'DirectMessagesRestricted']] : [200, ['_id' => '01DM'.substr($m[1], 4)]];
    }
    if (preg_match('~^/channels/(\w+)$~', $path, $m) && $method === 'GET') {
        return [200, ['_id' => $m[1], 'channel_type' => str_starts_with($m[1], '01R00M') ? 'TextChannel' : 'DirectMessage']];
    }
    if (preg_match('~^/servers/(\w+)/members/(\w+)$~', $path, $m) && $method === 'PATCH') {
        if ($m[1] !== $here['server']['_id'] || ! ($here['assign'] ?? false)) {
            return $no(403, 'MissingPermission');
        }
        // As member_edit.rs has it: the role of a bot is never given by hand, and all roles must be there.
        foreach (array_diff($body['roles'], $all['member_roles'][$m[2]] ?? []) as $new) {
            if (! isset($here['server']['roles'][$new]) || isset($here['server']['roles'][$new]['owner'])) {
                return $no(400, 'InvalidRole');
            }
        }
        $all['member_roles'][$m[2]] = $body['roles'];

        return [200, ['_id' => ['server' => $m[1], 'user' => $m[2]], 'roles' => $body['roles']]];
    }
    if (preg_match('~^/servers/(\w+)/members/(\w+)$~', $path, $m)) {
        return [200, ['_id' => ['server' => $m[1], 'user' => $m[2]], 'roles' => $all['member_roles'][$m[2]] ?? []]];
    }
    if (preg_match('~^/servers/(\w+)$~', $path, $m)) {
        return $m[1] === $here['server']['_id'] && ! ($here['out'] ?? false) ? [200, $here['server']] : $no(404, 'NotFound');
    }
    if (preg_match('~^/applications/(\w+)/servers/(\w+)/commands$~', $path, $m) && $method === 'PUT') {
        if ($m[1] !== $here['me']['_id'] || $m[2] !== $here['server']['_id'] || ($here['out'] ?? false)) {
            return $no(403, 'ApplicationNotInstalled');
        }
        // Read as a list of names there, so an empty list is no such thing.
        if (str_contains((string) file_get_contents('php://input'), '_localizations":[]')) {
            $all['wrong'][] = 'localizations as a list';

            return $no(422, 'InvalidJson');
        }
        try {
            check_commands($body);
        } catch (DomainException $why) {
            $all['wrong'][] = $why->getMessage();

            return $no(400, 'FailedValidation', $why->getMessage());
        }
        $here['commands'] = $body;
        // When each bot had how many commands, so that a wrong end can be explained.
        $all['puts'] = [...array_slice($all['puts'] ?? [], -40), [microtime(true), $m[1], count($body)]];

        return [200, $body];
    }
    if (preg_match('~^/channels/(\w+)/messages(?:/(\w+))?$~', $path, $m)) {
        $known = array_column($here['server']['channels'], null, '_id');
        if (! isset($known[$m[1]]) && ! str_starts_with($m[1], '01DM')) {
            return $no(404, 'NotFound');
        }
        if ($known[$m[1]]['closed'] ?? false) {
            return [403, ['type' => 'MissingPermission', 'permission' => 'SendMessage']];
        }
        // Ten writes in ten seconds for each channel.
        $all['wrote'][$m[1]] = array_values(array_filter($all['wrote'][$m[1]] ?? [], fn ($at) => $at > microtime(true) - 10));
        if (count($all['wrote'][$m[1]]) >= 10) {
            return [429, ['retry_after' => (int) (($all['wrote'][$m[1]][0] + 10 - microtime(true)) * 1000) + 1]];
        }
        $all['wrote'][$m[1]][] = microtime(true);
        $id = $m[2] ?? null;
        if ($id !== null && ! isset($all['messages'][$id])) {
            return $no(404, 'NotFound');
        }
        if ($method === 'DELETE') {
            // One whose answer the panel does not take: too large.
            if (in_array($id, $all['huge'] ?? [], true)) {
                return [200, ['much' => str_repeat('x', 5_000_000)]];
            }
            unset($all['messages'][$id]);

            return [204, null];
        }
        try {
            check_message($body, $method === 'POST', true);
        } catch (DomainException $why) {
            $all['wrong'][] = $why->getMessage();

            return $no(400, 'FailedValidation', $why->getMessage());
        }
        if ($method === 'POST') {
            $once = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
            if ($once !== '' && in_array($once, $all['once'] ?? [], true)) {
                return $no(409, 'DuplicateNonce');
            }
            $all['once'][] = $once;
            $id = ulid();
        }
        $all['messages'][$id] = array_merge($all['messages'][$id] ?? [], $body, ['_id' => $id, 'channel' => $m[1], 'edits' => ($all['messages'][$id]['edits'] ?? -1) + 1]);

        return [200, $all['messages'][$id]];
    }

    return $no(404, 'NotFound');
});
// listen.php: the first answer is taken, and the word about it comes too late for the one who said it.
if ($status === 204 && str_ends_with($path, '/callback') && is_file(__DIR__.'/lost')) {
    sleep(5);
}
http_response_code($status);
echo $answer === null ? '' : json_encode($answer);
