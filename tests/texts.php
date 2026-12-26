<?php

// The bot in the administrator's own words: what is written on the page is what stands in the chat, and nothing can be written that breaks it.

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use ZrzurBot\Bot;
use ZrzurBot\Link;
use ZrzurBot\Texts;

require __DIR__.'/stage.php';

$base = '/api/admin/extensions/zrzurbot';
DB::table('zrzurbot_texts')->delete();
Texts::forget();
$save = fn (string $name, ?string $text, string $language = 'en'): array => $ask($admin, 'PUT', "$base/texts", compact('name', 'text', 'language'));
$list = fn (string $language = 'en'): array => $ask($admin, 'GET', "$base/texts?language=$language")[1];
$find = function (array $list, string $name): ?array {
    foreach ($list['groups'] as $texts) {
        foreach ($texts as $one) {
            if ($one['name'] === $name) {
                return $one;
            }
        }
    }

    return null;
};
$slow = fn () => RateLimiter::clear("zrzurbot:use:$A");

$part('the list');
$is('administrators only', $ask($helper, 'GET', "$base/texts")[0] === 403 && $ask($helper, 'PUT', "$base/texts", ['name' => 'hello', 'text' => 'x', 'language' => 'en'])[0] === 403 && $ask($helper, 'POST', "$base/texts/test", ['name' => 'hello', 'text' => 'x', 'language' => 'en'])[0] === 403);
$is('not a language we have', $ask($admin, 'GET', "$base/texts?language=xx")[0] === 422);
foreach (Bot::LANGUAGES as $language) {
    $all = array_merge(...array_values($list($language)['groups']));
    $names = array_column($all, 'name');
    $is("$language: each once", count($names) === count(array_unique($names)) && count($names) > 250, count($names));
}
$fixed = array_diff(array_keys(Texts::originals('en')), $names);
$is('every text has its place, or is changed elsewhere', array_filter($fixed, fn (string $one): bool => preg_match('/^(c_|o_|write_example$|they_say$)/', $one) !== 1) === [], $fixed);
$is('no group is empty', array_filter($list()['groups'], fn (array $one): bool => $one === []) === []);

$part('own words');
$is('saved', ($got = $save('your_servers', 'My machines'))[0] === 200 && $find($got[1], 'your_servers')['own'] === 'My machines' && $got[1]['counts'] === ['en' => 1], $got);
$is('the chat says it', str_contains($says($got = $command($A, 'servers')), 'My machines'), $got);
$is('other languages do not', Bot::say('your_servers', 'de') !== 'My machines');
$is('with what the bot puts in', $save('ask_stop', ':name off? :name!')[0] === 200 && Bot::say('ask_stop', 'en', ['name' => 'A:name']) === 'A:name off? A:name!', Bot::say('ask_stop', 'en', ['name' => 'A:name']));
$is('commands by their own names', $save('hello', 'Use /servers')[0] === 200 && $ask($admin, 'PUT', "$base/commandrules", ['rules' => array_replace_recursive(array_fill_keys(Bot::COMMANDS, ['on' => true, 'roles' => [], 'channels' => []]), ['servers' => ['name' => 'mine']])])[0] === 200 && Bot::say('hello', 'en') === 'Use /mine', Bot::say('hello', 'en'));
$ask($admin, 'PUT', "$base/commandrules", ['rules' => array_fill_keys(Bot::COMMANDS, ['on' => true, 'roles' => [], 'channels' => []])]);
$is('mentions nobody', $save('failed', 'Hi @everyone <@'.$H.'>')[0] === 200 && ! preg_match('/@everyone|<@/', Bot::say('failed', 'en')), Bot::say('failed', 'en'));
$is('a name stays one line', $save('refresh', "Look\n again ")[0] === 200 && Bot::say('refresh', 'en') === 'Look again', Bot::say('refresh', 'en'));
$is('a name is short', mb_strlen($find($save('refresh', str_repeat('x', 90))[1], 'refresh')['own']) === 45);
$is('a sentence not without end', $save('failed', str_repeat('x', 700))[0] === 422);
$is('the number stays in', $save('link_text', 'Come in')[0] === 422 && $save('link_text', 'Enter :number, :minutes min')[0] === 200);
foreach (['c_help', 'o_server', 'they_say', 'nothing_like_it'] as $name) {
    $is("not $name", $save($name, 'x')[0] === 404);
}
$slow();

$part('all of them at their longest');
// Every text as long as it may be: the pretended Zrzur refuses what the real one would.
foreach (array_merge(...array_values($list()['groups'])) as $one) {
    $long = $one['short'] ? str_repeat('W', 45) : ($one['name'] === 'link_text' ? ':number ' : '').implode(' ', array_map(fn (string $part): string => ":$part", $one['parts'])).' '.str_repeat('w', $one['most'] - 60);
    DB::table('zrzurbot_texts')->updateOrInsert(['bot' => 0, 'language' => 'en', 'name' => $one['name']], ['text' => $long]);
}
Texts::forget();
foreach (['help', 'servers', 'status', 'link'] as $name) {
    $is("/$name", is_array($got = $command($A, $name)) && ($got['content'] ?? '').json_encode($got['embeds'] ?? []) !== '[]', $got);
    $slow();
}
// A schedule, so that the list of them has a line to choose from.
$timed = Pterodactyl\Models\Schedule::forceCreate(['server_id' => Pterodactyl\Models\Server::where('name', 'Survival')->value('id'), 'name' => 'long', 'cron_day_of_week' => '*', 'cron_month' => '*', 'cron_day_of_month' => '*', 'cron_hour' => '3', 'cron_minute' => '0', 'is_active' => false]);
foreach (['server', 'console', 'players', 'backup', 'schedule'] as $name) {
    $is("/$name", is_array($got = $command($A, $name, ['server' => 'Survival'])) && ($got['content'] ?? '').json_encode($got['embeds'] ?? []) !== '[]', $got);
    $slow();
}
$timed->delete();
$is('Zrzur took all of it', ($zrzur('wrong') ?? []) === [], $zrzur('wrong'));

$part('back');
$is('one', $find($save('your_servers', '')[1], 'your_servers')['own'] === null && Bot::say('your_servers', 'en') === 'Your servers');
$is('the same as the first is no own one', $save('your_servers', 'Your servers')[0] === 200 && DB::table('zrzurbot_texts')->where('name', 'your_servers')->doesntExist());
$save('failed', 'Ach', 'de');
$is('one language', $ask($admin, 'DELETE', "$base/texts", ['language' => 'en', 'all' => false])[1]['counts'] === ['de' => 1] && Bot::say('failed', 'de') === 'Ach');
$is('all', $ask($admin, 'DELETE', "$base/texts", ['language' => 'en', 'all' => true])[1]['counts'] === [] && Bot::say('failed', 'de') !== 'Ach');

$part('to oneself');
$test = fn (string $name, string $text): array => $ask($admin, 'POST', "$base/texts/test", compact('name', 'text') + ['language' => 'en']);
$before = count($zrzur('messages'));
$is('sent', ($got = $test('ask_stop', 'Really :name?'))[0] === 200, $got);
$is('as it will read', array_last($zrzur('messages'))['content'] === 'Really Survival?' && count($zrzur('messages')) === $before + 1, array_last($zrzur('messages')));
$is('nothing is stored', DB::table('zrzurbot_texts')->doesntExist());
$mine = Link::query()->where('user_id', $admin->id)->first();
$mine->delete();
$is('nobody to send it to', $test('ask_stop', 'x')[0] === 409 && $list()['me'] === false);
Link::query()->forceCreate($mine->getAttributes());

$part('the line under every card');
$look = fn (array $some): array => $ask($admin, 'PUT', "$base/look", $some + ['name' => '', 'colour' => '', 'language' => 'en', 'fixed' => false, 'owners' => false, 'channels' => []]);
$is('saved', ($got = $look(['foot' => 'shop.example @everyone']))[0] === 200 && str_starts_with($got[1]['look']['foot'], 'shop.example'), $got[1]['look'] ?? $got);
$is('it stands there', str_starts_with(($got = $command($A, 'server', ['server' => 'Survival']))['embeds'][0]['footer']['text'] ?? '', 'shop.example'), $got);
$is('it calls nobody', ! str_contains($got['embeds'][0]['footer']['text'] ?? '', '@everyone'));
$is('under what stands there already', substr_count(($got = $command($A, 'help'))['embeds'][0]['footer']['text'] ?? '', "\n") === 1, $got);
$is('left out, it stays', $look([])[1]['look']['foot'] !== '');
$is('and away', $look(['foot' => ''])[1]['look']['foot'] === '' && ! isset($command($A, 'server', ['server' => 'Survival'])['embeds'][0]['footer']));

$is('Zrzur would have taken everything', ($zrzur('wrong') ?? []) === [], $zrzur('wrong'));
printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
