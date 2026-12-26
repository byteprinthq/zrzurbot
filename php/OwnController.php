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
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule as Must;
use Pterodactyl\Models\Server;
use RuntimeException;

/** The bot a server has of its own, set up by the people of that server. Its token is never given out again. */
final class OwnController
{
    private const string ID = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D';

    public function show(Request $request, Server $server): JsonResponse
    {
        $this->allow($request, $server);

        return $this->state($server);
    }

    private function state(Server $server): JsonResponse
    {
        $own = Own::of($server);
        $said = [
            'open' => Own::open($server),
            'full' => $own === null && Own::query()->whereNotNull('server_id')->count() >= Own::most(),
            'portal' => $own?->app ? "$own->app/developers" : (Bot::api() === Bot::API ? 'https://developers.zrzur.com' : (Bot::text('app') !== '' ? Bot::text('app').'/developers' : null)),
            'bot' => null,
        ];
        if ($own === null) {
            return new JsonResponse($said);
        }

        return new JsonResponse(Own::as($own, static fn (): array => array_replace($said, [
            'bot' => ['id' => $own->bot_id, 'name' => $own->name, 'avatar' => $own->avatar ?: null],
            'invite' => "$own->app/bot/$own->bot_id?permissions=".AdminController::RIGHTS,
            'chat' => $own->chat_id === null ? null : ['id' => $own->chat_id, 'name' => $own->chat_name],
            'listening' => Gateway::listening($own),
            'state' => match (true) {
                $own->api !== Bot::api() => 'other',
                $own->problem !== null => $own->problem,
                $server->isSuspended() => 'suspended',
                ! Own::open($server) => 'closed',
                default => 'fine',
            },
            'language' => Bot::ownLanguage(),
            'channels' => Bot::many('channels'),
            'roles' => Bot::many('roles'),
            // Commands the administrator switched off for everybody are not offered.
            'rules' => self::rules($own),
        ])));
    }

    /** @return array<string, array{on: bool, roles: list<string>, channels: list<string>}> */
    private static function rules(Own $own): array
    {
        $all = [];
        foreach (Own::COMMANDS as $command) {
            if (Own::as(null, static fn (): bool => Bot::commandRule($command)['on'])) {
                $all[$command] = Own::as($own, static fn (): array => Bot::commandRule($command));
            }
        }

        return $all;
    }

    public function token(Request $request, Server $server): JsonResponse
    {
        $this->allow($request, $server);
        $request->validate(['token' => ['required', 'string', 'min:20', 'max:300', 'regex:/^[\x21-\x7E]+$/D']]);
        if (! Own::open($server)) {
            throw Problem::of(403, 'own_off');
        }
        $token = $request->string('token')->toString();
        $api = Bot::api();
        [$me, $node] = $this->ask(static function () use ($api, $token): array {
            $there = new Api($api, $token, Bot::privateNetwork());

            return [$there->me(), $there->node()];
        });
        $bot = $me['_id'] ?? null;
        if (! Bot::isId($bot) || ! is_array($me['bot'] ?? null)) {
            throw Problem::of(422, 'no_bot');
        }
        if ($bot === Bot::text('bot_id')) {
            throw Problem::of(422, 'token_panel');
        }
        $app = $node['app'] ?? null;
        $files = $node['features']['autumn']['url'] ?? null;
        $columns = [
            'api' => $api, 'token' => Crypt::encryptString($token), 'token_hash' => Own::hash($token), 'user_id' => $request->user()->id, 'problem' => null,
            'app' => is_string($app) && filter_var($app, FILTER_VALIDATE_URL) && preg_match('~^https?://~', $app) === 1 ? rtrim($app, '/') : 'https://app.zrzur.com',
            'name' => Text::label((string) ($me['display_name'] ?? $me['username'] ?? ''), 60),
            'avatar' => is_string($me['avatar']['_id'] ?? null) && is_string($files) ? rtrim($files, '/').'/avatars/'.rawurlencode($me['avatar']['_id']) : '',
        ];
        $lock = Cache::lock('zrzurbot:own-new', 30);
        if (! $lock->block(5)) {
            throw Problem::of(429, 'slow');
        }
        try {
            if (Own::query()->where(static fn ($any) => $any->whereNull('server_id')->orWhere('server_id', '!=', $server->id))->where(static fn ($any) => $any->where('bot_id', $bot)->orWhere('token_hash', $columns['token_hash']))->exists()) {
                throw Problem::of(422, 'token_taken');
            }
            $old = Own::of($server);
            if ($old !== null && $old->bot_id !== $bot) {
                // Another bot: the one before leaves with everything it was told.
                $old->away();
                $old = null;
            }
            if ($old === null && Own::query()->whereNotNull('server_id')->count() >= Own::most()) {
                throw Problem::of(422, 'own_full');
            }
            $own = $old ?? new Own(['server_id' => $server->id, 'bot_id' => $bot, 'language' => Bot::language($request->user()->language)]);
            $own->fill($columns)->save();
        } catch (UniqueConstraintViolationException) {
            throw Problem::of(422, 'token_taken');
        } finally {
            $lock->release();
        }
        $this->written($server, 'bot', $own->name);
        // Added to exactly one chat server already: nothing to choose.
        if ($own->chat_id === null) {
            $servers = rescue(static fn (): array => Own::as($own, Gateway::servers(...)), [], false);
            if (count($servers) === 1) {
                rescue(fn () => $this->choose($own, $servers[0]['id']), null, false);
            }
        }

        return $this->state($server);
    }

    /** The chat servers this bot was added to. */
    public function found(Request $request, Server $server): JsonResponse
    {
        $own = $this->own($request, $server);

        return new JsonResponse($this->ask(static fn (): array => Own::as($own, Gateway::servers(...))));
    }

    public function chat(Request $request, Server $server): JsonResponse
    {
        $own = $this->own($request, $server);
        $request->validate(['server' => ['required', 'string', self::ID]]);
        $this->choose($own, $request->string('server')->toString());

        return $this->state($server);
    }

    private function choose(Own $own, string $chat): void
    {
        try {
            $there = Own::as($own, static fn (): array => Api::bot()->server($chat));
        } catch (ApiProblem $problem) {
            throw $problem->status === 404 || $problem->status === 403 ? Problem::of(422, 'not_in_server') : Problem::from($problem);
        }
        if ($own->chat_id !== null && $own->chat_id !== $chat) {
            // What it wrote and whom it listened to belongs to the chat server before.
            rescue(static fn () => Own::as($own, static fn () => Api::bot()->commands($own->bot_id, (string) $own->chat_id, [])), null, false);
            Post::query()->where('own_id', $own->id)->delete();
            Rule::query()->where('own_id', $own->id)->update(['enabled' => false]);
            $own->fill(['channels' => null, 'roles' => null, 'commands' => null]);
        }
        $own->fill(['chat_id' => $chat, 'chat_name' => Text::label((string) ($there['name'] ?? ''), 80), 'mark' => ''])->save();
        $this->ask(static fn () => Own::as($own, Commands::register(...)));
    }

    /** Channels and roles of its chat server, to choose from. */
    public function places(Request $request, Server $server): JsonResponse
    {
        $own = $this->writes($request, $server);

        return new JsonResponse($this->ask(static fn (): array => Own::as($own, static fn (): array => AdminController::there())));
    }

    /** Who may use it, where, and which commands it has. */
    public function limits(Request $request, Server $server): JsonResponse
    {
        $own = $this->writes($request, $server);
        $request->validate([
            'channels' => ['present', 'array', 'max:50'], 'channels.*' => ['string', self::ID], 'roles' => ['present', 'array', 'max:50'], 'roles.*' => ['string', self::ID],
            'language' => ['required', 'string', Must::in(Bot::LANGUAGES)], 'rules' => ['present', 'array'],
        ]);
        $rules = (array) $own->commands;
        foreach (array_keys(self::rules($own)) as $command) {
            $request->validate([
                "rules.$command.on" => ['required', 'boolean'],
                "rules.$command.roles" => ['present', 'array', 'max:50'], "rules.$command.roles.*" => ['string', self::ID],
                "rules.$command.channels" => ['present', 'array', 'max:50'], "rules.$command.channels.*" => ['string', self::ID],
            ]);
            $rules[$command] = ['on' => $request->boolean("rules.$command.on"), 'roles' => array_values(array_unique($request->array("rules.$command.roles"))), 'channels' => array_values(array_unique($request->array("rules.$command.channels")))];
        }
        $own->update(['channels' => array_values(array_unique($request->array('channels'))), 'roles' => array_values(array_unique($request->array('roles'))),
            'language' => $request->string('language')->toString(), 'commands' => $rules]);
        $this->ask(static fn () => Own::as($own, static fn () => Bot::text('commands') === Commands::mark() ? null : Commands::register()));

        return $this->state($server);
    }

    /** Asks Zrzur whether everything is still right, takes over a new name or picture and writes the commands again. */
    public function check(Request $request, Server $server): JsonResponse
    {
        $own = $this->writes($request, $server);
        $this->ask(static function () use ($own): void {
            Own::as($own, static function () use ($own): void {
                $me = Api::bot()->me();
                $files = Api::bot()->node()['features']['autumn']['url'] ?? null;
                $there = Api::bot()->server((string) $own->chat_id);
                $own->update(['name' => Text::label((string) ($me['display_name'] ?? $me['username'] ?? ''), 60), 'chat_name' => Text::label((string) ($there['name'] ?? ''), 80), 'problem' => null,
                    'avatar' => is_string($me['avatar']['_id'] ?? null) && is_string($files) ? rtrim($files, '/').'/avatars/'.rawurlencode($me['avatar']['_id']) : '']);
                Commands::register();
            });
        });

        return $this->state($server);
    }

    public function destroy(Request $request, Server $server): Response
    {
        $this->allow($request, $server);
        $own = Own::of($server);
        if ($own !== null) {
            $own->away();
            $this->written($server, 'bot-removed', $own->name);
        }

        return new Response(status: 204);
    }

    public function posts(Request $request, Server $server): JsonResponse
    {
        $own = $this->own($request, $server);

        return new JsonResponse(Post::query()->where('own_id', $own->id)->with('server')->orderBy('id')->get()->map(AdminController::shown(...))->values());
    }

    public function addPost(Request $request, Server $server): JsonResponse
    {
        $own = $this->writes($request, $server);
        $request->validate(['channel' => ['required', 'string', self::ID]]);
        $given = AdminController::given($request);
        $channel = $request->string('channel')->toString();
        if (! in_array($channel, array_column($this->ask(static fn (): array => Own::as($own, static fn (): array => AdminController::there()))['channels'], 'id'), true)) {
            throw Problem::of(422, 'channel_there');
        }
        if (Post::query()->where('own_id', $own->id)->count() >= 5) {
            throw Problem::of(422, 'limit_cards');
        }
        try {
            $post = Post::query()->create($given + ['server_id' => $server->id, 'own_id' => $own->id, 'channel_id' => $channel, 'off_count' => -1, 'backups_after' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw Problem::of(409, 'twice');
        }
        Artisan::call('zrzurbot:watch', ['post' => $post->id]);

        return $this->posts($request, $server);
    }

    public function changePost(Request $request, Server $server, int $post): JsonResponse
    {
        $own = $this->writes($request, $server);
        $found = $this->post($own, $post);
        $given = AdminController::given($request);
        Own::as($own, static fn () => AdminController::change($found, $given));

        return $this->posts($request, $server);
    }

    public function again(Request $request, Server $server, int $post): JsonResponse
    {
        AdminController::anew($this->post($this->writes($request, $server), $post));

        return $this->posts($request, $server);
    }

    public function removePost(Request $request, Server $server, int $post): Response
    {
        $own = $this->own($request, $server);
        $found = $this->post($own, $post);
        Own::as($own, static fn () => AdminController::take($found));
        $found->delete();

        return new Response(status: 204);
    }

    private function post(Own $own, int $post): Post
    {
        return Post::query()->where('own_id', $own->id)->find($post) ?? throw Problem::of(404, 'gone');
    }

    private function allow(Request $request, Server $server): void
    {
        OwnerRules::may($request->user(), $server, 'bot') ?: throw Problem::of(403, 'no_right');
    }

    private function own(Request $request, Server $server): Own
    {
        $this->allow($request, $server);
        $own = Own::of($server) ?? throw Problem::of(404, 'gone');

        // The token never goes to another Zrzur than the one it was given for, and to none while this is switched off.
        return $own->api === Bot::api() && Own::open($server) ? $own : throw Problem::of(403, 'own_off');
    }

    private function writes(Request $request, Server $server): Own
    {
        $own = $this->own($request, $server);

        return $own->chat_id !== null ? $own : throw Problem::of(409, 'own_chat');
    }

    private function written(Server $server, string $what, string $name): void
    {
        \Pterodactyl\Facades\Activity::event("server:zrzurbot.$what")->subject($server)->property('name', $name)->log();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function ask(Closure $work): mixed
    {
        try {
            return $work();
        } catch (RuntimeException $problem) {
            throw $problem instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface ? $problem : Problem::from($problem);
        }
    }
}
