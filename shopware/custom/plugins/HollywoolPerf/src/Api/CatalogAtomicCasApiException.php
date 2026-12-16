<?php declare(strict_types=1);

namespace Hollywool\Perf\Api;

final class CatalogAtomicCasApiException extends \RuntimeException
{
    /** @param array<string,mixed> $conflicts */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $statusCode,
        ?\Throwable $previous = null,
        public readonly array $conflicts = [],
    ) {
        parent::__construct($message, 0, $previous);
    }
}
