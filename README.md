# Zrzur Bot

Look after your game servers from your [Zrzur](https://zrzur.com) chat server: commands, buttons, cards that keep themselves up to date, and a
message when something goes wrong. You host no extra program: the panel itself keeps a connection to Zrzur, with one process that its scheduler starts.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The page Zrzur Bot with three bots: the connection, what needs attention, the numbers of the shop and what the bot did last](art/page.webp)

## What you get

In the chat, for everybody who connected their panel account:

| Command | What it does |
|---|---|
| `/help` | What this person may do here, and the next step for somebody who is not connected |
| `/link`, `/unlink` | Connect the chat account with the panel account, or end that |
| `/servers` | Your servers with their state |
| `/server` | One server: state, processor, memory, disk, running since, address, players. Buttons to start, restart and stop it, and a menu to console, players, backups, schedules and more, all in the same message |
| `/console` | The last lines, more of them, or send a command |
| `/players` | Who is playing (Minecraft Java servers). With the extension Players also kick, ban, whitelist and operator |
| `/backup` | The backups: make one, or bring one back. With the extension Backups Plus also its backups |
| `/schedule` | The schedules: run one, switch one on or off |
| `/status` | For administrators: nodes, servers running, memory, and what is wrong now |
| `/tickets` | With the extension Support: read a ticket and answer it |
| `/shop` | With the extension Shop: products, order a server, buy one as a present |
| `/wallet` | With Shop: credit and last payments, top up, redeem a code, open a present, say "I have paid" |
| `/orders` | With Shop: renew, renew by itself, make larger, show the code of a present or take it back |
| `/customer` | With Shop, for its team: one person's credit, orders and requests, give or take credit |
| `/sales` | With Shop, for its team: numbers, stock, payments to confirm, new gift and discount codes |

With the extensions Alerts and Automation the menu of a server also switches their rules on and off. With Switch Game it shows the games that are kept.

- Answers are private: only the person who asked sees them. `/servers` and `/server` have the option `show` for everybody.
  Such an answer names the address of the server only if you switch that on under Limits; it is off at first.
- Servers and schedules are suggested while you type. Buttons change the same message. Stop, restart, force stop, schedules, bans and bringing a backup back ask first.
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

Several bots, if one is not enough (Admin, Zrzur Bot, "Another bot"):

- Up to 20 beside the first, for example one for your German community and one for the Arabic one. Each has its own chat server, language, name, colour,
  commands, limits, cards, messages and log. People connect their account once, and every bot of the panel knows them.
- "Always answer in this language" makes a bot speak one language to everybody. Without it each person gets their own.
- "Take over from another bot" copies language, look, commands and actions. Roles and channels come along when both are in the same chat server.
- Switched off, a bot takes its commands, cards and messages out of the chat. Switched on, they come back.

Commands your way (Admin, Zrzur Bot, Commands). Each bot has its own set:

- Give a command another name and another explanation, in any alphabet Zrzur allows: letters in small, digits, `-` and `_`, up to 32 signs.
- Say who may use it: roles of the chat server, or single people who connected their account. Say where: only in these channels, or everywhere but in those,
  and whether it works in the private chat with the bot.
- A waiting time for each person, up to an hour, and whether an answer may be shown to everybody.
- Up to 25 commands of your own: a name, a title, a text, a picture and buttons, as in the messages below. For everybody or only for the person who asks,
  and only in the channels you choose.
- "Who may do what where" shows channels against commands. Choose roles or a person, and the table shows what they can do and why not. Press a field to open
  or close a command in that channel.

Messages with buttons (Admin, Zrzur Bot, Channels):

- A title, a text and a picture by its web address, in a channel you choose. You see how it will look while you write.
- Up to ten buttons: the person's servers, one server, connect the account, help, state of the panel, tickets, a role, an answer you write, or a web address.
- You choose which roles may press them. A button gives nobody a right: what it opens is asked of the panel for the person who presses, as with a command.
- A button can also give a role of the chat server, and take it back with the next press. The bot needs the right "Assign Roles" there and a role above that one.
  Roles that look after others (manage, remove, ban, delete messages and the like) cannot be given by a button.

And a bot of its own for every server, if you allow it (it is allowed at first):

- The owner of a server pastes the token of their own bot on the page Zrzur Bot of that server and invites it to their own chat server.
- That bot knows this one server only, so nobody has to name it: `/server`, `/console`, `/players`, `/backup`, `/schedule`. Its name and picture are
  those from the developer portal.
- The owner chooses which commands it has, for which roles and channels, and writes cards and messages of this server to channels of that chat server.
- Everybody still acts with their own rights in the panel. One token works for one server only. "Remove bot" forgets the token.
- You set how many such bots there may be: 50 at first, at most 200. One process carries them all.

The bot in your words (Admin, Zrzur Bot, Look):

- Every sentence, button and title of the chat can be changed, for each language and each bot. A picture shows it while you write, the parts the bot fills
  in are there to pick, "Send it to me" shows it in your own private chat, and "Back to the original" undoes it.
- A colour, ready ones or your own, and one line of your own under every card.

The shop in the chat, with the extension Shop:

- Somebody chooses a product, the time and the game, gives the server a name and sees what it costs, what is in their wallet and your terms. Only the
  button after that pays. Pressed twice it pays once, and if the price changed meanwhile the new one is shown first.
- Presents: paid by one person, opened by another with a code. The code is shown only to whoever paid, and only when they ask for it.
- Buttons for the shop, one product, the wallet and the orders fit into every message with buttons.
- A role for buyers: whoever has a running server from the shop gets it, and loses it afterwards. The bot takes back only what it gave.
- Who may see numbers, customers and payments is set in Shop, under People. The bot asks Shop each time.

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

### Look after several bots

Each has its own chat server and language. The first message with buttons is made right on the first page.

![Three bots, one of them German, with the first message ready to be put into a channel](art/several.webp)

### Connect your own account

After /link in the chat, the panel shows which Zrzur account asks and wants the number from the chat.

![The page that asks to connect a Zrzur account with a number](art/ask.webp)

### Choose your notices

Everybody chooses what comes through Zrzur and by e-mail. Each group opens with a press.

![The account page with the groups of notifications and how many are on](art/account.webp)

### Set up the commands

Switch each one on or off, and see who may use it where.

![The list of commands with a switch, who may use each one and in which channels](art/commands.webp)

### See who may do what where

![A table of channels against commands, with a dot for works, not for these people, or not here](art/rights.webp)

### Let the bot tell what happens

Start with a ready set or make a rule.

![Two message rules and the setting for owners of servers](art/messages.webp)

### Choose the events of a rule

![The events of a rule as checkboxes](art/rule.webp)

### Say where and how

Channel, mention, quiet hours, your own words and a preview.

![The lower part of a rule with a preview of the message](art/rule-text.webp)

### Write a message with buttons

![A welcome message being written, with its four buttons and a picture of it beside](art/buttons.webp)

### Keep messages and live cards in channels

![Two messages with buttons and two servers with a live card](art/cards.webp)

### Add a card

![The card that asks for game server, channel and what to tell](art/card-new.webp)

### Change how the bot looks

![Name, language, colour of the cards and the line under them, with a card beside](art/look.webp)

### Give it your own words

![One sentence of the bot being changed, with a picture of the message beside](art/words.webp)

### See the log

Commands from the chat and messages, with the reason when one failed.

![The log with commands and messages, sent and failed](art/log.webp)

### Give one server its own bot

The page Zrzur Bot of a server says what it is for and starts with the token.

![The page of one server with the first step: make the bot](art/server.webp)

Then the owner sees that it is online, who may use it, and what it tells by itself.

![The page of one server with its own bot online](art/own.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The page Zrzur Bot in Arabic, laid out right to left"> <img src="art/phone.webp" width="26%" alt="The own bot of a server on a phone">

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/zrzurbot/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/zrzurbot

The panel's own cron job (`schedule:run`) has to run, as for every panel. Your panel does not need a public address.

## Settings

Admin, Zrzur Bot. Two steps:

1. **Make the bot** in the [developer portal](https://developers.zrzur.com) with New application, and paste its token.
2. **Add it to your chat server** with the button. The server appears on the page by itself.

The bot then listens over its own connection to Zrzur: one long-running `php artisan zrzurbot:listen`, started by the panel's scheduler only when a token
is set, and started again within a minute if it ends. Zrzur waits three seconds for a first answer. This process gives it by itself, without asking
the database, so a busy panel does not make it late. While it runs it also does what is due each minute (cards, messages, watching servers), in a short side process, so the scheduler starts nothing else for that. "Send test message" shows that it works.

It tells itself apart from the web through two small files in the panel's `storage/framework`. Where the web and the scheduler do not share that folder, or it cannot be written, both go by the cache instead: a change on the page then takes up to a minute to reach the bot.

If you would rather have Zrzur send to your panel over https: under the menu of the page, make the signing secret in the portal (your bot, tab Bot,
HTTP interactions), paste it, and give Zrzur the address shown. Then the first answer depends on how busy the web server of your panel is; on a panel under load it can come too late. Zrzur asks for your password or second factor there, so only you can do that.

After these two steps the page shows what is left: something to sell, if you have Shop, and a first message with buttons, which you put into a channel right
there. Later the same page shows what needs attention, what was sold and what the bot did last.

Under Messages you decide whether servers may have a bot of their own, and how many. If you saved the allowed actions before version 1.2, the new ones
(bring back, players, rules) stay off until you tick them.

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
- Everybody can disconnect in the chat (`/unlink`) and under Account, Notifications. Administrators can disconnect anybody.
- What happens through the chat stands in the panel's activity under the person's name, with "By Zrzur".

| In the chat | Right in the panel |
|---|---|
| Start | `control.start` |
| Stop, force stop | `control.stop` |
| Restart | `control.restart` |
| Read the console | `websocket.connect` |
| Send commands | `control.console` |
| Backup | `backup.create` |
| Bring a backup back | `backup.restore` |
| Run a schedule, switch it on or off | `schedule.update` |

Kick, ban, whitelist and operator, the rules of Alerts and Automation, and tickets follow the rights of those extensions. Rights are checked when a button
is shown and again when it is pressed.

Keep in mind: whoever takes over somebody's chat account can do what that person may do through the bot. Limit actions, channels and roles to what
you need. A card in a channel shows state, load and players to everybody who can read that channel, whatever their rights in the panel.

## Security

- A request counts only with the right signature (HMAC-SHA256 over time and content), at most five minutes old, and once. The signature is checked before
  anything else is read. Which requests were here is kept in the database, so installing an extension, which empties the panel's cache, changes nothing.
- Token and signing secret are stored encrypted and never shown again. A token is only sent to the address it was entered with.
- Names, console lines and commands cannot mention anybody or carry formatting into the chat, and long output is cut to the newest lines.
- Each person has at most 30 uses a minute, 10 of them changing something.

## What leaves your panel

To the API of Zrzur (`api.zrzur.com`, or your own), sent by the panel's PHP and never by the browser:

- the names and explanations of the commands,
- what people ask for in the chat: names, state, load, addresses, console lines, players, names of schedules and backups,
- with Shop: products, prices, credit, orders and codes, in private answers to the person they belong to or to your team,
- the cards and messages you switched on.

For players the panel asks the game server itself, at the address of its node, which only administrators can set. Link-local addresses, where
clouds keep their keys, are refused, and only the number and the names of players are read from the answer. There is no tracking and no server of ours in between.

## Limits

- Each bot of the panel works in one chat server, and so does the own bot of a game server.
- The shop in the chat belongs to the bots of the panel, not to the own bot of a game server. Prices, rights and payments are the matter of Shop:
  the price stands in the message before anything is paid, and payments with a card happen on the page of the payment service, never in the chat.
- The bot does not pause servers for the team and makes no private rooms for buyers.
- A list in the chat shows at most 25 products, prices, games or orders. The rest is in the panel.
- While Shop is switched off its commands and buttons leave the chat, and come back with it. The role for buyers stays as it is meanwhile; when Shop is removed, it is taken back.
- The role for buyers follows an order within a few minutes, and after renewing a paused server within an hour.
- A command of your own answers with text, a picture and buttons. It runs no program and no console line by itself.
- Whoever has the token of a server's own bot can write messages with buttons in its name. A press still does only what the person who presses may do, on
  that one server. Give the right "Give this server a bot of its own" only to people you trust.
- What Zrzur allows (27.0.2): 50 calls a second for each bot, 100 connections for each bot. After 10,000 refused calls from one address within ten minutes it
  turns that address away for ten minutes. So a refused token is not tried again until there is another, and not more than ten connections are opened at once.
- After "Bring back" with Backups Plus the message says that it has begun; the end stands in the panel.
- `/players` works for Minecraft Java servers the panel can reach on their main address.
- After start, stop or restart the message follows the server for about ten seconds. Slower servers: press Refresh.
- Zrzur keeps a private message with buttons usable for 15 minutes. After that, use the command again.
- A server that crashes and is started again by Wings within a minute may not be reported.
- The bot speaks the language each person has in Zrzur. The two pages in the panel speak seven languages too, but Pterodactyl itself only offers
  English; the extension [Languages](https://github.com/bloxent/languages) opens the others.
- The lines of the activity log are the panel's own and stand there in English.

## Remove it

    blx remove zrzurbot

This takes the commands and cards out of your chat server and deletes settings and tables. The bot itself stays in your developer portal; delete
it there.

`blx off zrzurbot` takes the commands and cards out of the chat too, because nobody would answer them. Everything stored stays, and `blx on` brings
all of it back within a minute. An extension that is off cannot clean up after itself: if you want to remove it then, switch it on again first.
Otherwise its tables (`zrzurbot_*`) stay in the database, with the tokens of further bots and webhook addresses still encrypted in them.
`blx undo zrzurbot`, `blx on zrzurbot` and `blx remove zrzurbot`, one after the other, clear them afterwards too.

## Build it yourself

    blx dev

`node scripts/words.mjs` checks the languages. `tests/run.sh <container>` runs the unit tests and then everything against a pretended Zrzur on a
test panel. `tests/socket.sh <container> listen.php` and `many.php 200` try the connection, alone and with 200 bots, and `load.php 20` a panel in trouble: long work, locked tables, every core busy. They start and stop a server there, so never use them on a panel people need.

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
