<?php declare(strict_types=1);

// Extra framework stand-ins for the calendar self-test, alongside FrameworkStubs.php:
// the retryable transaction wrapper and the JSON response. Both are guarded by
// class_exists, so the real vendor classes win when an autoloader is around.
// Nothing here talks to a database or the network.

namespace Doctrine\DBAL\Exception {
    // The four retryable classes the calendar must let through to the transaction.
    // LockWaitTimeoutException stays inside the DriverException family; DeadlockException
    // and TransactionRolledBack do not, so every named kind is caught only by its own
    // name in a catch list.
    if (!class_exists(DriverException::class)) {
        class DriverException extends \RuntimeException
        {
        }
    }

    if (!class_exists(LockWaitTimeoutException::class)) {
        class LockWaitTimeoutException extends DriverException
        {
        }
    }

    if (!class_exists(DeadlockException::class)) {
        // Not a DriverException child: the stub keeps the four kinds independent, so
        // dropping one name from a catch list lets its instances fall through.
        class DeadlockException extends \RuntimeException
        {
        }
    }

    if (!class_exists(TransactionRolledBack::class)) {
        class TransactionRolledBack extends \RuntimeException
        {
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Doctrine {
    if (!class_exists(RetryableTransaction::class)) {
        final class RetryableTransaction
        {
            public static function retryable(\Doctrine\DBAL\Connection $connection, \Closure $closure): mixed
            {
                return $connection->transactional($closure);
            }

            public static function transactional(\Doctrine\DBAL\Connection $connection, \Closure $closure): mixed
            {
                return $connection->transactional($closure);
            }
        }
    }
}

namespace Symfony\Component\HttpFoundation {
    if (!class_exists(JsonResponse::class)) {
        class JsonResponse extends Response
        {
            public readonly array $payload;

            public function __construct(array $payload = [], int $status = 200)
            {
                parent::__construct(json_encode($payload) ?: '', $status);
                $this->payload = $payload;
            }
        }
    }
}
