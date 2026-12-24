<?php

declare(strict_types=1);

namespace ZrzurBot;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/** What the bot answers, however the question came: over its own connection or to the panel's address. */
final class Answer
{
    /**
     * "Working on it", decided from the question alone, so that it can leave before anything is read: Zrzur waits three seconds, and on a
     * busy panel the database and the rights can use them up. Null where the first answer has to be the real one: suggestions, a form, and a
     * command that shows its answer to everybody.
     *
     * @param  array<mixed>  $asked
     * @return array<string, mixed>|null
     */
    public static function first(array $asked): ?array
    {
        $type = $asked['type'] ?? null;
        $pressed = (string) ($asked['component']['custom_id'] ?? '');
        $form = str_starts_with($pressed, 'm:') || (str_starts_with($pressed, 'h:') && str_ends_with($pressed, ':t'));
        $shown = in_array(['name' => 'show', 'value' => true], array_map(static fn (mixed $one): array => ['name' => $one['name'] ?? null, 'value' => $one['value'] ?? null], (array) ($asked['command']['options'] ?? [])), true);
        if (! in_array($type, ['Command', 'Component', 'ModalSubmit', 'Start'], true) || $form || $shown) {
            return null;
        }

        // On a private message of their own the answer takes its place, as Conversation::own() has it.
        return ($asked['message_ephemeral'] ?? false) === true && ($type === 'Component' || $type === 'ModalSubmit')
            ? ['type' => 'DeferredUpdate']
            : ['type' => 'DeferredMessage', 'data' => ['ephemeral' => true]];
    }

    /**
     * Everything behind a first answer that has already left.
     *
     * @param  array<string, mixed>  $asked
     * @param  array<string, mixed>  $first  what was answered already
     */
    public static function rest(array $asked, array $first): void
    {
        [$answer, $after] = self::to($asked);
        if ($after !== null) {
            $after();

            return;
        }
        $id = (string) $asked['_id'];
        $key = (string) ($asked['token'] ?? '');
        $message = (array) ($answer['data'] ?? []);
        try {
            // Looking up who pressed took the answer itself. A "no" about a message of their own comes beside it, so that its buttons stay;
            // everything else takes the place of "working on it", or of that message.
            if ($first['type'] === 'DeferredUpdate' && ($answer['type'] ?? null) === 'Message') {
                Api::bot()->followup($id, $key, $message);
            } else {
                Api::bot()->finish($id, $key, array_diff_key($message, ['ephemeral' => 0]));
            }
        } catch (Throwable $problem) {
            Log::notice('Zrzur Bot: an answer did not arrive', ['why' => $problem instanceof ApiProblem ? $problem->getMessage() : $problem::class]);
        }
    }

    /**
     * @param  array<string, mixed>  $asked  an interaction of Zrzur
     * @return array{array<string, mixed>, Closure|null} the first answer, and the work to do once it is on its way
     */
    public static function to(array $asked): array
    {
        $talk = new Conversation($asked);
        try {
            $answer = $talk->answer();
        } catch (Refused $no) {
            $answer = $talk->tell($no->word, $no->names);
        } catch (Throwable $problem) {
            report($problem);
            $answer = $talk->tell('failed');
        }
        if (! $answer instanceof Later) {
            return [$answer, null];
        }
        $id = (string) $asked['_id'];
        $key = (string) ($asked['token'] ?? '');
        $work = $answer->work;

        return [$answer->first, static fn () => self::finish($talk, $work, $id, $key)];
    }

    /** Zrzur waits three seconds for the first answer, and 15 minutes for the rest. */
    private static function finish(Conversation $talk, Closure $work, string $id, #[\SensitiveParameter] string $key): void
    {
        $finish = static fn (array $message) => Api::bot()->finish($id, $key, $message);
        try {
            try {
                $message = $work($finish);
            } catch (Refused $no) {
                $message = Cards::message($talk->cards->say($no->word, $no->names));
            } catch (ApiProblem $problem) {
                throw $problem;
            } catch (Throwable $problem) {
                report($problem);
                $message = Cards::message($talk->cards->say('failed'));
            }
            try {
                $finish($message);
            } catch (ApiProblem $problem) {
                if ($problem->status < 400 || $problem->status >= 500 || $problem->status === 429) {
                    throw $problem;
                }
                // Zrzur refuses some texts, such as a known fraud address in a console line. Then say at least that.
                $finish(Cards::message($talk->cards->say($problem->type === 'BlockedLink' ? 'text_refused' : 'not_shown')));
            }
        } catch (Throwable $problem) {
            Log::notice('Zrzur Bot: an answer did not arrive', ['why' => $problem instanceof ApiProblem ? $problem->getMessage() : $problem::class]);
        }
    }

    /** When Zrzur was last here, at most once a minute. */
    public static function note(bool $ping): void
    {
        $settings = Bot::settings();
        $now = time();
        $new = [];
        if ($ping) {
            $new['ping_at'] = $now;
        }
        if ($now - (int) $settings->get('contact_at', 0) >= 60) {
            $new['contact_at'] = $now;
        }
        if ($settings->get('other_bot') === true) {
            $new['other_bot'] = false;
        }
        if ($new !== []) {
            $settings->setMany($new);
        }
    }
}
