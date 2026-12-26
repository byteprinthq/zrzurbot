<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule as Must;
use RuntimeException;

/** The bots of the panel beside its first. Everything about one of them is set on the same pages as for the first (Which). */
final class BotsController
{
    /** What one bot can take over from another; roles and channels only when both are in the same chat server. */
    private const array COPIED = ['language', 'fixed', 'actions', 'show_address', 'shown_name', 'card_colour', 'foot'];

    public function index(): JsonResponse
    {
        $more = Own::more()->orderBy('id')->get()->map(self::shown(...))->all();

        // The first is listed without a token too as long as there are others, or nobody could come back to it.
        return new JsonResponse(['most' => Own::MORE, 'bots' => $more === [] && Bot::text('bot_id') === '' ? [] : [self::shown(null), ...$more]]);
    }

    /** @return array<string, mixed> */
    private static function shown(?Own $bot): array
    {
        return Own::as($bot, static fn (): array => [
            'id' => $bot?->id, 'label' => $bot?->label ?? '', 'name' => Bot::text('bot_name'), 'avatar' => Bot::text('avatar') ?: null,
            'server' => Bot::text('server_name'), 'language' => Bot::ownLanguage(), 'fixed' => Bot::fixed(), 'enabled' => $bot === null || $bot->enabled,
            'state' => match (true) {
                $bot !== null && ! $bot->enabled => 'off',
                $bot !== null && $bot->api !== Bot::api() => 'other',
                $bot?->problem === 'token' || ($bot === null && Gateway::waiting()) => 'token',
                ! Bot::ready() => 'unfinished',
                Gateway::listening($bot) => 'online',
                default => 'silent',
            },
        ]);
    }

    /** A new one starts with its token. The steps after that are those of the first. */
    public function store(Request $request): JsonResponse
    {
        if (Bot::text('bot_id') === '') {
            throw Problem::of(409, 'token_first');
        }
        $lock = Cache::lock('zrzurbot:own-new', 30);
        if (! $lock->block(5)) {
            throw Problem::of(429, 'slow');
        }
        try {
            if (Own::more()->count() >= Own::MORE) {
                throw Problem::of(422, 'bots_full');
            }

            return $this->token($request, null);
        } finally {
            $lock->release();
        }
    }

    /** The token of a new bot, or another one for the same. A different bot is a new one: what belongs to this one would be in the wrong place there. */
    public function token(Request $request, ?Own $bot): JsonResponse
    {
        $request->validate(['token' => ['required', 'string', 'min:20', 'max:300', 'regex:/^[\x21-\x7E]+$/D'], 'label' => ['nullable', 'string', 'max:60']]);
        $token = $request->string('token')->toString();
        // All bots of a panel are at the same Zrzur, because the people they know are.
        $api = Bot::api();
        try {
            $there = new Api($api, $token, Bot::privateNetwork());
            [$me, $node] = [$there->me(), $there->node()];
        } catch (RuntimeException $problem) {
            throw Problem::from($problem);
        }
        $id = $me['_id'] ?? null;
        if (! Bot::isId($id) || ! is_array($me['bot'] ?? null)) {
            throw Problem::of(422, 'no_bot');
        }
        if ($id === Own::as(null, static fn (): string => Bot::text('bot_id')) || Own::query()->where('bot_id', $id)->when($bot !== null, static fn ($query) => $query->whereKeyNot($bot->id))->exists()) {
            throw Problem::of(422, Own::query()->where('bot_id', $id)->whereNotNull('server_id')->exists() ? 'bot_of_server' : 'bot_there');
        }
        if ($bot !== null && $bot->bot_id !== $id) {
            throw Problem::of(422, 'bot_another');
        }
        $app = $node['app'] ?? null;
        $files = $node['features']['autumn']['url'] ?? null;
        $columns = [
            'api' => $api, 'token' => Crypt::encryptString($token), 'token_hash' => Own::hash($token), 'problem' => null, 'user_id' => $request->user()->id,
            'app' => is_string($app) && filter_var($app, FILTER_VALIDATE_URL) && preg_match('~^https?://~', $app) === 1 ? rtrim($app, '/') : 'https://app.zrzur.com',
            'name' => Text::label((string) ($me['display_name'] ?? $me['username'] ?? ''), 60),
            'avatar' => is_string($me['avatar']['_id'] ?? null) && is_string($files) ? rtrim($files, '/').'/avatars/'.rawurlencode($me['avatar']['_id']) : '',
        ];
        $new = $bot === null;
        if ($new) {
            $bot = Own::query()->create($columns + ['server_id' => null, 'bot_id' => $id, 'label' => (trim($request->string('label')->toString()) === '' ? '' : Text::label($request->string('label')->toString(), 60)),
                'language' => Own::as(null, Bot::ownLanguage(...)), 'mark' => '', 'enabled' => true]);
        } else {
            $bot->update($columns);
        }

        return Own::as($bot, static function () use ($node, $me, $id, $new): JsonResponse {
            Bot::settings()->set('owner_id', (string) ($me['bot']['owner'] ?? ''));
            AdminController::abilities($node, $id);
            $admin = new AdminController;
            if ($new) {
                $servers = rescue(Gateway::servers(...), [], false);
                if (count($servers) === 1) {
                    rescue(static fn () => $admin->choose($servers[0]['id']), null, false);
                }
            }

            return $admin->state();
        });
    }

    /** What the administrator calls it, and whether it is on. Switched off, it leaves nothing in the chat that nobody answers; switched on, its cards and messages come back. */
    public function update(Request $request, int $bot): JsonResponse
    {
        $found = self::find($bot);
        $request->validate(['label' => ['present', 'nullable', 'string', 'max:60'], 'enabled' => ['required', 'boolean']]);
        $on = $request->boolean('enabled');
        if ($found->enabled && ! $on && $found->chat_id !== null) {
            Own::as($found, AdminController::leave(...));
        }
        $found->update(['label' => (trim($request->string('label')->toString()) === '' ? '' : Text::label($request->string('label')->toString(), 60)), 'enabled' => $on] + ($found->enabled === $on ? [] : ['mark' => '']));

        return $this->index();
    }

    /** Takes over from another bot how it speaks, looks and what it may. Its own chat server, posts and rules stay as they are. */
    public function copy(Request $request, int $bot): JsonResponse
    {
        $to = self::find($bot);
        $request->validate(['from' => ['present', 'nullable', 'integer', Must::notIn([$bot])]]);
        $from = $request->input('from') === null ? null : self::find($request->integer('from'));
        [$values, $chat, $rules] = Own::as($from, static function (): array {
            $settings = Bot::settings();
            $values = [];
            foreach (self::COPIED as $key) {
                $values[$key] = $settings->get($key);
            }

            return [$values + ['channels' => Bot::many('channels'), 'roles' => Bot::many('roles')], Bot::text('server_id'), array_combine(Bot::COMMANDS, array_map(Bot::commandRule(...), Bot::COMMANDS))];
        });
        if ($chat === '' || $chat !== (string) $to->chat_id) {
            unset($values['channels'], $values['roles']);
            $rules = array_map(static fn (array $rule): array => ['roles' => [], 'channels' => [], 'closed' => []] + $rule, $rules);
        }
        Texts::copy($from?->id, $to->id);
        Own::as($to, static function () use ($values, $rules): void {
            // What the other never set goes back to what it is without a choice.
            Bot::forget(...array_keys(array_filter($values, is_null(...))));
            Bot::settings()->setMany(array_filter($values, static fn (mixed $value): bool => $value !== null) + ['command_rules' => $rules]);
            Post::query()->where('own_id', Bot::$own->id)->update(['shown' => null, 'shown_at' => null]);
            Note::again();
            if (Bot::ready() && Bot::text('commands') !== Commands::mark()) {
                // Zrzur may be away: the listener writes them again by itself.
                rescue(Commands::register(...), null, false);
            }
        });

        return Own::as($to->fresh(), static fn (): JsonResponse => (new AdminController)->state());
    }

    private static function find(int $bot): Own
    {
        return Own::more()->find($bot) ?? throw Problem::of(404, 'gone');
    }
}
