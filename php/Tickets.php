<?php

declare(strict_types=1);

namespace ZrzurBot;

use Pterodactyl\Models\User;

/** Requests of the extension Support, when it is there: read here, answered through its own buttons (its zrzur.json). */
final class Tickets
{
    private const int MOST = 15;

    private const int MESSAGES = 5;

    public static function there(): bool
    {
        return Kinds::handler('support') !== null && method_exists(\Support\Person::class, 'tickets') && method_exists(\Support\Team::class, 'may') && method_exists(\Support\Show::class, 'ticket');
    }

    private static function team(User $user): bool
    {
        return (new \Support\Team)->may($user);
    }

    /** What this person may read: the team everything, everybody else their own. */
    private static function all(User $user): \Illuminate\Database\Eloquent\Builder
    {
        return self::team($user) ? \Support\Models\Ticket::query()->whereNull('merged_into') : \Support\Person::tickets($user);
    }

    /** @return array<string, mixed> */
    public static function list(Cards $cards, User $user, string $language): array
    {
        self::there() ?: throw new Refused('not_there');
        $found = self::all($user)->orderByRaw("case when support_tickets.state = 'open' then 0 when support_tickets.state = 'solved' then 2 else 1 end")
            ->orderByDesc('support_tickets.last_at')->limit(self::MOST)->get();
        if ($found->isEmpty()) {
            return Cards::message($cards->say('tickets_none'), Cards::rows([$cards->button('t', 'refresh')]));
        }
        $lines = $options = [];
        foreach ($found as $ticket) {
            $state = self::state((string) $ticket->state, $language);
            $lines[] = '**'.Text::name((string) $ticket->title, 80)."**  $state";
            $options[] = ['label' => Text::label((string) $ticket->title), 'value' => (string) $ticket->uuid, 'description' => Text::label($state)];
        }

        return Cards::message('', Cards::rows([['type' => 'StringSelect', 'custom_id' => 'tk', 'placeholder' => $cards->say('tickets_choose'), 'options' => $options]], [$cards->button('t', 'refresh')]),
            [Cards::page($cards->say('menu_tickets'), implode("\n", $lines))]);
    }

    /** @return array<string, mixed> the last messages, and an answer */
    public static function one(Cards $cards, User $user, string $uuid, string $language): array
    {
        self::there() ?: throw new Refused('not_there');
        $ticket = self::all($user)->where('uuid', $uuid)->first() ?? throw new Refused('gone');
        $shown = \Support\Show::ticket($ticket, $user, false);
        $parts = [];
        foreach (array_slice((array) ($shown['messages'] ?? []), -self::MESSAGES) as $one) {
            // Notes of the team stay in the panel, whoever looks.
            if (! is_array($one) || ($one['inner'] ?? false) !== false || ! is_string($one['text'] ?? null) || trim($one['text']) === '') {
                continue;
            }
            $who = is_string($one['name'] ?? null) ? Text::name($one['name']) : $cards->say('tickets_team');
            $at = (int) strtotime((string) ($one['at'] ?? ''));
            $parts[] = "**$who**".($at > 0 ? " <t:$at:R>" : '')."\n".Text::name($one['text'], 600);
        }
        $buttons = [$cards->button("h:support:answer:$uuid:t", 'tickets_answer', 'Primary')];
        if ($ticket->state !== 'solved') {
            $buttons[] = $cards->button("h:support:solve:$uuid:?", 'tickets_solve', 'Success');
        }
        $path = self::team($user) && $ticket->user_id !== $user->id ? '/account/support-inbox/' : '/account/support/';

        return Cards::message('', Cards::rows($buttons, [$cards->button("tc:$uuid", 'refresh'), $cards->go(Bot::link($path.$uuid), 'open_panel'), $cards->button('t', 'tickets_back')]),
            [Cards::page(Text::title((string) $ticket->title), implode("\n\n", $parts) ?: $cards->say('tickets_empty'), self::state((string) $ticket->state, $language))]);
    }

    private static function state(string $state, string $language): string
    {
        $text = trans("ext-support::ui.state.$state", [], $language);

        return is_string($text) && ! str_contains($text, '::') ? $text : $state;
    }
}
