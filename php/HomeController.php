<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Shop\Shop;

/** What an administrator wants to know first: what is still to be done, what is broken, what was sold, and what the bot did last. */
final class HomeController
{
    public function __invoke(Request $request): JsonResponse
    {
        $first = Bot::$own === null;
        $shop = $first && Shopping::there() ? rescue(static fn (): array => self::shop($request), null, false) : null;
        $notes = Note::placed()->get(['id', 'title', 'text', 'problem', 'message_id']);

        return new JsonResponse([
            'begin' => ['post' => $notes->isNotEmpty(), 'people' => Link::query()->exists(), 'products' => $shop === null ? null : $shop['products'] > 0,
                // In the language the bot writes in, like the buttons under it.
                'text' => (string) trans('ext-'.Bot::ID.'::ui.'.($shop === null ? 'begin_text' : 'begin_text_shop'), [], Bot::ownLanguage())],
            'shop' => $shop,
            'problems' => [
                ...$notes->whereNotNull('problem')->map(static fn (Note $one): array => ['kind' => 'note', 'name' => Text::cut($one->title ?: trim(strtok($one->text, "\n") ?: ''), 80)])->values(),
                ...Post::query()->with('server')->where('own_id', Bot::$own?->id)->whereNotNull('problem')->limit(10)->get()->map(static fn (Post $one): array => ['kind' => 'post', 'name' => (string) $one->server?->name]),
                ...(($failed = Entry::query()->where('state', 'failed')->where('kind', '!=', 'command')->where('created_at', '>', now()->subDay())->count()) > 0 && $first ? [['kind' => 'failed', 'name' => (string) $failed]] : []),
                ...($first && Bot::text('buyers_problem') !== '' && Buyers::role() !== '' && Shopping::there() ? [['kind' => 'buyers', 'name' => '']] : []),
            ],
            'last' => $first ? RuleController::lines(Entry::query()->orderByDesc('id')->limit(5)->get(), $request->user()->language) : [],
        ]);
    }

    /** @return array{today: string, month: string, orders: int, ending: int, requests: int, products: int, open: bool} */
    private static function shop(Request $request): array
    {
        $user = $request->user();
        $sales = Shop::sales($user);
        $language = Bot::language($user->language);

        return ['today' => Shop::money($sales['today']['total'], $language), 'month' => Shop::money($sales['month']['total'], $language), 'orders' => $sales['month']['orders'], 'ending' => $sales['ending'],
            'requests' => $sales['requests'], 'products' => count(array_filter(Shop::stock($user), static fn (array $one): bool => $one['visible'])), 'open' => Shop::open()];
    }
}
