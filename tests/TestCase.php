<?php namespace Tests;

use Orchestra\Testbench\TestCase as BaseTestCase;

/**
 * Boots a minimal Laravel application so the Log, Validator, Request and App
 * facades used by the package resolve as they do in a host application.
 */
abstract class TestCase extends BaseTestCase
{
    protected function defineEnvironment($app): void
    {
        // the package logs through Log::debug; tests do not need a log file
        $app['config']->set('logging.default', 'null');
    }

    protected static function normalize(string $sql): string
    {
        return trim(preg_replace('/\s+/', ' ', $sql));
    }
}
