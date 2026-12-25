<?php

declare(strict_types=1);

namespace ZrzurBot;

/**
 * Just enough of a WebSocket to listen to Zrzur: text messages, ping and close. It never waits by itself, so that one process can hold many
 * of them: advance() and pull() do what is possible at this moment. Only open() and read() wait, for a single question.
 */
final class Socket
{
    private const int MOST_BYTES = 16_000_000;

    /** Seconds for connecting, encryption and handshake together. */
    private const int PATIENCE = 10;

    /** What is read from one connection before the others have their turn. */
    private const int AT_ONCE = 1_048_576;

    /** @var array<string, array{array{host: string, ip: string, port: int, secure: bool, path: string}, float}> */
    private static array $places = [];

    private string $buffer = '';

    private string $message = '';

    private string $out = '';

    /** connect, secure, greet or open */
    private string $step = 'connect';

    /** @param resource $stream */
    private function __construct(private $stream, private readonly bool $secure, private readonly string $hello, private readonly float $until, private readonly int $most) {}

    /** Begins to connect and comes back at once. */
    public static function start(string $url, bool $private, int $most = self::MOST_BYTES): self
    {
        // Many connections to one place at once look its name up once.
        $known = self::$places[$url] ?? null;
        if ($known === null || $known[1] < microtime(true)) {
            self::$places[$url] = $known = [Outside::socket($url, $private), microtime(true) + 60];
        }
        ['host' => $host, 'ip' => $ip, 'port' => $port, 'secure' => $secure, 'path' => $path] = $known[0];
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true]]);
        // Connected to the address that was checked, so the name cannot change its mind in between.
        $stream = @stream_socket_client('tcp://'.(str_contains($ip, ':') ? "[$ip]" : $ip).":$port", $code, $why, 8, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context);
        if ($stream === false) {
            throw new ApiProblem(0, 'NoAnswer');
        }
        stream_set_blocking($stream, false);
        $key = base64_encode(random_bytes(16));

        return new self($stream, $secure, "GET $path HTTP/1.1\r\nHost: $host:$port\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nUser-Agent: Byteprint-ZrzurBot/1.0\r\n\r\n", microtime(true) + self::PATIENCE, $most);
    }

    /** @param array{host: string, ip: string, port: int, secure: bool, path: string} $place looked up and checked by somebody else, good for a quarter of an hour */
    public static function know(string $url, array $place): void
    {
        self::$places[$url] = [$place, microtime(true) + 900];
    }

    public static function open(string $url, bool $private): self
    {
        $self = self::start($url, $private);
        while (! $self->advance()) {
            $self->wait(0.1);
        }

        return $self;
    }

    /** One step towards an open connection, as far as it goes without waiting. True once it is open. */
    public function advance(): bool
    {
        if ($this->step === 'open') {
            return true;
        }
        if (microtime(true) > $this->until) {
            throw new ApiProblem(0, 'NoAnswer');
        }
        if ($this->step === 'connect') {
            $read = $except = null;
            $write = [$this->stream];
            if ((int) @stream_select($read, $write, $except, 0, 0) === 0) {
                return false;
            }
            if (stream_socket_get_name($this->stream, true) === false) {
                throw new ApiProblem(0, 'NoAnswer');
            }
            $this->step = $this->secure ? 'secure' : 'greet';
            $this->secure || $this->write($this->hello);
        }
        if ($this->step === 'secure') {
            $done = @stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if ($done === false) {
                throw new ApiProblem(0, 'NoAnswer');
            }
            if ($done === 0) {
                return false;
            }
            $this->step = 'greet';
            $this->write($this->hello);
        }
        $this->pull();
        if (! str_contains($this->buffer, "\r\n\r\n")) {
            if (strlen($this->buffer) > 16_000) {
                throw new ApiProblem(0, 'NoAnswer');
            }

            return false;
        }
        [$head, $this->buffer] = explode("\r\n\r\n", $this->buffer, 2);
        if (preg_match('~^HTTP/1\.1 101~', $head) !== 1) {
            throw new ApiProblem(0, 'NoAnswer');
        }
        $this->step = 'open';

        return true;
    }

    /** @return resource */
    public function stream()
    {
        return $this->stream;
    }

    /** Whether it waits for room to write rather than for something to read. */
    public function writes(): bool
    {
        return $this->step === 'connect' || $this->out !== '';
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
        $this->write($head.$mask.($text ^ str_pad('', $length, $mask)));
    }

    private function write(string $bytes): void
    {
        $this->out .= $bytes;
        $this->flush();
    }

    /** Sends what the network takes now; the rest waits. */
    public function flush(): void
    {
        if ($this->out === '' || $this->step === 'connect') {
            return;
        }
        $sent = @fwrite($this->stream, $this->out);
        // More than this has nobody to read it: the connection is dead.
        if ($sent === false || strlen($this->out) > 1_000_000) {
            throw new ApiProblem(0, 'NoAnswer');
        }
        $this->out = substr($this->out, $sent);
    }

    /** Takes what has arrived. True when there may be more, already here and decrypted, which stream_select would not show. */
    public function pull(): bool
    {
        $this->flush();
        for ($took = 0; $took < self::AT_ONCE; $took += strlen($part)) {
            $part = @fread($this->stream, 65536);
            if ($part === false || $part === '') {
                if (feof($this->stream)) {
                    throw new ApiProblem(0, 'NoAnswer');
                }

                return false;
            }
            $this->buffer .= $part;
        }

        return true;
    }

    /** The next complete message of what has arrived. */
    public function next(): ?string
    {
        while (($frame = $this->frame()) !== null) {
            [$last, $opcode, $data] = $frame;
            if ($opcode === 8) {
                throw new ApiProblem(0, 'Closed');
            }
            if ($opcode === 9) {
                $this->send($data, 10);
            } elseif ($opcode <= 2) {
                $this->message .= $data;
                if (strlen($this->message) > $this->most) {
                    throw new ApiProblem(502, 'TooLarge');
                }
                if ($last) {
                    $message = $this->message;
                    $this->message = '';

                    return $message;
                }
            }
        }

        return null;
    }

    /** The next message, or null when none is complete within these seconds. */
    public function read(float $seconds): ?string
    {
        $until = microtime(true) + $seconds;
        while (true) {
            $message = $this->next();
            if ($message !== null) {
                return $message;
            }
            $left = $until - microtime(true);
            if ($left <= 0) {
                return null;
            }
            if (! $this->pull() && $this->buffer === '') {
                $this->wait($left);
            } else {
                $this->wait(min($left, 0.05));
            }
        }
    }

    private function wait(float $seconds): void
    {
        $read = [$this->stream];
        $write = $this->writes() ? [$this->stream] : null;
        $except = null;
        @stream_select($read, $write, $except, (int) $seconds, (int) (fmod($seconds, 1) * 1_000_000));
    }

    public function close(): void
    {
        @fclose($this->stream);
    }

    /** @return array{bool, int, string}|null */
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
        if ($length < 0 || $length > $this->most) {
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
