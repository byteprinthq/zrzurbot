<?php

// A pretended Minecraft Java server that only answers the list ping, for "players". php minecraft.php <port>

$line = stream_socket_server('tcp://127.0.0.1:'.(int) $argv[1], $code, $why) ?: exit($why);
$number = function (int $value): string {
    $bytes = '';
    do {
        $bytes .= chr(($value & 0x7F) | ($value > 127 ? 0x80 : 0));
        $value >>= 7;
    } while ($value > 0);

    return $bytes;
};
while (true) {
    $client = @stream_socket_accept($line, 3600);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 2);
    $asked = (string) fread($client, 512);
    // Handshake with "I want your status", then the empty question.
    if (str_ends_with($asked, "\x01\x01\x00") && $asked[1] === "\0") {
        $text = json_encode(['version' => ['name' => '26.4.1', 'protocol' => 800], 'players' => ['max' => 20, 'online' => 2, 'sample' => [['name' => 'Alma', 'id' => 'x'], ['name' => 'Benno', 'id' => 'y']]], 'description' => str_repeat('x', 9000)]);
        $answer = "\0".$number(strlen($text)).$text;
        fwrite($client, $number(strlen($answer)).$answer);
    }
    fclose($client);
}
