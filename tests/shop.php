<?php

// The shop in the chat: the real extension Shop with its real books, against the pretended Zrzur. No server is made: orders are set to running by hand.

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Shop\Book;
use Shop\Order;
use Shop\Price;
use Shop\Product;
use Shop\Shop;
use Shop\TopUp;
use ZrzurBot\Bot;
use ZrzurBot\Buyers;
use ZrzurBot\Commands;
use ZrzurBot\Shopping;

require __DIR__.'/stage.php';

if (! Shopping::there()) {
    exit("WRONG Shop is not installed on this panel\n0 fine, 1 wrong\n");
}
// By their full names: "Shop" alone is the class here.
Queue::fake([\Shop\MakeServer::class]);
$base = '/api/admin/extensions/zrzurbot';
$creative = Server::query()->where('name', 'Creative')->firstOrFail();
$people = [$admin->id, $helper->id, $stranger->id];
$tidy = function () use ($people): void {
    // Everything these three did, so that the clock of Shop finds no order of theirs.
    $orders = DB::table('shop_orders')->whereIn('user_id', $people)->orWhereIn('payer_id', $people)->pluck('id');
    DB::table('shop_lines')->whereIn('user_id', $people)->delete();
    foreach (['shop_requests', 'shop_presses', 'shop_claims', 'shop_payments', 'shop_wallets', 'shop_codes'] as $table) {
        Illuminate\Support\Facades\Schema::hasTable($table) && Illuminate\Support\Facades\Schema::hasColumn($table, 'user_id') && DB::table($table)->whereIn('user_id', $people)->delete();
    }
    DB::table('shop_codes')->whereIn('by_id', $people)->delete();
    DB::table('shop_orders')->whereIn('id', $orders)->delete();
    $products = DB::table('shop_products')->where('name', 'like', 'zbot %')->pluck('id');
    DB::table('shop_prices')->whereIn('product_id', $products)->delete();
    DB::table('shop_products')->whereIn('id', $products)->delete();
};
$tidy();
$owner = $creative->owner_id;
register_shutdown_function(function () use ($tidy, $creative, $owner): void {
    $tidy();
    DB::table('servers')->where('id', $creative->id)->update(['owner_id' => $owner]);
    Buyers::set('');
    DB::table('zrzurbot_buyers')->delete();
});
DB::table('allocations')->where('ip', '192.0.2.77')->whereNull('server_id')->delete();
foreach (range(25_000, 25_004) as $port) {
    Allocation::query()->forceCreate(['node_id' => $creative->node_id, 'ip' => '192.0.2.77', 'port' => $port]);
}
$eggs = [$creative->egg_id, Egg::query()->where('id', '!=', $creative->egg_id)->value('id')];
$make = function (string $name, array $with, array $prices) use ($creative, $eggs): Product {
    $one = Product::query()->create($with + ['name' => "zbot $name", 'about' => 'For **friends** @everyone', 'eggs' => $eggs, 'nodes' => [$creative->node_id], 'memory' => 64, 'disk' => 64, 'cpu' => 10, 'ports' => 1, 'databases' => 0, 'backups' => 0,
        'sale' => 0, 'visible' => true, 'position' => 0, 'version' => 1]);
    foreach ($prices as $n => $price) {
        Price::query()->create($price + ['product_id' => $one->id, 'renew' => null, 'trial' => false, 'position' => $n]);
    }

    return $one->refresh()->load('prices');
};
$small = $make('small', [], [['unit' => 'month', 'count' => 1, 'first' => 500], ['unit' => 'month', 'count' => 3, 'first' => 1200]]);
$large = $make('large', ['memory' => 128], [['unit' => 'month', 'count' => 1, 'first' => 900]]);
$give = fn (int $amount) => Book::hold($helper->id, fn ($wallet) => Book::move($wallet, $amount, 'given', 'zbot:'.bin2hex(random_bytes(6))));
$balance = fn ($user): int => Shop::wallet($user, 1, 1)['balance'];
$press = function (array $message, string $start) use ($buttons): string {
    return array_find($buttons($message), fn (string $id): bool => str_starts_with($id, $start)) ?? '';
};
$fresh = fn () => array_map(fn (string $who) => RateLimiter::clear("zrzurbot:shop:$who"), [$A, $H, $S]);

$part('there or not');
$names = array_column(Commands::all(), 'name');
$is('five commands', array_diff(Shopping::COMMANDS, $names) === [], $names);
$is('the page knows them', array_diff(Shopping::COMMANDS, array_keys($ask($admin, 'GET', "$base/state")[1]['command_rules'])) === []);
$is('help names them', str_contains($says($command($H, 'help')), '/shop') && ! str_contains($says($command($H, 'help')), '/sales') && str_contains($says($command($A, 'help')), '/sales'), $says($command($H, 'help')));
$is('only for connected people', $press($got = $command($N, 'shop'), 'bs:') === '', $got);

$part('buying');
$got = $command($H, 'shop');
$is('only for this person', $got['ephemeral'] === true);
$is('both are in the list', in_array((string) $small->id, $menu($got), true) && in_array((string) $large->id, $menu($got), true), $got);
$got = $click($H, 'bs:p', [(string) $small->id]);
$is('mentions nobody', ! str_contains($says($got), '@everyone'), $got);
$is('both must be chosen first', $press($got, 'bs:n') === '' && count($got['components']) === 3, $got);
$got = $click($H, "bs:c:$small->id:0", [(string) $small->prices[0]->id]);
$got = $click($H, "bs:e:$small->id:{$small->prices[0]->id}", [(string) $eggs[0]]);
$order = $press($got, 'bs:n');
$is('then it can be ordered', $order === "bs:n:{$small->prices[0]->id}:$eggs[0]", $buttons($got));
$got = $click($H, $order);
$is('a form at once', $got['type'] === 'Modal' && $got['modal']['custom_id'] === $order, $got);
$got = $form($H, $order, ['name' => 'Zbot house']);
$is('without money: what is missing, and no way to pay', $press($got, 'bs:y') === '' && $press($got, 'bw:t') !== '' && str_contains($says($got), Shop::money(500, 'en')), $got);
$give(2000);
$got = $form($H, $order, ['name' => 'Zbot house']);
$yes = $press($got, 'bs:y');
$is('nothing is paid by looking', $yes !== '' && $balance($helper) === 2000 && str_contains($says($got), Shop::money(1500, 'en')), $got);
$is('the button names the price', str_contains(json_encode($got['components']), Shop::money(500, 'en')), $got);
$is('somebody else cannot press it', $press($click($S, $yes), 'bo:o') === '' && $balance($helper) === 2000 && Shop::orders($stranger) === []);
$got = $click($H, $yes);
$is('bought', $balance($helper) === 1500 && count($mine = Shop::orders($helper)) === 1 && $mine[0]['name'] === 'Zbot house' && $mine[0]['auto'] === false, $got);
$again = $click($H, $yes);
$is('pressed twice, paid once', $balance($helper) === 1500 && count(Shop::orders($helper)) === 1 && $press($again, 'bo:o') === $press($got, 'bo:o'), $again);
$id = $mine[0]['id'];
// Before the clock of Shop makes a real server for it.
DB::table('servers')->where('id', $creative->id)->update(['owner_id' => $helper->id]);
DB::table('shop_orders')->where('id', $id)->update(['status' => Order::ACTIVE, 'server_id' => $creative->id, 'ends_at' => time() + 86_400 * 20]);

$part('an offer that is no longer true');
$got = $form($H, $order, ['name' => 'Second']);
$yes = $press($got, 'bs:y');
DB::table('shop_prices')->where('id', $small->prices[0]->id)->update(['first' => 700]);
$got = $click($H, $yes);
$is('is shown again, and not paid', $balance($helper) === 1500 && ($new = $press($got, 'bs:y')) !== '' && $new !== $yes && str_contains($says($got), Shop::money(700, 'en')), $got);
$is('an old one has an end', ($got = $click($H, 'bs:y:'.str_repeat('a', 20))) && $balance($helper) === 1500 && $press($got, 'bo:o') === '', $got);
$is('what is kept is not readable', ! str_contains((string) Illuminate\Support\Facades\Cache::get("zrzurbot:offer:$H:".explode(':', $new)[2]), 'Second'));
foreach ([
    'sold out meanwhile' => [fn () => DB::table('shop_products')->where('id', $small->id)->update(['stock' => 0]), fn () => DB::table('shop_products')->where('id', $small->id)->update(['stock' => null])],
    'hidden meanwhile' => [fn () => DB::table('shop_products')->where('id', $small->id)->update(['visible' => false]), fn () => DB::table('shop_products')->where('id', $small->id)->update(['visible' => true])],
    'larger or smaller meanwhile' => [fn () => DB::table('shop_products')->where('id', $small->id)->update(['memory' => 32]), fn () => DB::table('shop_products')->where('id', $small->id)->update(['memory' => 64])],
    'wallet spent meanwhile' => [fn () => Book::hold($helper->id, fn ($wallet) => Book::move($wallet, -1500, 'taken', 'zbot:'.bin2hex(random_bytes(6)))), fn () => $give(1500)],
] as $what => [$before, $after]) {
    $fresh();
    $yes = $press($form($H, $order, ['name' => 'Third']), 'bs:y');
    $count = Order::query()->count();
    $before();
    $had = $balance($helper);
    $got = $click($H, $yes);
    $is("$what: not bought", $yes !== '' && $balance($helper) === $had && Order::query()->count() === $count && $says($got) !== '', $got);
    $after();
}
$is('another account for the same chat person cannot use the offer', (function () use ($form, $click, $press, $order, $H, $helper, $stranger, $balance): bool {
    $yes = $press($form($H, $order, ['name' => 'Fourth']), 'bs:y');
    ZrzurBot\Link::query()->where('user_id', $stranger->id)->delete();
    ZrzurBot\Link::query()->where('zrzur_id', $H)->update(['user_id' => $stranger->id]);
    $had = [$balance($helper), $balance($stranger)];
    $click($H, $yes);
    $same = $had === [$balance($helper), $balance($stranger)] && Shop::orders($stranger) === [];
    ZrzurBot\Link::query()->where('zrzur_id', $H)->update(['user_id' => $helper->id]);
    ZrzurBot\Link::query()->create(['user_id' => $stranger->id, 'zrzur_id' => '01PERS0N0000000000000000SS', 'name' => 'pixel']);

    return $same;
})());
$fresh();

$part('orders');
$got = $command($H, 'orders');
$is('in the list', $menu($got) === [(string) $id], $got);
$got = $click($H, 'bo:o', [(string) $id]);
$is('what can be done', $press($got, 'bo:r') !== '' && $press($got, 'bo:l') !== '' && $press($got, 'bo:a') !== '', $buttons($got));
$is('not for others', $press($click($S, "bo:o:$id"), 'bo:r') === '' && $press($click($A, "bo:o:$id"), 'bo:r') === '');
foreach (["bo:r:$id", "bo:l:$id", "bo:a:$id:1", "bo:c:$id", "bo:t:$id:y"] as $foreign) {
    $click($S, $foreign);
}
$is('nor changed by them', Shop::order($helper, $id)['auto'] === false && Shop::order($helper, $id)['status'] === Order::ACTIVE);
$got = $click($H, "bo:a:$id:1");
$is('renews by itself', Shop::order($helper, $id)['auto'] === true && $press($got, "bo:a:$id:0") !== '', $got);
$click($H, "bo:a:$id:0");
$was = $balance($helper);
$got = $click($H, "bo:r:$id");
$ends = Shop::order($helper, $id)['ends_at'];
$is('renewing says what it costs first', $balance($helper) === $was && $press($got, 'bo:y') !== '', $got);
$got = $click($H, $press($got, 'bo:y'));
$is('renewed', $balance($helper) < $was && Shop::order($helper, $id)['ends_at'] > $ends, $got);
$got = $click($H, "bo:l:$id");
$is('the larger plan', $menu($got) === [(string) $large->prices[0]->id], $got);
$got = $click($H, "bo:g:$id", [(string) $large->prices[0]->id]);
$is('also with its price first', $press($got, 'bo:y') !== '' || $press($got, 'bw:t') !== '', $got);
$fresh();

$part('presents');
$give(3000);
$was = $balance($helper);
$got = $click($H, "bs:g:{$large->prices[0]->id}");
$got = $click($H, $press($got, 'bs:y'));
$is('paid, and the code is not simply shown', $balance($helper) === $was - 900 && ($show = $press($got, 'bo:c')) !== '', $got);
$present = (int) explode(':', $show)[2];
$code = (string) Shop::order($helper, $present)['present'];
$is('only when asked for', ! str_contains($says($got), $code) && str_contains($says($got = $click($H, $show)), $code) && $got['ephemeral'] !== false, $got);
$is('not for the team', ! str_contains($says($command($A, 'customer', ['person' => $H])), $code));
$got = $form($S, 'bw:r', ['code' => $code]);
$pick = array_find(array_merge([], ...array_map(fn ($row) => $row['components'], $got['components'] ?? [])), fn ($one): bool => str_starts_with($one['custom_id'] ?? '', 'bw:v'))['custom_id'] ?? '';
$is('the other one can choose a game', $pick !== '' && ! str_contains(json_encode($got), $code), $got);
$got = $click($S, $pick, [(string) $eggs[0]]);
$is('and name it', ($got['modal']['custom_id'] ?? '') === "$pick:$eggs[0]", $got);
$got = $form($S, "$pick:$eggs[0]", ['name' => 'My present']);
$is('it is theirs', (Shop::orders($stranger)[0]['name'] ?? '') === 'My present', $got);
DB::table('shop_orders')->where('user_id', $stranger->id)->update(['status' => Order::ENDED]);
$got = $click($H, "bs:g:{$large->prices[0]->id}");
$got = $click($H, $press($got, 'bs:y'));
$back = $press($got, 'bo:t');
$was = $balance($helper);
$is('taking back asks first', $press($got = $click($H, $back), "$back:y") !== '' && $balance($helper) === $was, $got);
$click($H, "$back:y");
$is('and gives the money back', $balance($helper) === $was + 900);
$click($H, "$back:y");
$is('once', $balance($helper) === $was + 900);
$fresh();

$part('the wallet and the team');
$is('the lines', str_contains($says($got = $command($H, 'wallet')), Shop::money($balance($helper), 'en')), $got);
foreach (['x', '-5', '0', '1.234', '99999999999'] as $wrongly) {
    $is("no amount: $wrongly", TopUp::query()->where('user_id', $helper->id)->count() === 0 && $form($H, 'bw:q', ['amount' => $wrongly, 'note' => 'n']) && TopUp::query()->where('user_id', $helper->id)->count() === 0);
}
$got = $form($H, 'bw:q', ['amount' => '٥٫٥٠', 'note' => 'Transfer <@'.$A.'>']);
$is('"I have paid", with Arabic digits', ($asked = TopUp::query()->where('user_id', $helper->id)->first())?->amount === 550, $got);
$got = $command($A, 'sales');
$is('the team sees that somebody waits', $press($got, 'bn:r') !== '' && $press($got, 'bn:g') !== '', $got);
$got = $click($A, 'bn:r');
$is('who and how much', in_array((string) $asked->id, $menu($got), true) && str_contains($says($got), 'zbothelper') && ! str_contains($says($got), '<@'), $got);
$got = $click($A, 'bn:q', [(string) $asked->id]);
$was = $balance($helper);
$form($S, "bn:y:$asked->id", ['amount' => '5.5', 'answer' => '']);
$is('nobody else confirms', $balance($helper) === $was);
$form($A, "bn:y:$asked->id", ['amount' => '5.5', 'answer' => '']);
$is('confirmed', $balance($helper) === $was + 550);
$form($A, "bn:y:$asked->id", ['amount' => '5.5', 'answer' => '']);
$is('once', $balance($helper) === $was + 550);
$is('numbers not for others', ! str_contains($says($command($H, 'sales')), 'zbot small') && ! str_contains($says($command($H, 'customer', ['person' => $S])), 'My present'));
$got = $command($A, 'customer', ['person' => $H]);
$is('one customer', str_contains($says($got), 'Creative') && $press($got, "bt:c:$helper->id") !== '', $got);
$is('without the right, no word about who has an account', $says($command($H, 'customer', ['person' => $S])) === $says($command($H, 'customer', ['person' => $N])) && $says($click($H, "bt:o:$admin->id")) === $says($click($H, 'bt:o:999999')));
$is('only the asker sees it', $command($A, 'customer', ['person' => $H])['ephemeral'] === true && $command($A, 'sales')['ephemeral'] === true);
$is('somebody without an account', $press($command($A, 'customer', ['person' => $N]), 'bt:c') === '');
$was = $balance($helper);
$form($A, "bt:c:$helper->id", ['amount' => '-1', 'reason' => 'Test']);
$is('credit taken', $balance($helper) === $was - 100);
$form($S, "bt:c:$helper->id", ['amount' => '100', 'reason' => 'Test']);
$is('not by others', $balance($helper) === $was - 100);
$got = $form($A, 'bn:g', ['amount' => '2', 'uses' => '1']);
$is('a gift code', preg_match('/`([^`]+)`/', $says($got), $found) === 1, $got);
$was = $balance($stranger);
$form($S, 'bw:r', ['code' => $found[1] ?? '']);
$is('works', $balance($stranger) === $was + 200);
$form($S, 'bw:r', ['code' => $found[1] ?? '']);
$is('once', $balance($stranger) === $was + 200);
$is('a discount code', preg_match('/`([^`]+)`/', $says($got = $form($A, 'bn:d', ['percent' => '20', 'uses' => '3', 'days' => '7'])), $found) === 1, $got);
$is('not from others', preg_match('/`([^`]+)`/', $says($got = $form($S, 'bn:g', ['amount' => '2', 'uses' => '1']))) === 0, $got);
$is('the books are right', Book::check() === [], Book::check());
$fresh();

$part('the role for buyers');
DB::table('zrzurbot_buyers')->delete();
store(function (array &$all): void { $all['assign'] = true; $all['member_roles'] = []; });
$worn = fn (string $who): array => store(fn (array &$all) => $all['member_roles'][$who] ?? []);
$is('only a role that may be given', $ask($admin, 'PUT', "$base/buyers", ['role' => '01R0LE0000000000000000NONE'])[0] === 422);
$is('administrators only', $ask($helper, 'PUT', "$base/buyers", ['role' => ROLE])[0] === 403);
$is('set', ($got = $ask($admin, 'PUT', "$base/buyers", ['role' => ROLE]))[0] === 200 && $got[1]['buyers']['role'] === ROLE, $got);
Buyers::round();
$is('who has a running server', $worn($H) === [ROLE] && $worn($S) === [] && $worn($A) === [], [$worn($H), $worn($S), Bot::text('buyers_problem')]);
$is('and then there is nothing to do', ! Buyers::due());
DB::table('shop_orders')->where('id', $id)->update(['status' => Order::ENDED]);
Event::dispatch(new \Shop\Events\OrderSuspended($id, $helper->id, null));
$is('an event is enough', Buyers::due());
Buyers::round();
$is('it is taken back', $worn($H) === []);
store(function (array &$all) use ($S): void { $all['member_roles'][$S] = [ROLE]; });
DB::table('zrzurbot_buyers')->update(['checked_at' => null]);
Buyers::round();
$is('not what somebody else gave', $worn($S) === [ROLE]);
DB::table('shop_orders')->where('id', $id)->update(['status' => Order::ACTIVE]);
Buyers::again($helper->id);
Buyers::round();
$ask($admin, 'PUT', "$base/buyers", ['role' => '']);
$has = $worn($H);
Buyers::round();
$is('switched off, everybody loses it', $has === [ROLE] && $worn($H) === [], $has);
store(function (array &$all): void { $all['assign'] = false; });
$ask($admin, 'PUT', "$base/buyers", ['role' => ROLE]);
Buyers::round();
$is('the page says when the bot may not', $ask($admin, 'GET', "$base/state")[1]['buyers']['problem'] === 'role_may_not', Bot::text('buyers_problem'));

$part('posts');
$got = $ask($admin, 'GET', "$base/notes")[1];
$is('buttons for the shop', isset($got['kinds']['shop'], $got['kinds']['product']) && in_array((string) $small->id, array_column($got['products'], 'id'), true), $got['kinds']);

$part('the first page');
$got = $ask($admin, 'GET', "$base/home");
$is('what was sold', $got[0] === 200 && $got[1]['shop']['products'] >= 2 && $got[1]['begin']['products'] === true && $got[1]['shop']['orders'] >= 3, $got[1]);
$is('what is broken', in_array('buyers', array_column($got[1]['problems'], 'kind'), true), $got[1]['problems']);
$is('administrators only', $ask($helper, 'GET', "$base/home")[0] === 403);

printf("%d fine, %d wrong.\n", $good, $bad);
exit($bad ? 1 : 0);
