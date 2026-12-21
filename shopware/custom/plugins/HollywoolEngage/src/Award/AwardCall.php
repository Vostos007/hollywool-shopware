<?php declare(strict_types=1);

namespace Hollywool\Engage\Award;

use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\TransactionRolledBack;
use Psr\Log\LoggerInterface;

/**
 * Shared guard for award port calls and retryable database errors.
 * Retryable errors climb out unchanged for RetryableTransaction; any other
 * Throwable is logged once at error level (source and exception class only,
 * no customer data) and becomes a false refusal.
 */
final class AwardCall
{
    /**
     * The driver text the core RetryableTransaction still retries, copied verbatim
     * from the core: only a DriverException whose message matches it climbs back up.
     */
    private const SAVEPOINT_DOES_NOT_EXIST = '/SAVEPOINT [^\s]+ does not exist/';

    /**
     * @param \Closure(): bool $call
     */
    public static function call(\Closure $call, string $source, ?LoggerInterface $logger = null): bool
    {
        try {
            return $call();
        } catch (\Throwable $error) {
            if (self::isRetryable($error)) {
                throw $error;
            }
            $logger?->error('engage award issuing failed', [
                'source' => $source,
                'exception' => $error::class,
            ]);

            return false;
        }
    }

    /**
     * Only the exceptions the core RetryableTransaction repeats go back up:
     * TransactionRolledBack, DeadlockException, LockWaitTimeoutException, and a
     * DriverException whose message matches the core savepoint pattern.
     */
    public static function isRetryable(\Throwable $error): bool
    {
        if ($error instanceof TransactionRolledBack || $error instanceof DeadlockException
            || $error instanceof LockWaitTimeoutException) {
            return true;
        }

        return $error instanceof DriverException
            && preg_match(self::SAVEPOINT_DOES_NOT_EXIST, $error->getMessage()) === 1;
    }
}
