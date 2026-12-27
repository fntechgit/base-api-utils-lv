<?php namespace Tests\Queue;

/**
 * Bound as scoped: one instance per job when the worker resets the scope between jobs.
 */
final class ScopedCounter
{
    public int $count = 0;
}
