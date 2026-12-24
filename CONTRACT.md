# Contract of Zrzur Bot: how an extension reaches people through Zrzur

Four steps. Without Zrzur Bot (or when it is off) every call does nothing and returns `false`, so you keep doing what you did before.

    bash ext/zrzurbot/share.sh <id>     # copies php/Zrzur.php into your namespace (run it again when Zrzur Bot says it changed)
    python ext/zrzurbot/check.py <id>   # zrzur.json and its words; must say "in order"

Do not talk to Zrzur yourself, and do not require Zrzur Bot.

## Sending

    use <YourNamespace>\Zrzur;

    // To one person. TRUE: the bot takes care (it mails itself if Zrzur fails) or the person wants nothing: send no mail of your own.
    // FALSE: send your mail as before.
    if (! Zrzur::person($user, 'ticket_answered', ['title' => $ticket->title, 'who' => $name], url("/account/support/$ticket->uuid"),
        [['label' => 'solve', 'action' => 'solve', 'data' => $ticket->uuid, 'style' => 'Success', 'sure' => true]])) {
        $user->notify(new Letter(...));
    }

    // To the rules of the administrator (channel, webhook). Call it once per happening, not once per person.
    Zrzur::event('ticket_new', $ticket->server, ['title' => $ticket->title], url("/admin/..."));

- `person` returns FALSE (send your mail as before) when the person is not connected, has not yet said how they want to be reached, or disconnected the bot.
  Nothing is ever swallowed before a choice. TRUE only after a choice: the bot sends it and no mail is wanted, or they want neither. FALSE after a choice:
  e-mail is wanted, with or without Zrzur as well.
- Call it from a place that runs once (a queued job is fine). It only writes a line into the bot's queue: fast, no network.
- At most 12 words per message. In a private message each is cut at 500 characters (120 in a channel of the rules), line breaks become spaces, and the message ends at 2000.
- Never put passwords, keys, IP addresses or e-mail addresses into `words`. The bot escapes every value and nothing in it mentions anybody.
- `$url` is a page of this panel and becomes a link. It must not hold a key.

## zrzur.json (root of your extension, packed with it)

    { "version": 1,
      "handler": "Support\\ZrzurActions",                        // only with buttons that do something
      "actions": ["solve"],                                      // the button labels, words action.solve
      "kinds": [
        { "id": "ticket_answered", "group": "support", "for": ["person"], "on": true,  "mail": true },
        { "id": "ticket_new",      "group": "support", "for": ["event"],  "on": false, "mail": false } ] }

(No comments in the real file.)

| key | meaning |
| --- | --- |
| `group` | `servers`, `backups`, `support`, `signins`, `security`, `news`, `other` |
| `for` | `person`: in the person's choices (Notifications). `event`: in the administrator's rules |
| `on` | ticked when a person says yes to "Send me these through Zrzur" |
| `mail` | you sent an e-mail for this before; it stays on until the person switches it off |

A kind that only a team can use takes one more field, `"only": "admins"`, next to `"for": ["person"]`. Normal accounts do not see it on the
Notifications page and cannot choose it; `person()` returns false for them; and a message already waiting is dropped, by Zrzur and by e-mail, when the
person is no administrator any more at the moment of sending. Without the field, everybody sees the kind, as before. There is no form of it for a
single Staff right yet.

Words: `resources/lang/<l>/zrzur.php` in en ar de fr es ru zh-Hans (and zh if you have that folder), one per line, no nesting:

    'ticket_answered' => 'An answer to my support request',                 // name in the lists
    'ticket_answered_text' => ':who answered your request ":title".',      // the message, :names from words
    'action.solve' => 'Mark as solved',

The message is rendered in the language of the person (rules: in the bot's language).

## Buttons that do something

`url` actions are plain link buttons. An `action` button calls your handler when pressed, in the private chat with the bot:

    final class ZrzurActions
    {
        /** Check the rights again here: $user is who pressed, as the panel knows them now. Return the text of the answer, plain, already translated. */
        public static function zrzur(User $user, string $action, string $data, string $language): string;
    }

`text: true` on an action opens a text form first; your handler then gets a fifth argument, `?string $text` (as typed, up to 4000 characters):
`zrzur(User $user, string $action, string $data, string $language, ?string $text = null): string`. A press or a form reaches you once.

`action` is at most 20 and `data` at most 60 characters of letters, digits, `-` and `_`. `sure: true` makes the bot ask before it calls you.

## Who is who (with the extension Sign-in)

One Zrzur account belongs to one panel account. Zrzur Bot has its own connections (`/link`); Sign-in has its own links. The bot reads both:

1. its own table first;
2. a person who disconnected the bot (`/unlink`, the page, or the administrator did) has no connection at all, however they sign in, until they connect again
   themselves (`/link`, or "Connect again" on the page);
3. else, when Sign-in is installed and enabled and has `\Signin\Zrzur`, these two methods (Sign-in's part, read only):

        namespace Signin;
        final class Zrzur {
            public static function of(\Pterodactyl\Models\User $user): ?array;   // ['id' => the Zrzur user id (ULID), 'name' => username] or null
            public static function user(string $zrzurId): ?\Pterodactyl\Models\User;
        }

   Sign-in stores only a hash of the subject today, so `of()` needs the raw id kept (encrypted is fine) for links of kind `zrzur`, from the next
   sign-in on. `user()` can be done with the hash it has.

Both disconnections, all cases:

| bot link | sign-in link | connected | after disconnecting in the bot | after disconnecting in Sign-in |
| --- | --- | --- | --- | --- |
| no | no | no | nothing to do | nothing to do |
| yes | no | the bot's | none | unchanged |
| no | yes | the sign-in's | none | none |
| yes | yes | the bot's | none | the bot's stays |

Only Sign-in installed: signing in works, the bot is not there. Only Zrzur Bot: `/link` works. Disconnecting in the bot does not remove a sign-in
link; disconnecting in Sign-in stops the bot reading it. The bot never matches people by name or e-mail address.

## How long Zrzur waits

A press or a command needs its first answer within **3 seconds** (`ACK_DEADLINE_SECS` in Zrzur's backend; the developer documentation says the same). After it, 15 minutes for the rest. Zrzur Bot therefore says "working on it" from the question alone, before it looks up who pressed or what they may do, and does everything else behind it. So a `zrzur()` handler may take longer than three seconds; what it returns arrives in place of "working on it", privately. Only a text form (`:t`) is answered with the form itself.

## Private messages: what Zrzur allows

- Bots in private messages are a switch of each Zrzur (`features.bot_dms`, on at zrzur.com). On, and with a **public** bot, "Connect Zrzur" in the panel opens the bot with a
  one-time code (`?start=`). Pressing Start and then Yes connects **nothing yet**: the panel page shows the name, picture and id of that Zrzur
  account and asks "Is this you?". Only the signed-in person can confirm; "No" ends the code. The code and the question last 10 minutes. Somebody
  who signs in to the panel with another Zrzur account (Sign-in) is refused. A new bot is private: the panel says so until "Public bot" is on.
- A bot that writes first needs a shared server and the person's privacy setting. So somebody connected through Sign-in alone may not be reachable yet:
  Zrzur refuses, the message goes by e-mail (also for kinds without a mail of their own), and Notifications offers to open the bot once.
- `bot_dms` off: nobody can open a chat with the bot without sharing a server with it. People who share a server still get private messages, as their
  privacy setting allows. Switched off or a private bot: `/link` in the chat server, and the page says which of the two it is.
- Blocking the bot is a no: each refused message goes by e-mail once and is not tried again. After unblocking, "Send a test" on the page clears the warning.

