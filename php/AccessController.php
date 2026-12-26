<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** The commands with their rules, and the page "Who may do what where". */
final class AccessController
{
    private const string ID = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D';

    public function save(Request $request): JsonResponse
    {
        Bot::ready() || throw Problem::of(409, 'token_first');
        $rules = self::rules($request);
        $names = array_map(static fn (string $command, array $rule): string => $rule['name'] ?: $command, array_keys($rules), $rules);
        $taken = [...$names, 'unlink', ...Note::commands()->pluck('command')->all()];
        count($taken) === count(array_unique($taken)) || throw Problem::of(422, 'command_twice');
        Bot::settings()->setMany(['command_rules' => $rules]);
        (new AdminController)->renew();

        return (new AdminController)->state();
    }

    /** What somebody would find, with the rules as they stand on the page, saved or not. Asked of the same place as in the chat. */
    public function look(Request $request): JsonResponse
    {
        Bot::ready() || throw Problem::of(409, 'token_first');
        $rules = array_intersect_key(self::rules($request), array_flip(Bot::commands()));
        $request->validate(['as' => ['present', 'array', 'max:50'], 'as.*' => ['string', self::ID], 'person' => ['nullable', 'integer']]);
        $link = $request->input('person') === null ? null : Link::query()->with('user')->find($request->integer('person')) ?? throw Problem::of(404, 'gone');
        try {
            $there = AdminController::there();
            $roles = $request->array('as');
            if ($link !== null) {
                try {
                    $roles = array_values(array_filter((array) (Api::bot()->member(Bot::text('server_id'), $link->zrzur_id)['roles'] ?? []), is_string(...)));
                } catch (ApiProblem $problem) {
                    throw $problem->status === 404 ? Problem::of(422, 'person_there') : $problem;
                }
            }
        } catch (RuntimeException $problem) {
            throw Problem::from($problem);
        }
        $own = Note::commands()->get()->mapWithKeys(static fn (Note $note): array => [$note->command => $note->rule()])->all();
        $table = [];
        $team = null;
        foreach ([null, ...array_column($there['channels'], 'id')] as $channel) {
            $row = [];
            foreach ($rules + $own as $command => $rule) {
                // A command of the administrator's own is typed, and nothing can be typed in the private chat.
                $row[$command] = $channel === null && ! isset($rules[$command]) ? 'not_private' : Access::no($rule, $roles, $link->zrzur_id ?? '', $channel);
                // Not a matter of roles: these need the panel, and whoever is not named has nothing there.
                if ($row[$command] === null && $command === 'status' && ! $link?->user?->root_admin) {
                    $row[$command] = 'only_admin';
                }
                if ($row[$command] === null && in_array($command, ['customer', 'sales'], true) && ($link?->user === null || ! ($team ??= Shopping::commands($link->user))[$command])) {
                    $row[$command] = 'only_team';
                }
            }
            $table[] = ['channel' => $channel, 'no' => $row];
        }

        return new JsonResponse(['names' => array_map(static fn (array $rule): string => $rule['name'], $rules) + array_fill_keys(array_keys($own), ''), 'rows' => $table]);
    }

    /** @return array<string, array<string, mixed>> */
    private static function rules(Request $request): array
    {
        $rules = [];
        foreach (Bot::COMMANDS as $command) {
            $at = "rules.$command";
            if (in_array($command, Shopping::COMMANDS, true) && ! $request->has($at)) {
                // Without Shop the page does not name them. What was set stays for the day it is back.
                $rules[$command] = Bot::commandRule($command);

                continue;
            }
            $request->validate([
                "$at.on" => ['required', 'boolean'], "$at.private" => ['sometimes', 'boolean'], "$at.share" => ['sometimes', 'boolean'],
                "$at.roles" => ['present', 'array', 'max:50'], "$at.roles.*" => ['string', self::ID], "$at.people" => ['sometimes', 'array', 'max:50'], "$at.people.*" => ['string', self::ID],
                "$at.channels" => ['present', 'array', 'max:50'], "$at.channels.*" => ['string', self::ID], "$at.closed" => ['sometimes', 'array', 'max:50'], "$at.closed.*" => ['string', self::ID],
                "$at.wait" => ['sometimes', 'integer', 'min:0', 'max:'.Access::WAIT], "$at.name" => ['sometimes', 'nullable', 'string', 'max:32'], "$at.about" => ['sometimes', 'nullable', 'string', 'max:100'],
            ]);
            $one = $request->array($at);
            foreach (['on', 'private', 'share'] as $key) {
                $one[$key] = $request->boolean("$at.$key", true);
            }
            foreach (['roles', 'people', 'channels', 'closed'] as $key) {
                $one[$key] = array_values(array_unique($one[$key] ?? []));
            }
            $one['wait'] = $request->integer("$at.wait");
            $name = ltrim(trim((string) ($one['name'] ?? '')), '/');
            $name === '' || Access::isName($name) || throw Problem::of(422, 'command_name');
            $about = trim((string) ($one['about'] ?? ''));
            $rules[$command] = ['name' => $name === $command ? '' : $name, 'about' => trim(Text::quiet($about)) === '' ? '' : Text::cut(Text::quiet(Text::label($about, 100)), 100)] + Access::rule($one);
        }

        return $rules;
    }
}
