<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** Sends the waiting messages. One rule or channel that fails never holds up another one. */
final class Send
{
    /** Tries before a message is given up: 1, 2, 4, 8, 16, 32 and then every 60 minutes, about eight hours in all. */
    public const int TRIES = 12;

    private const int SECONDS = 40;

    /** Messages for one channel in one run; Zrzur takes ten in ten seconds. */
    private const int MOST_HERE = 5;

    public static function run(): void
    {
        if (! Bot::speaks()) {
            return;
        }
        $lock = Cache::lock('zrzurbot:send', 90);
        if (! $lock->get()) {
            return;
        }
        try {
            $until = microtime(true) + self::SECONDS;
            $rules = Entry::query()->where('kind', 'message')->where('state', 'waiting')->where('due_at', '<=', now())->distinct()->orderBy('rule_id')->pluck('rule_id');
            foreach (Entry::query()->where('kind', 'person')->where('state', 'waiting')->where('due_at', '<=', now())->orderBy('id')->limit(30)->get() as $one) {
                if (microtime(true) > $until) {
                    break;
                }
                rescue(static fn () => ToPerson::send($one));
            }
            $sent = [];
            foreach ($rules as $id) {
                if (microtime(true) > $until) {
                    break;
                }
                try {
                    self::rule((int) $id, $sent, $until);
                } catch (Throwable $trouble) {
                    report($trouble);
                }
            }
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, int> $sent messages per place in this run */
    private static function rule(int $id, array &$sent, float $until): void
    {
        $rule = Rule::query()->with('server')->find($id);
        $due = Entry::query()->where('kind', 'message')->where('rule_id', $id)->where('state', 'waiting')->where('due_at', '<=', now())->orderBy('id')->limit(500)->get();
        if ($rule === null || ! $rule->enabled || ! OwnerRules::still($rule)) {
            self::close($due, 'failed', 'off');

            return;
        }
        $place = $rule->channel_id ?? "w$rule->id";
        $quiet = $rule->quietUntil(\Carbon\CarbonImmutable::now());
        if ($quiet !== null) {
            Entry::query()->whereIn('id', $due->pluck('id'))->update(['due_at' => $quiet]);

            return;
        }
        // Many at once are one message, also without bundling: nobody wants five hundred of them.
        $groups = $rule->bundle || $due->count() > self::MOST_HERE ? [$due] : $due->map(fn (Entry $one): Collection => collect([$one]))->all();
        foreach ($groups as $group) {
            if (($sent[$place] ?? 0) >= self::MOST_HERE || microtime(true) > $until) {
                return;
            }
            $sent[$place] = ($sent[$place] ?? 0) + 1;
            try {
                self::out($rule, Tell::message($rule, $group, self::language($rule)), 'zbot-'.$group->first()->id.'-'.$group->count());
                self::close($group, 'sent', null);
            } catch (ApiProblem $problem) {
                if ($problem->type === 'DuplicateNonce') {
                    self::close($group, 'sent', null);

                    continue;
                }
                self::later($group, $problem);

                return;
            } catch (RuntimeException $problem) {
                report($problem);
                self::close($group, 'failed', 'address');

                return;
            }
        }
    }

    /** The message to the place of the rule. */
    public static function out(Rule $rule, string $content, string $once = ''): void
    {
        $message = ['content' => $content];
        if ($rule->channel_id !== null) {
            $own = $rule->own_id === null ? null : Own::query()->with('server')->find($rule->own_id) ?? throw new Unusable('This bot is gone.');
            Own::as($own, static fn () => Api::bot()->send($rule->channel_id, $message, $once));

            return;
        }
        $address = $rule->webhookAddress() ?? throw new Unusable('The webhook cannot be read.');
        Api::webhook($address, $message, $once);
    }

    public static function language(Rule $rule): string
    {
        $user = $rule->user_id === null || $rule->server_id === null ? null : \Pterodactyl\Models\User::query()->find($rule->user_id);

        return $user === null ? Bot::ownLanguage() : Bot::language($user->language);
    }

    /** @param Collection<int, Entry> $group */
    private static function close(Collection $group, string $state, ?string $reason): void
    {
        Entry::query()->whereIn('id', $group->pluck('id'))->update(['state' => $state, 'reason' => $reason, 'done_at' => now()]);
    }

    /** @param Collection<int, Entry> $group */
    private static function later(Collection $group, ApiProblem $problem): void
    {
        $ids = $group->pluck('id');
        $reason = $problem->reason();
        // Zrzur asks to wait: that is no failed try.
        if ($problem->status === 429) {
            Entry::query()->whereIn('id', $ids)->update(['due_at' => now()->addSeconds(max(5, (int) ceil($problem->wait / 1000))), 'reason' => 'busy']);

            return;
        }
        // Gone or not allowed: trying again by itself would only annoy. The page offers it.
        if (in_array($problem->status, [403, 404], true)) {
            self::close($group, 'failed', $problem->status === 404 ? 'gone' : 'forbidden');

            return;
        }
        $tries = (int) $group->max('tries') + 1;
        if ($tries >= self::TRIES) {
            Entry::query()->whereIn('id', $ids)->update(['tries' => $tries]);
            self::close($group, 'failed', $reason);

            return;
        }
        Entry::query()->whereIn('id', $ids)->update(['tries' => $tries, 'reason' => $reason, 'due_at' => now()->addMinutes(min(60, 2 ** ($tries - 1)))]);
    }
}
