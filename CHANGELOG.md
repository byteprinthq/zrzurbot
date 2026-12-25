# Changelog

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
