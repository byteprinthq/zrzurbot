<?php

// What happens on a real test panel, all the way to the message that arrives in a pretended Zrzur. Nothing here sends: the panel's own
// scheduler, queue and listener do. Run by e2e.sh, in phases: "real" (servers, nodes, schedules, other extensions, buttons), then
// "installed", "signin" and "removed" around installing and removing Sign-in.

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Task;
use Pterodactyl\Models\User;
use ZrzurBot\Bot;
use ZrzurBot\Entry;
use ZrzurBot\Events;
use ZrzurBot\Gateway;
use ZrzurBot\Link;
use ZrzurBot\Prefs;
use ZrzurBot\Rule;

require '/app/vendor/autoload.php';
require __DIR__.'/zrzur.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
foreach ([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class] as $class) {
    $app->bind($class, fn () => new class { public function handle($r, $next) { return $next($r); } });
}

const API = 'http://127.0.0.1:9177';
const ADMIN_Z = '01ZB0T0000000000000000ADMN';
const ROOM = '01R00M0000000000000000000A';
$phase = $argv[1] ?? 'real';
// "rest" is "real" without the waiting for a real server and a node to change.
$quick = $phase === 'rest';
$phase = $quick ? 'real' : $phase;
$app->instance('request', Request::create((string) config('app.url')));
$good = $bad = 0;
$is = function (string $name, bool $fine, mixed $got = null) use (&$good, &$bad): void {
    $fine ? $good++ : $bad++;
    echo ($fine ? '  ok    ' : '  WRONG ').$name.($fine ? '' : '  '.mb_substr((string) json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 500))."\n";
};
$until = function (callable $fine, int $seconds): bool {
    $end = microtime(true) + $seconds;
    do {
        if ($fine()) {
            return true;
        }
        usleep(500_000);
    } while (microtime(true) < $end);

    return false;
};
$zrzur = fn (string $name): mixed => store(fn (array &$all): mixed => $all[$name] ?? null);
$messages = fn (): array => array_values((array) $zrzur('messages'));
// The message about one event: the line was marked as sent, and a message with these words arrived since the mark.
$mark = function () use ($messages): int {
    Entry::query()->delete();

    return count($messages());
};
$arrives = function (string $event, string $words, int $from, int $seconds = 200) use ($is, $until, $messages): ?array {
    $began = microtime(true);
    $found = null;
    $until(function () use ($event, $words, $from, $messages, &$found): bool {
        foreach (array_slice($messages(), $from) as $one) {
            if (str_contains((string) ($one['content'] ?? ''), $words)) {
                $found = $one;
            }
        }

        return $found !== null && Entry::query()->where('event', $event)->where('state', 'sent')->exists();
    }, $seconds);
    $is(sprintf('%s after %d s: %s', $event, (int) (microtime(true) - $began), str_replace("\n", ' / ', (string) ($found['content'] ?? ''))), $found !== null,
        [Entry::query()->get(['event', 'state', 'reason'])->toArray(), array_slice($messages(), $from)]);

    return $found;
};

$admin = User::query()->where('username', 'admin')->firstOrFail();
$friend = User::query()->where('username', 'friend')->firstOrFail();
$survival = Server::query()->with(['node', 'egg'])->where('name', 'Survival')->firstOrFail();
$ask = function (User $user, string $method, string $path, array $body = []) use ($app, $kernel): array {
    $request = Request::create($path, $method, [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($user->fresh());
    $answer = $kernel->handle($request);

    return [$answer->getStatusCode(), json_decode((string) $answer->getContent(), true), (string) $answer->getContent()];
};

if ($phase === 'real') {
    $token = 'pretended_'.bin2hex(random_bytes(24));
    store(function (array &$all) use ($token): void {
        $all = ['token' => $token, 'me' => ['_id' => '01ZB0T000000000000000000AA', 'username' => 'Gatekeeper'], 'messages' => [], 'interactions' => [], 'log' => [],
            'server' => ['_id' => '01SERVER0000000000000000AA', 'name' => 'Pixel Friends', 'channels' => [['channel_type' => 'TextChannel', '_id' => ROOM, 'name' => 'panel']], 'roles' => []]];
    });
    file_put_contents(__DIR__.'/private', Bot::privateNetwork() ? '1' : '0');
    ZrzurBot\AdminController::clear();
    Bot::settings()->set('private_network', true);
    foreach (['api' => API, 'bot_id' => '01ZB0T000000000000000000AA', 'bot_name' => 'Gatekeeper', 'server_id' => '01SERVER0000000000000000AA', 'server_name' => 'Pixel Friends', 'app' => 'https://app.zrzur.com'] as $key => $value) {
        Bot::settings()->set($key, $value);
    }
    Bot::settings()->setSecret('token', $token);
    Rule::query()->delete();
    $made = $ask($admin, 'POST', '/api/admin/extensions/zrzurbot/rules', ['name' => 'Everything', 'enabled' => true, 'events' => Events::all(), 'channel' => ROOM, 'webhook' => '', 'use_webhook' => false,
        'mention' => '', 'quiet_from' => null, 'quiet_to' => null, 'timezone' => 'UTC', 'bundle' => false, 'text' => null, 'scope' => ['servers' => [], 'eggs' => [], 'nodes' => []]]);
    $is('one rule for every event', $made[0] < 300, $made[2]);

    $power = fn (string $signal) => Daemon::server($survival)->power($signal);
    $panel = fn (string $signal): array => $ask($admin, 'POST', "/api/client/servers/$survival->uuid/power", ['signal' => $signal]);
    $seen = fn (): string => (string) DB::table('zrzurbot_seen')->where('name', "s$survival->id")->value('state');
    $state = fn (): string => (string) (rescue(fn () => Daemon::server($survival)->details()['state'], 'unknown', false));
    $limits = ['disk' => $survival->disk, 'memory' => $survival->memory];
    register_shutdown_function(fn () => Server::query()->whereKey($survival->id)->toBase()->update($limits));

    if (! $quick) {
    echo "- a real server\n";
    DB::table('zrzurbot_seen')->where('name', "s$survival->id")->delete();
    $power('kill');
    $is('it is watched while off', $until(fn () => $seen() === 'off', 150), [$seen(), $state()]);
    $from = $mark();
    $got = $panel('start');
    $is('started from the panel', $got[0] < 300, $got[2]);
    $arrives('started', 'Survival', $from);
    $from = $mark();
    $panel('stop');
    $arrives('stopped', 'Survival', $from);
    $from = $mark();
    $panel('start');
    $arrives('started', 'Survival', $from);
    $from = $mark();
    // Around the panel, so nothing says anybody wanted it: as when the program dies.
    $power('kill');
    $arrives('crashed', 'Survival', $from, 260);
    $panel('start');
    $is('running again', $until(fn () => $seen() === 'on', 200), [$seen(), $state()]);

    echo "- limits\n";
    Daemon::server($survival)->files()->putContent('zbot-e2e.bin', str_repeat('x', 3 * 1048576));
    register_shutdown_function(fn () => rescue(fn () => Daemon::server($survival)->files()->deleteFiles('/', ['zbot-e2e.bin']), null, false));
    $from = $mark();
    Server::query()->whereKey($survival->id)->toBase()->update(['disk' => 2]);
    $arrives('disk_full', 'Survival', $from, 260);
    $from = $mark();
    Server::query()->whereKey($survival->id)->toBase()->update(['memory' => 1]);
    $arrives('memory_full', 'Survival', $from);
    Server::query()->whereKey($survival->id)->toBase()->update($limits);
    }

    echo "- a node of its own, with a pretended Wings\n";
    $node = $survival->node->replicate(['uuid']);
    $node->forceFill(['uuid' => (string) Str::uuid(), 'name' => 'zbot-e2e node', 'fqdn' => '127.0.0.1', 'scheme' => 'http', 'daemonListen' => 9180, 'daemon_token_id' => Str::random(16)]);
    if (array_key_exists('daemon_connect', $node->getAttributes())) {
        $node->forceFill(['daemon_connect' => 9180]);
    }
    $node->save();
    file_put_contents(__DIR__.'/wings.php', '<?php header("Content-Type: application/json"); if ($_SERVER["REQUEST_METHOD"] !== "GET") { http_response_code(204); exit; } echo json_encode(["version" => "1.0.0", "architecture" => "amd64", "cpu_count" => 2, "kernel_version" => "6", "os" => "linux"]);');
    $wings = null;
    $start = function () use (&$wings): void {
        $wings = (int) shell_exec('php -S 127.0.0.1:9180 '.__DIR__.'/wings.php >/dev/null 2>&1 & echo $!');
    };
    $stop = function () use (&$wings): void {
        $wings && posix_kill($wings, 9);
        $wings = null;
    };
    $gone = null;
    register_shutdown_function(function () use ($stop, $node): void {
        $stop();
        Server::query()->where('node_id', $node->id)->toBase()->delete();
        Allocation::query()->where('node_id', $node->id)->delete();
        Node::query()->whereKey($node->id)->delete();
    });
    $start();
    if (! $quick) {
    $is('the node is seen up', $until(fn () => DB::table('zrzurbot_seen')->where('name', "n$node->id")->value('state') === 'on', 150));
    $from = $mark();
    $stop();
    $arrives('node_offline', 'zbot-e2e node', $from, 260);
    $from = $mark();
    $start();
    $arrives('node_online', 'zbot-e2e node', $from);
    }

    echo "- a server is deleted\n";
    $allocation = Allocation::query()->forceCreate(['node_id' => $node->id, 'ip' => '127.0.0.1', 'port' => 25999]);
    $gone = $survival->replicate(['uuid', 'uuidShort', 'external_id']);
    $uuid = (string) Str::uuid();
    $gone->forceFill(['uuid' => $uuid, 'uuidShort' => substr($uuid, 0, 8), 'name' => 'zbot-e2e throwaway', 'node_id' => $node->id, 'allocation_id' => $allocation->id, 'owner_id' => $friend->id])->save();
    $allocation->forceFill(['server_id' => $gone->id])->save();
    $from = $mark();
    app(Pterodactyl\Contracts\Servers\DeletesServers::class)->delete($gone);
    $arrives('deleted', 'zbot-e2e throwaway', $from);

    echo "- a schedule that fails\n";
    $panel('kill');
    $is('the server is off', $until(fn () => $state() === 'offline', 90), $state());
    $schedule = Schedule::query()->forceCreate(['server_id' => $survival->id, 'name' => 'zbot-e2e nightly', 'cron_day_of_week' => '*', 'cron_month' => '*', 'cron_day_of_month' => '*', 'cron_hour' => '3', 'cron_minute' => '0', 'is_active' => true, 'only_when_online' => false, 'next_run_at' => now()->addDay()]);
    Task::query()->forceCreate(['schedule_id' => $schedule->id, 'sequence_id' => 1, 'action' => 'command', 'payload' => 'say hello', 'time_offset' => 0, 'continue_on_failure' => false]);
    register_shutdown_function(fn () => Schedule::query()->whereKey($schedule->id)->delete());
    $from = $mark();
    app(Pterodactyl\Contracts\Schedules\ProcessesSchedules::class)->process($schedule->fresh());
    $arrives('schedule_failed', 'zbot-e2e nightly', $from, 300);

    echo "- other extensions\n";
    $from = $mark();
    // As Scanner\Finds writes it down when it stops a server.
    Pterodactyl\Facades\Activity::event('server:scanner.stop')->subject($survival)->property('file', '/plugins/zbot-e2e.jar')->log();
    $arrives('scanner_stopped', 'Survival', $from);
    $from = $mark();
    $place = Alerts\Place::query()->forceCreate(['server_id' => null, 'user_id' => $admin->id, 'user_name' => 'admin', 'name' => 'zbot-e2e webhook', 'kind' => 'web', 'language' => 'en', 'zone' => 'UTC', 'together' => 0, 'most' => 10, 'failures' => 10]);
    register_shutdown_function(fn () => Alerts\Place::query()->whereKey($place->id)->delete());
    (new ReflectionMethod(Alerts\Send::class, 'pause'))->invoke(null, $place, 'failing');
    $arrives('alerts_paused', 'zbot-e2e webhook', $from);

    echo "- Support: somebody asks, the team takes, answers and solves it with the buttons under the messages\n";
    Link::query()->updateOrCreate(['user_id' => $admin->id], ['zrzur_id' => ADMIN_Z, 'name' => 'admin-on-zrzur']);
    Prefs::query()->updateOrCreate(['user_id' => $admin->id], ['chosen_at' => now(), 'choices' => [], 'left_at' => null]);
    $subject = Support\Models\Subject::query()->create(['name' => 'zbot-e2e', 'server' => 'may', 'questions' => [], 'place' => 999, 'team' => [$admin->id]]);
    register_shutdown_function(function () use ($subject, $admin): void {
        Support\Models\Ticket::query()->where('subject_id', $subject->id)->delete();
        $subject->delete();
        Link::query()->where('user_id', $admin->id)->delete();
        Prefs::query()->whereKey($admin->id)->delete();
    });
    // What a message offers: the custom id of each button under it.
    $buttons = fn (?array $message): array => preg_match_all('/"custom_id":"(h:[^"]+)"/', (string) json_encode($message, JSON_UNESCAPED_SLASHES), $found) ? $found[1] : [];
    $from = count($messages());
    $ticket = Support\Desk::open($friend, $subject, $survival->user_id === $friend->id ? $survival : null, 'zbot-e2e: my world is gone', [], [], null);
    $note = null;
    $until(function () use ($messages, $from, &$note, $buttons): bool {
        foreach (array_slice($messages(), $from) as $one) {
            if (str_contains((string) json_encode($one, JSON_UNESCAPED_SLASHES), 'h:support:')) {
                $note = $one;
            }
        }

        return $note !== null;
    }, 200);
    $is('the new request arrives privately: '.str_replace("\n", ' / ', (string) ($note['content'] ?? '')), $note !== null, array_slice($messages(), $from));
    $offered = $buttons($note);
    echo '  buttons: '.implode('  ', $offered)."\n";

    $is('the listener is running by itself', $until(fn () => Gateway::listening(), 150));
    file_put_contents(__DIR__.'/listener', (string) Illuminate\Support\Facades\Cache::get('zrzurbot:listener'));
    $press = function (string $id, ?string $text = null) use ($zrzur, $until): array {
        $asked = strtoupper(substr(bin2hex(random_bytes(13)), 0, 26));
        $one = ['_id' => $asked, 'application_id' => '01ZB0T000000000000000000AA', 'channel_id' => '01DM0T0000000000000000ADMN', 'user' => ['_id' => ADMIN_Z, 'username' => 'admin-on-zrzur'], 'token' => 'tok']
            + ($text === null ? ['type' => 'Component', 'component' => ['custom_id' => $id]] : ['type' => 'ModalSubmit', 'modal' => ['custom_id' => $id, 'fields' => [['custom_id' => 'text', 'value' => $text]]]]);
        file_put_contents(__DIR__."/$asked.tmp", json_encode(['type' => 'InteractionCreate', 'interaction' => $one]));
        rename(__DIR__."/$asked.tmp", __DIR__."/send-$asked");
        $until(fn () => isset($zrzur('callbacks')[$asked]), 15);

        return (array) ($zrzur('callbacks')[$asked][0] ?? []);
    };
    $said = fn (array $answer): string => str_replace("\n", ' / ', (string) ($answer['message']['content'] ?? $answer['data']['content'] ?? json_encode($answer, JSON_UNESCAPED_SLASHES)));
    $button = function (string $action) use ($offered, $ticket): string {
        foreach ($offered as $id) {
            if (str_starts_with($id, "h:support:$action:")) {
                return $id;
            }
        }
        echo "  (no button \"$action\" under the message)\n";

        return "h:support:$action:$ticket->uuid";
    };
    $answer = $press($button('take'));
    // The first answer only says it is being worked on: what was asked for follows.
    $until(fn () => $ticket->fresh()->assigned_id === $admin->id, 30);
    $is('take: '.$said($answer), $ticket->fresh()->assigned_id === $admin->id, $answer);
    $form = $press($button('answer').(str_ends_with($button('answer'), ':t') ? '' : ':t'));
    $is('answer opens a text form', ($form['type'] ?? '') === 'Modal', $form);
    $answer = $press((string) ($form['modal']['custom_id'] ?? "ht:support:answer:$ticket->uuid"), 'We restored the world from last night. @everyone');
    $until(fn () => $ticket->messages()->where('text', 'like', 'We restored the world%')->exists(), 30);
    $is('answer sent: '.$said($answer), $ticket->messages()->where('text', 'like', 'We restored the world%')->where('side', 'team')->exists(), $answer);
    $answer = $press($button('solve'));
    if (str_contains($button('solve'), ':?')) {
        $answer = $press(substr($button('solve'), 0, -2));
    }
    $until(fn () => $ticket->fresh()->state === Support\Models\Ticket::SOLVED, 30);
    $is('solve: '.$said($answer), $ticket->fresh()->state === Support\Models\Ticket::SOLVED, [$answer, $ticket->fresh()->state]);
    $from = $mark();
    Support\Desk::open($friend, $subject, $survival, 'zbot-e2e: please look at my server', [], [], null);
    $asked = Support\Models\Ticket::query()->where('subject_id', $subject->id)->orderByDesc('id')->firstOrFail();
    Support\Desk::giveAccess($asked, $friend, 1);
    $arrives('support_asked', 'Survival', $from);
}

if ($phase === 'installed') {
    echo "- Sign-in was installed\n";
    $arrives('ext_installed', 'Sign', 0, 200);
    // The listener from before knows nothing of the new extension: another one has to take over.
    $old = (int) @file_get_contents(__DIR__.'/listener');
    $is('a new listener took over', $old > 0 && $until(fn () => ($now = (int) Illuminate\Support\Facades\Cache::get('zrzurbot:listener')) > 0 && $now !== $old, 90), [$old, Illuminate\Support\Facades\Cache::get('zrzurbot:listener')]);
}

if ($phase === 'signin') {
    echo "- who is who with the real Sign-in\n";
    $is('the class is there', class_exists(Signin\Zrzur::class));
    $friendZ = '01ZB0T0000000000000000FRND';
    $provider = Signin\Provider::query()->forceCreate(['slug' => 'zbot-e2e', 'kind' => 'zrzur', 'label' => 'zbot-e2e', 'enabled' => true, 'main' => false, 'client_id' => 'x', 'addresses' => ['api' => API], 'fields' => [], 'rules' => []]);
    register_shutdown_function(fn () => $provider->delete());
    Link::query()->where('user_id', $friend->id)->delete();
    Prefs::query()->whereKey($friend->id)->delete();
    $is('not connected yet', ZrzurBot\Who::of($friend) === null);
    // What Sign-in writes after somebody linked their account on its page.
    Signin\Link::query()->forceCreate(['provider_id' => $provider->id, 'user_id' => $friend->id, 'subject' => $provider->subject($friendZ), 'zrzur_id' => $friendZ, 'name' => 'friend-on-zrzur']);
    $is('the panel knows their Zrzur', ZrzurBot\Who::of($friend)?->zrzur_id === $friendZ, ZrzurBot\Who::of($friend));
    $is('and the chat knows the person', ZrzurBot\Who::zrzur($friendZ)?->user_id === $friend->id);
    Prefs::query()->updateOrCreate(['user_id' => $friend->id], ['chosen_at' => now(), 'choices' => [], 'left_at' => null]);
    $from = $mark();
    ZrzurBot\Hand::person('zrzurbot', $friend, 'backup_failed', ['server' => 'zbot-e2e signin'], url('/'));
    $got = null;
    $until(function () use ($messages, $from, &$got): bool {
        $got = array_values(array_filter(array_slice($messages(), $from), fn (array $one): bool => str_contains((string) ($one['content'] ?? ''), 'zbot-e2e signin')))[0] ?? null;

        return $got !== null;
    }, 200);
    $is('the private message arrives: '.str_replace("\n", ' / ', (string) ($got['content'] ?? '')), $got !== null, array_slice($messages(), $from));
    Signin\Link::query()->where('provider_id', $provider->id)->delete();
    $is('unlinked in Sign-in, forgotten by the bot', ZrzurBot\Who::of($friend) === null && ZrzurBot\Who::zrzur($friendZ) === null);
    Prefs::query()->whereKey($friend->id)->delete();
}

if ($phase === 'removed') {
    echo "- Sign-in was removed\n";
    $arrives('ext_removed', 'signin', 0, 200);
    ZrzurBot\AdminController::clear();
    Bot::settings()->set('private_network', @file_get_contents(__DIR__.'/private') === '1');
}

printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
