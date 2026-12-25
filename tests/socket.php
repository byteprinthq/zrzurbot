<?php

// A pretended gateway of Zrzur for listen.php and many.php: php socket.php <port> <dir>. Sends each file <dir>/send-* to whoever is signed in, then removes it.
// With <dir>/bots.json (token: chat server) only those tokens are let in, and send-<bot id>-* goes to that bot alone. <dir>/mute-<bot id>: it hears nothing back.

[, $port, $dir] = $argv;
$server = stream_socket_server("tcp://127.0.0.1:$port", $code, $why) ?: exit($why);
$clients = [];
$frame = function ($to, string $text): void {
    $length = strlen($text);
    fwrite($to, chr(0x81).($length < 126 ? chr($length) : chr(126).pack('n', $length)).$text);
};
while (true) {
    $read = [$server, ...array_column($clients, 'stream')];
    $write = $except = null;
    if (stream_select($read, $write, $except, 0, 200_000) > 0) {
        foreach ($read as $stream) {
            if ($stream === $server) {
                $stream = stream_socket_accept($server);
                $head = '';
                while (! str_contains($head, "\r\n\r\n") && ($part = fread($stream, 2048)) !== false && $part !== '') {
                    $head .= $part;
                }
                preg_match('/Sec-WebSocket-Key: (\S+)/i', $head, $found);
                fwrite($stream, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ".base64_encode(sha1($found[1].'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true))."\r\n\r\n");
                $clients[(int) $stream] = ['stream' => $stream, 'buffer' => ''];

                continue;
            }
            $id = (int) $stream;
            $part = fread($stream, 8192);
            if ($part === '' || $part === false) {
                fclose($stream);
                unset($clients[$id]);

                continue;
            }
            $clients[$id]['buffer'] .= $part;
            // Masked frames of up to 64 KB are all the bot sends.
            while (strlen($buffer = $clients[$id]['buffer']) >= 6) {
                $length = ord($buffer[1]) & 0x7F;
                $at = 2;
                if ($length === 126) {
                    $length = unpack('n', substr($buffer, 2, 2))[1];
                    $at = 4;
                }
                if (strlen($buffer) < $at + 4 + $length) {
                    break;
                }
                $text = substr($buffer, $at + 4, $length) ^ str_pad('', $length, substr($buffer, $at, 4));
                $clients[$id]['buffer'] = substr($buffer, $at + 4 + $length);
                $said = json_decode($text, true);
                $type = $said['type'] ?? null;
                if ($type === 'Authenticate') {
                    $known = is_file("$dir/bots.json") ? json_decode(file_get_contents("$dir/bots.json"), true) : null;
                    if ($known !== null) {
                        $bot = $known[$said['token'] ?? ''] ?? null;
                        if ($bot === null) {
                            $frame($stream, '{"type":"Error","data":{"type":"InvalidSession"}}');

                            continue;
                        }
                        $clients[$id]['bot'] = $bot['id'];
                        if (is_file("$dir/mute-$bot[id]")) {
                            continue;
                        }
                    }
                    $frame($stream, '{"type":"Authenticated"}');
                    file_put_contents("$dir/signed", '.', FILE_APPEND);
                    $frame($stream, '{"type":"Ready","servers":[{"_id":"01SERVER0000000000000000AA","name":"Pretended"}]}');
                } elseif ($type === 'Ping') {
                    file_put_contents("$dir/pings", '.', FILE_APPEND);
                    // A connection that died without a word: everything arrives nowhere, and nothing comes back.
                    is_file("$dir/deaf") || $frame($stream, '{"type":"Pong","data":0}');
                }
            }
        }
    }
    foreach (glob("$dir/send-*") as $file) {
        $only = preg_match('~/send-([0-9A-Z]{26})-~', $file, $found) === 1 ? $found[1] : null;
        foreach ($clients as $client) {
            ($only === null || ($client['bot'] ?? null) === $only) && $frame($client['stream'], file_get_contents($file));
        }
        unlink($file);
    }
}
