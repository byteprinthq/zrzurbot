<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Throwable;

/** Once a minute: brings the cards in the channels up to date and says when something went wrong. */
final class Watch extends Command
{
    /** Numbers on a card change all the time. Without a new state it is written again after this many seconds at the earliest. */
    public const int CALM = 300;

    /** Checks in a row before a server counts as down; the node itself gets one more. */
    public const int CHECKS_OFF = 2;

    public const int CHECKS_SILENT = 3;

    public const int DISK_FULL = 90;

    public const int DISK_FINE = 80;

    protected $signature = 'zrzurbot:watch {post? : Only this one, and without waiting} {--apart : Not when the scheduler or the listener looked a moment ago}';

    protected $description = 'Update the server cards in Zrzur and send the messages about servers.';

    /** @var array<string, true> channels Zrzur wants no more messages in for now */
    private array $closed = [];

    public function handle(): int
    {
        // At the full minute the scheduler looks, and a listener that begins with it does its first round seconds later: a server is only
        // said to be offline after two looks that lie apart.
        if ($this->option('apart') && ! Cache::add('zrzurbot:looked', true, 30)) {
            return self::SUCCESS;
        }

        return Bot::together($this->go(...));
    }

    private function go(): int
    {
        if (! Bot::speaks()) {
            return self::SUCCESS;
        }
        $this->closed = [];
        $only = $this->argument('post');
        // After an update of the extension the commands may read differently. Only a try that failed waits an hour.
        if ($only === null && Bot::ready() && Bot::text('commands') !== Commands::mark() && Cache::add('zrzurbot:commands-wait', true, 3600)) {
            try {
                Commands::register();
                Cache::forget('zrzurbot:commands-wait');
            } catch (ApiProblem) {
                // The page of the administrator shows that they are missing.
            }
        }
        if ($only === null && Shopping::changed()) {
            Shopping::follow();
        }
        $posts = Post::query()->with(['server.node', 'server.allocation', 'server.egg', 'server.transfer'])->when($only !== null, fn ($query) => $query->whereKey((int) $only))->orderBy('id')->get();
        foreach ($posts->groupBy(static fn (Post $post): int => $post->own_id ?? 0) as $id => $mine) {
            $own = $id === 0 ? null : Own::query()->with('server')->find($id);
            if ($id === 0 ? Bot::ready() : $own?->chat_id !== null && $own->runs()) {
                Own::as($own, fn () => $this->through($mine, $only !== null));
            }
        }
        if ($only === null) {
            Own::as(null, static fn () => rescue(Buyers::round(...)));
            foreach ([null, ...Own::more()->orderBy('id')->get()] as $own) {
                Own::as($own, static fn () => Bot::ready() && $own?->runs() !== false && rescue(Note::catchUp(...)));
            }
        }

        return self::SUCCESS;
    }

    /** @param \Illuminate\Support\Collection<int, Post> $posts everything one bot writes */
    private function through(\Illuminate\Support\Collection $posts, bool $only): void
    {
        $silent = [];
        $news = [];
        foreach ($posts->groupBy('server_id') as $group) {
            $server = $group->first()?->server;
            if ($server === null) {
                continue;
            }
            $now = Reading::of($server, true, $silent);
            foreach ($group as $post) {
                try {
                    if (! $only && $post->problem !== null && $post->retry_at?->isFuture()) {
                        continue;
                    }
                    foreach ($this->news($post, $server, $now) as $one) {
                        $news[$post->channel_id][] = ['post' => $post] + $one;
                    }
                    // A deleted card stays deleted until somebody asks for it. The messages go on.
                    if ($post->card && ($only || $post->problem !== 'gone')) {
                        $this->card($post, $server, $now);
                    }
                } catch (Throwable $problem) {
                    report($problem);
                }
            }
        }
        foreach ($news as $channel => $lines) {
            $this->tell((string) $channel, $lines);
        }
    }

    private function card(Post $post, Server $server, Reading $now): void
    {
        $cards = new Cards(Bot::ownLanguage());
        $message = $cards->shared($server, $now, $post->address);
        $shown = hash('sha256', (string) json_encode($message));
        if (! self::due($post, $now->state, $shown, time()) || isset($this->closed[$post->channel_id])) {
            return;
        }
        try {
            if ($post->message_id === null) {
                $post->message_id = Api::bot()->send($post->channel_id, $message + ['flags' => 1]);
            } else {
                Api::bot()->edit($post->channel_id, $post->message_id, $message);
            }
            $post->fill(['state' => $now->state, 'shown' => $shown, 'shown_at' => now(), 'problem' => null, 'retry_at' => null])->save();
        } catch (ApiProblem $problem) {
            $this->failed($post, $problem);
        }
    }

    /** A new state goes out at once, new numbers after a while, the same thing never. */
    public static function due(Post $post, string $state, string $shown, int $now): bool
    {
        return match (true) {
            $post->message_id === null => true,
            $post->shown === $shown => false,
            $post->state !== $state => true,
            default => $post->shown_at === null || $now - $post->shown_at->getTimestamp() >= ($post->every ? $post->every * 60 : self::CALM),
        };
    }

    /**
     * What there is to say about this server in this channel. Remembers what was said, so nothing is said twice. "before" is what to
     * remember instead when it could not be said: then the next look finds it again, if it is still true.
     *
     * @return list<array{line: string, before: array<string, mixed>}>
     */
    private function news(Post $post, Server $server, Reading $now): array
    {
        $lines = [];
        $name = Text::name($server->name);
        if (in_array('down', $post->alerts, true)) {
            $before = $post->only(['off_count', 'off_since', 'told_down']);
            $word = self::upOrDown($post, $now->state, fn (): bool => self::wantedOff($server, ($post->off_since ?? now())->copy()->subMinutes(10)));
            if ($word !== null) {
                $lines[] = ['line' => $this->say($word, ['name' => $name]), 'before' => $before];
            }
        }
        if (in_array('disk', $post->alerts, true) && $now->state !== 'busy' && $now->state !== 'silent') {
            $full = $now->full($server);
            if (self::diskFull($post, $full)) {
                $lines[] = ['line' => $this->say('news_disk', ['name' => $name, 'percent' => (int) $full]), 'before' => ['told_disk' => false]];
            }
        }
        if (in_array('backup', $post->alerts, true)) {
            $since = $post->backups_after ?? now();
            $post->backups_after ??= $since;
            $failed = Backup::query()->where('server_id', $server->id)->where('is_successful', false)->where('completed_at', '>', $since)->orderBy('completed_at')->limit(5)->get();
            foreach ($failed as $backup) {
                $lines[] = ['line' => $this->say('news_backup', ['name' => $name, 'backup' => Text::name($backup->name)]), 'before' => ['backups_after' => $post->backups_after]];
                $post->backups_after = $backup->completed_at;
            }
        }
        if ($post->isDirty()) {
            $post->save();
        }

        return $lines;
    }

    /**
     * Counts, and gives the word to say or null.
     *
     * @param  callable(): bool  $wanted  whether somebody stopped it on purpose
     */
    public static function upOrDown(Post $post, string $state, callable $wanted): ?string
    {
        if ($state === 'running') {
            $told = $post->told_down;
            $post->fill(['off_count' => 0, 'off_since' => null, 'told_down' => false]);

            return $told ? 'news_up' : null;
        }
        // On its way, or not to be reached because somebody is working on it: neither up nor down.
        if ($state !== 'offline' && $state !== 'silent') {
            return null;
        }
        if ($post->told_down) {
            return null;
        }
        // Below zero: it was already off when this began, or somebody stopped it. Only a start counts from here.
        if ($post->off_count < 0) {
            return null;
        }
        $post->off_since ??= now();
        $post->off_count = min(1000, $post->off_count + 1);
        if ($post->off_count < ($state === 'offline' ? self::CHECKS_OFF : self::CHECKS_SILENT)) {
            return null;
        }
        if ($state === 'offline' && $wanted()) {
            $post->off_count = -1;

            return null;
        }
        $post->told_down = true;

        return $state === 'offline' ? 'news_down' : 'news_silent';
    }

    /** Says it once, and again only after there was room in between. */
    public static function diskFull(Post $post, ?int $full): bool
    {
        if ($full === null || $full < self::DISK_FINE) {
            $post->told_disk = false;

            return false;
        }
        if ($full < self::DISK_FULL || $post->told_disk) {
            return false;
        }

        return $post->told_disk = true;
    }

    /** The last thing somebody did shortly before the server went off was to stop it. */
    public static function wantedOff(Server $server, \DateTimeInterface $since): bool
    {
        $entries = $server->activity()->where('timestamp', '>=', $since)
            ->where(fn ($any) => $any->where('event', 'like', 'server:power.%')->orWhere('event', 'server:console.command'))
            ->orderByDesc('timestamp')->orderByDesc('activity_logs.id')->limit(50)->get();
        foreach ($entries as $entry) {
            if ($entry->event === 'server:power.stop' || $entry->event === 'server:power.kill') {
                return true;
            }
            if (str_starts_with($entry->event, 'server:power.')) {
                return false;
            }
            $command = strtolower(trim((string) ($entry->properties['command'] ?? ''), " /\t"));
            $stop = strtolower(trim((string) $server->egg->inherit_config_stop, " /\t"));
            if ($command !== '' && in_array($command, ['stop', 'end', 'quit', 'exit', $stop], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{post: Post, line: string, before: array<string, mixed>}> $lines */
    private function tell(string $channel, array $lines): void
    {
        foreach (array_chunk($lines, 10) as $n => $part) {
            if (isset($this->closed[$channel])) {
                $this->unsaid(array_slice($lines, 10 * $n));

                return;
            }
            $message = ['content' => implode("\n", array_column($part, 'line'))];
            // The same mark for the same words after a try without an answer: it may have arrived, and Zrzur then takes no second one.
            $mark = 'zrzurbot:once:'.hash('sha256', $channel.$message['content']);
            $once = Cache::get($mark) ?? Str::random(40);
            try {
                try {
                    Api::bot()->send($channel, $message, $once);
                } catch (ApiProblem $problem) {
                    if ($problem->status !== 0 && $problem->status < 500) {
                        throw $problem;
                    }
                    sleep(2);
                    Api::bot()->send($channel, $message, $once);
                }
            } catch (ApiProblem $problem) {
                // Otherwise the first try had arrived after all.
                if ($problem->type !== 'DuplicateNonce') {
                    Cache::put($mark, $once, 600);
                    $this->unsaid(array_slice($lines, 10 * $n));
                    foreach (collect($part)->pluck('post')->unique('id') as $post) {
                        $this->failed($post, $problem, false);
                    }

                    return;
                }
            }
            Cache::forget($mark);
            foreach ($part as ['post' => $post]) {
                if ($post->problem !== null && (! $post->card || $post->problem !== 'gone')) {
                    Cache::forget("zrzurbot:tries:$post->id");
                    $post->update(['problem' => null, 'retry_at' => null]);
                }
            }
        }
    }

    /** @param list<array{post: Post, line: string, before: array<string, mixed>}> $lines */
    private function unsaid(array $lines): void
    {
        // Backwards, so that the earliest of several counts.
        foreach (array_reverse($lines) as ['post' => $post, 'before' => $before]) {
            $post->fill($before)->save();
        }
    }

    private function failed(Post $post, ApiProblem $problem, bool $card = true): void
    {
        if ($problem->status === 429) {
            $this->closed[$post->channel_id] = true;

            return;
        }
        // Somebody deleted the message or the channel: writing a card again and again would only annoy. The panel offers to do it.
        $gone = $problem->status === 404;
        $tries = (int) Cache::get("zrzurbot:tries:$post->id", 0) + 1;
        Cache::put("zrzurbot:tries:$post->id", $tries, 86400);
        $post->fill(['problem' => $gone ? 'gone' : $problem->reason(), 'retry_at' => $gone && $card ? null : now()->addMinutes(min($problem->status === 0 || $problem->status >= 500 ? 5 : 60, 2 ** min(6, $tries)))])->save();
        Log::notice('Zrzur Bot: a card or message could not be written', ['post' => $post->id, 'why' => $problem->reason()]);
    }

    /** @param array<string, string|int> $names */
    private function say(string $word, array $names): string
    {
        return Bot::say($word, Bot::ownLanguage(), $names);
    }
}
