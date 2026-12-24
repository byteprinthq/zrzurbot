<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** The queue's part: sends what is due. The minute of the scheduler does the same, so nothing is lost without a worker. */
final class Deliver implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 55;

    public int $tries = 1;

    public function __construct()
    {
        // The queue the panel's own worker reads.
        $this->onQueue('standard');
    }

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        Send::run();
    }
}
