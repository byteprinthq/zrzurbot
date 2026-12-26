<?php

// What calculates or reads something, without panel, database or network. php tests/units.php (PHP 8.3 with mbstring).

declare(strict_types=1);

use ZrzurBot\Line;
use ZrzurBot\Outside;
use ZrzurBot\Players;
use ZrzurBot\Signature;
use ZrzurBot\Text;

$at = is_dir('/app/extensions/zrzurbot/php') ? '/app/extensions/zrzurbot/php' : dirname(__DIR__).'/php';
is_file('/app/vendor/autoload.php') && require_once '/app/vendor/autoload.php';
foreach (['Signature', 'Text', 'Players', 'Outside', 'Unusable', 'Line'] as $class) {
    require_once "$at/$class.php";
}

$bad = $good = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$bad, &$good): void {
    if ($want === $got) {
        $good++;

        return;
    }
    $bad++;
    echo "WRONG $name\n  wanted ".json_encode($want, JSON_UNESCAPED_UNICODE)."\n  got    ".json_encode($got, JSON_UNESCAPED_UNICODE)."\n";
};

// The example Zrzur publishes in its source, its SDK and its documentation.
$secret = 'zrzur_sign_f27c5773e21ddeceaeb5e956dc45c16451f737addd5c0e4472f61060bca9b030';
$sign = 'v1=928e5ffdc88564103b59f5485a6bfa7e1a633dca64f397396606a314f572c4d3';
$body = '{"type":"Ping"}';
$is('published example', $sign, Signature::sign($secret, 1700000000, $body));
foreach ([[0, true], [300, true], [301, false], [-300, true], [-301, false]] as [$off, $want]) {
    $is("clock $off", $want, Signature::valid($secret, '1700000000', $body, $sign, 1700000000 + $off));
}
$is('other body', false, Signature::valid($secret, '1700000000', $body.' ', $sign, 1700000000));
$is('other time', false, Signature::valid($secret, '1700000001', $body, $sign, 1700000000));
$is('no secret', false, Signature::valid('', '1700000000', $body, Signature::sign('', 1700000000, $body), 1700000000));
foreach (['', '-1', '1e9', ' 1700000000', "1700000000\n", '99999999999999999999'] as $time) {
    $is('time '.json_encode($time), false, Signature::valid($secret, $time, $body, $sign, 1700000000));
}
foreach (['', 'v1=', 'v2='.substr($sign, 3), strtoupper($sign), substr($sign, 3)] as $other) {
    $is("signature $other", false, Signature::valid($secret, '1700000000', $body, $other, 1700000000));
}

$gap = "\u{200B}";
$is('everyone', "@{$gap}everyone", Text::name('@everyone'));
$is('person', "\\<{$gap}@{$gap}01ABCDEFGHJKMNPQRSTVWXYZ01\\>", str_replace('<', '\<', Text::name('<@01ABCDEFGHJKMNPQRSTVWXYZ01>')));
$is('markdown', '\*\*a\*\* \[b\]\(https:'.$gap.'//x\)', Text::name('**a** [b](https://x)'));
$is('lines', 'a b', Text::name("a\n\n b"));
$is('empty', '?', Text::name("\u{202E}\u{200B} "));
$is('turned around', 'abc', Text::label("a\u{202E}b\u{2066}c"));
$is('long name', 60, mb_strlen(Text::name(str_repeat('ä', 500))));
$is('broken letters', true, mb_check_encoding(Text::label("a\xFFb"), 'UTF-8'));
$is('emoji by id', ":{$gap}01ABCDEFGHJKMNPQRSTVWXYZ01:", Text::title(':01ABCDEFGHJKMNPQRSTVWXYZ01:'));
$is('terminal colours', "```\nHello world\n```", Text::block(["\x1B[32mHello\x1B[0m \x1B]0;title\x07world\r"]));
$is('only one block', 2, substr_count(Text::block(['a```b', '```']), '```'));
$is('nothing', '', Text::block(['', ' ']));
$long = Text::block(array_map(fn (int $i): string => "line $i ".str_repeat('x', 400), range(1, 100)));
$is('long block fits', true, mb_strlen($long) < 3600);
$is('newest lines stay', true, str_contains($long, 'line 100 ') && ! str_contains($long, 'line 1 '));

$is('players', ['online' => 2, 'most' => 20, 'names' => ['Alex', 'Steve_1']], Players::understand('{"players":{"online":2,"max":20,"sample":[{"name":"Alex"},{"name":"Steve_1"},{"name":"§aBuy now @everyone"},{"name":["x"]},"x"]}}'));
$is('players without names', ['online' => 0, 'most' => 0, 'names' => []], Players::understand('{"players":{"online":-1}}'));
foreach (['', '[]', '{}', '{"players":3}', '{"players":{"online":"2"}}', "\xFF"] as $wrong) {
    $is("players $wrong", null, Players::understand($wrong));
}

foreach (['127.0.0.1', '10.1.2.3', '192.168.1.1', '172.16.0.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fe80::1', 'fd00::1', '::ffff:10.0.0.1', '64:ff9b::a00:1', '2002:a00:1::'] as $address) {
    $is("private $address", false, Outside::isPublic($address));
}
foreach (['169.254.169.254', '0.0.0.0', '0.1.2.3', '224.0.0.1', '255.255.255.255', '::', '::ffff:169.254.169.254', '64:ff9b::a9fe:a9fe', 'fe80::1', 'ff02::1', 'fd00:ec2::254', 'x', ''] as $address) {
    $is("no node $address", false, Outside::isNode($address));
}
foreach (['127.0.0.1', '10.1.2.3', '192.168.1.1', '1.1.1.1', '::1', 'fd12::1', '2606:4700:4700::1111'] as $address) {
    $is("node $address", $address, Outside::node($address));
}
$is('no node by a hidden name', null, Outside::node('169.254.169.254'));

// Every language: no circles for colours, all words there, Chinese also under the two letters the panel's route knows.
foreach (['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans', 'zh'] as $language) {
    foreach (['chat', 'ui'] as $file) {
        $words = require dirname($at)."/resources/lang/$language/$file.php";
        $is("no circles $language/$file", 0, preg_match('/[\x{26AA}\x{1F534}-\x{1F7EB}]/u', (string) json_encode($words, JSON_UNESCAPED_UNICODE)));
        $is("words $language/$file", array_keys(require dirname($at)."/resources/lang/en/$file.php"), array_keys($words));
    }
}

foreach (['1.1.1.1', '8.8.8.8', '2606:4700:4700::1111'] as $address) {
    $is("public $address", true, Outside::isPublic($address));
}
foreach (['http://a.example', 'https://u:p@a.example', 'ftp://a', '', 'a.example', 'https://'] as $address) {
    try {
        Outside::parts($address);
        $is("address $address", 'refused', 'taken');
    } catch (RuntimeException) {
        $good++;
    }
}
$is('address', ['https', 'a.example', 8443], Outside::parts('https://A.example:8443/x'));

// One server's bot: suggestions while somebody types take no press away, and a flood is told to wait for only so long.
$line = new Line('own1', 1, 'bot', 'token', 'chat', 'hash', true);
foreach (range(1, 30) as $unused) {
    $line->takes(1000.0, true);
}
$is('typing takes no press away', true, $line->takes(1000.0));
foreach (range(2, 20) as $unused) {
    $line->takes(1000.0);
}
$is('the twenty-first press', false, $line->takes(1000.0));
$is('and it is told to wait', true, $line->refuses(1000.0));
$is('ten seconds later', true, $line->takes(1011.0));

echo "$good fine, $bad wrong\n";
exit($bad ? 1 : 0);
