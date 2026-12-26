<?php

declare(strict_types=1);

namespace ZrzurBot;

use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;

/**
 * The start menu of the private chat: everything that concerns this person, by buttons and lists alone. Every screen is built anew from what
 * the person may see at that moment, so an old message shows nothing the person has since lost, and somebody else gets their own things.
 */
final class Menu
{
    private const int NOTICES = 8;

    private const int TICKETS = 8;

    private const int PAGE = 25;

    public function __construct(private readonly Cards $cards, private readonly User $user, private readonly string $language) {}

    public static function for(User $user, ?string $language = null): self
    {
        $language ??= Bot::fixed() ? Bot::ownLanguage() : Bot::language($user->language);

        return new self(new Cards($language), $user, $language);
    }

    /** @return array<string, mixed> only the entries that have something behind them for this person */
    public function home(string $word = 'menu_hello'): array
    {
        $buttons = [];
        if (People::servers($this->user)->exists()) {
            $buttons[] = $this->cards->button('z:servers', 'menu_servers', 'Primary');
        }
        if ($this->entries()->exists()) {
            $buttons[] = $this->cards->button('z:notices', 'menu_notices');
        }
        if ($this->hasTickets()) {
            $buttons[] = $this->cards->button('z:tickets', 'menu_tickets');
        }
        if ($this->kinds() !== []) {
            $buttons[] = $this->cards->button('z:prefs:1', 'menu_notify');
        }
        $buttons[] = $this->cards->button('z:account', 'menu_account');

        return Cards::message(
            $this->cards->say($word, ['name' => Text::name($this->user->username), 'panel' => Text::name((string) config('app.name'))]),
            Cards::rows(...array_chunk($buttons, 3)),
        );
    }

    /** @return array<string, mixed> the last messages for this person, also those that could not be delivered here */
    public function notices(): array
    {
        $parts = [];
        foreach ($this->entries()->orderByDesc('id')->limit(40)->get() as $entry) {
            [$extension, $kind] = explode('.', $entry->event, 2) + [1 => ''];
            $known = Kinds::all()[$entry->event] ?? null;
            if ($known === null || ! Kinds::open($known, $this->user) || ! $this->stillTheirs((string) ($entry->data['url'] ?? ''))) {
                continue;
            }
            $words = array_map(static fn (string $value): string => Text::name($value, 120), $entry->data['words'] ?? []);
            // Zrzur shows it in the reader's own time.
            $when = $entry->created_at === null ? '' : '<t:'.$entry->created_at->getTimestamp().':f>';
            $parts[] = "**$when**".($entry->state === 'failed' ? '  '.$this->cards->say('menu_by_mail') : '')."\n".Text::cut(Kinds::say($extension, "{$kind}_text", $this->language, $words), 300);
            if (count($parts) === self::NOTICES) {
                break;
            }
        }

        return Cards::message($parts === [] ? $this->cards->say('menu_no_notices') : Text::cut(implode("\n\n", $parts), 2000), Cards::rows([$this->back()]));
    }

    /** @return array<string, mixed> */
    public function tickets(): array
    {
        if (! $this->hasTickets()) {
            return $this->home();
        }
        $lines = $links = [];
        foreach (\Support\Person::tickets($this->user)->orderByDesc('support_tickets.last_at')->limit(self::TICKETS)->get() as $ticket) {
            $title = Text::name((string) $ticket->title, 80);
            $lines[] = "**$title**  ".trans("ext-support::ui.state.$ticket->state", [], $this->language);
            if (count($links) < 4) {
                $links[] = ['type' => 'Button', 'style' => 'Link', 'label' => Text::label((string) $ticket->title, 40), 'url' => Bot::link("/account/support/$ticket->uuid")];
            }
        }

        return Cards::message(implode("\n", $lines), Cards::rows($links, [$this->back()]));
    }

    /** @return array<string, mixed> */
    public function account(): array
    {
        return Cards::message(
            $this->cards->say('menu_account_text', ['name' => Text::name($this->user->username), 'panel' => Text::name((string) config('app.name'))]),
            Cards::rows([$this->cards->button('z:leave', 'unlink', 'Danger'), $this->back()]),
        );
    }

    /** @return array<string, mixed> every kind this person can be told about, with how it reaches them now */
    public function prefs(int $page): array
    {
        $kinds = $this->kinds();
        if ($kinds === []) {
            return $this->home();
        }
        $pages = (int) ceil(count($kinds) / self::PAGE);
        $page = max(1, min($pages, $page));
        $prefs = Prefs::for($this->user->id);
        $options = [];
        foreach (array_slice($kinds, ($page - 1) * self::PAGE, self::PAGE, true) as $id => $kind) {
            $options[] = ['value' => $id, 'label' => Text::label(Kinds::name($id, $this->language), 80), 'description' => Text::cut($this->how($prefs->choice($id, $kind)), 90)];
        }
        $turn = $pages > 1 ? [
            ['disabled' => $page <= 1] + $this->cards->button('z:prefs:'.max(1, $page - 1), 'before'),
            ['disabled' => $page >= $pages] + $this->cards->button('z:prefs:'.min($pages, $page + 1).':', 'next'),
        ] : [];

        return Cards::message(
            $this->cards->say($prefs->chosen_at === null ? 'menu_notify_first' : 'menu_notify_text'),
            Cards::rows([['type' => 'StringSelect', 'custom_id' => 'z:kind', 'placeholder' => $this->cards->say('menu_choose_kind'), 'options' => $options]], $turn, [$this->back()]),
        );
    }

    /** @return array<string, mixed> one kind, with a switch for each way it can reach */
    public function kind(string $id): array
    {
        $kind = $this->kinds()[$id] ?? null;
        if ($kind === null) {
            return $this->prefs(1);
        }
        [$zrzur, $mail] = Prefs::for($this->user->id)->choice($id, $kind);
        $switch = fn (string $way, bool $on): array => $this->cards->button("z:set:$id:$way", "menu_{$way}_".($on ? 'on' : 'off'), $on ? 'Success' : 'Secondary');
        $switches = [$switch('zrzur', $zrzur), ...($kind['mail'] ? [$switch('mail', $mail)] : [])];

        return Cards::message(
            '**'.Text::name(Kinds::name($id, $this->language), 120)."**\n".$this->how([$zrzur, $mail]),
            Cards::rows($switches, [$this->cards->button('z:prefs:1', 'menu_back'), $this->back()]),
        );
    }

    /** One switch pressed. The same choices and the same rights as on the page. */
    public function set(string $id, string $way): array
    {
        $kind = $this->kinds()[$id] ?? null;
        if ($kind === null) {
            return $this->prefs(1);
        }
        $prefs = Prefs::for($this->user->id);
        [$zrzur, $mail] = $prefs->choice($id, $kind);
        $choices = $prefs->choices ?? [];
        $choices[$id] = ['zrzur' => $way === 'zrzur' ? ! $zrzur : $zrzur, 'mail' => $kind['mail'] && ($way === 'mail' ? ! $mail : $mail)];
        Prefs::query()->updateOrCreate(['user_id' => $this->user->id], ['chosen_at' => now(), 'choices' => $choices]);

        return $this->kind($id);
    }

    /** @param array{0: bool, 1: bool} $how */
    private function how(array $how): string
    {
        return $this->cards->say(match (true) {
            $how[0] && $how[1] => 'menu_both',
            $how[0] => 'menu_only_zrzur',
            $how[1] => 'menu_only_mail',
            default => 'menu_none',
        });
    }

    /** @return array<string, array<string, mixed>> */
    private function kinds(): array
    {
        return array_filter(Kinds::all(), fn (array $kind): bool => $kind['person'] && Kinds::open($kind, $this->user));
    }

    private function entries(): \Illuminate\Database\Eloquent\Builder
    {
        return Entry::query()->where('kind', 'person')->where('user_id', $this->user->id);
    }

    /** A notice about a server is shown only while the server is still theirs. */
    private function stillTheirs(string $url): bool
    {
        return preg_match('~/server/([0-9a-f]{8})(?:$|[/?#])~', $url, $found) !== 1 || People::server($this->user, $found[1]) !== null;
    }

    private function hasTickets(): bool
    {
        return class_exists(\Support\Person::class) && app(ExtensionRepository::class)->enabled()->has('support')
            && rescue(fn (): bool => \Support\Person::tickets($this->user)->exists(), false, false);
    }

    /** @return array<string, mixed> */
    private function back(): array
    {
        return $this->cards->button('z:home', 'menu_home');
    }
}
