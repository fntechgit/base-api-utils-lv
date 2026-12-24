<?php namespace Tests\Transactions;

use Doctrine\DBAL\Exception\RetryableException;

/**
 * A concrete retryable exception for testing.
 * ConnectionLost requires a Driver\Exception argument which is hard to construct;
 * RetryableException is a marker interface that triggers the same retry logic.
 */
final class TestRetryableException extends \RuntimeException implements RetryableException
{
}
