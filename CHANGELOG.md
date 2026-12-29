# Changelog

## 2.0.1

- Byteprint is called Bloxent now, and its command `byp` is `blx`. Only the name changes: your settings and your data stay as they are
- The line "Bloxent by Zrzur" stands on every page of this extension and has to stay: without it the extensions of Bloxent stop until it is back. The panel goes on, and nothing is deleted or sent
- A fingerprint of its own shows that the extension is ours

## 2.0.0

- A server is no longer said to be offline after looks that lie only seconds apart, which could happen when the bot's listener had just started.
- A message that cannot be taken out of its channel because the address is not usable no longer breaks off the removing of the others, or the page.
- Its styles no longer slow the whole panel down: they make the browser work out nothing again while none of the bot's dialogs is open.
- When more presses come at once than a server's bot takes, the others are now told to wait, instead of getting no answer. Typing for suggestions no
  longer counts against them.
- Several bots for one panel, up to 20 beside the first: each with its own chat server, language, look, commands, limits, cards, messages and log. The bot
  you have stays as it is. One process carries them all.
- Each bot can answer everybody in one language, for example a German bot and an Arabic one, or each person in their own.
- A new bot can take over language, look, commands and actions from another one. A bot can be switched off and on without losing anything.
- Messages with buttons: write a title, a text and a picture address into a channel, with up to ten buttons that show somebody's servers, open one server,
  connect the account, open help, status or tickets, give or take back a role, answer with your own text or open a web address. You choose which roles may press them.
- Somebody who signs in to the panel with Zrzur (extension Sign-in) connects the bot with one click, without the number.
- Commands your way: another name and explanation, who may use them, in which channels and in which not, a waiting time, no answer for everybody.
- Up to 25 commands of your own for each bot, with title, text, picture and buttons.
- "Who may do what where": channels against commands, seen with the roles you choose or as one person. Press a field to open or close it.
- The bot in your own words: every sentence, button and title, for each language and each bot, with a picture of it while you write, a test message to
  yourself and a way back to the original.
- A line of your own under every card, and ready colours beside the free choice.
- With the extension Shop the bot sells: `/shop`, `/wallet`, `/orders`, and for the team `/customer` and `/sales`. Buttons for the shop, one product, the wallet
  and the orders fit into every message with buttons.
- A role for everybody with a running server from the shop. The bot takes back only what it gave.
- The first page shows what is left to do, what needs attention, what was sold and what the bot did last. The first message with buttons is made right there.
- A bot that is taken away while its connection is in trouble takes its commands and messages out of the chat too.
- Which signed requests were here is kept in the database. Installing an extension empties the panel's cache and no longer that memory.
- Work behind a press steps back behind the first answers when the machine has too much to do.
- When a bot leaves with many messages in one channel, it takes them out at the speed Zrzur allows instead of leaving some behind.
- A message that could not be written yet is written later also on a panel without server cards.
- After going back and updating again, the commands in the chat are renewed at once instead of up to an hour later.
- After the extension is removed, the process that listens to the chat ends by itself. Before, it could stay connected.
- While nothing happens the bot does much less: what is due each minute is done by the connected listener instead of starting PHP anew, settings are read once, and it looks around only when something was written.
- Long texts of your own no longer make Zrzur refuse the lists of servers, schedules and backups.
- What the pages refuse is said in the language of the person, not in English.
- Its addresses are only registered when one of them is asked, so the other pages of the panel do not go through them.

## 1.2.0

- A bot of its own for every server: its owner pastes a token, invites the bot and chooses commands, roles, channels and messages. One process carries them
  all, and one with trouble does not stop the others. Administrators switch this on or off and set the highest number.
- The page of a server says what it is for. Administrators can allow messages of the panel's bot right there. It is not in the menu when there is nothing to do.
- New right for helpers: give this server a bot of its own. New key for Plans: a bot of its own.
- `/help` says what this person may do here, and the next step for somebody who is not connected.
- `/server` leads to everything: console, players, backups, schedules, rules and game in the same message, with a way back everywhere.
- `/players` with the extension Players: kick, ban (asks first), whitelist, operator.
- `/backup` lists backups, makes one and brings one back after a question, also those of Backups Plus.
- `/schedule` switches schedules on and off.
- `/console` shows more lines on request, and commands are sent through a form.
- `/status` for administrators: nodes, running servers, memory, what is wrong.
- `/tickets` with the extension Support: read and answer.
- Rules of Alerts and Automation can be switched on and off from the chat.
- All cards share one look.
- The same button pressed twice within four seconds counts once.
- Where the allowed actions were saved before, the new ones (bring back, players, rules) are off until ticked.
- A lost connection is opened again by the same process.
- The first answer leaves within a fraction of a second, also when the panel is under load, its database does not answer, or other work takes long.

## 1.1.0

- Message rules for events of the panel, with ready sets, preview, test, quiet hours, bundling, webhooks of your Zrzur and owners' own rules.
- A queue with retries and a log with "Try again".
- Commands one by one: on or off, roles, channels. Name and colour of the bot's messages. How often a card changes its numbers.
- Works with Plans.
- Set up with the token alone: the bot listens over its own connection, finds its server and sends a test message.
- Notifications for each person: private messages from the bot, e-mail, both or neither. Connect Zrzur by the bot's Start link.
- Connecting by the Start link is finished in the panel, by the signed-in person, who sees which Zrzur account asks.
- A test message after unblocking the bot.
- A start menu in the private chat: servers, notices, tickets, notifications and account, by buttons alone.
- Kinds only administrators can choose.
- Other extensions reach people and channels through Zrzur Bot (CONTRACT.md).
- "Working on it" leaves before anything is looked up (Zrzur waits three seconds), and each press is worked on beside the others.
- The connection hands over without a gap, also when an extension is installed, updated or removed.
- Says when the bot was deleted or its token replaced, and that a private bot cannot be found by its Start link.
- Nothing is started by the minute while there is nothing to do.
- Work in the background no longer lets the memory of the panel's queue grow from hour to hour.
- The limits of a command count for every button and form behind it.
- A message about a crash, a full disk or a failed backup is said later when Zrzur does not answer.
- A deleted card no longer stops the messages of its channel.
- A rule that was switched off tells nothing from the time it was off.
- A connection that died without a word is noticed after about a minute.
- Somebody who may no longer write in a channel says nothing there through a rule of their server either.

## 1.0.0

- First version: commands and buttons for servers, console, players, backups and schedules, connecting people with a private link, cards that keep
  themselves up to date, messages about outages, failed backups and full disks, and limits by action, channel and role
