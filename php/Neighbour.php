<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Exceptions\Http\Server\ServerStateConflictException;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Other extensions, when they are there. They are asked as their own page asks them, as this person: so their rights, their limits and their log
 * hold here too. Nothing here is needed: without the extension, or when it changed so much that this no longer fits, the bot offers less.
 */
final class Neighbour
{
    /** Which of an extension's words say why something was not done; the code stands behind it. */
    private const array WORDS = ['players' => 'ui.stop', 'automation' => 'ui.stops', 'alerts' => 'ui.stops'];

    public static function has(string $extension, string $class, string $method): bool
    {
        return app(ExtensionRepository::class)->enabled()->has($extension) && class_exists($class) && method_exists($class, $method);
    }

    /**
     * @param  array<string, mixed>  $input  what the form of the page would send
     * @param  array<string, mixed>  $names  what stands in the address of the page's request
     * @return array<string, mixed>
     */
    public static function ask(string $extension, string $class, string $method, User $user, Server $server, string $language, array $input = [], array $names = []): array
    {
        if (! self::has($extension, $class, $method) || ! self::open($extension, $server)) {
            throw new Refused('not_there');
        }
        $names = ['server' => $server] + $names;
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], (string) json_encode($input));
        $request->setRouteResolver(static fn (): object => new class($names)
        {
            /** @param array<string, mixed> $names */
            public function __construct(private readonly array $names) {}

            public function parameter(string $name, mixed $default = null): mixed
            {
                return $this->names[$name] ?? $default;
            }

            public function getName(): string
            {
                return 'zrzurbot';
            }
        });
        $before = app()->bound('request') ? app('request') : null;
        $spoke = app()->getLocale();
        self::stand($request);
        // Only now: the framework gives every new request its own answer to who is asking.
        $request->setUserResolver(static fn (): User => $user);
        app()->setLocale($language);
        try {
            $answer = app()->call([app($class), $method], ['request' => $request] + $names);
        } catch (HttpResponseException $said) {
            $answer = $said->getResponse();
        } catch (ServerStateConflictException) {
            throw new Refused('busy');
        } catch (ModelNotFoundException) {
            throw new Refused('gone');
        } catch (ValidationException) {
            throw new Refused('failed');
        } catch (Throwable $trouble) {
            $answer = method_exists($trouble, 'render') ? rescue(static fn () => $trouble->render($request), null, false) : null;
            if (! $answer instanceof Response) {
                if ($trouble instanceof HttpExceptionInterface) {
                    throw match ($trouble->getStatusCode()) {
                        403 => $trouble->getMessage() === '' ? new Refused('no_right') : self::said($trouble->getMessage()),
                        404 => new Refused('gone'),
                        429 => new Refused('slow'),
                        default => new Refused('failed'),
                    };
                }
                Log::warning('Zrzur Bot: another extension could not be asked', ['extension' => $extension, 'why' => $trouble::class]);
                throw new Refused('failed');
            }
        } finally {
            app()->setLocale($spoke);
            self::stand($before);
        }
        $data = $answer instanceof Response ? json_decode((string) $answer->getContent(), true) : $answer;
        if ($answer instanceof Response && $answer->getStatusCode() >= 400) {
            throw self::no($extension, is_array($data) ? $data : [], $answer->getStatusCode(), $language);
        }

        return is_array($data) ? $data : [];
    }

    private static function stand(?Request $request): void
    {
        $request === null ? app()->forgetInstance('request') : app()->instance('request', $request);
        Facade::clearResolvedInstance('request');
    }

    /** @param array<string, mixed> $data */
    private static function no(string $extension, array $data, int $status, string $language): Refused
    {
        $code = $data['stop'] ?? $data['code'] ?? $data['reason'] ?? null;
        if (isset(self::WORDS[$extension]) && is_string($code)) {
            $key = "ext-$extension::".self::WORDS[$extension].".$code";
            $names = array_map(strval(...), array_filter((array) ($data['names'] ?? $data['about'] ?? []), is_scalar(...)));
            $text = trans($key, $names + ['about' => is_scalar($data['about'] ?? null) ? (string) $data['about'] : ''], $language);
            // Their pages write names as {{name}}.
            if (is_string($text) && $text !== $key) {
                return self::said((string) preg_replace_callback('/\{\{(\w+)\}\}/', static fn (array $found): string => $names[$found[1]] ?? (is_scalar($data['about'] ?? null) ? (string) $data['about'] : ''), $text));
            }
        }
        if (is_string($data['message'] ?? null) && ! isset(self::WORDS[$extension]) && $data['message'] !== '') {
            return self::said($data['message']);
        }

        return new Refused(match ($status) {
            403 => 'no_right', 404 => 'gone', 429 => 'slow', default => 'failed'
        });
    }

    private static function said(string $text): Refused
    {
        return new Refused('they_say', ['text' => Text::name($text, 300)]);
    }

    /** Whether Plans leaves that extension open on this server. */
    private static function open(string $extension, Server $server): bool
    {
        return ! self::has('plans', \Plans\Plans::class, 'open') || rescue(static fn (): bool => \Plans\Plans::open($extension, $server), true);
    }

    /** The name another extension shows for itself. */
    public static function name(string $extension): string
    {
        return Text::label((string) (app(ExtensionRepository::class)->enabled()->get($extension)->name ?? $extension), 40);
    }

    /** What this person may do to players of this server now. @return list<string> */
    public static function moderates(User $user, Server $server, string $state): array
    {
        if (! self::has('players', \Players\DoingController::class, '__invoke') || ! method_exists(\Players\Rights::class, 'of') || ! self::open('players', $server)) {
            return [];
        }

        return (array) rescue(static fn (): array => array_values(array_intersect(Conversation::MODERATE, (array) (\Players\Rights::of($user, $server, $state)['actions'] ?? []))), []);
    }

    /**
     * Rules of Alerts and Automation, as far as this person may switch them.
     *
     * @return list<array{ref: string, name: string, on: bool, from: string}>
     */
    public static function rules(User $user, Server $server, string $language): array
    {
        $all = [];
        foreach (['alerts' => [\Alerts\AlertsController::class, 'turnRule'], 'automation' => [\Automation\RulesController::class, 'turn']] as $extension => [$class, $turn]) {
            if (! self::has($extension, $class, 'index') || ! self::has($extension, $class, $turn) || ! self::open($extension, $server) || ! $user->can("ext.$extension.manage", $server)) {
                continue;
            }
            try {
                $found = self::ask($extension, $class, 'index', $user, $server, $language)['rules'] ?? [];
            } catch (Refused) {
                continue;
            }
            foreach (is_array($found) ? $found : [] as $rule) {
                if (! is_int($rule['id'] ?? null) || ! is_bool($rule['on'] ?? null)) {
                    continue;
                }
                $kind = is_string($rule['kind'] ?? null) ? trans("ext-alerts::ui.when.{$rule['kind']}", [], $language) : '';
                $name = $extension === 'automation' ? (string) ($rule['name'] ?? '') : (is_string($kind) && ! str_contains($kind, '::') ? (string) preg_replace('/\{\{\w+\}\}/', '…', $kind) : (string) ($rule['kind'] ?? ''));
                $all[] = ['ref' => ($extension === 'alerts' ? 'a' : 'm').$rule['id'], 'name' => Text::label($name, 80), 'on' => $rule['on'], 'from' => $extension];
            }
        }

        return array_slice($all, 0, 25);
    }

    /** Whether there is a list of rules for this person to open. */
    public static function switches(User $user, Server $server): bool
    {
        return array_any(['alerts' => \Alerts\AlertsController::class, 'automation' => \Automation\RulesController::class],
            static fn (string $class, string $extension): bool => self::has($extension, $class, 'index') && self::open($extension, $server) && $user->can("ext.$extension.manage", $server));
    }

    public static function turn(User $user, Server $server, string $language, string $ref, bool $on): void
    {
        [$extension, $class, $method] = $ref[0] === 'a' ? ['alerts', \Alerts\AlertsController::class, 'turnRule'] : ['automation', \Automation\RulesController::class, 'turn'];
        self::ask($extension, $class, $method, $user, $server, $language, ['on' => $on], ['rule' => (int) substr($ref, 1)]);
    }

    public static function backups(): bool
    {
        return self::has('backups-plus', \Backups\ServerController::class, 'index') && self::has('backups-plus', \Backups\ServerController::class, 'restore');
    }

    /**
     * What the server runs, and the games it can be switched back to.
     *
     * @return array{game: string, version: string|null, kept: list<array{name: string, at: int, size: int}>}
     */
    public static function game(User $user, Server $server, string $language): array
    {
        $said = ['game' => (string) ($server->egg?->name ?? ''), 'version' => null, 'kept' => []];
        if (self::has('eggs', \SwitchGame\GameController::class, 'page') && $user->can('ext.eggs.view', $server)) {
            try {
                $page = self::ask('eggs', \SwitchGame\GameController::class, 'page', $user, $server, $language);
                $said['game'] = is_string($page['now']['name'] ?? null) ? $page['now']['name'] : $said['game'];
                foreach (array_slice((array) ($page['kept'] ?? []), 0, 10) as $one) {
                    $said['kept'][] = ['name' => (string) ($one['name'] ?? ''), 'at' => (int) strtotime((string) ($one['at'] ?? '')), 'size' => (int) ($one['size'] ?? 0)];
                }
            } catch (Refused) {
                // Then only the game.
            }
        }
        // It reads the files of the server, so only for those who may.
        if (self::has('versions', \Versions\Running::class, 'known') && $user->can('file.read', $server) && $user->can('ext.versions.view', $server)) {
            $known = rescue(static fn (): ?array => app(\Versions\Running::class)->known($server), null, false);
            if (($known['state'] ?? null) === 'known') {
                $said['version'] = trim(implode(' ', array_filter([$known['name'] ?? $known['software'] ?? null, $known['version'] ?? null, isset($known['build']) ? "($known[build])" : null], is_string(...)))) ?: null;
            }
        }

        return $said;
    }

    public static function games(): bool
    {
        return self::has('eggs', \SwitchGame\GameController::class, 'page') || self::has('versions', \Versions\Running::class, 'known');
    }

    /**
     * Console lines without what is private: passwords, keys, addresses. As the extension Logs does it when it is there.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function clean(Server $server, array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $text = implode("\n", array_map(static fn (string $line): string => str_replace(["\r", "\n"], '', mb_scrub($line)), $lines));
        $words = [];
        foreach ($server->variables()->get() as $variable) {
            $value = trim((string) ($variable->server_value ?? ''));
            if (preg_match('~pass|pwd|secret|token|key|auth|login|gslt|webhook~i', $variable->env_variable.' '.$variable->name) === 1 && strlen($value) >= 4 && preg_match('~^(?:true|false|null|none|default|\d{1,5})$~i', $value) !== 1) {
                $words[] = $value;
            }
        }
        if (self::has('logs', \Logs\Cleaner::class, 'clean') && method_exists(\Logs\Cleaner::class, 'secrets')) {
            $clean = rescue(static fn (): string => (new \Logs\Cleaner(\Logs\Cleaner::secrets($server)))->clean($text));
            if (is_string($clean)) {
                return explode("\n", $clean);
            }
        }

        return explode("\n", self::plainly($text, $words));
    }

    /** @param list<string> $words */
    public static function plainly(string $text, array $words): string
    {
        foreach ($words as $word) {
            $text = str_ireplace($word, '[…]', $text);
        }

        return (string) preg_replace([
            '~(?<=://)[^\s/@]+:[^\s/@]+(?=@)~',
            '~\b((?:pass(?:word|wd)?|pwd|secret|token|api[ _-]?key|authorization)["\']?\s*[:=]\s*["\']?)(?:Bearer\s+)?[^\s"\',;]+~i',
            '~\b[\w.+-]+@[\w-]+(?:\.[\w-]+)+\b~',
            '~(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?![\w.])~',
            '~(?<![\w:])(?:[0-9a-f]{1,4}:){3,7}(?::?[0-9a-f]{1,4}){1,4}(?![\w:])~i',
        ], ['[…]', '$1[…]', '[…]', '[…]', '[…]'], $text);
    }
}
