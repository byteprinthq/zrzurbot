<?php

declare(strict_types=1);

namespace ZrzurBot;

use Closure;
use Illuminate\Support\Facades\Event;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Activity\ActivityLogTargetableService;

/** What happens in here is written into the panel's activity as done by this person, by Zrzur. */
final class Byline
{
    private static ?string $name = null;

    public static function listen(): void
    {
        Event::listen('eloquent.creating: '.ActivityLog::class, static function (ActivityLog $entry): void {
            if (self::$name !== null) {
                $entry->properties = collect($entry->properties)->merge(['by' => 'Zrzur', 'useragent' => 'By Zrzur, '.self::$name]);
            }
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function as(User $user, string $name, Closure $work): mixed
    {
        $target = app(ActivityLogTargetableService::class);
        $target->setActor($user);
        self::$name = $name;
        try {
            return $work();
        } finally {
            self::$name = null;
            $target->reset();
        }
    }
}
