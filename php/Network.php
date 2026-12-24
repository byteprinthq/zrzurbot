<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Console\Command;

/** Not a switch in the browser: only who has a shell on the panel's machine can open the way into its own network. */
final class Network extends Command
{
    protected $signature = 'zrzurbot:network {which : "public" or "private"}';

    protected $description = 'Allow or refuse a Zrzur API address inside your own network (for a Zrzur you host yourself).';

    public function handle(): int
    {
        $which = $this->argument('which');
        if (! in_array($which, ['public', 'private'], true)) {
            $this->error('Say "public" or "private".');

            return self::INVALID;
        }
        Bot::settings()->set('private_network', $which === 'private');
        $this->info($which === 'private' ? 'The API address may now be in your own network, also with http.' : 'The API address has to be a public https address.');

        return self::SUCCESS;
    }
}
