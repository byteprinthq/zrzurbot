<?php

declare(strict_types=1);

namespace ZrzurBot;

use Carbon\CarbonInterval;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Shop\Shop;

/**
 * The extension Shop in the chat, when it is there. Every price, right and payment is Shop's own matter: this only asks its public class and shows
 * the answer. What somebody is about to pay for is kept under a key for a quarter of an hour, with the mark of the offer they saw. That key is also the
 * key of the press, so pressing twice pays once.
 */
final class Shopping
{
    /** The commands that need Shop. The last two are for its team. */
    public const array COMMANDS = ['shop', 'wallet', 'orders', 'customer', 'sales'];

    /** Beginnings of button names, and the command whose switch and limits hold for them. */
    public const array CLICKS = ['bs' => 'shop', 'bw' => 'wallet', 'bo' => 'orders', 'bt' => 'customer', 'bn' => 'sales'];

    private const int MOST = 25;

    private const int LIFE = 900;

    public function __construct(private readonly Cards $cards, private readonly User $user, private readonly string $zrzur, private readonly string $language) {}

    public static function there(): bool
    {
        // An older one without its public class, or without a version, is as good as none.
        return app(ExtensionRepository::class)->enabled()->has('shop') && class_exists(Shop::class) && defined(Shop::class.'::VERSION') && Shop::VERSION >= 1;
    }

    /** Buttons that lead into the shop. */
    public static function sells(string $kind): bool
    {
        return in_array($kind, ['shop', 'wallet', 'orders', 'product'], true);
    }

    /** Whether Shop came or went since the commands and messages in the chat were written. */
    public static function changed(): bool
    {
        return Bot::panel()->get('shop_there') !== self::there();
    }

    /** Every bot offers the shop, or falls silent about it. */
    public static function follow(): void
    {
        foreach ([null, ...Own::more()->orderBy('id')->get()] as $own) {
            Own::as($own, static function () use ($own): void {
                if (Bot::ready() && $own?->runs() !== false) {
                    rescue(static fn () => Bot::text('commands') === Commands::mark() ? null : Commands::register(), report: false);
                    rescue(Note::again(...), report: false);
                }
            });
        }
        Bot::panel()->set('shop_there', self::there());
    }

    /** What an administrator can put a button for. @return list<array<string, mixed>> */
    public static function products(User $user): array
    {
        return rescue(static fn (): array => Shop::products($user), [], false);
    }

    /** What this person can do in the shop, for /help. @return array<string, bool> */
    public static function commands(User $user): array
    {
        if (! self::there()) {
            return [];
        }
        $rights = rescue(static fn (): array => Shop::rights($user), [], false);

        return ['shop' => true, 'wallet' => true, 'orders' => true, 'customer' => in_array('customers', $rights, true), 'sales' => in_array('sales', $rights, true)];
    }

    /** Whether this press opens a form. A form can only be the first answer, so it is built without asking anybody. */
    public static function form(string $id): bool
    {
        return preg_match('~^(bs:n|bw:[arqv]|bt:c|bn:[gdyn])(:|$)~', $id) === 1;
    }

    /** @return array<string, mixed> the first screen of a command */
    public function open(string $command, ?User $who = null): array
    {
        return $this->safely(fn (): array => match ($command) {
            'shop' => $this->shop(), 'wallet' => $this->wallet(), 'orders' => $this->orders(), 'sales' => $this->sales(),
            'customer' => $this->customer($who),
            default => throw new Refused('unknown'),
        });
    }

    /** @return array<string, mixed> what a button or a list leads to */
    public function press(string $id, string $chosen = ''): array
    {
        [$place, $what, $a, $b, $c] = explode(':', $id) + ['', '', '', '', ''];
        $number = ctype_digit($chosen) ? (int) $chosen : 0;

        return $this->safely(fn (): array => match ("$place:$what") {
            'bs:' => $this->shop(),
            'bs:p' => $this->product($a === '' ? $number : (int) $a, (int) $b, (int) $c),
            'bs:c' => $this->product((int) $a, $number, (int) $b),
            'bs:e' => $this->product((int) $a, (int) $b, $number),
            'bs:g' => $this->offer(['kind' => 'buy', 'ask' => ['price' => (int) $a, 'present' => true]]),
            'bs:y', 'bo:y' => $this->agree($a),
            'bw:' => $this->wallet(),
            'bw:t' => $this->ways(),
            'bo:' => $this->orders(),
            'bo:z' => $this->orders(true),
            'bo:o' => $this->order($a === '' ? $number : (int) $a),
            'bo:r' => $this->renewal((int) $a),
            'bo:w' => $this->renewal((int) $a, $number),
            'bo:a' => $this->order(Shop::auto($this->user, (int) $a, $b === '1')['id']),
            'bo:l' => $this->larger((int) $a),
            'bo:g' => $this->larger((int) $a, $number),
            'bo:c' => $this->code((int) $a),
            'bo:t' => $this->takeBack((int) $a, $b === 'y'),
            'bt:o' => $this->customer(User::query()->find((int) $a)),
            'bn:q' => $this->request($number),
            'bn:' => $this->sales(),
            'bn:r' => $this->requests(),
            default => throw new Refused('unknown'),
        });
    }

    /** @return array<string, mixed> the form behind a button */
    public function ask(string $id, string $chosen = ''): array
    {
        self::there() ?: throw new Refused('not_there');
        [$place, $what, $a, $b] = explode(':', $id) + ['', '', '', ''];
        $field = fn (string $name, string $word, int $most, bool $needed = true, bool $long = false): array => ['type' => 'Field', 'label' => Text::cut($this->cards->say($word), 45),
            'component' => ['type' => 'TextInput', 'custom_id' => $name, 'style' => $long ? 'Paragraph' : 'Short', 'max_length' => $most, 'required' => $needed]];
        [$title, $fields] = match ("$place:$what") {
            'bs:n' => ['shop_order', [$field('name', 'shop_server_name', 40), $field('code', 'shop_discount', 60, false)]],
            'bw:a' => ['shop_top_up', [$field('amount', 'shop_amount', 12)]],
            'bw:q' => ['shop_paid', [$field('amount', 'shop_amount', 12), $field('note', 'shop_paid_note', 300, false, true)]],
            'bw:r' => ['shop_redeem', [$field('code', 'shop_code', 60)]],
            'bw:v' => ['shop_open_present', [$field('name', 'shop_server_name', 40)]],
            'bt:c' => ['shop_credit', [$field('amount', 'shop_credit_amount', 12), $field('reason', 'shop_reason', 200)]],
            'bn:y' => ['shop_confirm', [$field('amount', 'shop_arrived_amount', 12), $field('answer', 'shop_answer', 200, false)]],
            'bn:n' => ['shop_refuse', [$field('answer', 'shop_answer', 200)]],
            'bn:g' => ['shop_new_gift', [$field('amount', 'shop_amount', 12), $field('uses', 'shop_uses', 5)]],
            'bn:d' => ['shop_new_discount', [$field('percent', 'shop_percent', 3), $field('uses', 'shop_uses', 5), $field('days', 'shop_days', 4, false)]],
            default => throw new Refused('unknown'),
        };

        // What was chosen from a list goes with the form.
        return ['type' => 'Modal', 'modal' => ['custom_id' => $what === 'v' && $b === '' ? "$place:$what:$a:$chosen" : $id, 'title' => Text::cut($this->cards->say($title), 45), 'components' => $fields]];
    }

    /**
     * A form that was sent.
     *
     * @param  array<string, string|null>  $said
     * @return array<string, mixed>
     */
    public function sent(string $id, array $said, string $press): array
    {
        [$place, $what, $a, $b] = explode(':', $id) + ['', '', '', ''];
        $press = "zrzurbot:$press";

        return $this->safely(fn (): array => match ("$place:$what") {
            'bs:n' => $this->offer(['kind' => 'buy', 'ask' => ['price' => (int) $a, 'egg' => (int) $b, 'name' => (string) ($said['name'] ?? ''), 'code' => $said['code'] ?? null, 'auto' => false]]),
            'bw:a' => $this->pay($a, $this->amount($said['amount'] ?? null), $press),
            'bw:q' => $this->paid($this->amount($said['amount'] ?? null), (string) ($said['note'] ?? ''), $press),
            'bw:r' => $this->redeem((string) ($said['code'] ?? ''), $press),
            'bw:v' => $this->unwrap($a, (int) $b, (string) ($said['name'] ?? '')),
            'bt:c' => $this->credit((int) $a, $this->amount($said['amount'] ?? null, true), (string) ($said['reason'] ?? ''), $press),
            'bn:y' => $this->decide((int) $a, $this->amount($said['amount'] ?? null), (string) ($said['answer'] ?? '')),
            'bn:n' => $this->decide((int) $a, null, (string) ($said['answer'] ?? '')),
            'bn:g' => $this->newCode(['kind' => 'gift', 'amount' => $this->amount($said['amount'] ?? null), 'uses' => $this->whole($said['uses'] ?? null)]),
            'bn:d' => $this->newCode(['kind' => 'discount', 'percent' => $this->whole($said['percent'] ?? null), 'uses' => $this->whole($said['uses'] ?? null)]
                + (($said['days'] ?? null) === null ? [] : ['ends_at' => time() + 86_400 * min(3650, $this->whole($said['days']))])),
            default => throw new Refused('unknown'),
        });
    }

    /** Shop asks this itself with everything it does. This is for what is looked up here before it. */
    private function needs(string $right): void
    {
        in_array($right, Shop::rights($this->user), true) || throw new \Shop\Refused('right');
    }

    /** A no of Shop is a sentence for the person, in their language. @param Closure(): array<string, mixed> $work */
    private function safely(Closure $work): array
    {
        self::there() ?: throw new Refused('not_there');
        try {
            return $work();
        } catch (\Shop\Refused $no) {
            return Cards::message(Text::cut(Text::quiet($no->say($this->language)), 1500), Cards::rows($no->word === 'short' ? [$this->cards->button('bw:t', 'shop_top_up', 'Primary'), $this->cards->button('bw', 'shop_wallet')] : [$this->cards->button('bw', 'shop_wallet')]));
        }
    }

    /** @return array<string, mixed> */
    private function shop(): array
    {
        $products = array_slice(Shop::products($this->user), 0, self::MOST);
        $side = [$this->cards->button('bw', 'shop_wallet'), $this->cards->button('bo', 'shop_orders'), $this->cards->button('bs', 'refresh')];
        if ($products === []) {
            return Cards::message($this->cards->say(Shop::open() ? 'shop_empty' : 'shop_closed'), Cards::rows($side));
        }
        $lines = $options = [];
        foreach ($products as $one) {
            $price = $this->from($one);
            $state = $one['open'] ? $price : $this->cards->say('shop_sold_out');
            $lines[] = '**'.Text::name((string) $one['name'], 80)."**  $state".($one['sale'] === null ? '' : "  **-{$one['sale']['percent']} %**");
            $options[] = ['label' => Text::label((string) $one['name']), 'value' => (string) $one['id'], 'description' => Text::cut(Cards::size($one['size']['memory'] * 1048576).",  $state", 100)];
        }
        $page = Cards::page($this->cards->say('shop_title', ['panel' => Text::title((string) config('app.name'))]), implode("\n", $lines));

        return Cards::message(Shop::open() ? '' : $this->cards->say('shop_closed'), Cards::rows([['type' => 'StringSelect', 'custom_id' => 'bs:p', 'placeholder' => $this->cards->say('shop_choose'), 'options' => $options]], $side), [$page]);
    }

    /** @return array<string, mixed> one product, and what is still to be chosen */
    private function product(int $id, int $price = 0, int $egg = 0): array
    {
        $one = Shop::product($this->user, $id);
        $prices = array_column($one['prices'], null, 'id');
        $games = array_column($one['games'], 'name', 'id');
        $price = isset($prices[$price]) ? $price : (count($prices) === 1 ? array_key_first($prices) : 0);
        $egg = isset($games[$egg]) ? $egg : (count($games) === 1 ? array_key_first($games) : 0);
        $rows = [];
        if (count($prices) > 1) {
            $rows[] = [['type' => 'StringSelect', 'custom_id' => "bs:c:$id:$egg", 'placeholder' => $price ? Text::cut($this->price($prices[$price]), 150) : $this->cards->say('shop_choose_time'),
                'options' => array_map(fn (array $way): array => ['label' => Text::cut($this->price($way), 100), 'value' => (string) $way['id']], array_slice(array_values($prices), 0, self::MOST))]];
        }
        if (count($games) > 1) {
            $options = [];
            foreach (array_slice($games, 0, self::MOST, true) as $game => $name) {
                $options[] = ['label' => Text::label((string) $name), 'value' => (string) $game];
            }
            $rows[] = [['type' => 'StringSelect', 'custom_id' => "bs:e:$id:$price", 'placeholder' => $egg ? Text::label((string) $games[$egg]) : $this->cards->say('shop_choose_game'), 'options' => $options]];
        }
        $do = [];
        if ($one['open'] && Shop::open() && $price) {
            if ($egg) {
                $do[] = $this->cards->button("bs:n:$price:$egg", 'shop_order', 'Primary');
            }
            if (! $prices[$price]['trial']) {
                $do[] = $this->cards->button("bs:g:$price", 'shop_as_present');
            }
        }
        $size = $one['size'];
        $page = Cards::page(Text::title((string) $one['name']), Text::cut(Text::quiet((string) $one['about']), 1500));
        $page['fields'] = array_map($this->cards->field(...), ...[array_merge(['memory', 'disk', 'cpu', 'shop_price'], $one['left'] === null ? [] : ['shop_left'], $games === [] ? [] : ['shop_games'], $one['sale'] === null ? [] : ['shop_sale']),
            array_merge([$this->much($size['memory']), $this->much($size['disk']), $size['cpu'] ? "$size[cpu] %" : $this->cards->say('shop_free'), $price ? $this->price($prices[$price]) : $this->from($one)],
                $one['left'] === null ? [] : [(string) $one['left']], $games === [] ? [] : [Text::cut(implode(', ', array_map(static fn (mixed $name): string => Text::name((string) $name, 40), $games)), 300)], $one['sale'] === null ? [] : ["-{$one['sale']['percent']} %"])]);
        if (is_string($one['picture']) && str_starts_with($one['picture'], 'http')) {
            $page['image_url'] = $one['picture'];
        }

        return Cards::message($one['open'] ? '' : $this->cards->say('shop_sold_out'), Cards::rows(...[...$rows, [...$do, $this->cards->button('bs', 'shop_all')]]), [array_filter($page)]);
    }

    /**
     * What it costs, and the button that pays. Nothing is taken before that button.
     *
     * @param  array<string, mixed>  $wish
     * @return array<string, mixed>
     */
    private function offer(array $wish, string $note = ''): array
    {
        [$lines, $pay, $mark, $missing, $terms] = match ($wish['kind']) {
            'buy' => $this->bill($wish),
            'renew' => $this->renewBill($wish),
            'larger' => $this->largerBill($wish),
        };
        $buttons = [];
        if ($missing > 0) {
            $lines[] = $this->cards->say('shop_missing', ['amount' => $this->money($missing)]);
            $buttons[] = $this->cards->button('bw:t', 'shop_top_up', 'Primary');
        } else {
            $key = $this->keep($wish + ['mark' => $mark]);
            $buttons[] = ['type' => 'Button', 'style' => 'Success', 'label' => Text::cut($this->cards->say($terms === '' ? 'shop_pay' : 'shop_pay_agree', ['amount' => $pay]), 80), 'custom_id' => ($wish['kind'] === 'buy' ? 'bs' : 'bo').":y:$key"];
        }
        if ($terms !== '') {
            $lines[] = '';
            $lines[] = '**'.$this->cards->say('shop_terms')."**\n".Text::cut(Text::quiet($terms), 2800);
            if (mb_strlen(Text::quiet($terms)) > 2800) {
                // Nobody agrees to what they could not read to the end.
                $buttons[] = $this->cards->go(Bot::link('/account/shop'), 'shop_terms_all');
            }
        }
        $buttons[] = $this->cards->button($wish['kind'] === 'buy' ? 'bs' : "bo:o:$wish[order]", 'cancel');

        return Cards::message($note, Cards::rows($buttons), [Cards::page($this->cards->say("shop_offer_$wish[kind]"), implode("\n", $lines))]);
    }

    /** @return array{list<string>, string, string, int, string} */
    private function bill(array $wish): array
    {
        $got = Shop::quote($this->user, $wish['ask']);
        $lines = ['**'.Text::name((string) $got['product'], 80).'**'.(($got['name'] ?? '') === '' || $got['name'] === null ? '' : '  '.Text::name((string) $got['name']))];
        $lines[] = $this->cards->say('shop_pay_now', ['amount' => $this->money($got['pay'])]).($got['off'] > 0 ? '  '.$this->cards->say('shop_off', ['amount' => $this->money($got['off'])]) : '');
        if ($got['unit'] !== 'once') {
            $lines[] = $got['trial'] || $got['renew'] === null ? $this->cards->say('shop_runs', ['time' => $this->period($got['unit'], $got['count'])])
                : $this->cards->say('shop_then', ['time' => $this->period($got['unit'], $got['count']), 'amount' => $this->money($got['renew'])]);
        }
        $lines[] = $this->after($got);

        return [$lines, $this->money($got['pay']), $got['mark'], $got['missing'], (string) $got['terms']];
    }

    /** @return array{list<string>, string, string, int, string} */
    private function renewBill(array $wish): array
    {
        $got = Shop::renewal($this->user, $wish['order'], $wish['price']);
        $lines = [$this->cards->say('shop_pay_now', ['amount' => $this->money($got['pay'])]), ...($got['ends_at'] === null ? [] : [$this->cards->say('shop_until', ['time' => "<t:$got[ends_at]:f>"])]), $this->after($got)];

        return [$lines, $this->money($got['pay']), $got['mark'], $got['missing'], ''];
    }

    /** @return array{list<string>, string, string, int, string} */
    private function largerBill(array $wish): array
    {
        $got = array_find(Shop::plans($this->user, $wish['order']), static fn (array $one): bool => $one['price'] === $wish['price']) ?? throw new Refused('gone');
        $balance = Shop::wallet($this->user, 1, 1)['balance'];
        $lines = ['**'.Text::name((string) $got['name'], 80).'**  '.$this->much($got['size']['memory']), $this->cards->say('shop_pay_now', ['amount' => $this->money($got['pay'])])];
        if ($got['renew'] !== null) {
            $lines[] = $this->cards->say('shop_later', ['amount' => $this->money($got['renew'])]);
        }
        $lines[] = $this->after(['balance' => $balance, 'after' => $balance - $got['pay']]);

        return [$lines, $this->money($got['pay']), $got['mark'], max(0, $got['pay'] - $balance), ''];
    }

    /** They saw the offer and pressed. The same press again gives the same answer. @return array<string, mixed> */
    private function agree(string $key): array
    {
        $wish = $this->kept($key);
        $press = "zrzurbot:$key";
        try {
            $order = match ($wish['kind']) {
                'buy' => Shop::buy($this->user, ['agree' => true] + $wish['ask'], $wish['mark'], $press),
                'renew' => Shop::renew($this->user, $wish['order'], $wish['mark'], $press, $wish['price']),
                'larger' => Shop::enlarge($this->user, $wish['order'], $wish['price'], $wish['mark'], $press),
                default => throw new Refused('unknown'),
            };
        } catch (\Shop\Refused $no) {
            // Something changed since: the new offer, and they decide once more.
            return $no->word === 'changed' ? $this->offer(array_diff_key($wish, ['mark' => 1]), $this->cards->say('shop_changed')) : throw $no;
        }

        return $this->order($order['id'], $this->cards->say(match (true) {
            $wish['kind'] !== 'buy' => "shop_did_$wish[kind]", $order['status'] === 'present' => 'shop_did_present', default => 'shop_did_buy',
        }), $order);
    }

    /** @return array<string, mixed> */
    private function wallet(string $note = ''): array
    {
        $got = Shop::wallet($this->user, 1, 8);
        $lines = ['**'.$this->money($got['balance']).'**', '', ...$this->lines($got['lines'])];

        return Cards::message($note, Cards::rows([$this->cards->button('bw:t', 'shop_top_up', 'Primary'), $this->cards->button('bw:r', 'shop_redeem'), $this->cards->button('bs', 'shop_shop'), $this->cards->button('bo', 'shop_orders'), $this->cards->button('bw', 'refresh')]),
            [Cards::page($this->cards->say('shop_wallet'), implode("\n", $lines))]);
    }

    /** @return array<string, mixed> how money comes into the wallet */
    private function ways(): array
    {
        $about = Shop::about()['topup'];
        $buttons = [];
        foreach (array_slice(Shop::tills($this->user), 0, 4) as $till) {
            $buttons[] = ['type' => 'Button', 'style' => 'Primary', 'label' => Text::label((string) $till['name'].($till['live'] ? '' : ' ('.$this->cards->say('shop_test').')')), 'custom_id' => "bw:a:$till[id]"];
        }
        $text = $about['on'] ? Text::cut(Text::quiet((string) $about['text']), 2000) : '';
        if ($about['on']) {
            $buttons[] = $this->cards->button('bw:q', 'shop_paid', $buttons === [] ? 'Primary' : 'Secondary');
        }
        foreach (array_filter(Shop::requests($this->user), static fn (array $one): bool => $one['state'] === 'open') as $one) {
            $text .= "\n".$this->cards->say('shop_waits', ['amount' => $this->money($one['amount'])]);
        }

        return Cards::message($buttons === [] ? $this->cards->say('shop_no_way') : '', Cards::rows($buttons, [$this->cards->button('bw:r', 'shop_redeem'), $this->cards->button('bw', 'shop_wallet')]),
            trim($text) === '' ? [] : [Cards::page($this->cards->say('shop_top_up'), trim($text))]);
    }

    /** @return array<string, mixed> the payment service's own page: no card number ever comes here */
    private function pay(string $till, int $amount, string $press): array
    {
        $got = Shop::pay($this->user, $till, $amount, $press);

        return Cards::message($this->cards->say('shop_go_pay', ['amount' => Text::name(is_int($got['charge']) ? $this->money($got['charge']) : (string) $got['charge'])]),
            Cards::rows([$this->cards->go($got['url'], 'shop_pay_page'), $this->cards->button('bw', 'shop_wallet')]));
    }

    /** @return array<string, mixed> */
    private function paid(int $amount, string $note, string $press): array
    {
        Shop::request($this->user, $amount, $note, $press);

        return Cards::message($this->cards->say('shop_asked', ['amount' => $this->money($amount)]), Cards::rows([$this->cards->button('bw', 'shop_wallet')]));
    }

    /** @return array<string, mixed> */
    private function redeem(string $code, string $press): array
    {
        $got = Shop::redeem($this->user, $code, $press);
        if ($got['kind'] === 'money') {
            return $this->wallet($this->cards->say('shop_arrived', ['amount' => $this->money($got['amount'])]));
        }
        $key = $this->keep(['kind' => 'present', 'code' => $code]);
        $games = array_slice($got['games'], 0, self::MOST);
        $rows = count($games) === 1 ? [[$this->cards->button("bw:v:$key:{$games[0]['id']}", 'shop_open_present', 'Primary')]]
            : [[['type' => 'StringSelect', 'custom_id' => "bw:v:$key", 'placeholder' => $this->cards->say('shop_choose_game'), 'options' => array_map(static fn (array $one): array => ['label' => Text::label((string) $one['name']), 'value' => (string) $one['id']], $games)]]];

        return Cards::message('', Cards::rows(...$rows), [Cards::page($this->cards->say('shop_present'), '**'.Text::name((string) $got['product'], 80)."**\n".$this->cards->say('shop_present_text'))]);
    }

    /** @return array<string, mixed> */
    private function unwrap(string $key, int $egg, string $name): array
    {
        $wish = $this->kept($key);
        $order = Shop::unwrap($this->user, (string) ($wish['code'] ?? throw new Refused('unknown')), $egg, $name, "zrzurbot:$key");

        return $this->order($order['id'], $this->cards->say('shop_did_buy'), $order);
    }

    /** @return array<string, mixed> */
    private function orders(bool $ended = false): array
    {
        $orders = array_slice(array_values(array_filter(Shop::orders($this->user, $ended), static fn (array $one): bool => ! $ended || in_array($one['status'], ['ended', 'failed'], true))), 0, self::MOST);
        $side = [$this->cards->button('bs', 'shop_shop'), $this->cards->button('bw', 'shop_wallet'), $ended ? $this->cards->button('bo', 'shop_running') : $this->cards->button('bo:z', 'shop_ended'), $this->cards->button($ended ? 'bo:z' : 'bo', 'refresh')];
        if ($orders === []) {
            return Cards::message($this->cards->say('shop_no_orders'), Cards::rows($side));
        }
        $options = array_map(fn (array $one): array => ['label' => Text::label((string) $one['name']), 'value' => (string) $one['id'], 'description' => Text::cut($this->cards->say("shop_is_$one[status]"), 100)], $orders);

        return Cards::message('', Cards::rows([['type' => 'StringSelect', 'custom_id' => 'bo:o', 'placeholder' => $this->cards->say('shop_choose_order'), 'options' => $options]], $side),
            [Cards::page($this->cards->say('shop_orders'), implode("\n", array_map($this->orderLine(...), $orders)))]);
    }

    /** @param array<string, mixed> $one */
    private function orderLine(array $one): string
    {
        return '**'.Text::name((string) $one['name'], 60).'**  '.$this->cards->say("shop_is_$one[status]").($one['status'] === 'active' && $one['ends_at'] !== null ? "  <t:$one[ends_at]:R>" : '');
    }

    /** @return array<string, mixed> */
    private function order(int $id, string $note = '', ?array $one = null): array
    {
        $one ??= Shop::order($this->user, $id);
        $fields = [$this->cards->field('state', $this->cards->say("shop_is_$one[status]"))];
        if ($one['ends_at'] !== null) {
            $fields[] = $this->cards->field('shop_ends', "<t:$one[ends_at]:f>");
        }
        if ($one['renew'] !== null) {
            $fields[] = $this->cards->field('shop_renewing', $this->money($one['renew']));
        }
        if ($one['can_auto']) {
            $fields[] = $this->cards->field('shop_auto', $this->cards->say($one['auto'] ? 'is_on' : 'is_off'));
        }
        if (($one['server']['address'] ?? null) !== null) {
            $fields[] = $this->cards->field('address', '`'.str_replace('`', '', (string) $one['server']['address']).'`');
        }
        $text = array_filter([$one['why'] === null ? '' : Text::quiet((string) $one['why']), $one['held'] ? $this->cards->say('shop_held') : '', $one['status'] === 'suspended' && $one['delete_at'] !== null ? $this->cards->say('shop_deleted_at', ['time' => "<t:$one[delete_at]:f>"]) : '']);
        $do = [];
        if ($one['can_renew']) {
            $do[] = $this->cards->button("bo:r:$one[id]", 'shop_renew', 'Primary');
        }
        if ($one['can_auto'] && in_array($one['status'], ['active', 'suspended', 'making'], true)) {
            $do[] = $this->cards->button("bo:a:$one[id]:".($one['auto'] ? '0' : '1'), $one['auto'] ? 'shop_auto_off' : 'shop_auto_on');
        }
        if ($one['status'] === 'active' && ! $one['trial']) {
            $do[] = $this->cards->button("bo:l:$one[id]", 'shop_larger');
        }
        if ($one['present'] !== null) {
            $do[] = $this->cards->button("bo:c:$one[id]", 'shop_show_code', 'Primary');
            $do[] = $this->cards->button("bo:t:$one[id]", 'shop_take_back');
        }
        $side = $one['server'] !== null && $one['server']['installed'] && ! Bot::single() ? [$this->cards->button("c:{$one['server']['id']}", 'manage')] : [];

        return Cards::message($note, Cards::rows(array_slice($do, 0, 5), [...$side, $this->cards->button('bo', 'shop_orders'), $this->cards->button("bo:o:$one[id]", 'refresh')]),
            [['fields' => $fields] + Cards::page(Text::title((string) $one['name']), implode("\n", $text))]);
    }

    /** @return array<string, mixed> */
    private function renewal(int $id, ?int $price = null): array
    {
        if ($price === null && Shop::order($this->user, $id)['trial']) {
            // A trial goes on with one of the prices of its product.
            $ways = array_slice(Shop::renewal($this->user, $id)['ways'] ?? [], 0, self::MOST);

            return $ways === [] ? $this->order($id, $this->cards->say('shop_no_way_on')) : Cards::message('', Cards::rows([['type' => 'StringSelect', 'custom_id' => "bo:w:$id", 'placeholder' => $this->cards->say('shop_choose_time'),
                'options' => array_map(fn (array $way): array => ['label' => Text::cut($this->price($way), 100), 'value' => (string) $way['id']], $ways)]], [$this->cards->button("bo:o:$id", 'cancel')]));
        }

        return $this->offer(['kind' => 'renew', 'order' => $id, 'price' => $price]);
    }

    /** @return array<string, mixed> */
    private function larger(int $id, int $price = 0): array
    {
        if ($price > 0) {
            return $this->offer(['kind' => 'larger', 'order' => $id, 'price' => $price]);
        }
        $plans = array_slice(Shop::plans($this->user, $id), 0, self::MOST);
        if ($plans === []) {
            return $this->order($id, $this->cards->say('shop_no_larger'));
        }

        return Cards::message('', Cards::rows([['type' => 'StringSelect', 'custom_id' => "bo:g:$id", 'placeholder' => $this->cards->say('shop_choose_larger'), 'options' => array_map(fn (array $one): array => ['label' => Text::label((string) $one['name']), 'value' => (string) $one['price'],
            'description' => Text::cut($this->much($one['size']['memory']).',  '.$this->cards->say('shop_pay_now', ['amount' => $this->money($one['pay'])]), 100)], $plans)]], [$this->cards->button("bo:o:$id", 'cancel')]));
    }

    /** The code of a present, for whoever paid for it. @return array<string, mixed> */
    private function code(int $id): array
    {
        $code = Shop::order($this->user, $id)['present'] ?? throw new Refused('gone');

        return Cards::message($this->cards->say('shop_code_is', ['code' => '`'.str_replace('`', '', (string) $code).'`']), Cards::rows([$this->cards->button("bo:o:$id", 'shop_back')]));
    }

    /** @return array<string, mixed> */
    private function takeBack(int $id, bool $sure): array
    {
        if (! $sure) {
            return Cards::message($this->cards->say('shop_take_back_ask'), Cards::rows([$this->cards->button("bo:t:$id:y", 'shop_take_back', 'Danger'), $this->cards->button("bo:o:$id", 'cancel')]));
        }
        Shop::takeBack($this->user, $id, "zrzurbot:back:$id");

        return $this->wallet($this->cards->say('shop_did_back'));
    }

    /** One person as the team sees them. @return array<string, mixed> */
    private function customer(?User $who, string $note = ''): array
    {
        // First the right: whether somebody has an account is nobody else's business.
        $this->needs('customers');
        $who ??= throw new Refused('shop_nobody');
        $got = Shop::customer($this->user, $who);
        $rights = Shop::rights($this->user);
        $orders = array_slice($got['orders'], 0, 10);
        $page = Cards::page(Text::title((string) $got['username']), implode("\n", $orders === [] ? [$this->cards->say('shop_no_orders')] : array_map($this->orderLine(...), $orders)));
        $page['fields'] = [$this->cards->field('shop_wallet', $this->money($got['wallet']['balance'])), ['inline' => false] + $this->cards->field('shop_last', Text::cut(implode("\n", $this->lines(array_slice($got['wallet']['lines'], 0, 6))), 1000))];
        $rows = [];
        if ($got['requests'] !== [] && in_array('requests', $rights, true)) {
            $rows[] = [$this->pick($got['requests'])];
        }
        $rows[] = [...(in_array('credit', $rights, true) ? [$this->cards->button("bt:c:$who->id", 'shop_credit', 'Primary')] : []), $this->cards->button("bt:o:$who->id", 'refresh')];

        return Cards::message($note, Cards::rows(...$rows), [$page]);
    }

    /** @return array<string, mixed> */
    private function credit(int $id, int $amount, string $reason, string $press): array
    {
        $this->needs('credit');
        $who = User::query()->find($id) ?? throw new Refused('shop_nobody');
        $balance = Shop::credit($this->user, $who, $amount, $reason, $press);
        $note = $this->cards->say('shop_did_credit', ['name' => Text::name($who->username), 'amount' => $this->money($balance)]);

        // The right to give credit is not the right to look at people.
        return in_array('customers', Shop::rights($this->user), true) ? $this->customer($who, $note) : Cards::message($note);
    }

    /** @return array<string, mixed> */
    private function sales(): array
    {
        $got = Shop::sales($this->user);
        $stock = array_map(fn (array $one): string => Text::name((string) $one['name'], 60).'  '.($one['left'] === null ? $this->cards->say('shop_free') : "$one[left] / $one[stock]"), array_slice(Shop::stock($this->user), 0, 15));
        $page = Cards::page($this->cards->say('shop_sales'), '');
        $page['fields'] = [
            $this->cards->field('shop_today', $this->money($got['today']['total'])), $this->cards->field('shop_month', $this->money($got['month']['total'])), $this->cards->field('shop_new_orders', $got['today']['orders'].' / '.$got['month']['orders']),
            $this->cards->field('shop_is_active', (string) $got['running']), $this->cards->field('shop_is_suspended', (string) $got['paused']), $this->cards->field('shop_soon', (string) $got['ending']),
            $this->cards->field('shop_requests', (string) $got['requests']), ['inline' => false] + $this->cards->field('shop_stock', Text::cut(implode("\n", $stock), 1000)),
        ];
        $rights = Shop::rights($this->user);

        return Cards::message('', Cards::rows([
            ...(in_array('requests', $rights, true) ? [$this->cards->button('bn:r', 'shop_requests', $got['requests'] > 0 ? 'Primary' : 'Secondary')] : []),
            ...(in_array('codes', $rights, true) ? [$this->cards->button('bn:g', 'shop_new_gift'), $this->cards->button('bn:d', 'shop_new_discount')] : []), $this->cards->button('bn', 'refresh'),
        ]), [array_filter($page)]);
    }

    /** @return array<string, mixed> */
    private function requests(): array
    {
        $open = Shop::openRequests($this->user);

        return $open === [] ? Cards::message($this->cards->say('shop_no_requests'), Cards::rows([$this->cards->button('bn', 'shop_sales')]))
            : Cards::message('', Cards::rows([$this->pick($open)], [$this->cards->button('bn', 'shop_sales'), $this->cards->button('bn:r', 'refresh')]), [Cards::page($this->cards->say('shop_requests'), implode("\n", array_map($this->requestLine(...), array_slice($open, 0, self::MOST))))]);
    }

    /** @param list<array<string, mixed>> $open @return array<string, mixed> */
    private function pick(array $open): array
    {
        return ['type' => 'StringSelect', 'custom_id' => 'bn:q', 'placeholder' => $this->cards->say('shop_choose_request'), 'options' => array_map(fn (array $one): array => ['label' => Text::label($this->money($one['amount']).'  '.($one['user']['username'] ?? '')), 'value' => (string) $one['id']]
            + (trim((string) $one['note']) === '' ? [] : ['description' => Text::label((string) $one['note'], 100)]), array_slice($open, 0, self::MOST))];
    }

    /** @param array<string, mixed> $one */
    private function requestLine(array $one): string
    {
        return '**'.$this->money($one['amount']).'**  '.Text::name((string) ($one['user']['username'] ?? '?'))."  <t:$one[at]:R>".(trim((string) $one['note']) === '' ? '' : '  '.Text::name((string) $one['note'], 80));
    }

    /** @return array<string, mixed> */
    private function request(int $id): array
    {
        $one = array_find(Shop::openRequests($this->user), static fn (array $one): bool => $one['id'] === $id) ?? throw new Refused('gone');

        return Cards::message($this->requestLine($one), Cards::rows([$this->cards->button("bn:y:$id", 'shop_confirm', 'Success'), $this->cards->button("bn:n:$id", 'shop_refuse', 'Danger'), $this->cards->button('bn:r', 'shop_requests')]));
    }

    /** @return array<string, mixed> */
    private function decide(int $id, ?int $amount, string $answer): array
    {
        Shop::decide($this->user, $id, $amount, $answer);

        return Cards::message($this->cards->say($amount === null ? 'shop_did_refuse' : 'shop_did_confirm', ['amount' => $this->money($amount ?? 0)]), Cards::rows([$this->cards->button('bn:r', 'shop_requests')]));
    }

    /** @param array<string, mixed> $wish @return array<string, mixed> */
    private function newCode(array $wish): array
    {
        $got = Shop::code($this->user, $wish);

        return Cards::message($this->cards->say('shop_code_new', ['code' => '`'.str_replace('`', '', (string) $got['code']).'`']), Cards::rows([$this->cards->button('bn', 'shop_sales')]));
    }

    /** @param list<array<string, mixed>> $lines @return list<string> */
    private function lines(array $lines): array
    {
        if ($lines === []) {
            return [$this->cards->say('shop_no_lines')];
        }

        return array_map(function (array $one): string {
            $about = $one['order'] ?? $one['reason'] ?? null;

            return "<t:$one[at]:d>  **".($one['amount'] > 0 ? '+' : '').$this->money($one['amount']).'**  '.$this->cards->say('shop_line_'.str_replace('-', '_', (string) $one['kind'])).($about === null || trim((string) $about) === '' ? '' : '  '.Text::name((string) $about, 60));
        }, $lines);
    }

    /** @param array{balance: int, after: int} $got */
    private function after(array $got): string
    {
        return $this->cards->say('shop_balance', ['amount' => $this->money($got['balance'])]).($got['after'] < 0 ? '' : '  '.$this->cards->say('shop_after', ['amount' => $this->money($got['after'])]));
    }

    /** @param array<string, mixed> $one the cheapest way to have it */
    private function from(array $one): string
    {
        $prices = array_filter($one['prices'], static fn (array $way): bool => ! $way['trial']) ?: $one['prices'];

        return $prices === [] ? '' : $this->cards->say('shop_from', ['amount' => $this->money(min(array_column($prices, 'now')))]);
    }

    /** @param array<string, mixed> $way "5.00 Credits, 1 month" */
    private function price(array $way): string
    {
        $time = $way['unit'] === 'once' ? $this->cards->say('shop_once') : $this->period($way['unit'], $way['count']);

        return ($way['trial'] ? $this->cards->say('shop_trial').':  ' : '').$this->money($way['now']).",  $time";
    }

    /** "3 months" in the language of the person. */
    private function period(string $unit, int $count): string
    {
        $time = match ($unit) {
            'day' => CarbonInterval::days($count), 'week' => CarbonInterval::weeks($count), default => CarbonInterval::months($count),
        };

        return $time->locale($this->language === 'zh-Hans' ? 'zh_CN' : $this->language)->forHumans();
    }

    private function money(int $amount): string
    {
        return Shop::money($amount, $this->language);
    }

    /** Megabytes; none is no limit. */
    private function much(int $megabytes): string
    {
        return $megabytes > 0 ? Cards::size($megabytes * 1048576) : $this->cards->say('shop_free');
    }

    /** "5", "5.00" or "5,00" as the shop counts, without ever calculating with fractions. */
    private function amount(?string $said, bool $below = false): int
    {
        $places = (int) Shop::about()['unit']['decimals'];
        // Arabic and Persian digits are digits too.
        $said = strtr(trim((string) $said), array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٫', '−'], [...range('0', '9'), ...range('0', '9'), '.', '-']));
        if (preg_match('/^([+-]?)(\d{1,9})(?:[.,](\d{1,4}))?$/D', $said, $found) !== 1 || strlen($found[3] ?? '') > $places || ($found[1] === '-' && ! $below)) {
            throw new Refused('shop_amount_no');
        }
        $amount = (int) ($found[2].str_pad($found[3] ?? '', $places, '0'));

        return $amount === 0 ? throw new Refused('shop_amount_no') : ($found[1] === '-' ? -$amount : $amount);
    }

    private function whole(?string $said): int
    {
        return preg_match('/^\d{1,5}$/D', trim((string) $said)) === 1 && (int) $said > 0 ? (int) $said : throw new Refused('shop_number_no');
    }

    /** @param array<string, mixed> $wish it can hold a code, so it is not readable where it lies */
    private function keep(array $wish): string
    {
        $key = Str::lower(Str::random(20));
        Cache::put("zrzurbot:offer:$this->zrzur:$key", Crypt::encrypt($wish), self::LIFE);

        return $key;
    }

    /** @return array<string, mixed> what this person, and nobody else, was shown a moment ago */
    private function kept(string $key): array
    {
        $kept = preg_match('/^[a-z0-9]{20}$/D', $key) === 1 ? Cache::get("zrzurbot:offer:$this->zrzur:$key") : null;
        $wish = is_string($kept) ? rescue(static fn (): mixed => Crypt::decrypt($kept), null, false) : null;

        return is_array($wish) ? $wish : throw new Refused('shop_over');
    }
}
