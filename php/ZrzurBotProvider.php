<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionDisabling;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Events\Extensions\ExtensionRemoving;
use Pterodactyl\Extensions\ExtensionProvider;

final class ZrzurBotProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        $this->registerApiRoutes();
        $this->registerWebRoutes($this->extensionPath('routes', 'zrzur.php'));
        $this->registerCommands([Watch::class, Sense::class, Network::class, Listener::class]);
        $this->registerPermissions((string) trans('ext-zrzurbot::ui.rights'), ['messages' => (string) trans('ext-zrzurbot::ui.right_messages')]);
        $this->registerSchedule(fn (Schedule $schedule) => $schedule->command('zrzurbot:events')->everyMinute()->when(Work::events(...))->withoutOverlapping(10)->runInBackground());
        $this->listenToServerOperations(Listen::operation(...));
        Listen::start();
        $this->registerSchedule(fn (Schedule $schedule) => $schedule->command('zrzurbot:watch')->everyMinute()->when(Work::watch(...))->withoutOverlapping(10)->runInBackground());
        Byline::listen();
        $this->registerSchedule(fn (Schedule $schedule) => $schedule->command('zrzurbot:listen')->everyMinute()->when(Work::listen(...))->runInBackground());

        // The panel forgets settings by itself when an extension is removed, but not tables, and it knows nothing about the chat.
        Event::listen(static function (ExtensionRemoving $event): void {
            if ($event->manifest->id === Bot::ID) {
                rescue(static fn () => AdminController::clear());
            }
        });
        // Switched off, nobody answers the commands and no card is brought up to date: both leave the chat until it is on again.
        Event::listen(static function (ExtensionDisabling $event): void {
            if ($event->manifest->id === Bot::ID) {
                rescue(static fn () => AdminController::leave());
            }
        });
        // By now the files are gone, so nothing of this extension is used in here.
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier === 'zrzurbot') {
                Schema::dropIfExists('zrzurbot_rules');
                Schema::dropIfExists('zrzurbot_log');
                Schema::dropIfExists('zrzurbot_seen');
                Schema::dropIfExists('zrzurbot_posts');
                Schema::dropIfExists('zrzurbot_links');
                Schema::dropIfExists('zrzurbot_people');
                DB::table('migrations')->where('migration', 'like', '%_zrzurbot_%')->delete();
            }
        });

        // The panel's activity page looks its lines up in its own language files.
        $loader = $this->app->make('translation.loader');
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
    }
}
