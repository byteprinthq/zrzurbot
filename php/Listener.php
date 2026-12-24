<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Console\Command;

/** Keeps the bot's connection to Zrzur open; see Gateway. Started every minute, ends at once while one is running. */
final class Listener extends Command
{
    protected $signature = 'zrzurbot:listen';

    protected $description = 'Listen to Zrzur for commands and buttons';

    public function handle(): int
    {
        Gateway::run();

        return self::SUCCESS;
    }
}
