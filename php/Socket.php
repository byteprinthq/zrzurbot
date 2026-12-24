<?php

declare(strict_types=1);

namespace ZrzurBot;

/** Just enough of a WebSocket to listen to Zrzur: text messages, ping and close. */
final class Socket
{
    private const int MOST_BYTES = 16_000_000;

    private string $buffer = '';

    private string $message = '';

    /** @param resource $stream */
    private function __construct(private $stream) {}

    public static function open(string $url, bool $private): self
    {
        ['host' => $host, 'ip' => $ip, 'port' => $port, 'secure' => $secure, 'path' => $path] = Outside::socket($url, $private);
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true]]);
        // Connected to the address that was checked, so the name cannot change its mind in between.
        $stream = @stream_socket_client(($secure ? 'tls' : 'tcp').'://'.(str_contains($ip, ':') ? "[$ip]" : $ip).":$port", $code, $why, 8, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            throw new ApiProblem(0, 'NoAnswer');
        }
        stream_set_timeout($stream, 8);
        $key = base64_encode(random_bytes(16));
        fwrite($stream, "GET $path HTTP/1.1\r\nHost: $host:$port\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nUser-Agent: Byteprint-ZrzurBot/1.0\r\n\r\n");
        $self = new self($stream);
        while (! str_contains($self->buffer, "\r\n\r\n")) {
            $part = fread($stream, 4096);
            if ($part === false || $part === '' || strlen($self->buffer) > 16_000) {
                throw new ApiProblem(0, 'NoAnswer');
            }
            $self->buffer .= $part;
        }
        [$head, $self->buffer] = explode("\r\n\r\n", $self->buffer, 2);
        if (preg_match('~^HTTP/1\.1 101~', $head) !== 1) {
            throw new ApiProblem(0, 'NoAnswer');
        }

        return $self;
    }

    public function send(string $text, int $opcode = 1): void
    {
        $length = strlen($text);
        $head = chr(0x80 | $opcode).match (true) {
            $length < 126 => chr(0x80 | $length),
            $length < 65536 => chr(0x80 | 126).pack('n', $length),
            default => chr(0x80 | 127).pack('J', $length),
        };
        $mask = random_bytes(4);
        if (@fwrite($this->stream, $head.$mask.($text ^ str_pad('', $length, $mask))) === false) {
            throw new ApiProblem(0, 'NoAnswer');
        }
    }

    /** The next message, or null when none is complete within these seconds. */
    public function read(float $seconds): ?string
    {
        $until = microtime(true) + $seconds;
        while (true) {
            $frame = $this->frame();
            if ($frame !== null) {
                [$last, $opcode, $data] = $frame;
                if ($opcode === 8) {
                    throw new ApiProblem(0, 'Closed');
                }
                if ($opcode === 9) {
                    $this->send($data, 10);
                } elseif ($opcode <= 2) {
                    $this->message .= $data;
                    if (strlen($this->message) > self::MOST_BYTES) {
                        throw new ApiProblem(502, 'TooLarge');
                    }
                    if ($last) {
                        $message = $this->message;
                        $this->message = '';

                        return $message;
                    }
                }

                continue;
            }
            $left = $until - microtime(true);
            if ($left <= 0) {
                return null;
            }
            $read = [$this->stream];
            $write = $except = null;
            // Data already decrypted does not show up here, so TLS is also asked directly.
            $waiting = (stream_get_meta_data($this->stream)['unread_bytes'] ?? 0) > 0;
            if (! $waiting && @stream_select($read, $write, $except, (int) $left, (int) (fmod($left, 1) * 1_000_000)) === 0) {
                return null;
            }
            $part = fread($this->stream, 65536);
            if ($part === false || ($part === '' && feof($this->stream))) {
                throw new ApiProblem(0, 'NoAnswer');
            }
            $this->buffer .= $part;
        }
    }

    public function close(): void
    {
        @fclose($this->stream);
    }

    /** @return array{bool, int, string}|null one whole frame from what has arrived */
    private function frame(): ?array
    {
        if (strlen($this->buffer) < 2) {
            return null;
        }
        $first = ord($this->buffer[0]);
        $length = ord($this->buffer[1]) & 0x7F;
        $at = 2;
        if ($length === 126 || $length === 127) {
            $size = $length === 126 ? 2 : 8;
            if (strlen($this->buffer) < $at + $size) {
                return null;
            }
            $length = (int) unpack($size === 2 ? 'n' : 'J', substr($this->buffer, $at, $size))[1];
            $at += $size;
        }
        if ($length < 0 || $length > self::MOST_BYTES) {
            throw new ApiProblem(502, 'TooLarge');
        }
        if (strlen($this->buffer) < $at + $length) {
            return null;
        }
        $data = substr($this->buffer, $at, $length);
        $this->buffer = substr($this->buffer, $at + $length);

        return [($first & 0x80) !== 0, $first & 0x0F, $data];
    }
}
