<?php namespace libs\utils;

use Monolog\Logger;

/**
 * Puts RedactingLogProcessor on a Laravel log channel, from config/logging.php:
 *
 *     'stack' => [
 *         'driver'   => 'stack',
 *         'channels' => ['daily', 'stderr'],
 *         'tap'      => [\libs\utils\RedactingLogTap::class],
 *     ],
 *
 * A tap on a stack covers every sink of the stack. A channel the application asks for by name
 * (Log::channel('daily')) is another logger and needs the tap of its own.
 *
 * The processor is put under the ones the channel already has, and Monolog runs the ones added
 * later first, so it runs last: what another processor writes into the record is redacted too.
 */
final class RedactingLogTap
{
    /**
     * @param \Illuminate\Log\Logger|Logger $logger
     */
    public function __invoke($logger): void
    {
        $monolog = $logger instanceof Logger ? $logger : $logger->getLogger();

        $processors = [];
        while (count($monolog->getProcessors()) > 0) $processors[] = $monolog->popProcessor();

        $monolog->pushProcessor(new RedactingLogProcessor());
        foreach (array_reverse($processors) as $processor) $monolog->pushProcessor($processor);
    }
}
