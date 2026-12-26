<?php

declare(strict_types=1);

namespace ZrzurBot;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule as Must;
use Pterodactyl\Models\Server;
use RuntimeException;

/** The page of the administrators. What was entered as a secret is never given out again, only whether it is there. */
final class AdminController
{
    private const array KEYS = ['api', 'app', 'token', 'secret', 'bot_id', 'bot_name', 'server_id', 'server_name', 'avatar', 'owner_id', 'dms', 'public', 'fixed', 'channels', 'roles', 'actions', 'language', 'commands', 'commands_at', 'ping_at', 'contact_at', 'other_bot', 'show_address', 'command_rules', 'owners', 'owner_channels', 'shown_name', 'card_colour', 'foot', 'buyers_role', 'buyers_problem', 'shop_there'];

    /** See the channel, read back, write, show cards. Nothing to look after other people. */
    public const int RIGHTS = (1 << 20) | (1 << 21) | (1 << 22) | (1 << 26) | (1 << 28);

    public function state(): JsonResponse
    {
        $settings = Bot::settings();
        $bot = Bot::text('bot_id');

        return new JsonResponse([
            'which' => Bot::$own?->id,
            'label' => (string) Bot::$own?->label,
            'enabled' => Bot::$own === null || Bot::$own->enabled,
            'fixed' => $settings->get('fixed') === true,
            'api' => Bot::api(),
            'own' => Bot::api() !== Bot::API,
            'app' => Bot::text('app') ?: null,
            'bot' => $bot === '' ? null : ['id' => $bot, 'name' => Bot::text('bot_name')],
            'invite' => $bot === '' ? null : Bot::text('app')."/bot/$bot?permissions=".self::RIGHTS,
            'server' => Bot::text('server_id') === '' ? null : ['id' => Bot::text('server_id'), 'name' => Bot::text('server_name')],
            'secret' => Bot::text('secret') !== '',
            'listening' => Gateway::listening(Bot::$own),
            'dms' => $settings->get('dms') === true,
            'public' => $settings->get('public') === true,
            'avatar' => Bot::text('avatar') ?: null,
            'address' => Bot::address(),
            'reachable' => str_starts_with(Bot::address(), 'https://') || Bot::privateNetwork(),
            'ping' => self::when($settings->get('ping_at')),
            'contact' => self::when($settings->get('contact_at')),
            'other_bot' => $settings->get('other_bot') === true,
            'commands' => Bot::ready() && Bot::text('commands') === Commands::mark(),
            'command_rules' => $rules = array_combine(Bot::commands(), array_map(Bot::commandRule(...), Bot::commands())),
            'command_people' => (object) Link::query()->with('user')->whereIn('zrzur_id', array_merge(...array_values(array_column($rules, 'people'))))->get()->mapWithKeys(static fn (Link $link): array => [$link->zrzur_id => (string) ($link->user?->username ?? $link->name)])->all(),
            'look' => ['name' => Bot::shownName(), 'colour' => Bot::cardColour(), 'foot' => Bot::foot()],
            'own_bots' => ['on' => Own::allowed(), 'most' => Own::most(), 'count' => Own::query()->whereNotNull('server_id')->count(), 'limit' => Own::LIMIT],
            'owners' => ['on' => Bot::ownersMay(), 'channels' => Bot::ownerChannels()],
            'buyers' => Bot::$own === null && Shopping::there() ? ['role' => Buyers::role(), 'problem' => Bot::text('buyers_problem')] : null,
            'studio' => app(\Pterodactyl\Services\Extensions\ExtensionRepository::class)->enabled()->has('botstudio'),
            'language' => Bot::ownLanguage(),
            'limits' => ['channels' => Bot::many('channels'), 'roles' => Bot::many('roles'), 'actions' => Bot::actions(), 'address' => Bot::showsAddress()],
        ]);
    }

    /** Where the developer portal of an own Zrzur is: its API says where its app lives. No token goes with this. */
    public function portal(Request $request): JsonResponse
    {
        $request->validate(['api' => ['required', 'string', 'max:200']]);
        $api = rtrim(trim($request->string('api')->toString()), '/');
        $app = null;
        $this->ask(static function () use ($api, &$app): void {
            Outside::parts($api, Bot::privateNetwork());
            $app = (new Api($api, '', Bot::privateNetwork()))->node()['app'] ?? null;
        });

        return new JsonResponse(['app' => is_string($app) && preg_match('~^https?://~', $app) === 1 && filter_var($app, FILTER_VALIDATE_URL) ? rtrim($app, '/') : null]);
    }

    /** Whether this Zrzur lets anybody write to a bot, and whether this bot may be found: both decide how people can connect. */
    public static function abilities(array $node, string $bot): void
    {
        Bot::settings()->setMany(['dms' => ($node['features']['bot_dms'] ?? false) === true, 'public' => rescue(static fn () => Api::bot()->isPublic($bot), false, false)]);
    }

    /** Address and token always come together: a token never goes to an address it was not given for. */
    public function bot(Request $request): JsonResponse
    {
        if (Bot::$own !== null) {
            return (new BotsController)->token($request, Bot::$own);
        }
        $request->validate(['api' => ['nullable', 'string', 'max:200'], 'token' => ['required', 'string', 'min:20', 'max:300', 'regex:/^[\x21-\x7E]+$/D']]);
        $api = rtrim(trim($request->string('api')->toString()) ?: Bot::API, '/');
        $token = $request->string('token')->toString();
        [$me, $node] = $this->ask(function () use ($api, $token): array {
            Outside::parts($api, Bot::privateNetwork());
            $there = new Api($api, $token, Bot::privateNetwork());

            return [$there->me(), $there->node()];
        }, saved: false);
        if (! Bot::isId($me['_id'] ?? null) || ! is_array($me['bot'] ?? null)) {
            throw Problem::of(422, 'no_bot');
        }
        if (Own::query()->where('bot_id', $me['_id'])->exists()) {
            throw Problem::of(422, Own::more()->where('bot_id', $me['_id'])->exists() ? 'bot_there' : 'bot_of_server');
        }
        $app = is_string($node['app'] ?? null) && filter_var($node['app'], FILTER_VALIDATE_URL) && preg_match('~^https?://~', $node['app']) ? rtrim($node['app'], '/') : 'https://app.zrzur.com';
        $settings = Bot::settings();
        if ($api !== Bot::api()) {
            // Another Zrzur has other people behind the same kind of ids, and knows none of the other bots.
            Link::query()->delete();
            Rule::query()->where('own_id', Bot::$own?->id)->delete();
        }
        if ($api !== Bot::api() || $me['_id'] !== Bot::text('bot_id')) {
            Post::query()->where('own_id', Bot::$own?->id)->delete();
            Note::mine()->delete();
            Bot::forget(...array_diff(self::KEYS, ['language', 'actions']));
        }
        $files = $node['features']['autumn']['url'] ?? null;
        $picture = is_string($me['avatar']['_id'] ?? null) && is_string($files) ? rtrim($files, '/').'/avatars/'.rawurlencode($me['avatar']['_id']) : '';
        $settings->setMany(['api' => $api, 'app' => $app, 'bot_id' => $me['_id'], 'bot_name' => Text::label((string) ($me['display_name'] ?? $me['username'] ?? ''), 60), 'avatar' => $picture, 'owner_id' => (string) ($me['bot']['owner'] ?? '')]);
        $settings->setSecret('token', $token);
        self::abilities($node, $me['_id']);
        // Added to exactly one server already: nothing to choose.
        if (Bot::text('server_id') === '') {
            $servers = rescue(Gateway::servers(...), []);
            if (count($servers) === 1) {
                rescue(fn () => $this->choose($servers[0]['id']));
            }
        }

        return $this->state();
    }

    public function server(Request $request): JsonResponse
    {
        $request->validate(['server' => ['required', 'string', 'max:300']]);
        // The id, or the address of a page of the server.
        if (preg_match('~(?:^|/server/)([0-9A-HJKMNP-TV-Z]{26})(?:$|[/?#])~D', trim($request->string('server')->toString()), $found) !== 1) {
            throw Problem::of(422, 'server_id');
        }
        if (Bot::text('token') === '') {
            throw Problem::of(409, 'token_first');
        }
        $this->choose($found[1]);

        return $this->state();
    }

    public function choose(string $server): void
    {
        try {
            $there = Api::bot()->server($server);
        } catch (ApiProblem $problem) {
            throw $problem->status === 404 || $problem->status === 403 ? Problem::of(422, 'not_in_server') : Problem::from($problem);
        } catch (RuntimeException $problem) {
            throw Problem::from($problem);
        }
        $settings = Bot::settings();
        if ($server !== Bot::text('server_id')) {
            Post::query()->where('own_id', Bot::$own?->id)->delete();
            Note::mine()->delete();
            Bot::forget('channels', 'roles', 'commands', 'commands_at', 'command_rules', 'owner_channels', ...(Bot::$own === null ? ['buyers_role', 'buyers_problem'] : []));
            Bot::$own === null && DB::table('zrzurbot_buyers')->delete();
            // Their channels were on the other chat server. Webhooks stay.
            Rule::query()->where('own_id', Bot::$own?->id)->whereNotNull('channel_id')->update(['enabled' => false]);
        }
        $settings->setMany(['server_id' => $server, 'server_name' => Text::label((string) ($there['name'] ?? ''), 80)]);
        $this->ask(Commands::register(...));
    }

    /** The chat servers the bot was added to, to choose from. */
    public function found(): JsonResponse
    {
        if (Bot::text('token') === '') {
            throw Problem::of(409, 'token_first');
        }
        $found = [];
        $this->ask(static function () use (&$found): void {
            // Asked first: it says clearly when the token is no longer good.
            Api::bot()->me();
            $found = Gateway::servers();
        });

        return new JsonResponse($found);
    }

    /** A first message, to see it arrive: into a channel, or privately to whoever made the bot. */
    public function hello(Request $request): JsonResponse
    {
        $this->ready();
        $request->validate(['channel' => ['nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D']]);
        $channel = $request->input('channel');
        $this->ask(static function () use ($channel): void {
            $api = Api::bot();
            $api->send($channel ?? $api->direct(Bot::text('owner_id')), ['content' => Bot::say('hello', Bot::ownLanguage(), ['panel' => Text::name((string) config('app.name'))])]);
        });

        return $this->state();
    }

    public function secret(Request $request): JsonResponse
    {
        $request->validate(['secret' => ['required', 'string', 'max:200']]);
        $secret = trim($request->string('secret')->toString());
        if (preg_match('/^zrzur_sign_[0-9a-f]{64}$/D', $secret) !== 1) {
            throw Problem::of(422, 'secret');
        }
        Bot::settings()->setSecret('secret', $secret);
        Bot::forget('ping_at', 'contact_at', 'other_bot');

        return $this->state();
    }

    /** Asks Zrzur whether token, server and commands are still right. */
    public function check(): JsonResponse
    {
        $this->ready();
        $this->ask(static function (): void {
            $me = Api::bot()->me();
            self::abilities(Api::bot()->node(), (string) Bot::text('bot_id'));
            $there = Api::bot()->server(Bot::text('server_id'));
            Bot::settings()->setMany(['bot_name' => Text::label((string) ($me['username'] ?? ''), 60), 'server_name' => Text::label((string) ($there['name'] ?? ''), 80)]);
        });

        return $this->state();
    }

    public function commands(): JsonResponse
    {
        $this->ready();
        $this->ask(Commands::register(...));

        return $this->state();
    }

    public function disconnect(): Response
    {
        Bot::$own === null ? self::clear() : Bot::$own->away();

        return new Response(status: 204);
    }

    /** Takes commands and cards out of the chat as well as it still can, then everything here. */
    public static function clear(): void
    {
        self::leave();
        $own = Own::query()->exists();
        Entry::query()->where(static fn ($any) => $any->whereNull('rule_id')->orWhereNotIn('rule_id', Rule::query()->whereNotNull('own_id')->select('id')))->delete();
        Rule::query()->where('own_id', Bot::$own?->id)->delete();
        Post::query()->where('own_id', Bot::$own?->id)->delete();
        Note::mine()->delete();
        Texts::clear(null);
        DB::table('zrzurbot_buyers')->delete();
        if ($own) {
            // The bots of the servers stay, and with them the people who use them and the Zrzur they are on.
            Bot::forget(...array_diff(self::KEYS, ['api', 'actions', 'command_rules']));

            return;
        }
        DB::table('zrzurbot_seen')->delete();
        Link::query()->delete();
        Bot::forget(...self::KEYS);
    }

    /** The bots of the servers fall silent too: when the extension is switched off or removed. */
    public static function leaveOwn(): void
    {
        $until = microtime(true) + 20;
        foreach (Own::running() as $own) {
            if (microtime(true) > $until) {
                break;
            }
            if ($own->chat_id !== null) {
                // A further bot of the panel takes its cards with it, as the first does.
                rescue(static fn () => Own::as($own, $own->server_id === null ? self::leave(...) : static fn () => Api::bot()->commands($own->bot_id, $own->chat_id, [])), null, false);
            }
        }
        // Written again once somebody listens again.
        Own::query()->update(['mark' => '']);
    }

    /** Nothing in the chat that nobody answers any more. What is stored here stays, so switching on again brings it back. */
    public static function leave(): void
    {
        if (Bot::ready()) {
            $until = microtime(true) + 15;
            try {
                Api::bot()->commands(Bot::text('bot_id'), Bot::text('server_id'), []);
                foreach (Post::query()->where('own_id', Bot::$own?->id)->whereNotNull('message_id')->get() as $post) {
                    if (microtime(true) > $until) {
                        break;
                    }
                    self::take($post, $until);
                }
                foreach (Note::mine()->whereNotNull('message_id')->get() as $note) {
                    if (microtime(true) > $until) {
                        break;
                    }
                    $note->take($until);
                }
            } catch (RuntimeException) {
                // Zrzur does not answer or the token is no longer good. That must not keep anybody from leaving.
            }
            Post::query()->where('own_id', Bot::$own?->id)->update(['message_id' => null, 'shown' => null]);
            Note::mine()->where(static fn ($any) => $any->whereNull('problem')->orWhere('problem', '!=', 'gone'))->update(['message_id' => null]);
            Bot::forget('commands', 'commands_at');
            Cache::forget('zrzurbot:commands-wait');
        }
    }

    public function limits(Request $request): JsonResponse
    {
        $this->ready();
        $request->validate([
            'channels' => ['present', 'array', 'max:100'], 'channels.*' => ['string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'roles' => ['present', 'array', 'max:100'], 'roles.*' => ['string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'actions' => ['present', 'array'], 'actions.*' => ['string', Must::in(Bot::ACTIONS)],
                        'address' => ['required', 'boolean'],
        ]);
        Bot::settings()->setMany([
            'channels' => array_values(array_unique($request->array('channels'))),
            'roles' => array_values(array_unique($request->array('roles'))),
            'actions' => array_values(array_unique($request->array('actions'))),
            'show_address' => $request->boolean('address'),
        ]);
        if (Bot::text('commands') !== Commands::mark()) {
            $this->ask(Commands::register(...));
        }

        return $this->state();
    }

    /** Whether servers may have a bot of their own, and how many of these there may be. */
    public function own(Request $request): JsonResponse
    {
        $request->validate(['on' => ['required', 'boolean'], 'most' => ['required', 'integer', 'min:1', 'max:'.Own::LIMIT]]);
        Bot::settings()->setMany(['own_bots' => $request->boolean('on'), 'own_most' => $request->integer('most')]);

        return $this->state();
    }

    /** The role for everybody with a running server from the shop. Empty: none. */
    public function buyers(Request $request): JsonResponse
    {
        Bot::$own === null && Shopping::there() || throw Problem::of(404, 'gone');
        $role = (string) ($request->validate(['role' => ['present', 'nullable', 'string', 'max:26']])['role'] ?? '');
        if ($role !== '') {
            try {
                $roles = array_column(self::there()['roles'], null, 'id');
            } catch (RuntimeException $problem) {
                throw Problem::from($problem);
            }
            ($roles[$role]['givable'] ?? false) || throw Problem::of(422, 'role_power');
        }
        Buyers::set($role);

        return $this->state();
    }

    /** Lets the owner of this panel switch messages by the panel's bot on from the page of a server. */
    public function owners(Request $request): JsonResponse
    {
        $this->ready();
        $request->validate(['channels' => ['required', 'array', 'min:1', 'max:50'], 'channels.*' => ['string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D']]);
        Bot::settings()->setMany(['owners' => true, 'owner_channels' => array_values(array_unique($request->array('channels')))]);

        return $this->state();
    }

    /** Tells Zrzur the commands again when they are not what it was told. */
    public function renew(): void
    {
        if (Bot::text('commands') !== Commands::mark()) {
            $this->ask(Commands::register(...));
        }
    }

    /** How the bot looks, and whether owners of servers may set messages. */
    public function look(Request $request): JsonResponse
    {
        $this->ready();
        $request->validate([
            'name' => ['nullable', 'string', 'max:32'], 'colour' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/D'], 'foot' => ['sometimes', 'nullable', 'string', 'max:100'],
            'language' => ['required', 'string', Must::in(Bot::LANGUAGES)], 'fixed' => ['nullable', 'boolean'],
            'owners' => ['required', 'boolean'], 'channels' => ['present', 'array', 'max:50'], 'channels.*' => ['string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
        ]);
        Bot::settings()->setMany([
            'shown_name' => trim($request->string('name')->toString()) === '' ? '' : Text::label($request->string('name')->toString(), 32),
            'card_colour' => $request->string('colour')->toString(),
            'foot' => ! $request->has('foot') ? Bot::foot() : (trim($request->string('foot')->toString()) === '' ? '' : Text::quiet(Text::label($request->string('foot')->toString(), 100))),
            'language' => $request->string('language')->toString(),
            'fixed' => $request->boolean('fixed'),
            // Owners of servers write through the first bot.
        ] + (Bot::$own !== null ? [] : ['owners' => $request->boolean('owners'), 'owner_channels' => array_values(array_unique($request->array('channels')))]));
        // Cards are written again with the new look.
        Post::query()->where('own_id', Bot::$own?->id)->update(['shown' => null, 'shown_at' => null]);
        // Its messages too, whose colour and button names may be those of the bot, and in a language of its own the commands.
        Note::again();
        $this->renew();

        return $this->state();
    }

    /** Channels and roles of the chat server, to choose from. */
    public function places(): JsonResponse
    {
        $this->ready();

        return new JsonResponse($this->ask(static fn (): array => self::there()));
    }

    /** @return array{channels: list<array{id: string, name: string}>, roles: list<array{id: string, name: string, givable: bool}>} */
    public static function there(): array
    {
        $there = Api::bot()->server(Bot::text('server_id'));
        $channels = $roles = [];
        foreach ((array) ($there['channels'] ?? []) as $channel) {
            if (is_array($channel) && Bot::isId($channel['_id'] ?? null) && ($channel['channel_type'] ?? null) === 'TextChannel') {
                $channels[] = ['id' => $channel['_id'], 'name' => Text::label((string) ($channel['name'] ?? ''), 60)];
            }
        }
        foreach ((array) ($there['roles'] ?? []) as $id => $role) {
            if (is_array($role) && Bot::isId($id)) {
                $roles[] = ['id' => $id, 'name' => Text::label((string) ($role['name'] ?? ''), 60), 'givable' => Roles::givable($role)];
            }
        }

        return ['channels' => $channels, 'roles' => $roles];
    }

    public function servers(Request $request): JsonResponse
    {
        $search = Text::cut(trim($request->string('q')->toString()), 100);
        $servers = Server::query()->when($search !== '', function ($query) use ($search): void {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($any) => $any->where('name', 'like', $like)->orWhere('uuidShort', 'like', $like));
        })->orderBy('name')->limit(30)->get(['id', 'name', 'uuidShort']);

        return new JsonResponse($servers->map(fn (Server $server): array => ['id' => $server->uuidShort, 'name' => $server->name])->values());
    }

    public function links(Request $request): JsonResponse
    {
        $search = Text::cut(trim((string) $request->query('search', '')), 60);
        $like = '%'.addcslashes($search, '%_\\').'%';
        $page = Link::query()->with('user')->when($search !== '', static fn ($some) => $some->where(static fn ($any) => $any->where('name', 'like', $like)->orWhereHas('user', static fn ($user) => $user->where('username', 'like', $like))))
            ->orderByDesc('id')->paginate(20, page: max(1, $request->integer('page', 1)));

        return new JsonResponse(['pages' => $page->lastPage(), 'total' => $page->total(), 'links' => array_map(static fn (Link $link): array => [
            'id' => $link->id, 'user' => $link->user?->username, 'name' => $link->name, 'zrzur' => $link->zrzur_id,
            'since' => $link->created_at?->toIso8601String(), 'used' => $link->used_at?->toIso8601String(),
        ], $page->items())]);
    }

    public function unlink(int $link): Response
    {
        LinkController::end(Link::query()->with('user')->find($link) ?? throw Problem::of(404, 'gone'));

        return new Response(status: 204);
    }

    public function posts(): JsonResponse
    {
        return new JsonResponse(Post::query()->where('own_id', Bot::$own?->id)->with('server')->orderBy('id')->get()->map(self::shown(...))->values());
    }

    /** @return array<string, mixed> */
    public static function shown(Post $post): array
    {
        return [
            'id' => $post->id, 'server' => ['id' => $post->server?->uuidShort, 'name' => $post->server?->name], 'channel' => $post->channel_id,
            'card' => $post->card, 'address' => $post->address, 'every' => $post->every ?? 5, 'alerts' => $post->alerts, 'state' => $post->state, 'problem' => $post->problem, 'shown' => $post->shown_at?->toIso8601String(),
        ];
    }

    public function addPost(Request $request): JsonResponse
    {
        $this->ready();
        $request->validate(['server' => ['required', 'string', 'max:20'], 'channel' => ['required', 'string', 'max:40']]);
        $given = self::given($request);
        $server = Server::query()->where('uuidShort', $request->string('server')->toString())->first() ?? throw Problem::of(422, 'game_server');
        $channel = $request->string('channel')->toString();
        if (! in_array($channel, array_column($this->ask(static fn (): array => self::there())['channels'], 'id'), true)) {
            throw Problem::of(422, 'channel_there');
        }
        try {
            $post = Post::query()->create($given + ['server_id' => $server->id, 'own_id' => Bot::$own?->id, 'channel_id' => $channel, 'off_count' => -1, 'backups_after' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw Problem::of(409, 'twice');
        }
        Artisan::call('zrzurbot:watch', ['post' => $post->id]);

        return $this->posts();
    }

    public function changePost(Request $request, int $post): JsonResponse
    {
        $this->ready();
        self::change(Post::query()->where('own_id', Bot::$own?->id)->find($post) ?? throw Problem::of(404, 'gone'), self::given($request));

        return $this->posts();
    }

    /** @param array<string, mixed> $given */
    public static function change(Post $post, array $given): void
    {
        if (! $given['card'] && $post->message_id !== null) {
            self::take($post);
            $given += ['message_id' => null, 'state' => null, 'shown' => null, 'shown_at' => null];
        }
        // What happened while nobody wanted to hear about it is not told afterwards.
        if (in_array('down', $given['alerts'], true) && ! in_array('down', $post->alerts, true)) {
            $given += ['off_count' => -1, 'told_down' => false];
        }
        if (in_array('backup', $given['alerts'], true) && ! in_array('backup', $post->alerts, true)) {
            $given += ['backups_after' => now()];
        }
        $post->update($given + ($given['card'] ? ['shown_at' => null] : []));
        Artisan::call('zrzurbot:watch', ['post' => $post->id]);
    }

    /** After somebody deleted the message in the chat, or gave the bot its rights back. */
    public function again(int $post): JsonResponse
    {
        $this->ready();
        self::anew(Post::query()->where('own_id', Bot::$own?->id)->find($post) ?? throw Problem::of(404, 'gone'));

        return $this->posts();
    }

    public static function anew(Post $post): void
    {
        if ($post->problem === 'gone') {
            $post->fill(['message_id' => null, 'shown' => null, 'shown_at' => null]);
        }
        $post->fill(['problem' => null, 'retry_at' => null, 'shown' => null, 'shown_at' => null])->save();
        Artisan::call('zrzurbot:watch', ['post' => $post->id]);
    }

    public function removePost(int $post): Response
    {
        $post = Post::query()->where('own_id', Bot::$own?->id)->find($post) ?? throw Problem::of(404, 'gone');
        self::take($post);
        $post->delete();

        return new Response(status: 204);
    }

    /** Takes a card out of its channel; it may be gone already. */
    public static function take(Post $post, float $until = 0.0): void
    {
        $post->message_id === null || Api::bot()->gone($post->channel_id, $post->message_id, $until);
    }

    /** @return array{card: bool, address: bool, alerts: list<string>} */
    public static function given(Request $request): array
    {
        $request->validate(['card' => ['required', 'boolean'], 'address' => ['required', 'boolean'], 'alerts' => ['present', 'array'], 'alerts.*' => ['string', Must::in(Post::ALERTS)]]);
        $request->validate(['every' => ['nullable', 'integer', 'min:1', 'max:60']]);
        $alerts = array_values(array_intersect(Post::ALERTS, $request->array('alerts')));
        if (! $request->boolean('card') && $alerts === []) {
            throw Problem::of(422, 'nothing');
        }

        return ['card' => $request->boolean('card'), 'address' => $request->boolean('address'), 'every' => $request->integer('every') ?: 5, 'alerts' => $alerts];
    }

    private function ready(): void
    {
        if (! Bot::ready()) {
            throw Problem::of(409, 'token_first');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function ask(Closure $work, bool $saved = true): mixed
    {
        try {
            return $work();
        } catch (RuntimeException $problem) {
            // A token that worked before and no longer does: the bot was deleted, or given another token.
            if ($saved && $problem instanceof ApiProblem && $problem->status === 401) {
                throw Problem::of(422, 'bot_gone');
            }
            throw Problem::from($problem);
        }
    }

    private static function when(mixed $time): ?string
    {
        return is_int($time) && $time > 0 ? gmdate('Y-m-d\TH:i:s\Z', $time) : null;
    }
}
