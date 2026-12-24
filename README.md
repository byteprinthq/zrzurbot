# Zrzur Bot

Look after your game servers from your [Zrzur](https://zrzur.com) chat server: commands, buttons, cards that keep themselves up to date, and a
message when something goes wrong. No program runs anywhere: Zrzur asks your panel, and your panel answers.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![The page Zrzur Bot of a connected bot](art/page.webp)

## What you get

In the chat, for everybody who connected their panel account:

| Command | What it does |
|---|---|
| `/link`, `/unlink` | Connect the chat account with the panel account, or end that |
| `/servers` | Your servers with their state |
| `/server` | One server: state, processor, memory, disk, running since, address, and buttons to start, stop and restart it |
| `/console` | The last lines of the console, or send a command |
| `/players` | Who is playing (Minecraft Java servers) |
| `/backup` | Make a backup now |
| `/schedule` | Run one of the schedules now |

- Answers are private: only the person who asked sees them. `/servers` and `/server` have the option `show` for everybody.
  Such an answer names the address of the server only if you switch that on under Limits; it is off at first.
- Servers and schedules are suggested while you type. Buttons change the same message. Stop, restart, force stop and schedules ask first.
- Everything speaks seven languages: English, Arabic, German, French, Spanish, Russian and Chinese, by the language of the person.

By itself, by rules you make (Admin, Zrzur Bot, Messages):

- Pick events: servers created, deleted, suspended, installed, failed, reinstalled, moved; started, stopped, crashed, disk or memory nearly full;
  backups made, failed, deleted; accounts created or deleted, an administrator signing in, two-factor sign-in switched off, helpers added or removed;
  a node away or back; extensions installed or removed; a schedule that failed; and, with those extensions, what the scanner, Support and Alerts report.
- For all servers or chosen games, nodes or single ones. To a channel by the bot, or to a webhook of your Zrzur, with a mention or none, quiet hours,
  everything within a minute as one message, your own words with placeholders and a preview, and "Send a test".
- Three ready sets: everything about new servers, only trouble, for the team.
- Owners of a server can make rules for their own server, if you allow it and name the channels, and only where they may write themselves.
- Messages wait in a queue: Zrzur's pauses are obeyed, a try that fails is repeated for about eight hours, one bad place holds nothing else up, and the
  log shows what failed and why, with "Try again". Messages never hold passwords, keys, email or IP addresses of people.

**Zrzur Bot or Alerts?** Zrzur Bot tells a Zrzur chat (by the bot or a Zrzur webhook) what happens on the whole panel; Alerts watches single servers for
their people and also reaches email or any address of your own.

And for single servers in chosen channels:

- A card for a server. A new state shows within about a minute; new numbers at most every five minutes; nothing is written when nothing changed.
- Messages when a server went down without being stopped by anybody and when it is up again, when its node does not answer, when a backup failed,
  and when the disk is 90 % full.

Every command can be switched off or limited to roles and channels. The name on the bot's messages, the colour of its cards, their language and how
often the numbers on a card change are yours to choose. With the extension Plans you decide per game which servers may do what.

## Every feature in pictures

### Make the bot

Paste the token from the developer portal. It is never shown again.

![The first step with the box for the bot token](art/connect.webp)

### Add it to your chat server

Open or copy the invite link, then choose the server.

![The second step with the invite link and a chat server to use](art/invite.webp)

### Connect your own account

After /link in the chat, the panel shows which Zrzur account asks and wants the number from the chat.

![The page that asks to connect a Zrzur account with a number](art/ask.webp)

### Choose your notices

A connected account chooses what comes through Zrzur and by e-mail.

![A connected account with the switches for notifications](art/account.webp)

### Allow commands and set limits

Each command can be limited to roles and channels.

![The commands with roles and channels, and the allowed actions](art/commands.webp)

### Let the bot tell what happens

Start with a ready set or make a rule.

![Two message rules and the setting for owners of servers](art/messages.webp)

### Choose the events of a rule

![The events of a rule as checkboxes](art/rule.webp)

### Say where and how

Channel, mention, quiet hours, your own words and a preview.

![The lower part of a rule with a preview of the message](art/rule-text.webp)

### Keep live cards in channels

![Two servers with a live card in a channel](art/cards.webp)

### Add a card

![The card that asks for game server, channel and what to tell](art/card-new.webp)

### Change how the bot looks

![Name, language and colour of the cards](art/look.webp)

### See the log

Commands from the chat and messages, with the reason when one failed.

![The log with sent messages and one that failed](art/log.webp)

### Set messages for your own server

Owners can do this when the administrator allows it.

![The page Messages in the chat of one server](art/server.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The page Zrzur Bot in Arabic, laid out right to left"> <img src="art/phone.webp" width="26%" alt="The page Zrzur of a person on a phone">

## Install

    byp install https://github.com/byteprinthq/zrzurbot

You need Pterodactyl v2 and [byp](https://github.com/byteprinthq/byteprint). Without byp: take the `.byp` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions.

The panel's own cron job (`schedule:run`) has to run, as for every panel. Your panel does not need a public address.

## Settings

Admin, Zrzur Bot. Two steps:

1. **Make the bot** in the [developer portal](https://developers.zrzur.com) with New application, and paste its token.
2. **Add it to your chat server** with the button. The server appears on the page by itself.

The bot then listens over its own connection to Zrzur: one long-running `php artisan zrzurbot:listen`, started by the panel's scheduler only when a token
is set, and started again within a minute if it ends. "Send test message" shows that it works.

If you would rather have Zrzur send to your panel over https: under the menu of the page, make the signing secret in the portal (your bot, tab Bot,
HTTP interactions), paste it, and give Zrzur the address shown. Zrzur asks for your password or second factor there, so only you can do that.

After that you can choose which actions, channels and roles are allowed, the language of the cards and messages, and what is written where.
Force stop is off until you allow it.

## How people are reached

Under **Notifications** in the account area each person connects their Zrzur account and chooses what comes as a private message and what by e-mail.
Connecting by the Start link takes two yeses: in Zrzur, then on the panel page, which shows the Zrzur account and asks "Is this you?". Nothing is sent before they say yes. If Zrzur refuses a message, it goes by e-mail. Other extensions use the same way: see [CONTRACT.md](CONTRACT.md).

**In the private chat** nobody needs a command: write anything to the bot, or press Start, and a menu comes with what exists for this person: My
servers, My notices (the last ones, also those that could not be delivered), Tickets (with the extension Support), Notifications (the same switches and
the same rights as the page) and Account (disconnect). Every private notice of the bot has a Menu button too.

**A Zrzur of your own.** Switch on "I run my own Zrzur" in the first step and give the address of its API. If that address is inside your own
network, allow it once on the machine of the panel. The switch is deliberately not on the page:

    php artisan zrzurbot:network private     (back again: public)

## Rights

- Somebody can do in the chat at most what they can do in the panel: owner, subuser with that right, or administrator. It is looked up at every
  single use, so a right you take away is gone at once. If the panel demands two-factor sign-in, the chat does too.
- People connect themselves. `/link` gives a private link that works once, for ten minutes, and a number. The person signs in to the panel, sees
  which chat account asks, and enters the number. Nobody is connected by typing an ID or an e-mail address, or with an API key. The code in the link stands behind a `#`, so no server
  log ever holds it, and it leaves the address bar at once.
- Everybody can disconnect in the chat (`/unlink`) and under Account, Zrzur. Administrators can disconnect anybody.
- What happens through the chat stands in the panel's activity under the person's name, with "By Zrzur".

| In the chat | Right in the panel |
|---|---|
| Start | `control.start` |
| Stop, force stop | `control.stop` |
| Restart | `control.restart` |
| Read the console | `websocket.connect` |
| Send commands | `control.console` |
| Backup | `backup.create` |
| Run a schedule | `schedule.update` |

Keep in mind: whoever takes over somebody's chat account can do what that person may do through the bot. Limit actions, channels and roles to what
you need. A card in a channel shows state, load and players to everybody who can read that channel, whatever their rights in the panel.

## Security

- A request counts only with the right signature (HMAC-SHA256 over time and content), at most five minutes old, and once. That is checked before
  anything else is read.
- Token and signing secret are stored encrypted and never shown again. A token is only sent to the address it was entered with.
- Names, console lines and commands cannot mention anybody or carry formatting into the chat, and long output is cut to the newest lines.
- Each person has at most 30 uses a minute, 10 of them changing something.

## What leaves your panel

To the API of Zrzur (`api.zrzur.com`, or your own), sent by the panel's PHP and never by the browser:

- the names and explanations of the commands,
- what people ask for in the chat: names, state, load, addresses, console lines, players, names of schedules and backups,
- the cards and messages you switched on.

For players the panel asks the game server itself, at the address of its node, which only administrators can set. Link-local addresses, where
clouds keep their keys, are refused, and only the number and the names of players are read from the answer. There is no tracking and no server of ours in between.

## Limits

- One bot and one chat server for each panel.
- `/players` works for Minecraft Java servers the panel can reach on their main address.
- After start, stop or restart the message follows the server for about ten seconds. Slower servers: press Refresh.
- Zrzur keeps a private message with buttons usable for 15 minutes. After that, use the command again.
- A server that crashes and is started again by Wings within a minute may not be reported.
- The bot speaks the language each person has in Zrzur. The two pages in the panel speak seven languages too, but Pterodactyl itself only offers
  English; the extension [Languages](https://github.com/byteprinthq/languages) opens the others.
- The lines of the activity log are the panel's own and stand there in English.

## Remove it

    byp remove zrzurbot

This takes the commands and cards out of your chat server and deletes settings and tables. The bot itself stays in your developer portal; delete
it there.

`byp off zrzurbot` takes the commands and cards out of the chat too, because nobody would answer them. Everything stored stays, and `byp on` brings
all of it back within a minute. An extension that is off cannot clean up after itself: if you want to remove it then, switch it on again first.
Otherwise its tables (`zrzurbot_*`) stay in the database. They hold no token and no secret.

## Build it yourself

    byp dev

`node scripts/words.mjs` checks the languages. `tests/run.sh <container>` runs the unit tests and then everything against a pretended Zrzur on a
test panel. It starts and stops a server there, so never use it on a panel people need.

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
