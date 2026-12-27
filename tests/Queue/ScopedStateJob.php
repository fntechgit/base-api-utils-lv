<?php namespace Tests\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A queued job that counts on the scoped instance it receives and records the count.
 */
final class ScopedStateJob implements ShouldQueue
{
    use Queueable;

    public static array $countsWhenRun = [];

    public function handle(ScopedCounter $counter): void
    {
        $counter->count++;
        self::$countsWhenRun[] = $counter->count;
    }
}
