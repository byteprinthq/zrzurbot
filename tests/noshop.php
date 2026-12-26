<?php

// Shop is switched off: the bot works and says nothing about it. It is switched off before this program starts the panel, and on again at the end.

$had = is_dir('/app/extensions/shop');
if ($had) {
    register_shutdown_function(static fn () => print shell_exec('cd /app && php artisan p:extension:enable shop 2>&1 | tail -1'));
    shell_exec('cd /app && php artisan p:extension:disable shop 2>&1');
}

use ZrzurBot\Bot;
use ZrzurBot\Commands;
use ZrzurBot\Note;
use ZrzurBot\Shopping;

require __DIR__.'/stage.php';

$base = '/api/admin/extensions/zrzurbot';
$part('without Shop');
$is('it is not there', ! Shopping::there());
$is('no command of it', array_intersect(Shopping::COMMANDS, array_column(Commands::all(), 'name')) === []);
$state = $ask($admin, 'GET', "$base/state")[1];
$is('not on the page', array_intersect(Shopping::COMMANDS, array_keys($state['command_rules'])) === [] && $state['buyers'] === null, $state['command_rules']);
$is('nor among the words', ! isset($ask($admin, 'GET', "$base/texts?language=en")[1]['groups']['shop']));
$home = $ask($admin, 'GET', "$base/home");
$is('nor on the first page', $home[0] === 200 && $home[1]['shop'] === null && $home[1]['begin']['products'] === null, $home);
$is('nor as a button', array_intersect(['shop', 'wallet', 'orders', 'product'], array_keys($ask($admin, 'GET', "$base/notes")[1]['kinds'])) === []);
$is('nor in /help', ! str_contains($says($command($A, 'help')), '/shop'));
$is('nor where the rights stand', array_intersect(Shopping::COMMANDS, array_keys($ask($admin, 'POST', "$base/access", ['rules' => $state['command_rules'], 'as' => [], 'person' => null])[1]['names'] ?? ['shop' => 1])) === []);
$note = Note::query()->create(['own_id' => null, 'channel_id' => ROOM, 'title' => 'Old', 'text' => 'x', 'colour' => '', 'image' => '', 'roles' => [], 'public' => false, 'channels' => [],
    'buttons' => [['kind' => 'shop', 'label' => '', 'style' => 'Primary', 'value' => ''], ['kind' => 'servers', 'label' => '', 'style' => 'Secondary', 'value' => '']]]);
$is('an old message keeps its other buttons', $buttons($note->message()) === ["f:$note->id:1"], $note->message());
foreach (['bs', 'bw', 'bo', "f:$note->id:0", 'bw:a:stripe', 'bn'] as $old) {
    $got = $click($A, $old);
    $is("an old button is answered: $old", $got['type'] !== 'Modal' && str_contains($says($got), Bot::say('not_there', 'en')), $got);
}
$got = $command($A, 'shop');
$is('an old command too', str_contains($says($got), Bot::say('not_there', 'en')), $got);
$note->delete();
$is('the rest works', str_contains($says($command($A, 'servers')), 'Survival'));

printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
