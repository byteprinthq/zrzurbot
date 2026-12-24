<?php

declare(strict_types=1);

namespace ZrzurBot;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/**
 * The bot's own connection to Zrzur. With it commands and buttons work with the token alone: no address to enter, no secret,
 * also for a panel Zrzur cannot reach from outside.
 */
final class Gateway
{
    private const string ALIVE = 'zrzurbot:listening';

    private const int RUN = 3300;

    private const int PING = 20;

    /** Zrzur answers every ping. After so many seconds without a word the connection is dead, whatever the network says. */
    private const int DEAD = 70;

    /** How long an ending listener stays while its successor signs in. */
    private const int HANDOVER = 45;

    /** Presses worked on at the same time; more than that wait their turn. */
    private const int BESIDE = 8;

    /** Which process signed in last. */
    private const string WHO = 'zrzurbot:listener';

    /** @var array<int, true> */
    private static array $working = [];

    /** @var list<Closure> work that waits for a free place beside the listener */
    private static array $waiting = [];

    /** Held by the listener, so that a press is answered without reading anything first. */
    private static ?Api $api = null;

    private static string $bot = '';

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

    /** After a refused token, not every minute again. */
    public static function waiting(): bool
    {
        return Cache::get('zrzurbot:listen-wait') === hash('sha256', Bot::text('token'));
    }

    /** @return resource|null the lock, held, or null when another process has it */
    private static function lock()
    {
        // A command once run as another user owns the file: it can still be locked when only read.
        $path = storage_path('framework/zrzurbot-listen.lock');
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

    /** Signed in to Zrzur now. */
    public static function listening(): bool
    {
        return (int) Cache::get(self::ALIVE, 0) > time() - 60;
    }

    /** @return list<array{id: string, name: string}> the servers the bot has been added to */
    public static function servers(): array
    {
        [$socket, $ready] = self::connect();
        $socket->close();
        $found = [];
        foreach ((array) ($ready['servers'] ?? []) as $one) {
            if (is_array($one) && Bot::isId($one['_id'] ?? null)) {
                $found[] = ['id' => $one['_id'], 'name' => Text::label((string) ($one['name'] ?? ''), 80)];
            }
        }

        return $found;
    }

    /**
     * Listens for up to 55 minutes, or until what it works with changed. Then it starts its successor and stays until that one is signed in,
     * so that nobody presses into a gap. For those seconds two hear the same; whichever notes a press first answers it (see answer()).
     */
    public static function run(): void
    {
        if (! Bot::ready() || (self::$held = self::lock()) === null) {
            return;
        }
        Bot::$fresh = true;
        // Extensions installed, updated or removed since this process started are unknown to it: their buttons, their kinds, its own new code.
        $code = null;
        $token = Bot::text('token');
        $socket = null;
        $successor = null;
        try {
            self::$api = Api::bot();
            self::$bot = Bot::text('bot_id');
            [$socket] = self::connect();
            self::signedIn();
            $code = self::code();
            $until = time() + self::RUN;
            $next = 0;
            $heard = time();
            while ($successor === null || (time() < $successor && (int) Cache::get(self::WHO, 0) === getmypid())) {
                self::reap();
                if ($successor === null && time() >= $next) {
                    app()->forgetScopedInstances();
                    // Taken apart or switched off: over, and nobody follows.
                    if (! Bot::ready() || ! app()->build(ExtensionRepository::class)->enabled()->has(Bot::ID)) {
                        break;
                    }
                    if (time() >= $until || self::code() !== $code || memory_get_usage(true) > 200_000_000 || Bot::text('token') !== $token) {
                        if (! self::follow()) {
                            break;
                        }
                        $successor = time() + self::HANDOVER;
                    } else {
                        self::signedIn();
                        $socket->send('{"type":"Ping","data":0}');
                        $next = time() + self::PING;
                    }
                }
                $message = $socket->read($successor === null && self::$waiting === [] ? 5 : 0.5);
                // Only when nothing is left to read: this process may have been busy itself.
                if ($message !== null) {
                    $heard = time();
                } elseif (time() - $heard > self::DEAD) {
                    throw new ApiProblem(0, 'NoAnswer');
                }
                self::hear($message);
            }
            // What is already on the way to this connection.
            for ($i = 0; $successor !== null && $i < 50 && ($message = $socket->read(0.2)) !== null; $i++) {
                self::hear($message);
            }
        } catch (Throwable $trouble) {
            // The next minute connects again.
            if ($trouble instanceof ApiProblem && $trouble->status === 401) {
                Cache::put('zrzurbot:listen-wait', hash('sha256', $token), 900);
            }
            report($trouble);
        } finally {
            // Nobody is left to wait for.
            while (self::$waiting !== []) {
                rescue(array_shift(self::$waiting));
            }
            $socket?->close();
            if ((int) Cache::get(self::WHO, 0) === getmypid()) {
                Cache::forget(self::ALIVE);
            }
            self::release();
        }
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

    private static function signedIn(): void
    {
        Cache::put(self::WHO, getmypid(), 90);
        Cache::put(self::ALIVE, time(), 90);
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

    private static function hear(?string $message): void
    {
        foreach (self::events($message) as $event) {
            if (($event['type'] ?? null) === 'Message') {
                self::beside(static fn () => rescue(static fn () => self::wrote($event)));
            }
            if (($event['type'] ?? null) === 'InteractionCreate' && is_array($event['interaction'] ?? null)) {
                app()->forgetScopedInstances();
                rescue(static fn () => self::answer($event['interaction']));
            }
        }
    }

    /**
     * The first answer goes at once; everything after it, which may wait for the database or a node, is done beside the listener, so that the
     * next person does not stand in line behind it.
     */
    private static function beside(Closure $work): void
    {
        self::$waiting[] = $work;
        self::reap();
    }

    private static function start(Closure $work): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            app()->forgetScopedInstances();
            $work();

            return;
        }
        // Parent and child must not speak over one connection: both open their own again.
        foreach (array_keys(DB::getConnections()) as $name) {
            DB::purge($name);
        }
        foreach (array_keys((array) app('redis')->connections()) as $name) {
            app('redis')->purge($name);
        }
        Cache::forgetDriver();
        $child = pcntl_fork();
        if ($child === -1) {
            $work();

            return;
        }
        if ($child > 0) {
            self::$working[$child] = true;

            return;
        }
        try {
            if (self::$held !== null) {
                fclose(self::$held);
            }
            app()->forgetScopedInstances();
            $work();
        } finally {
            // Not an ordinary end: that would say goodbye on the connection the parent is still listening on.
            posix_kill(getmypid(), 9);
        }
    }

    private static function reap(): void
    {
        foreach (array_keys(self::$working) as $child) {
            if (pcntl_waitpid($child, $status, WNOHANG) !== 0) {
                unset(self::$working[$child]);
            }
        }
        while (self::$waiting !== [] && count(self::$working) < self::BESIDE) {
            self::start(array_shift(self::$waiting));
        }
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

    /** @param array<string, mixed> $asked */
    private static function answer(array $asked): void
    {
        $id = $asked['_id'] ?? null;
        if (! Bot::isId($id) || ($asked['application_id'] ?? null) !== self::$bot || ! Cache::add('zrzurbot:seen:'.$id, true, 900)) {
            return;
        }
        $key = (string) ($asked['token'] ?? '');
        if (($first = Answer::first($asked)) !== null) {
            self::$api->callback($id, $key, $first);
            self::beside(static function () use ($asked, $first): void {
                Answer::note(false);
                Answer::rest($asked, $first);
            });

            return;
        }
        Answer::note(false);
        [$answer, $after] = Answer::to($asked);
        self::$api->callback($id, $key, $answer);
        if ($after !== null) {
            self::beside($after);
        }
    }

    /** @return array{Socket, array<string, mixed>} a signed-in connection and what Zrzur says first */
    private static function connect(): array
    {
        $address = Api::bot()->node()['ws'] ?? null;
        if (! is_string($address)) {
            throw new ApiProblem(0, 'NoAnswer');
        }
        $socket = Socket::open($address.(str_contains($address, '?') ? '&' : '?').'format=json&version=1', Bot::privateNetwork());
        $socket->send((string) json_encode(['type' => 'Authenticate', 'token' => Bot::text('token')]));
        $until = microtime(true) + 10;
        while (microtime(true) < $until) {
            foreach (self::events($socket->read($until - microtime(true))) as $event) {
                if (($event['type'] ?? null) === 'Ready') {
                    return [$socket, $event];
                }
                if (($event['type'] ?? null) === 'Error') {
                    throw new ApiProblem(401, 'InvalidSession');
                }
            }
        }
        throw new ApiProblem(0, 'NoAnswer');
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
