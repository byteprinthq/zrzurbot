<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Support\Facades\Notification;
use Pterodactyl\Models\User;
use RuntimeException;

/** One line of the queue for one person: a private message of the bot, or, when that cannot work, an e-mail. */
final class ToPerson
{
    public static function send(Entry $entry): void
    {
        $user = User::query()->find($entry->user_id);
        if ($user === null) {
            self::close($entry, 'failed', 'gone');

            return;
        }
        // The right may have been taken away since it was queued: then not by Zrzur and not by e-mail.
        $kind = Kinds::all()[$entry->event] ?? null;
        if ($kind !== null && ! Kinds::open($kind, $user)) {
            self::close($entry, 'failed', 'right');

            return;
        }
        $who = Who::of($user);
        // Disconnected since it was queued.
        if ($who === null) {
            self::fallBack($entry, $user, 'unlinked');

            return;
        }
        try {
            $api = Api::bot();
            $api->send($api->direct($who->zrzur_id), self::message($entry, Bot::language($user->language)), "zbot-p$entry->id");
        } catch (ApiProblem $problem) {
            if ($problem->type === 'DuplicateNonce') {
                self::close($entry, 'sent', null);
            } elseif ($problem->status === 429) {
                $entry->update(['due_at' => now()->addSeconds(max(5, (int) ceil($problem->wait / 1000))), 'reason' => 'busy']);
            } elseif (in_array($problem->status, [400, 403, 404], true)) {
                self::fallBack($entry, $user, 'closed');
            } elseif ($entry->tries + 1 >= Send::TRIES || $entry->created_at?->lt(now()->subMinutes(30))) {
                // Half an hour late is late enough for a person: the e-mail takes over.
                self::fallBack($entry, $user, $problem->reason());
            } else {
                $entry->update(['tries' => $entry->tries + 1, 'reason' => $problem->reason(), 'due_at' => now()->addMinutes(min(10, 2 ** $entry->tries))]);
            }

            return;
        } catch (RuntimeException $problem) {
            report($problem);
            self::fallBack($entry, $user, 'address');

            return;
        }
        self::close($entry, 'sent', null);
    }

    /** @return array<string, mixed> */
    public static function message(Entry $entry, string $language): array
    {
        [$extension, $kind] = explode('.', $entry->event, 2) + [1 => ''];
        $data = $entry->data ?? [];
        $words = array_map(static fn (string $value): string => Text::name($value, 500), $data['words'] ?? []);
        $buttons = [];
        foreach ($data['actions'] ?? [] as $one) {
            $label = Text::label(Kinds::say($extension, "action.{$one['label']}", $language), 80);
            $id = "h:$extension:{$one['action']}:{$one['data']}".(($one['text'] ?? false) ? ':t' : ($one['sure'] ? ':?' : ''));
            if ($one['url'] !== null) {
                $buttons[] = ['type' => 'Button', 'style' => 'Link', 'label' => $label, 'url' => $one['url']];
            } elseif (strlen($id) <= 100) {
                $buttons[] = ['type' => 'Button', 'style' => $one['style'], 'label' => $label, 'custom_id' => $id];
            }
        }
        if (($data['url'] ?? null) !== null) {
            $buttons[] = ['type' => 'Button', 'style' => 'Link', 'label' => Bot::say('open_panel', $language), 'url' => $data['url']];
        }
        $message = ['content' => Text::cut(Kinds::say($extension, "{$kind}_text", $language, $words), 2000)];

        $menu = ['type' => 'Button', 'style' => 'Secondary', 'label' => Bot::say('menu_button', $language), 'custom_id' => 'z:home'];

        return $message + ['components' => Cards::rows($buttons, [$menu])];
    }

    /** The e-mail when the person has not one already. */
    private static function fallBack(Entry $entry, User $user, string $reason): void
    {
        $data = $entry->data ?? [];
        if (! ($data['mail'] ?? false)) {
            [$extension, $kind] = explode('.', $entry->event, 2) + [1 => ''];
            $language = Bot::language($user->language);
            Notification::send($user, new Letter(
                Kinds::say($extension, $kind, $language),
                Kinds::say($extension, "{$kind}_text", $language, $data['words'] ?? []),
                Bot::say('open_panel', $language),
                $data['url'] ?? Bot::link('/'),
            ));
        }
        self::close($entry, 'failed', $reason);
    }

    private static function close(Entry $entry, string $state, ?string $reason): void
    {
        $entry->update(['state' => $state, 'reason' => $reason, 'done_at' => now()]);
    }
}
