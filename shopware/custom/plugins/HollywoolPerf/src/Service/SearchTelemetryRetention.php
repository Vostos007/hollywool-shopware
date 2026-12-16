<?php declare(strict_types=1);

namespace Hollywool\Perf\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Deletes raw search telemetry rows older than a cutoff, batch by batch,
 * so one run never holds a huge delete transaction on the live table.
 */
final class SearchTelemetryRetention
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ?SystemConfigService $config = null,
        private readonly int $deleteBatchSize = 10_000
    ) {
    }

    public function deleteOlderThan(string $cutoffUtc): int
    {
        $deleted = 0;
        do {
            $batch = (int) $this->connection->executeStatement(
                'DELETE FROM `hollywool_search_telemetry` WHERE `created_at` < :cutoff LIMIT '.$this->deleteBatchSize,
                ['cutoff' => $cutoffUtc]
            );
            $deleted += $batch;
        } while ($batch === $this->deleteBatchSize);

        // silent=true (4th argument, 6.7.12.1 SystemConfigService::set): the
        // marker must not invalidate the storefront HTTP cache tag
        // system.config- every night; the config cache itself is still cleared.
        $this->config?->set('HollywoolPerf.searchTelemetryRetention.lastRun', [
            'cutoff' => $cutoffUtc,
            'deleted' => $deleted,
            'finishedAt' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.v'),
        ], null, true);

        return $deleted;
    }
}
