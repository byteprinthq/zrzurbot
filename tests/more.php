<?php

// Everything new in 1.2.0 on a real panel against the pretended Zrzur (zrzur.php): the commands of the panel's bot, the other extensions behind them,
// and bots of single servers. The answers are made in this process, as the listener makes them. See tests/run.sh.
// It makes two people, some servers without files and some bots of its own and removes them; the bot is disconnected before and after.

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use ZrzurBot\Answer;
use ZrzurBot\Bot;
use ZrzurBot\Commands;
use ZrzurBot\Entry;
use ZrzurBot\Gateway;
use ZrzurBot\Link;
use ZrzurBot\Neighbour;
use ZrzurBot\Own;
use ZrzurBot\Post;
use ZrzurBot\Rule;
use ZrzurBot\Text;

require __DIR__.'/stage.php';

$part('help');
$got = $command($N, 'help');
$is('somebody new hears the next step', $got['ephemeral'] === true && str_contains($got['content'], 'connect your account') && $buttons($got) === ['li'], $got);
$got = $click($N, 'li');
$is('and the button gives the link', str_contains($says($got), '**') && str_contains((string) json_encode($got['components'], JSON_UNESCAPED_SLASHES), '/extensions/zrzurbot/link#code='), $got);
$got = $command($A, 'help');
$is('an administrator', array_all(['/servers', '/server', '/console', '/backup', '/status', '/tickets', '/unlink'], fn ($one) => str_contains($says($got), "**$one**")), $got);
$got = $command($H, 'help');
$is('a helper sees only what the helper may do', str_contains($says($got), '**/console**') && ! str_contains($says($got), '**/backup**') && ! str_contains($says($got), '**/schedule**') && ! str_contains($says($got), '**/status**'), $got);
$got = $command($S, 'help');
$is('without servers', str_contains($got['content'], 'no servers') && ! str_contains($says($got), '**/server**'), $got);
foreach (['ar', 'de', 'fr', 'es', 'ru', 'zh-Hans'] as $language) {
    $got = $command($A, 'help', more: ['locale' => $language]);
    $is("help in $language", ! str_contains($says($got), 'What you can do') && ! str_contains($says($got), 'help_'), $got);
}
Bot::settings()->set('command_rules', ['console' => ['on' => false, 'roles' => [], 'channels' => []], 'backup' => ['on' => true, 'roles' => ['01R0E0000000000000000000ZZ'], 'channels' => []]]);
$got = $command($A, 'help');
$is('what is switched off or not for this role is not named', ! str_contains($says($got), '**/console**') && ! str_contains($says($got), '**/backup**') && str_contains($says($got), '**/server**'), $got);
$is('nor answers', str_contains($command($A, 'console', ['server' => $mine])['content'], 'switched off'));
$is('nor through the menu of the card', str_contains($click($A, "n:$mine", ['console'])['content'], 'switched off'));
Bot::forget('command_rules');

$part('the control centre');
$power($survival, 'start', 'running');
$got = $command($A, 'server', ['server' => $mine]);
$is('card with a menu', in_array("n:$mine", $buttons($got), true) && array_diff(['console', 'players', 'backups'], $menu($got)) === [], $got);
$here = $menu($got);
foreach ($here as $where) {
    $got = $click($A, "n:$mine", [$where]);
    $is("to $where and back", $got['type'] === 'DeferredUpdate' && in_array("c:$mine", $buttons($got), true), $got);
}
$is('the menu leads nowhere else', str_contains($click($A, "n:$mine", ['files'])['content'], 'not know'));
$is('nor empty', str_contains($click($A, "n:$mine")['content'], 'not know'));
$got = $command($H, 'server', ['server' => $mine]);
$is('a helper gets fewer places', $menu($got) === ['console', 'players'], $menu($got));
foreach (['backups', 'schedules', 'rules'] as $where) {
    $is("and cannot force $where", str_contains($click($H, "n:$mine", [$where])['content'], 'may not'));
}
$is('a stranger none', str_contains($click($S, "n:$mine", ['console'])['content'], 'no such server'));
$got = $click($A, "a:start:$mine");
$is('an old Start button', str_contains($got['content'], 'on already') && in_array("a:stop:$mine", $buttons($got), true), $got);
$sub->update(['permissions' => ['websocket.connect', 'control.stop']]);
$got = $click($H, "a:stop:$mine");
$is('asked', $buttons($got) === ["y:stop:$mine", "c:$mine"], $got);
$sub->update(['permissions' => ['websocket.connect']]);
$is('the right went between question and yes', str_contains($click($H, "y:stop:$mine")['content'], 'may not') && ZrzurBot\Reading::of($survival, true)->state === 'running');
$key = "zrzurbot:just:$survival->uuid:".hash('xxh128', 'stop');
Cache::put($key, true, 5);
$is('two people at once: the second is told', str_contains($click($A, "y:stop:$mine")['content'], 'a moment ago'));
Cache::forget($key);
$survival->update(['name' => "**[x](https://a.example)** @everyone <@$A> `code` ".str_repeat('ب', 100)]);
foreach (['', 'console', 'players', 'backups', 'schedules', 'rules', 'game'] as $where) {
    $got = $where === '' ? $command($A, 'server', ['server' => $mine]) : $click($A, "n:$mine", [$where]);
    $is("a wild name on $where", ! preg_match('/@everyone|<@[0-9A-Z]{26}>/', $says($got)), $got);
}
$survival->update(['name' => 'Survival']);
// Only this process sees the wrong address.
DB::beginTransaction();
$survival->node->update(['fqdn' => '127.0.0.1', 'daemonListen' => 9]);
Cache::forget("resources:$survival->uuid");
$got = $command($A, 'server', ['server' => $mine]);
$is('the node is away', str_contains($says($got), 'does not answer') && ! str_contains($says($got), 'failed'), $got);
$got = $command($A, 'console', ['server' => $mine]);
$is('console of a node that is away', str_contains($got['content'], 'does not answer') && $buttons($got) === ["c:$mine"], $got);
$got = $command($A, 'status');
$is('and in /status', str_contains($says($got), 'does not answer'), $got);
DB::rollBack();
$survival->unsetRelation('node')->refresh();

$part('status');
Cache::forget("resources:$survival->uuid");
$got = $command($A, 'status');
$is('for administrators', str_contains($says($got), 'Servers on') && $buttons($got) === ['q', 'link'], $got);
$is('for nobody else', str_contains($command($H, 'status')['content'], 'administrators') && str_contains($click($H, 'q')['content'], 'administrators'));

$part('console');
// The part of run.php before leaves a line there that the pretended Zrzur refuses on purpose. It moves up out of sight.
foreach (range(1, 110) as $at) {
    ZrzurBot\Act::command(Link::query()->with('user')->where('zrzur_id', $A)->first(), $survival, "say line $at");
}
sleep(2);
$got = $command($A, 'console', ['server' => $mine]);
$is('lines', str_contains($says($got), '```') && in_array("m:$mine", $buttons($got), true), $got);
$is('pages out of range', in_array($click($A, "o:$mine:999")['type'], ['DeferredUpdate'], true) && in_array($click($A, "o:$mine:-5")['type'], ['DeferredUpdate'], true));
$long = Text::parts([...array_map(fn ($i) => "line $i ".str_repeat('x', 2000), range(1, 60)), str_repeat('`', 5000)]);
$is('very long lines fit', array_all($long, fn ($one) => mb_strlen(Text::block($one, 3900)) <= 4096), count($long));
$is('no line is lost between the parts', array_sum(array_map(count(...), $long)) === 61);
$is('private things are left out', ! preg_match('/hunter2|10\.1\.2\.3|s3cret|a@b\.example|2001:db8/', Neighbour::plainly("password=hunter2 from 10.1.2.3 token: \"s3cret\" a@b.example 2001:db8:0:0:0:0:0:1 s3cret", ['s3cret'])));
$is('the rest stays', str_contains(Neighbour::plainly('[12:30:45] Alma joined, 20 of 20', []), '[12:30:45] Alma joined, 20 of 20'));
$got = $form($A, "mf:$mine", ['command' => 'list']);
$is('a command through the form', str_contains($got['content'], 'list'), $got);
$is('an empty form', str_contains($form($A, "mf:$mine", ['command' => "  \n "])['content'], 'no command'));
$is('a form without fields', str_contains($form($A, "mf:$mine", [])['content'], 'no command'));

$part('players');
$got = $click($A, "n:$mine", ['players']);
$can = Neighbour::moderates($admin, $survival, 'running');
$is('the extension Players says what is possible', $can !== [], $can);
$is('list with a menu', str_contains($says($got), 'Alma') && in_array("w:$mine", $buttons($got), true) && in_array("wm:$mine", $buttons($got), true), $got);
$got = $click($A, "w:$mine", ['Alma']);
$is('what to do with one', in_array("wd:$mine:kick:Alma", $buttons($got), true) && in_array("p:$mine", $buttons($got), true), $got);
$got = $click($A, "wd:$mine:ban:Alma");
$is('asks before a ban', $buttons($got) === ["wy:$mine:ban:Alma", "p:$mine"], $got);
$got = $click($A, "wd:$mine:kick:Alma");
$is('kick', preg_match('/kicked|did not (?:do|say)|not say/', $got['content']) === 1, $got['content'] ?? $got);
$got = $click($A, "wd:$mine:allow:Zbot_Tester");
echo '  the game said: '.$got['content']."\n";
$is('a player who is not on', preg_match('/whitelist|not say|did not do/', $got['content']) === 1, $got);
str_contains($got['content'], 'did not do') || $is('in the log as this person', ($entry = ActivityLog::query()->where('event', 'like', 'server:players%')->latest('id')->first()) !== null && $entry->actor_id === $admin->id, $entry);
$got = $click($A, "wm:$mine");
$is('a form for somebody else', $got['type'] === 'Modal' && $got['modal']['components'][1]['component']['type'] === 'RadioGroup', $got);
$got = $form($A, "wf:$mine", ['player' => 'Benno', 'action' => 'ban']);
$is('the form asks before a ban too', $buttons($got) === ["wy:$mine:ban:Benno", "p:$mine"], $got);
foreach (['Benno; stop', '@a[r=5]', '', str_repeat('x', 40), '/op me', '"x"', '{}'] as $name) {
    $is('no such name: '.json_encode($name), str_contains($form($A, "wf:$mine", ['player' => $name, 'action' => 'kick'])['content'], 'not a name'));
}
$is('no such thing to do', preg_match('/not know/', $form($A, "wf:$mine", ['player' => 'Benno', 'action' => 'stop'])['content']) === 1);
foreach (["wd:$mine:kick:Alma", "wy:$mine:ban:Alma", "wm:$mine", "w:$mine"] as $id) {
    $is("a helper may not $id", preg_match('/may not/', $click($H, $id, ['Alma'])['content']) === 1);
}
$allowed(['start', 'stop', 'restart', 'console', 'command', 'players', 'backup', 'schedule']);
$got = $click($A, "p:$mine");
$is('where the owner of the panel does not want it', ! in_array("w:$mine", $buttons($got), true) && str_contains($click($A, "wy:$mine:ban:Alma")['content'], 'may not'), $got);
Bot::forget('actions');

$part('backups');
Backup::query()->where('server_id', $survival->id)->where('name', 'like', 'zbot %')->get()->each(fn ($old) => rescue(fn () => app(Pterodactyl\Contracts\Backups\DeletesBackups::class)->delete($old)));
$limit = $survival->backup_limit;
// This process may make more than the panel allows in ten minutes.
config(['backups.throttles.limit' => 0, 'backups.throttles.period' => 0]);
$survival->update(['backup_limit' => $survival->backups()->count() + 3]);
$got = $command($A, 'backup', ['server' => $mine]);
$is('without a name the list', in_array("k:$mine", $buttons($got), true) && str_contains($says($got), 'Backups of'), $got);
$got = $command($A, 'backup', ['server' => $mine, 'name' => 'zbot **one**']);
$is('made, and the message changes', str_contains($got['steps'][0]['content'], 'being made') && str_contains($got['content'], 'is done'), array_column($got['steps'], 'content'));
$made = Backup::query()->where('server_id', $survival->id)->latest('id')->firstOrFail();
$got = $click($A, "kr:$mine", ["p$made->id"]);
$is('restoring asks', $buttons($got) === ["kx:$mine:p$made->id", "k:$mine"] && str_contains($got['content'], 'stopped'), $got);
$sub->update(['permissions' => ['websocket.connect', 'backup.create']]);
$is('making without seeing', str_contains($command($H, 'backup', ['server' => $mine])['content'], 'may not') && str_contains($click($H, "kx:$mine:p$made->id")['content'], 'may not'));
$sub->update(['permissions' => ['websocket.connect', 'backup.create', 'backup.read']]);
$is('seeing is not restoring', ! in_array("kr:$mine", $buttons($command($H, 'backup', ['server' => $mine])), true) && str_contains($click($H, "kx:$mine:p$made->id")['content'], 'may not'));
$is('a backup of another server', str_contains($click($A, "kx:$lobby->uuidShort:p$made->id")['content'], 'does not exist'));
foreach (['p0', 'b0', 'x1', '', 'p-1', "p$made->id' or 1=1"] as $ref) {
    $is("no backup '$ref'", str_contains($click($A, "kx:$mine:$ref")['content'], 'does not exist'));
}
$power($survival, 'stop', 'offline');
$got = $click($A, "kx:$mine:p$made->id");
$is('restored', str_contains($got['steps'][0]['content'], 'being restored') && (str_contains($got['content'], 'is over') || str_contains($got['content'], 'being restored')), array_column($got['steps'], 'content'));
for ($i = 0; $i < 30 && $survival->fresh()->status !== null; $i++) {
    sleep(1);
}
$is('the server is there again', $survival->fresh()->status === null, $survival->fresh()->status);
$is('restoring stands in the log', $log('server:backup.restore')?->actor_id === $admin->id);
$survival->refresh();
rescue(fn () => app(Pterodactyl\Contracts\Backups\DeletesBackups::class)->delete($made));
$survival->update(['backup_limit' => $limit]);
if (Neighbour::backups()) {
    [$all, $may] = ZrzurBot\Store::list($admin, $survival, 'en');
    $is('Backups Plus is asked', is_bool($may['make']), $may);
    echo '  Backups Plus here: '.json_encode($may).', '.count(array_filter($all, fn ($one) => $one['ref'][0] === 'b'))." backups\n";
    if ($may['make']) {
        $before = count(array_filter($all, fn ($one) => $one['ref'][0] === 'b'));
        $got = $click($A, "kb:$mine");
        $is('it makes one', str_contains($got['content'], 'is making a backup'), $got);
        for ($i = 0; $i < 40 && count(array_filter(ZrzurBot\Store::list($admin, $survival, 'en')[0], fn ($one) => $one['ref'][0] === 'b')) <= $before; $i++) {
            sleep(1);
        }
        $new = array_find(ZrzurBot\Store::list($admin, $survival, 'en')[0], fn ($one) => $one['ref'][0] === 'b');
        $is('it arrives', $new !== null);
        if ($new !== null) {
            $got = $click($A, "kr:$mine", [$new['ref']]);
            $is('its question says what stays', str_contains($got['content'], 'databases stay'), $got);
            $got = $click($A, "kx:$mine:$new[ref]");
            $is('it restores', str_contains($says($got), 'being restored'), $got);
        }
    }
}

$part('schedules');
$schedule = Schedule::query()->create(['server_id' => $survival->id, 'name' => 'zbot @everyone', 'cron_day_of_week' => '1', 'cron_month' => '2', 'cron_day_of_month' => '3', 'cron_hour' => '4', 'cron_minute' => '5', 'is_active' => false, 'is_processing' => false, 'only_when_online' => true, 'next_run_at' => now()->addDay()]);
$got = $click($A, "st:$mine:$schedule->hashid:1");
$now = $schedule->fresh();
$is('switched on, the rest stays', $now->is_active && [$now->cron_minute, $now->cron_hour, $now->cron_day_of_month, $now->cron_month, $now->cron_day_of_week, $now->only_when_online] === ['5', '4', '3', '2', '1', true], $got);
$is('pressed again, still on', $click($A, "st:$mine:$schedule->hashid:1")['type'] === 'DeferredUpdate' && $schedule->fresh()->is_active);
$is('and off', $click($A, "st:$mine:$schedule->hashid:0")['type'] === 'DeferredUpdate' && ! $schedule->fresh()->is_active);
$is('not by a helper', str_contains($click($H, "st:$mine:$schedule->hashid:1")['content'], 'may not') && ! $schedule->fresh()->is_active);
$is('nor on another server', str_contains($click($A, "st:$lobby->uuidShort:$schedule->hashid:1")['content'], 'does not exist'));
$schedule->delete();

$part('alerts and automation');
$made = [];
if (class_exists(\Alerts\Rule::class) && class_exists(\Automation\Rule::class)) {
    // Both switched off, so that nothing is sent and nothing is run.
    $made[] = \Alerts\Rule::query()->create(['server_id' => $survival->id, 'kind' => 'start', 'options' => [], 'again' => false, 'urgent' => false, 'on' => false, 'user_name' => 'admin', 'armed_at' => now()]);
}
$rules = Neighbour::rules($admin, $survival, 'en');
echo '  rules here: '.count($rules)."\n";
$got = $click($A, "n:$mine", ['rules']);
$is('the list', str_contains($says($got), 'Alerts and automation'), $got);
if ($rules !== []) {
    [$one] = $rules;
    $got = $click($A, "er:$mine", [$one['ref'].':'.($one['on'] ? 0 : 1)]);
    $after = array_find(Neighbour::rules($admin, $survival, 'en'), fn ($rule) => $rule['ref'] === $one['ref']);
    $is('switched', $after['on'] === ! $one['on'], [$got, $after]);
    $click($A, "er:$mine", [$one['ref'].':'.($one['on'] ? 1 : 0)]);
}
array_map(fn ($one) => $one->delete(), $made);
foreach (['a1', 'x1:1', 'a999999999:1', 'a1:2', "a1:1\n"] as $value) {
    $is('no rule '.json_encode($value), preg_match('/not know|does not exist|did not work/', $click($A, "er:$mine", [$value])['content']) === 1);
}
$is('not by a helper', str_contains($click($H, "er:$mine", ['a1:1'])['content'], 'may not'));

$part('tickets');
if (ZrzurBot\Tickets::there()) {
    $got = $command($A, 'tickets');
    $is('a list, or none', in_array('t', $buttons($got), true), $got);
    $first = $menu($got)[0] ?? null;
    if ($first !== null) {
        $got = $click($A, 'tk', [$first]);
        $is('one of them', in_array("h:support:answer:$first:t", $buttons($got), true) && in_array('t', $buttons($got), true), $got);
        $is('its form', $click($A, "h:support:answer:$first:t")['type'] === 'Modal');
        $is('not of somebody else', str_contains($click($S, 'tk', [$first])['content'], 'does not exist'));
    }
    $is('no such ticket', str_contains($click($A, 'tk', ['7d444840-9dc0-11d1-b245-5ffdce74fad2'])['content'], 'does not exist'));
    $is('no nonsense', str_contains($click($A, 'tk', ["' or 1=1"])['content'], 'not know'));
    $is('other extensions have no buttons in here', preg_match('/not know|no such/', $click($A, 'h:alerts:pause:1:?')['content']) === 1);
}

$part('many servers, no servers');
$row = (array) DB::table('servers')->where('id', $survival->id)->first();
unset($row['id'], $row['allocation_id']);
// Places on the node that no server uses; the address is one for documentation.
DB::table('allocations')->where('ip', '192.0.2.77')->delete();
DB::table('allocations')->insert(array_map(fn ($port) => ['node_id' => $survival->node_id, 'ip' => '192.0.2.77', 'port' => $port], range(20000, 20199)));
$allocations = DB::table('allocations')->where('ip', '192.0.2.77')->pluck('id')->all();
for ($i = 0; $i < 200; $i++) {
    $uuid = (string) \Illuminate\Support\Str::uuid();
    $rows[] = ['uuid' => $uuid, 'uuidShort' => substr($uuid, 0, 8), 'name' => sprintf('zbot many %03d', $i), 'owner_id' => $stranger->id, 'external_id' => null, 'allocation_id' => $allocations[$i]] + $row;
}
DB::table('servers')->insert($rows);
$start = microtime(true);
$got = $command($S, 'servers');
$is('200 servers in pages', str_contains($says($got), 'zbot many 000') && in_array('l:2:', $buttons($got), true), $got);
printf("  200 servers listed in %d ms\n", (microtime(true) - $start) * 1000);
$is('the last page and beyond', $click($S, 'l:999')['type'] === 'DeferredUpdate' && $click($S, 'l:-1')['type'] === 'DeferredUpdate');
$got = $command($S, 'help');
$is('help with 200 servers', str_contains($says($got), '**/server**'), $got);
$got = $command($A, 'status');
$is('status with 200 servers', str_contains($says($got), 'Servers on'), $got);
DB::table('servers')->whereIn('uuid', array_column($rows, 'uuid'))->delete();
DB::table('allocations')->where('ip', '192.0.2.77')->delete();
$is('none left', str_contains($command($S, 'servers')['content'], 'no servers'));

$part('a bot for one server: setting it up');
$at = fn (Server $server, string $path = ''): string => "/api/client/servers/$server->uuidShort/extensions/zrzurbot$path";
$one = $plus('1', 'Survivor');
$two = $plus('2', 'Lobbyist');
$is('the page says there is a way', $ask($admin, 'GET', $at($survival, '/here'))[1] === ['show' => true]);
$is('nobody else', $ask($stranger, 'GET', $at($survival, '/own'))[0] >= 403 && $ask($helper, 'GET', $at($survival, '/own'))[0] === 403);
$is('nobody else sets a token', $ask($helper, 'POST', $at($survival, '/own/token'), ['token' => $one['token']])[0] === 403 && Own::query()->count() === 0);
$got = $ask($admin, 'GET', $at($survival, '/own'));
$is('nothing yet', $got[1]['open'] === true && $got[1]['bot'] === null && $got[1]['full'] === false, $got);
$slack = function () use ($admin): void {
    foreach (['token', 'found', 'chat', 'places', 'limits', 'check', 'cards', 'owner'] as $kind) {
        foreach (["zrzurbot-$kind".$admin->id, "zrzurbot-$kind".sha1((string) $admin->id), "zrzurbot-$kind".$admin->getAuthIdentifier()] as $name) {
            RateLimiter::clear($name);
            RateLimiter::clear(md5($name));
        }
    }
};
foreach (['', 'x', str_repeat('a', 301), "abc def ghi jkl mno pqr", ['x'], 'pretended_unknown_to_zrzur_at_all'] as $wrong) {
    $slack();
    $is('no token '.json_encode($wrong), $ask($admin, 'POST', $at($survival, '/own/token'), ['token' => $wrong])[0] === 422);
}
$slack();
$got = $ask($admin, 'POST', $at($survival, '/own/token'), ['token' => $token]);
$is("not the panel's own bot", $got[0] === 422 && str_contains($got[2], 'bot of the panel itself'), $got);
$got = $ask($admin, 'POST', $at($survival, '/own/token'), ['token' => $one['token']]);
$is('its own bot', $got[0] === 200 && $got[1]['bot']['name'] === 'Survivor', $got);
$is('the token is in no answer', ! str_contains($got[2], $one['token']) && ! str_contains($ask($admin, 'GET', $at($survival, '/own'))[2], $one['token']));
$own = Own::of($survival);
$is('and encrypted in the table', $own !== null && ! str_contains(json_encode(DB::table('zrzurbot_bots')->get()), $one['token']) && Crypt::decryptString(DB::table('zrzurbot_bots')->value('token')) === $one['token']);
$slack();
$got = $ask($admin, 'POST', $at($lobby, '/own/token'), ['token' => $one['token']]);
$is('the same token for another server', $got[0] === 422 && str_contains($got[2], 'another server'), $got);
$again = 'pretended_'.bin2hex(random_bytes(24));
store(function (array &$all) use ($one, $again): void { $all['bots'][$again] = $all['bots'][$one['token']]; });
$got = $ask($admin, 'POST', $at($lobby, '/own/token'), ['token' => $again]);
$is('nor a new token of the same bot', $got[0] === 422 && str_contains($got[2], 'another server'), $got);
$is('nor for the panel', ($got = $ask($admin, 'POST', '/api/admin/extensions/zrzurbot/bot', ['token' => $one['token'], 'api' => API]))[0] === 422 && str_contains($got[2], 'a server of this panel'), $got);
$got = $ask($admin, 'POST', $at($survival, '/own/chat'), ['server' => CHAT]);
$is('a chat server it is not in', $got[0] === 422, $got);
$got = $ask($admin, 'POST', $at($survival, '/own/chat'), ['server' => $one['chat']]);
$is('its chat server', $got[0] === 200 && $got[1]['chat']['id'] === $one['chat'], $got);
$its = fn (): array => array_column(store(fn (array &$all) => $all['bots'][$one['token']]['commands'] ?? []), null, 'name');
$is('its commands', array_keys($its()) === ['help', 'link', 'unlink', 'server', 'console', 'players', 'backup', 'schedule'], array_keys($its()));
$is('none asks which server', array_all($its(), fn ($one) => ! in_array('server', array_column($one['options'] ?? [], 'name'), true)));

$part('a bot for one server: using it');
$own = Own::of($survival);
$got = $command($A, 'server', [], $own);
$is('its server without a name', str_contains($says($got), 'Survival') && ! in_array('l:1', $buttons($got), true), $got);
foreach (['console' => [], 'players' => [], 'backup' => []] as $name => $options) {
    $got = $command($A, $name, $options, $own);
    $is("/$name", $got['type'] === 'DeferredMessage' && ! str_contains($says($got), 'did not work'), $got);
}
$got = $command($A, 'server', ['server' => $lobby->uuidShort], $own);
$is('it knows no other, even when told', str_contains($says($got), 'Survival'), $got);
foreach (["c:$lobby->uuidShort", "y:stop:$lobby->uuidShort", "o:$lobby->uuidShort", "k:$lobby->uuidShort", "n:$lobby->uuidShort"] as $id) {
    $is("nor by a forged button $id", str_contains($click($A, $id, ['console'], $own)['content'], 'one server'));
}
foreach (['l:1', 'q', 't', 'open', 'z:servers', 'h:support:solve:7d444840-9dc0-11d1-b245-5ffdce74fad2:?'] as $id) {
    $is("nothing of the panel's bot: $id", ! preg_match('/Lobby|Servers on/', $says($click($A, $id, [$lobby->uuidShort], $own))));
}
foreach (['servers', 'status', 'tickets'] as $name) {
    $is("nor /$name", ! preg_match('/Lobby|Servers on/', $says($command($A, $name, [], $own))));
}
$is('somebody without rights here', str_contains($command($S, 'server', [], $own)['content'], 'one server'));
$is('a helper with one right', $menu($command($H, 'server', [], $own)) !== [] && str_contains($click($H, "y:stop:$mine", [], $own)['content'], 'may not'));
$is('not from another chat server', str_contains($command($A, 'server', [], $own, ['server_id' => CHAT])['content'], 'chat server'));
$is('nor in private', str_contains($command($A, 'server', [], $own, ['server_id' => null])['content'], 'chat server'));
$got = $command($S, 'help', [], $own);
$is('help says so', str_contains($got['content'], 'one server'), $got);
$got = $command($N, 'link', [], $own);
$is('connecting works through it', str_contains((string) json_encode($got['components'] ?? []), 'link#code='), $got);

$part('a bot for one server: limits, cards, messages');
$limits = ['channels' => [], 'roles' => [], 'language' => 'de', 'rules' => array_fill_keys(Own::COMMANDS, ['on' => true, 'roles' => [], 'channels' => []])];
$slack();
$got = $ask($admin, 'PUT', $at($survival, '/own/limits'), ['roles' => ['01R0E0000000000000000000ZZ']] + $limits);
$is('only a role', $got[0] === 200 && str_contains($command($A, 'server', [], Own::of($survival))['content'], 'Your role'), $got);
$got = $ask($admin, 'PUT', $at($survival, '/own/limits'), ['rules' => ['console' => ['on' => false, 'roles' => [], 'channels' => []]] + $limits['rules']] + $limits);
$is('a command switched off', $got[0] === 200 && ! isset($its()['console']) && str_contains($command($A, 'console', [], Own::of($survival))['content'], 'switched off'), [$got, array_keys($its())]);
$is('the panel keeps its own limits', Bot::many('roles') === [] && $command($A, 'console', ['server' => $mine])['type'] === 'DeferredMessage' && Bot::commandRule('console')['on']);
Bot::settings()->set('command_rules', ['players' => ['on' => false, 'roles' => [], 'channels' => []]]);
$is("switched off for the panel, off for its bots", str_contains($command($A, 'players', [], Own::of($survival))['content'], 'switched off'));
Bot::forget('command_rules');
$ask($admin, 'PUT', $at($survival, '/own/limits'), $limits);
foreach ([['language' => 'xx'], ['rules' => []], ['channels' => ['x']], ['roles' => 'x']] as $wrong) {
    $slack();
    $is('limits '.json_encode($wrong), $ask($admin, 'PUT', $at($survival, '/own/limits'), $wrong + $limits)[0] === 422);
}
$what = ['card' => true, 'address' => false, 'every' => 5, 'alerts' => ['down']];
$slack();
$got = $ask($admin, 'POST', $at($survival, '/own/posts'), ['channel' => $one['room']] + $what);
$is('a card', $got[0] === 200 && count($got[1]) === 1 && count($zrzur('messages')) === 1, $got);
$is('not where it cannot see', $ask($admin, 'POST', $at($survival, '/own/posts'), ['channel' => ROOM] + $what)[0] === 422);
$is("not among the panel's cards", $ask($admin, 'GET', '/api/admin/extensions/zrzurbot/posts')[1] === []);
$post = Post::query()->firstOrFail();
$is('nobody else changes it', $ask($helper, 'DELETE', $at($survival, "/own/posts/$post->id"))[0] === 403);
$rule = ['name' => 'Down', 'enabled' => true, 'events' => ['stopped', 'crashed'], 'channel' => $one['room'], 'use_webhook' => false, 'webhook' => '', 'mention' => '', 'quiet_from' => null, 'quiet_to' => null, 'timezone' => 'UTC', 'bundle' => false, 'text' => '', 'scope' => ['servers' => [], 'eggs' => [], 'nodes' => []]];
$got = $ask($admin, 'POST', $at($survival, '/messages'), $rule);
$is('a message rule through its own bot', in_array($got[0], [200, 201], true) && ($got[1]['rules'][0]['own'] ?? null) === true && $got[1]['own'] === true, $got);
$made = Rule::query()->latest('id')->first();
$before = count($zrzur('messages'));
$is('its test goes through it', $made !== null && $ask($admin, 'POST', $at($survival, "/messages/$made->id/test"))[0] < 300 && count($zrzur('messages')) === $before + 1);

$part('a bot for one server: trouble');
$survival->update(['status' => 'suspended']);
$is('suspended, it rests', count(Own::running()) === 0 && str_contains($command($A, 'server', [], Own::of($survival->refresh()))['content'], 'switched off'));
$survival->update(['status' => null]);
$survival->refresh();
Bot::settings()->setMany(['own_bots' => false]);
$is('switched off for all', count(Own::running()) === 0 && $ask($admin, 'GET', $at($survival, '/own'))[1]['state'] === 'closed' && $ask($admin, 'GET', $at($survival, '/own/places'))[0] === 403);
Bot::settings()->setMany(['own_bots' => true, 'own_most' => 1]);
$slack();
$is('no more than allowed', ($got = $ask($admin, 'POST', $at($lobby, '/own/token'), ['token' => $two['token']]))[0] === 422 && str_contains($got[2], 'as many server bots'), $got);
$is('and the page says so first', $ask($admin, 'GET', $at($lobby, '/own'))[1]['full'] === true);
Bot::settings()->set('own_most', 50);
foreach ([['on' => true, 'most' => 0], ['on' => true, 'most' => 100000], ['on' => 'x', 'most' => 5]] as $wrong) {
    $is('switch '.json_encode($wrong), $ask($admin, 'PUT', '/api/admin/extensions/zrzurbot/own', $wrong)[0] === 422);
}
$is('the switch', $ask($admin, 'PUT', '/api/admin/extensions/zrzurbot/own', ['on' => true, 'most' => 7])[1]['own_bots'] === ['on' => true, 'most' => 7, 'count' => 1, 'limit' => Own::LIMIT]);
$is('for administrators only', $ask($helper, 'PUT', '/api/admin/extensions/zrzurbot/own', ['on' => false, 'most' => 7])[0] === 403);
// Its token was replaced on Zrzur.
store(function (array &$all) use ($one): void { $all['kept'] = $all['bots'][$one['token']]; unset($all['bots'][$one['token']]); });
$slack();
$is('a refused token is said', $ask($admin, 'POST', $at($survival, '/own/check'))[0] === 422);
$new = 'pretended_'.bin2hex(random_bytes(24));
store(function (array &$all) use ($new): void { $all['bots'][$new] = $all['kept']; });
$got = $ask($admin, 'POST', $at($survival, '/own/token'), ['token' => $new]);
$is('a new token keeps the rest', $got[0] === 200 && $got[1]['chat']['id'] === $one['chat'] && Post::query()->count() === 1 && Rule::query()->whereNotNull('own_id')->count() === 1, [Post::query()->get(['own_id', 'server_id', 'channel_id'])->toArray(), Rule::query()->get(['own_id', 'name'])->toArray(), $got[0], $got[1]['chat'] ?? $got]);
$slack();
$is('the lobby has one too', $ask($admin, 'POST', $at($lobby, '/own/token'), ['token' => $two['token']])[0] === 200 && $ask($admin, 'POST', $at($lobby, '/own/chat'), ['server' => $two['chat']])[0] === 200);
$is('they do not mix', str_contains($says($command($A, 'server', [], Own::of($lobby))), 'Lobby') && str_contains($says($command($A, 'server', [], Own::of($survival))), 'Survival'));
$is('and the panel still has its own', Bot::$own === null && Bot::text('bot_id') === BOT);
$got = $ask($admin, 'DELETE', $at($survival, '/own'));
$there = store(fn (array &$all) => $all['bots'][$new]);
$is('removed: commands, cards, rules and token are gone', $got[0] === 204 && $there['commands'] === [] && Own::of($survival) === null && Post::query()->count() === 0 && Rule::query()->whereNotNull('own_id')->count() === 0, [$got, $there['commands'] ?? null, Post::query()->get(['own_id', 'server_id'])->toArray(), Rule::query()->get(['own_id', 'name'])->toArray(), Own::of($survival)?->id]);
$is('in the log', $log('server:zrzurbot.bot-removed')?->actor_id === $admin->id);
$is('a press on an old card then finds nothing', Own::query()->where('bot_id', $one['bot'])->doesntExist());

$part('no dead end');
Own::of($lobby)?->away();
Bot::settings()->setMany(['own_bots' => false, 'owners' => false, 'owner_channels' => []]);
$survival->update(['owner_id' => $stranger->id]);
$is('neither way: not in the menu of an owner', $ask($stranger, 'GET', $at($survival, '/here'))[1] === ['show' => false]);
$got = $ask($stranger, 'GET', $at($survival, '/messages'));
$is('an owner sees no switch', $got[1]['switch'] === false && $got[1]['channels_open'] === [], $got);
$got = $ask($admin, 'GET', $at($survival, '/messages'));
$is('an administrator sees one', $got[1]['switch'] === true && $ask($admin, 'GET', $at($survival, '/here'))[1]['show'] === true, $got);
Bot::settings()->set('own_bots', true);
$got = $ask($stranger, 'GET', $at($survival, '/messages'));
$is('the owner has the way with an own bot', $ask($stranger, 'GET', $at($survival, '/here'))[1]['show'] === true && $got[1]['own_open'] === true && $got[1]['may_bot'] === true && $got[1]['limit'] === 0, $got);
$is('switching on needs a channel', $ask($admin, 'PUT', '/api/admin/extensions/zrzurbot/owners', ['channels' => []])[0] === 422);
$is('and an administrator', $ask($stranger, 'PUT', '/api/admin/extensions/zrzurbot/owners', ['channels' => [ROOM]])[0] === 403);
$is('switched on right there', $ask($admin, 'PUT', '/api/admin/extensions/zrzurbot/owners', ['channels' => [ROOM]])[0] === 200 && $ask($stranger, 'GET', $at($survival, '/messages'))[1]['limit'] > 0);
$survival->update(['owner_id' => $row['owner_id']]);
Own::query()->get()->each(fn (Own $own) => $own->away());
$sub->delete();

$part('a message Zrzur answers for in a way the panel does not take');
Post::query()->delete();
ZrzurBot\Note::query()->delete();
$said = [];
Illuminate\Support\Facades\Log::listen(static function ($line) use (&$said): void {
    str_contains($line->message, 'stays in its channel') && $said[] = $line->context['why'] ?? '';
});
$there = fn (): array => array_values(array_intersect(array_keys($zrzur('messages') ?? []), ['01HUGE', '01TWO', '01THREE', '01FOUR', '01FIVE']));
$fill = function () use ($survival, $lobby): array {
    store(function (array &$all): void {
        foreach (['01HUGE', '01TWO', '01THREE', '01FOUR', '01FIVE'] as $id) {
            $all['messages'][$id] = ['_id' => $id, 'channel' => ROOM];
        }
        $all['huge'] = ['01HUGE'];
    });
    $cards = array_map(fn (Server $server, string $id): Post => Post::query()->forceCreate(['server_id' => $server->id, 'channel_id' => ROOM, 'card' => true, 'alerts' => [], 'message_id' => $id]), [$survival, $lobby], ['01HUGE', '01TWO']);
    $notes = array_map(fn (string $id): ZrzurBot\Note => ZrzurBot\Note::query()->create(['channel_id' => ROOM, 'title' => $id, 'buttons' => [], 'roles' => [], 'message_id' => $id]), ['01THREE', '01FOUR', '01FIVE']);

    return [$cards, $notes];
};
$fill();
rescue(static fn () => ZrzurBot\AdminController::leave(), report: false);
$is('the others are still taken out', $there() === ['01HUGE'], $there());
$is('and the one that stays is written down, once', $said === ['The answer is too large.'], $said);
Post::query()->delete();
ZrzurBot\Note::query()->delete();
[[$card], ] = $fill();
$got = $ask($admin, 'DELETE', "/api/admin/extensions/zrzurbot/posts/$card->id");
$is('the page answers when a card is removed', $got[0] === 204 && Post::query()->whereKey($card->id)->doesntExist(), $got);
$note = ZrzurBot\Note::query()->create(['channel_id' => ROOM, 'title' => 'x', 'buttons' => [], 'roles' => [], 'message_id' => '01HUGE']);
$got = $ask($admin, 'DELETE', "/api/admin/extensions/zrzurbot/notes/$note->id");
$is('and when a message is', $got[0] === 200 && ZrzurBot\Note::query()->whereKey($note->id)->doesntExist(), $got);
Post::query()->delete();
ZrzurBot\Note::query()->delete();
store(function (array &$all): void {
    unset($all['huge']);
});

$is('Zrzur would have taken everything', ($zrzur('wrong') ?? []) === [], $zrzur('wrong'));
$is('nobody else hears a language left behind', app()->getLocale() === config('app.locale'), app()->getLocale());
sort($firsts);
printf("  first answers: middle %d ms, slowest %d ms\n", $firsts[intdiv(count($firsts), 2)] * 1000, end($firsts) * 1000);
foreach (['help', 'server', 'console', 'players', 'backup', 'schedule', 'status', 'tickets', 'servers'] as $name) {
    if (isset($takes[$name])) {
        sort($takes[$name]);
        printf("  /%s done: middle %d ms, slowest %d ms\n", $name, $takes[$name][intdiv(count($takes[$name]), 2)] * 1000, end($takes[$name]) * 1000);
    }
}
printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
