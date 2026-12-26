<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Models\User;
use Shop\Shop;
use Throwable;

/**
 * One role of the first bot's chat server for everybody with a server from Shop that is running. The minute after something happens to an order the
 * person is looked at again, and everybody once an hour. The bot takes back only what it gave.
 */
final class Buyers
{
    private const string TABLE = 'zrzurbot_buyers';

    private const int AT_ONCE = 50;

    private const int AGAIN = 3600;

    public static function role(): string
    {
        return Bot::text('buyers_role');
    }

    /** By name and not by class: these classes only exist where Shop is. */
    public static function listen(): void
    {
        foreach (['OrderReady', 'OrderFailed', 'OrderSuspended', 'OrderDeleted', 'OrderHeld'] as $what) {
            Event::listen("Shop\\Events\\$what", static function (object $event): void {
                rescue(static fn () => self::again((int) ($event->user ?? 0)), report: false);
            });
        }
        // With Shop gone for good nobody is a buyer any more.
        Event::listen(ExtensionRemoved::class, static function (ExtensionRemoved $event): void {
            $event->identifier === 'shop' && self::role() !== '' && rescue(static fn () => self::set(''), report: false);
        });
    }

    /** While Shop is only switched off nobody can say who still has a server, so nothing changes. Without a role to give there is nothing to ask it. */
    private static function knows(): bool
    {
        return self::role() === '' || Shopping::there();
    }

    /** Look at this person again in the next minute. */
    public static function again(int $user): void
    {
        DB::table(self::TABLE)->where('user_id', $user)->update(['checked_at' => null]);
    }

    public static function set(string $role): void
    {
        Bot::settings()->set('buyers_role', $role);
        Bot::forget('buyers_problem');
        DB::table(self::TABLE)->update(['checked_at' => null]);
    }

    public static function due(): bool
    {
        return Bot::ready() && self::knows() && (self::fresh()->exists() || self::waiting()->exists());
    }

    /** Some people at a time. The next minute goes on where this one ended. */
    public static function round(): void
    {
        if (! Bot::ready() || ! self::knows()) {
            return;
        }
        foreach (self::fresh()->limit(self::AT_ONCE)->get(['zrzur_id', 'user_id']) as $new) {
            DB::table(self::TABLE)->insertOrIgnore(['zrzur_id' => $new->zrzur_id, 'user_id' => $new->user_id]);
        }
        $until = microtime(true) + 40;
        foreach (self::waiting()->orderBy('checked_at')->limit(self::AT_ONCE)->get() as $one) {
            if (microtime(true) > $until) {
                return;
            }
            try {
                self::look($one);
            } catch (Refused $no) {
                if ($no->word === 'slow') {
                    // Somebody presses a button for a role at this moment. The next minute will do.
                    continue;
                }
                // The role is gone, or the bot may not give it. That holds for everybody: the page says it, and in an hour it is tried again.
                Bot::settings()->set('buyers_problem', $no->word);
                DB::table(self::TABLE)->where(static fn ($any) => $any->whereNull('checked_at')->orWhere('checked_at', '<', time() - self::AGAIN))->update(['checked_at' => time()]);

                return;
            } catch (ApiProblem $problem) {
                if ($problem->status !== 404) {
                    return;
                }
                // Not in the chat server. A role went with them.
                if (Link::query()->where('zrzur_id', $one->zrzur_id)->doesntExist()) {
                    DB::table(self::TABLE)->where('id', $one->id)->delete();

                    continue;
                }
                DB::table(self::TABLE)->where('id', $one->id)->update(['role' => null, 'checked_at' => time()]);
            } catch (Throwable $problem) {
                report($problem);
                DB::table(self::TABLE)->where('id', $one->id)->update(['checked_at' => time()]);
            }
        }
    }

    /** People who connected their account since. */
    private static function fresh(): \Illuminate\Database\Query\Builder
    {
        return DB::table('zrzurbot_links as l')->whereRaw(self::role() === '' ? '1 = 0' : '1 = 1')
            ->whereNotExists(static fn ($some) => $some->from(self::TABLE.' as b')->whereColumn('b.zrzur_id', 'l.zrzur_id'));
    }

    /** Without a role to give, only those who still have one from here. */
    private static function waiting(): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TABLE)->where(static fn ($any) => $any->whereNull('checked_at')->orWhere('checked_at', '<', time() - self::AGAIN)
            // Whoever ended the connection, or connected another account, does not wait an hour.
            ->orWhere(static fn ($some) => $some->where('checked_at', '<', time() - 300)->whereNotExists(static fn ($link) => $link->from('zrzurbot_links as l')->whereColumn('l.zrzur_id', self::TABLE.'.zrzur_id')->whereColumn('l.user_id', self::TABLE.'.user_id'))))
            ->when(self::role() === '', static fn ($some) => $some->whereNotNull('role'));
    }

    private static function look(object $one): void
    {
        $link = Link::query()->with('user')->where('zrzur_id', $one->zrzur_id)->first();
        $want = $link?->user instanceof User && self::role() !== '' && self::buys($link->user) ? self::role() : '';
        $has = (string) $one->role;
        if ($has !== '' && $has !== $want) {
            try {
                Roles::put($one->zrzur_id, $has, false);
            } catch (Refused $no) {
                // A role that does not exist any more needs no taking back.
                $no->word === 'role_not' || throw $no;
            }
            DB::table(self::TABLE)->where('id', $one->id)->update(['role' => null]);
            $has = '';
        }
        if ($want !== '' && $has === '' && Roles::put($one->zrzur_id, $want, true)) {
            $has = $want;
        }
        if ($link === null) {
            DB::table(self::TABLE)->where('id', $one->id)->delete();

            return;
        }
        DB::table(self::TABLE)->where('id', $one->id)->update(['user_id' => $link->user_id, 'role' => $has === '' ? null : $has, 'checked_at' => time()]);
        Bot::text('buyers_problem') === '' || Bot::forget('buyers_problem');
    }

    private static function buys(User $user): bool
    {
        return array_any(Shop::orders($user), static fn (array $one): bool => $one['status'] === 'active' && $one['server'] !== null);
    }
}
