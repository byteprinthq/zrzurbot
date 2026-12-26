<?php

declare(strict_types=1);

namespace ZrzurBot;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/**
 * The connections to Zrzur: of the panel's bot, and of the bots servers have of their own. One process holds them all and waits for them
 * together. With them commands and buttons work with the token alone: no address to enter, no secret, also for a panel Zrzur cannot reach.
 *
 * While it listens, this process never asks the database, the cache or a name server, and never waits for work: a panel under load, or a
 * database that does not answer, must not make the first answer late. Processes beside it look around (survey) and do the work (start).
 */
final class Gateway
{
    private const string ALIVE = 'zrzurbot:listening';

    private const int RUN = 3300;

    private const int PING = 20;

    /** It looks around when something was written (Mark), and by itself only this often. */
    private const int LOOK = 600;

    /** How often what is due is done: cards, messages, what servers do. */
    private const int ROUND = 60;

    /** Where the web cannot see the listener's lock, the listener is there while what it says about itself is this fresh. */
    private const int APART = 300;

    /** Where the listener cannot write the file that says something changed, it looks around this often instead. */
    private const int BLIND = 20;

    /** The word in the lock file, also kept in the cache: who reads both and finds the same shares the listener's storage. */
    private const string FILE = 'zrzurbot:listen-file';

    private static string $word = '';

    /** Zrzur answers every ping. After so many seconds without a word the connection is dead, whatever the network says. */
    private const int DEAD = 70;

    /** How long an ending listener stays while its successor signs in. */
    private const int HANDOVER = 45;

    /** Presses worked on at the same time: for the panel's bot, for all bots of servers together, and for one of these. The rest waits its turn. */
    private const int BESIDE = 8;

    private const int BESIDE_OWN = 6;

    private const int BESIDE_ONE = 2;

    /** Connections being opened at the same time, so that a restart does not fall on Zrzur all at once. */
    private const int OPENING = 10;

    /** Places kept free for what needs its real answer first: suggestions, forms, and what everybody sees. */
    private const int BESIDE_URGENT = 6;

    /** Work that may wait for one server's bot. More is not taken. */
    private const int LINED_UP = 20;

    /** Zrzur wants the first answer within three seconds. Suggestions that could not even begin by then are let go. */
    private const float STALE = 2.5;

    /** When the real answer is not there by then, this process says something in its place. */
    private const float OWED = 1.5;

    /** A process that looks around for longer than this is stuck; the next one is asked. */
    private const int LOOKING = 60;

    /** Largest message of a server's bot. It only asks for its servers and for presses. */
    private const int OWN_BYTES = 2_000_000;

    /** What Zrzur sends: servers and presses, for the panel's bot also private messages. Nothing that is said in the channels. */
    private const string PANEL = 'format=json&version=1&ready=servers&intents=37';

    private const string OWN = 'format=json&version=1&ready=servers&intents=33';

    /** Which process signed in last. */
    private const string WHO = 'zrzurbot:listener';

    /** @var array<string, Line> */
    private static array $lines = [];

    /** @var array<int, array{line: string, urgent: bool, ask: string}> process beside the listener, and for which line */
    private static array $working = [];

    /** @var list<array{line: string, own: int|null, small: bool, work: Closure, born: float, urgent: bool, ask: string}> work that waits for a free place beside the listener */
    private static array $waiting = [];

    /** @var array<string, array{at: float, key: string, answer: array<string, mixed>}> presses whose real answer is still being made */
    private static array $owed = [];

    /** @var array<string, float> presses already heard here */
    private static array $heard = [];

    private static ?Mouth $mouth = null;

    /** @var array{pid: int, from: resource, since: float, said: string}|null the process that looks around at the moment */
    private static ?array $looking = null;

    /** @var array{own: array<int, string>, gone: list<string>, wait: string, open: list<int>} what the next one that looks around writes down */
    private static array $notes = self::NOTES;

    private const array NOTES = ['own' => [], 'gone' => [], 'wait' => '', 'open' => []];

    /** Something changed that the panel should know soon. */
    private static bool $hurry = false;

    private static bool $private = false;

    /** The listener's own number, also in the processes beside it. */
    private static int $me = 0;

    /** Which process signed in last, as far as is known here. */
    private static int $last = 0;

    /** @var array{string, float}|null where Zrzur listens, and until when that is not asked again */
    private static ?array $address = null;

    private static float $pause = 0;

    /** The process that does what is due, or did last. */
    private static int $round = 0;

    /** @var list<int> the short processes that only said the listener is there */
    private static array $brief = [];

    /** @var resource|null */
    private static $held = null;

    /** Whether a listener process is alive, however it ended: the system lets go of its lock the moment it dies. So never two. */
    public static function running(): bool
    {
        $lock = self::lock();
        if ($lock === null) {
            return true;
        }
        flock($lock, LOCK_UN);
        fclose($lock);

        return false;
    }

    /** A listener runs and does what is due every minute itself; the scheduler then has nothing to start. */
    public static function rounds(): bool
    {
        return self::forks() && self::running();
    }

    /** After a refused token, not every minute again. */
    public static function waiting(): bool
    {
        return Cache::get('zrzurbot:listen-wait') === hash('sha256', Bot::text('token'));
    }

    /** @return resource|null the lock, held, or null when another process has it */
    private static function lock()
    {
        // A command once run as another user owns the file: it can still be locked when only read.
        $path = self::path();
        $file = @fopen($path, 'c') ?: @fopen($path, 'r');
        if ($file === false) {
            return null;
        }
        if (! flock($file, LOCK_EX | LOCK_NB)) {
            fclose($file);

            return null;
        }

        return $file;
    }

    /** The panel's bot is signed in to Zrzur now, or the bot of this server. */
    public static function listening(?Own $own = null): bool
    {
        // Written when it looks around, so it may be that old; one that died without a word holds no lock any more.
        $seen = (int) Cache::get($own === null ? self::ALIVE : self::ALIVE.":$own->id", 0);
        $word = Cache::get(self::FILE);
        if (is_string($word) && $word !== '' && @file_get_contents(self::path()) === $word) {
            return $seen > time() - self::LOOK - 300 && self::running();
        }

        // This is not the listener's storage, or nothing can be written there: only what it says itself counts.
        return $seen > time() - self::APART;
    }

    /** The lock of the one listener, in the panel's storage; where nothing can be made there, in the temporary folder. */
    private static function path(): string
    {
        $path = storage_path('framework/zrzurbot-listen.lock');

        return is_file($path) || is_writable(dirname($path)) ? $path : sys_get_temp_dir().'/zrzurbot-'.substr(md5(base_path()), 0, 12).'.lock';
    }

    /** What the listener says about itself once a minute, and what it picks up from the cache that its storage did not bring. */
    private static function beat(): void
    {
        rescue(static function (): void {
            Mark::fetch();
            foreach (self::$lines as $line) {
                if ($line->state === 'open') {
                    Cache::put($line->own === null ? self::ALIVE : self::ALIVE.":$line->own", time(), self::LOOK + 300);
                }
            }
            Cache::put(self::FILE, self::$word, self::LOOK + 300);
        });
    }

    /** Whether there is a bot that is not connected because nobody listens. */
    public static function wanted(): bool
    {
        return (Bot::ready() && ! self::waiting()) || Own::running() !== [];
    }

    /** @return list<array{id: string, name: string}> the servers the bot has been added to */
    public static function servers(): array
    {
        $socket = Socket::open(self::place(Bot::single() ? self::OWN : self::PANEL), Bot::privateNetwork());
        try {
            $socket->send(self::hello(Bot::text('token')));
            $until = microtime(true) + 10;
            while (($left = $until - microtime(true)) > 0) {
                foreach (self::events($socket->read($left)) as $event) {
                    if (self::ready($event)) {
                        $found = [];
                        foreach ((array) ($event['servers'] ?? []) as $one) {
                            if (is_array($one) && Bot::isId($one['_id'] ?? null)) {
                                $found[] = ['id' => $one['_id'], 'name' => Text::label((string) ($one['name'] ?? ''), 80)];
                            }
                        }

                        return $found;
                    }
                }
            }
        } finally {
            $socket->close();
        }
        throw new ApiProblem(0, 'NoAnswer');
    }

    /**
     * Listens for up to 55 minutes, or until what it works with changed. Then it starts its successor and stays until that one is signed in,
     * so that nobody presses into a gap. For those seconds two hear the same; whichever notes a press first answers it (see fresh()).
     */
    public static function run(): void
    {
        Bot::$fresh = true;
        if (! self::wanted() || (self::$held = self::lock()) === null) {
            return;
        }
        self::$mouth = new Mouth;
        // Nothing is written where the file could only be opened for reading.
        self::$word = bin2hex(random_bytes(8));
        rescue(static function (): void {
            ftruncate(self::$held, 0);
            fwrite(self::$held, self::$word);
            fflush(self::$held);
        }, report: false);
        self::$me = getmypid();
        $begun = microtime(true);
        $next = 0.0;
        $looked = 0.0;
        $successor = null;
        $known = false;
        $mark = Mark::read();
        $round = microtime(true) + 5;
        try {
            // Extensions installed, updated or removed since this process started are unknown to it: their buttons, their kinds, its own new code.
            $code = self::code();
            $seen = self::survey(false, true);
            self::apart();
            while ($successor === null || (time() < $successor && self::$last === getmypid())) {
                $now = microtime(true);
                if ($seen !== null) {
                    // Switched off, or no bot left: over, and nobody follows.
                    if (! $seen['on'] || ! self::gather($seen)) {
                        break;
                    }
                    if ($successor === null && ($now >= $begun + self::RUN || $seen['code'] !== $code || memory_get_usage(true) > 200_000_000)) {
                        if (! self::follow()) {
                            break;
                        }
                        $successor = time() + self::HANDOVER;
                        self::$last = getmypid();
                    }
                }
                if (self::$hurry) {
                    self::$hurry = false;
                    $next = min($next, $now + 0.5);
                }
                if (($changed = Mark::read()) !== $mark) {
                    $mark = $changed;
                    // A moment later: what is being written may not be there for others yet.
                    $next = min($next, $now + 1);
                }
                if (! Mark::usable()) {
                    $next = min($next, $looked + self::BLIND);
                }
                if ($successor === null && $now >= $round) {
                    // Just after the full minute, as the scheduler would.
                    $round = (floor(time() / self::ROUND) + 1) * self::ROUND + 2;
                    // Without processes of its own the scheduler does what is due, and the listener only says that it is there.
                    self::forks() ? self::round() : self::beat();
                }
                if ($now >= $next && self::$looking === null) {
                    // At the end it only waits for the one after it to be signed in.
                    $looked = $now;
                    $next = $now + ($successor === null ? self::LOOK : 2);
                    self::look($known && $successor === null);
                }
                self::reap();
                if ($successor === null) {
                    self::begin($now);
                }
                self::turn($successor !== null);
                $seen = self::seen();
                // The one before may go once every bot had its try here, or after half a minute: one that does not answer holds up nobody.
                if (! $known && (microtime(true) > $begun + 30 || array_filter(self::$lines, static fn (Line $line): bool => ! $line->tried) === [])) {
                    $known = true;
                    $next = 0.0;
                }
            }
            // What is already on the way to these connections.
            for ($until = microtime(true) + 1; $successor !== null && microtime(true) < $until;) {
                self::turn(true);
            }
        } catch (Throwable $trouble) {
            // The next minute connects again.
            report($trouble);
        } finally {
            // First answers that are still on their way, and then the work behind them: nobody is left to wait for.
            for ($until = microtime(true) + 3; self::$mouth->busy() && microtime(true) < $until; usleep(10_000)) {
                self::$mouth->turn();
            }
            while (self::$waiting !== []) {
                self::start(array_shift(self::$waiting));
            }
            foreach (self::$lines as $line) {
                $line->close();
            }
            rescue(static function (): void {
                if ((int) Cache::get(self::WHO, 0) === getmypid()) {
                    foreach (self::$lines as $line) {
                        Cache::forget($line->own === null ? self::ALIVE : self::ALIVE.":$line->own");
                    }
                }
            });
            self::$lines = [];
            self::release();
        }
    }

    /**
     * Everything the listener has to know, and everything it wants written down. This is the part that asks the database, the cache and
     * Zrzur, so it runs in a process of its own (look) and not in the one that answers.
     *
     * @return array{on: bool, code: string, last: int, lines: list<array{key: string, own: int|null, bot: string, token: string, chat: string, hash: string, small: bool}>, base: string, private: bool, api: array<string, mixed>|null, ws: string|null, at: array<string, array<string, mixed>>}
     */
    private static function survey(bool $known, bool $address): array
    {
        app()->forgetScopedInstances();

        return Bot::together(static fn (): array => self::surveyed($known, $address));
    }

    /** @return array{on: bool, code: string, last: int, lines: list<array{key: string, own: int|null, bot: string, token: string, chat: string, hash: string, small: bool}>, base: string, private: bool, api: array<string, mixed>|null, ws: string|null, at: array<string, array<string, mixed>>} */
    private static function surveyed(bool $known, bool $address): array
    {
        // Removed or switched off: its tables may be gone, so nothing else is asked. This answer ends the listener.
        if (! app()->build(ExtensionRepository::class)->enabled()->has(Bot::ID)) {
            return ['on' => false, 'code' => '', 'last' => 0, 'lines' => [], 'base' => '', 'private' => false, 'api' => null, 'ws' => null, 'at' => []];
        }
        foreach (self::$notes['gone'] as $key) {
            Cache::forget($key);
        }
        if (self::$notes['wait'] !== '') {
            Cache::put('zrzurbot:listen-wait', self::$notes['wait'], 900);
        }
        foreach (self::$notes['own'] as $id => $what) {
            [$problem, $hash] = explode(' ', $what);
            Own::query()->whereKey($id)->where('token_hash', $hash)->update(['problem' => $problem]);
        }
        if (self::$notes['open'] !== []) {
            Own::query()->whereKey(self::$notes['open'])->whereNotNull('problem')->update(['problem' => null]);
        }
        foreach (self::$lines as $line) {
            if ($line->state === 'open') {
                Cache::put($line->own === null ? self::ALIVE : self::ALIVE.":$line->own", time(), self::LOOK + 300);
            }
        }
        if ($known) {
            Cache::put(self::WHO, self::$me, self::LOOK + 300);
        }
        $said = ['on' => true, 'code' => self::code(), 'last' => (int) Cache::get(self::WHO, 0),
            'lines' => [], 'base' => Bot::api(), 'private' => Bot::privateNetwork(), 'api' => null, 'ws' => null, 'at' => []];
        if (Bot::ready() && ! self::waiting()) {
            $said['lines'][] = ['key' => 'panel', 'own' => null, 'bot' => Bot::text('bot_id'), 'token' => Bot::text('token'), 'chat' => Bot::text('server_id'), 'hash' => '', 'small' => false];
        }
        foreach (Own::running() as $own) {
            $token = $own->secret();
            if ($token !== '') {
                $said['lines'][] = ['key' => "own$own->id", 'own' => $own->id, 'bot' => $own->bot_id, 'token' => $token, 'chat' => (string) $own->chat_id, 'hash' => $own->token_hash, 'small' => $own->server_id !== null,
                    'says' => $own->server_id === null ? '' : Own::as($own, static fn (): string => Bot::fixed() ? Bot::ownLanguage() : '')];
            }
        }
        try {
            $said['api'] = Outside::socket($said['base'], $said['private']);
            if ($address) {
                $said['ws'] = self::place('');
                foreach ([self::PANEL, self::OWN] as $with) {
                    $url = self::with($said['ws'], $with);
                    $said['at'][$url] = Outside::socket($url, $said['private']);
                }
            }
        } catch (Throwable $trouble) {
            // Zrzur is away: what is known already is good enough, and it is asked again soon.
            $said['ws'] = null;
        }

        return $said;
    }

    /** Sends somebody to look around. The answer comes through a pipe when it is ready (seen). */
    private static function look(bool $known): void
    {
        $address = self::$address === null || self::$address[1] < microtime(true);
        $pair = self::forks() ? stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) : false;
        $child = $pair === false ? -1 : pcntl_fork();
        if ($pair === false || $child === -1) {
            self::$looking = ['pid' => 0, 'from' => null, 'since' => microtime(true), 'said' => serialize(rescue(static fn (): array => self::survey($known, $address), []))];
            self::$notes = self::NOTES;

            return;
        }
        if ($child > 0) {
            fclose($pair[1]);
            stream_set_blocking($pair[0], false);
            self::$looking = ['pid' => $child, 'from' => $pair[0], 'since' => microtime(true), 'said' => ''];
            // It has them. If it fails, the same trouble shows itself again.
            self::$notes = self::NOTES;

            return;
        }
        try {
            self::child();
            rescue(static fn () => proc_nice(5), null, false);
            $said = serialize(self::survey($known, $address));
            for ($sent = 0; $sent < strlen($said); $sent += $part) {
                $part = (int) fwrite($pair[1], substr($said, $sent));
                if ($part < 1) {
                    break;
                }
            }
            fclose($pair[1]);
        } catch (Throwable $trouble) {
            report($trouble);
        } finally {
            posix_kill(getmypid(), 9);
        }
    }

    /** What is due, in a process of its own; while the one before is still at it, none. */
    private static function round(): void
    {
        // The one before is still at what is due: then this one only says that the listener is there.
        $busy = self::$round !== 0 && pcntl_waitpid(self::$round, $status, WNOHANG) === 0;
        self::$brief = array_values(array_filter(self::$brief, static fn (int $one): bool => pcntl_waitpid($one, $status, WNOHANG) === 0));
        $child = pcntl_fork();
        if ($child !== 0) {
            if (! $busy) {
                self::$round = max(0, $child);
            } elseif ($child > 0) {
                self::$brief[] = $child;
            }

            return;
        }
        try {
            self::child();
            app()->forgetScopedInstances();
            rescue(static fn () => proc_nice(5), null, false);
            self::beat();
            $busy || Work::round();
        } catch (Throwable $trouble) {
            report($trouble);
        } finally {
            posix_kill(getmypid(), 9);
        }
    }

    /** @return array<string, mixed>|null what was found, once it is here. Nothing when it could not be found out: then everything stays as it is. */
    private static function seen(): ?array
    {
        if (self::$looking === null) {
            return null;
        }
        if (self::$looking['pid'] !== 0) {
            while (is_string($part = fread(self::$looking['from'], 65536)) && $part !== '') {
                self::$looking['said'] .= $part;
            }
            if (! feof(self::$looking['from'])) {
                if (microtime(true) - self::$looking['since'] > self::LOOKING) {
                    posix_kill(self::$looking['pid'], 9);
                }

                return null;
            }
            fclose(self::$looking['from']);
            pcntl_waitpid(self::$looking['pid'], $status);
        }
        $said = @unserialize(self::$looking['said'], ['allowed_classes' => false]);
        self::$looking = null;
        if (! is_array($said) || ! isset($said['lines'], $said['on'])) {
            return null;
        }

        return $said;
    }

    /**
     * Which bots there are now. What stayed the same keeps its connection. False when there is none.
     *
     * @param  array<string, mixed>  $seen
     */
    private static function gather(array $seen): bool
    {
        self::$last = $seen['last'];
        if ($seen['api'] !== null) {
            self::$mouth->at($seen['base'], $seen['api']);
        }
        if ($seen['ws'] !== null) {
            self::$address = [$seen['ws'], microtime(true) + 600];
        }
        foreach ($seen['at'] as $url => $place) {
            Socket::know($url, $place);
        }
        self::$private = $seen['private'];
        $wanted = [];
        foreach ($seen['lines'] as $one) {
            $wanted[$one['key']] = new Line($one['key'], $one['own'], $one['bot'], $one['token'], $one['chat'], $one['hash'], $one['small']);
            $wanted[$one['key']]->says = $one['says'] ?? '';
        }
        foreach (self::$lines as $key => $line) {
            if (isset($wanted[$key]) && $line->same($wanted[$key])) {
                $line->says = $wanted[$key]->says;
                $wanted[$key] = $line;
            } else {
                $line->close();
                self::$notes['gone'][] = $line->own === null ? self::ALIVE : self::ALIVE.":$line->own";
                // Written down by the next one that looks around, which is not left to wait for its turn.
                self::$hurry = true;
            }
        }
        self::$lines = $wanted;

        return $wanted !== [];
    }

    /** Opens connections that are not there, a few at a time. */
    private static function begin(float $now): void
    {
        if ($now < self::$pause || self::$address === null) {
            return;
        }
        $opening = count(array_filter(self::$lines, static fn (Line $line): bool => $line->state === 'opening' || $line->state === 'signing'));
        foreach (self::$lines as $line) {
            if ($opening >= self::OPENING) {
                return;
            }
            if ($line->state !== 'idle' || $line->retry > $now) {
                continue;
            }
            try {
                $line->socket = Socket::start(self::with(self::$address[0], $line->small ? self::OWN : self::PANEL), self::$private, $line->small ? self::OWN_BYTES : 16_000_000);
                $line->state = 'opening';
                $opening++;
            } catch (Throwable $trouble) {
                self::lost($line, $trouble);

                // They all go to the same Zrzur: when it cannot even be found, the next one is not asked at once.
                self::$pause = microtime(true) + 3;

                return;
            }
        }
    }

    /** Waits until one of the connections has something to say, and takes what it is. One that breaks concerns no other. */
    private static function turn(bool $ending): void
    {
        $read = $write = [];
        $wait = match (true) {
            self::$mouth->busy() => 0.005,
            self::$waiting !== [], self::$owed !== [], self::$looking !== null => 0.05,
            default => $ending ? 0.3 : 1.0,
        };
        foreach (self::$lines as $key => $line) {
            if ($line->socket === null) {
                continue;
            }
            $line->socket->writes() ? $write[$key] = $line->socket->stream() : null;
            if (! ($line->state === 'opening' && $line->socket->writes())) {
                $read[$key] = $line->socket->stream();
            }
            if ($line->more) {
                $wait = 0;
            }
        }
        if ($read === [] && $write === []) {
            usleep(self::$mouth->busy() ? 5_000 : 50_000);
            self::$mouth->turn();
            self::owe();

            return;
        }
        $except = null;
        @stream_select($read, $write, $except, (int) $wait, (int) (fmod($wait, 1) * 1_000_000));
        self::$mouth->turn();
        foreach (self::$lines as $key => $line) {
            if ($line->socket === null) {
                continue;
            }
            try {
                if (isset($read[$key]) || isset($write[$key]) || $line->more || $line->state === 'opening') {
                    self::serve($line);
                }
                self::keep($line);
            } catch (Throwable $trouble) {
                self::lost($line, $trouble);
            }
        }
        self::$mouth->turn();
        self::owe();
    }

    /** Where the real answer is not there in time, something is said in its place; the work goes on and changes it. */
    private static function owe(): void
    {
        $now = microtime(true);
        foreach (self::$owed as $id => $one) {
            if ($one['at'] + self::OWED <= $now) {
                unset(self::$owed[$id]);
                // If the real one was quicker after all, Zrzur does not take this one.
                self::$mouth->say($id, $one['key'], $one['answer'], static fn () => null, $one['at']);
            }
        }
    }

    private static function serve(Line $line): void
    {
        if ($line->state === 'opening') {
            if (! $line->socket->advance()) {
                return;
            }
            $line->socket->send(self::hello($line->token));
            $line->state = 'signing';
            $line->heard = microtime(true);
        }
        $line->more = $line->socket->pull();
        for ($i = 0; $i < 50; $i++) {
            $message = $line->socket->next();
            if ($message === null) {
                return;
            }
            $line->heard = microtime(true);
            if ($line->state === 'open') {
                self::hear($line, $message);

                continue;
            }
            foreach (self::events($message) as $event) {
                if (self::ready($event)) {
                    $line->state = 'open';
                    $line->tried = true;
                    $line->tries = 0;
                    $line->ping = 0;
                    if ($line->own !== null) {
                        self::$notes['open'][] = $line->own;
                    }
                    self::$hurry = true;
                }
            }
        }
        $line->more = true;
    }

    /** Ping, and whether anybody is still there. */
    private static function keep(Line $line): void
    {
        $now = microtime(true);
        // Only when nothing is left to read: this process may have been busy itself.
        if (! $line->more && $line->state !== 'opening' && $now - $line->heard > ($line->state === 'signing' ? 20 : self::DEAD)) {
            throw new ApiProblem(0, 'NoAnswer');
        }
        if ($line->state !== 'open') {
            return;
        }
        if ($now >= $line->ping) {
            $line->socket->send('{"type":"Ping","data":0}');
            $line->ping = $now + self::PING;
        }
        if ($line->own !== null && $now >= $line->compare) {
            // After an update, or when the administrator changed what is allowed, the commands read differently.
            $line->compare = $now + 600;
            self::beside($line, static fn () => Bot::ready() && Bot::text('commands') !== Commands::mark() ? Commands::register() : null, INF);
        }
    }

    /** This connection is gone. It is tried again after a while, each time a little later; a refused token not at all until there is another. */
    private static function lost(Line $line, Throwable $trouble): void
    {
        $line->close();
        $line->tried = true;
        $line->tries++;
        $line->retry = microtime(true) + min(300, 2 ** min(9, $line->tries)) * random_int(50, 150) / 100;
        $refused = $trouble instanceof ApiProblem && $trouble->status === 401;
        self::$hurry = true;
        self::$notes['gone'][] = $line->own === null ? self::ALIVE : self::ALIVE.":$line->own";
        if ($line->own === null) {
            if ($refused) {
                self::$notes['wait'] = hash('sha256', $line->token);
            }
        } elseif ($refused || $line->tries === 3) {
            self::$notes['open'] = array_values(array_diff(self::$notes['open'], [$line->own]));
            self::$notes['own'][$line->own] = ($refused ? 'token' : 'silent').' '.$line->hash;
        }
        if ($refused) {
            unset(self::$lines[$line->key]);
        }
        if ($line->tries === 1 || ! $trouble instanceof ApiProblem) {
            report($trouble);
        }
    }

    /** Where Zrzur says it listens. Asked again after ten minutes; while it does not answer, the old one is good enough. */
    private static function place(string $with): string
    {
        if (self::$address === null || self::$address[1] < microtime(true)) {
            try {
                $found = Api::bot()->node()['ws'] ?? null;
                self::$address = is_string($found) ? [$found, microtime(true) + 600] : throw new ApiProblem(0, 'NoAnswer');
            } catch (Throwable $trouble) {
                self::$address = self::$address === null ? throw $trouble : [self::$address[0], microtime(true) + 60];
            }
        }

        return $with === '' ? self::$address[0] : self::with(self::$address[0], $with);
    }

    private static function with(string $address, string $with): string
    {
        return $address.(str_contains($address, '?') ? '&' : '?').$with;
    }

    private static function hello(#[\SensitiveParameter] string $token): string
    {
        return (string) json_encode(['type' => 'Authenticate', 'token' => $token]);
    }

    /** @param array<string, mixed> $event the answer to signing in; not every no is about the token */
    private static function ready(array $event): bool
    {
        if (($event['type'] ?? null) === 'Error') {
            $why = $event['data']['type'] ?? $event['error'] ?? 'InvalidSession';
            throw new ApiProblem($why === 'InvalidSession' ? 401 : 0, is_string($why) ? $why : 'Unknown');
        }

        return ($event['type'] ?? null) === 'Ready';
    }

    /** What is installed and switched on, and when its manifest was last written. */
    private static function code(): string
    {
        clearstatcache();
        $all = [];
        foreach (app()->build(ExtensionRepository::class)->enabled() as $id => $extension) {
            $all[$id] = $id.':'.($extension->version ?? '').':'.(int) @filemtime(base_path("extensions/$id/extension.json"));
        }
        ksort($all);

        return implode(',', $all);
    }

    private static function release(): void
    {
        if (self::$held !== null) {
            flock(self::$held, LOCK_UN);
            fclose(self::$held);
            self::$held = null;
        }
    }

    /** Lets the lock go and starts the next listener. False where PHP may not start programs: then the scheduler does it within a minute. */
    private static function follow(): bool
    {
        if (! function_exists('exec')) {
            return false;
        }
        self::release();
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('artisan')).' zrzurbot:listen >/dev/null 2>&1 &');

        return true;
    }

    private static function hear(Line $line, string $message): void
    {
        // Most of what Zrzur sends is about something else. That is thrown away before it is taken apart.
        if (! str_contains($message, '"InteractionCreate"') && ($line->small || ! str_contains($message, '"Message"'))) {
            return;
        }
        foreach (self::events($message) as $event) {
            if (($event['type'] ?? null) === 'Message' && ! $line->small) {
                self::beside($line, static fn () => self::wrote($event), INF);
            }
            $asked = $event['interaction'] ?? null;
            if (($event['type'] ?? null) === 'InteractionCreate' && is_array($asked) && ($asked['application_id'] ?? null) === $line->bot && Bot::isId($asked['_id'] ?? null)) {
                self::asked($line, $asked);
            }
        }
    }

    /**
     * Somebody pressed or wrote a command. "Working on it" leaves from here at once; everything after it is done beside the listener.
     *
     * @param  array<string, mixed>  $asked
     */
    private static function asked(Line $line, array $asked): void
    {
        $id = (string) $asked['_id'];
        $key = (string) ($asked['token'] ?? '');
        $now = microtime(true);
        if (isset(self::$heard[$id])) {
            return;
        }
        if (count(self::$heard) > 5000) {
            self::$heard = array_filter(self::$heard, static fn (float $at): bool => $at > $now - 900);
        }
        self::$heard[$id] = $now;
        $typing = ($asked['type'] ?? null) === 'Autocomplete';
        if ($line->small && (! $line->takes($now, $typing) || count(array_filter(self::$waiting, static fn (array $one): bool => $one['line'] === $line->key)) >= self::LINED_UP)) {
            // Too much at once for the bot of one server. Nobody who pressed stays without an answer: this one costs no work.
            if (! $typing && $line->refuses($now)) {
                $language = $line->says !== '' ? $line->says : Bot::language(is_string($asked['locale'] ?? null) ? $asked['locale'] : null);
                self::$mouth->say($id, $key, ['type' => 'Message', 'data' => ['content' => (string) trans('ext-'.Bot::ID.'::chat.slow', [], $language), 'ephemeral' => true]], static function (): void {}, $now);
            }

            return;
        }
        $first = Answer::first($asked);
        if ($first === null) {
            self::$owed[$id] = ['at' => $now, 'key' => $key, 'answer' => Answer::instead($asked)];
            self::beside($line, static fn () => self::whole($asked), ($asked['type'] ?? null) === 'Autocomplete' ? $now : INF, $id);

            return;
        }
        self::$mouth->say($id, $key, $first, static function (int $status, int $try) use ($line, $asked, $first): void {
            // 409: the listener that takes over was quicker, and does the work. After a second try it may have been our own first one;
            // fresh() then makes sure that only one of the two goes on.
            if (($status >= 200 && $status < 300) || ($status === 409 && $try > 1)) {
                self::beside($line, static fn () => self::rest($asked, $first), INF);
            } elseif ($status !== 409) {
                Log::notice('Zrzur Bot: a first answer did not arrive', ['status' => $status, 'tries' => $try]);
            }
        }, $now);
    }

    /**
     * Work that may wait for the database or a node is done beside the listener, so that the next person does not stand in line behind it.
     *
     * @param  float  $born  when it was asked; INF for what may wait
     */
    private static function beside(Line $line, Closure $work, float $born, string $ask = ''): void
    {
        self::$waiting[] = ['line' => $line->key, 'own' => $line->own, 'small' => $line->small, 'work' => $work, 'born' => $born, 'urgent' => $ask !== '', 'ask' => $ask];
        self::reap();
    }

    /** @param array{line: string, own: int|null, small: bool, work: Closure, born: float, urgent: bool, ask: string} $one */
    private static function start(array $one): void
    {
        $work = static function () use ($one): void {
            app()->forgetScopedInstances();
            rescue(static function () use ($one): void {
                if ($one['own'] === null) {
                    ($one['work'])();

                    return;
                }
                // Read again: it may have been removed or changed since this listener looked.
                $own = Own::query()->with('server')->find($one['own']);
                if ($own !== null) {
                    Own::as($own, $one['work']);
                }
            });
        };
        $child = self::forks() ? pcntl_fork() : -1;
        if ($child === -1) {
            $work();
            unset(self::$owed[$one['ask']]);

            return;
        }
        if ($child > 0) {
            self::$working[$child] = ['line' => $one['line'], 'small' => $one['small'], 'urgent' => $one['urgent'], 'ask' => $one['ask']];

            return;
        }
        try {
            self::child();
            // What still owes its first answer hurries. All other work steps back behind the process that gives first answers.
            $one['urgent'] || rescue(static fn () => proc_nice(5), null, false);
            $work();
        } finally {
            // Not an ordinary end: that would say goodbye on the connections the parent is still listening on.
            posix_kill(getmypid(), 9);
        }
    }

    private static function forks(): bool
    {
        return function_exists('pcntl_fork') && function_exists('posix_kill');
    }

    /** The first thing in a process beside the listener. */
    private static function child(): void
    {
        if (self::$held !== null) {
            fclose(self::$held);
            self::$held = null;
        }
        self::apart();
    }

    /** Two processes must not speak over one connection: whoever needs the database or the cache opens its own again. */
    private static function apart(): void
    {
        foreach (array_keys(DB::getConnections()) as $name) {
            DB::purge($name);
        }
        foreach (array_keys((array) app('redis')->connections()) as $name) {
            app('redis')->purge($name);
        }
        Cache::forgetDriver();
    }

    private static function reap(): void
    {
        foreach (self::$working as $child => $one) {
            if (pcntl_waitpid($child, $status, WNOHANG) !== 0) {
                unset(self::$working[$child], self::$owed[$one['ask']]);
            }
        }
        foreach (self::$waiting as $at => $one) {
            if ($one['born'] < microtime(true) - self::STALE) {
                unset(self::$waiting[$at]);

                continue;
            }
            $calm = array_filter(self::$working, static fn (array $other): bool => $other['urgent'] === $one['urgent']);
            $panel = count(array_filter($calm, static fn (array $other): bool => ! $other['small']));
            $mine = count(array_filter($calm, static fn (array $other): bool => $other['line'] === $one['line']));
            if (match (true) {
                $one['urgent'] => count($calm) < self::BESIDE_URGENT && $mine < ($one['small'] ? self::BESIDE_ONE : self::BESIDE_URGENT),
                ! $one['small'] => $panel < self::BESIDE,
                default => count($calm) - $panel < self::BESIDE_OWN && $mine < self::BESIDE_ONE,
            }) {
                unset(self::$waiting[$at]);
                self::start($one);
            }
        }
        self::$waiting = array_values(self::$waiting);
    }

    /**
     * Somebody wrote to the bot privately: whatever they wrote, the menu answers. What they wrote is not read.
     *
     * @param  array<string, mixed>  $message
     */
    public static function wrote(array $message): void
    {
        $channel = $message['channel'] ?? null;
        $author = $message['author'] ?? null;
        if (! Bot::isId($channel) || ! Bot::isId($author) || $author === Bot::text('bot_id') || isset($message['system']) || isset($message['webhook']) || isset($message['user']['bot'])) {
            return;
        }
        // Once a day for each channel: is it the private chat with this author?
        $private = Cache::remember("zrzurbot:dm:$channel", 86400, static fn (): bool => (Api::bot()->channel($channel)['channel_type'] ?? null) === 'DirectMessage');
        if (! $private || ! Cache::add("zrzurbot:menu:$channel", true, 5)) {
            return;
        }
        $user = People::linked($author)?->user;
        $said = $user === null
            ? Cards::message(Bot::say('start_hello', Bot::ownLanguage(), ['panel' => Text::name((string) config('app.name'))]))
            : Menu::for($user)->home();
        Api::bot()->send($channel, array_filter($said, static fn (mixed $part): bool => $part !== '' && $part !== []));
    }

    /** Whether nobody has answered this one yet: two listeners may hear it while they hand over. */
    private static function fresh(mixed $id): bool
    {
        return Bot::isId($id) && Seen::first($id);
    }

    /**
     * @param  array<string, mixed>  $asked
     * @param  array<string, mixed>  $first  what was answered already
     */
    private static function rest(array $asked, array $first): void
    {
        if (self::fresh($asked['_id'] ?? null)) {
            Answer::note(false);
            Answer::rest($asked, $first);
        }
    }

    /** @param array<string, mixed> $asked where the first answer has to be the real one */
    private static function whole(array $asked): void
    {
        $id = $asked['_id'] ?? null;
        if (! self::fresh($id)) {
            return;
        }
        Answer::note(false);
        [$answer, $after] = Answer::to($asked);
        try {
            Api::bot()->callback($id, (string) ($asked['token'] ?? ''), $answer);
        } catch (ApiProblem $problem) {
            if ($problem->status !== 409) {
                throw $problem;
            }
            // It took too long, and the listener said something in its place.
            if ($after === null) {
                Answer::late($asked, $answer);
            }
        }
        $after === null || $after();
    }

    /** @return list<array<string, mixed>> */
    private static function events(?string $message): array
    {
        $event = $message === null ? null : json_decode($message, true, 64);
        if (! is_array($event)) {
            return [];
        }

        return ($event['type'] ?? null) === 'Bulk' ? array_values(array_filter((array) ($event['v'] ?? []), is_array(...))) : [$event];
    }
}
