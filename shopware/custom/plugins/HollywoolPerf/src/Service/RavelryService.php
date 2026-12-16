<?php declare(strict_types=1);

namespace Hollywool\Perf\Service;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;

class RavelryService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Synchronize Ravelry specs into product customFields in DB.
     *
     * @param array<string, mixed> $ravelryData Map of product_id or product_number => ravelry attributes
     */
    public function syncRavelryCustomFields(array $ravelryData, Context $context): array
    {
        $updated = 0;
        $failed = 0;

        foreach ($ravelryData as $identifier => $data) {
            try {
                // Resolve product ID by ID or Product Number
                $productId = $this->resolveProductId((string) $identifier);
                if ($productId === null) {
                    $this->logger->error('hollywool.ravelry.product_not_resolved', [
                        'identifier' => (string) $identifier,
                    ]);
                    $failed++;
                    continue;
                }

                $existingFieldsJson = $this->connection->fetchOne(
                    'SELECT custom_fields FROM product WHERE id = UNHEX(:id) AND version_id = UNHEX(:versionId)',
                    [
                        'id' => $productId,
                        'versionId' => '0FA91CE3E96A414F4D4F4F4E444F4630', // Context::LIVE_VERSION
                    ]
                );

                $customFields = [];
                if (\is_string($existingFieldsJson) && $existingFieldsJson !== '') {
                    $decoded = json_decode($existingFieldsJson, true);
                    if (\is_array($decoded)) {
                        $customFields = $decoded;
                    }
                }

                // Inject Ravelry attributes
                $customFields['hollywool_ravelry_yarn_id'] = (string) ($data['yarn_id'] ?? $customFields['hollywool_ravelry_yarn_id'] ?? '');
                $customFields['hollywool_ravelry_gauge'] = (string) ($data['gauge'] ?? $customFields['hollywool_ravelry_gauge'] ?? '');
                $customFields['hollywool_ravelry_needle_size'] = (string) ($data['needle_size'] ?? $customFields['hollywool_ravelry_needle_size'] ?? '');
                $customFields['hollywool_ravelry_notes'] = $data['notes'] ?? $customFields['hollywool_ravelry_notes'] ?? [];
                $customFields['hollywool_ravelry_top_patterns'] = $data['top_patterns'] ?? $customFields['hollywool_ravelry_top_patterns'] ?? [];

                $this->connection->executeStatement(
                    'UPDATE product SET custom_fields = :fields WHERE id = UNHEX(:id) AND version_id = UNHEX(:versionId)',
                    [
                        'fields' => json_encode($customFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'id' => $productId,
                        'versionId' => '0FA91CE3E96A414F4D4F4F4E444F4630',
                    ]
                );

                $updated++;
            } catch (\Throwable $e) {
                $this->logger->error('hollywool.ravelry.sync_failed', [
                    'identifier' => $identifier,
                    'error' => $e->getMessage(),
                ]);
                $failed++;
            }
        }

        return ['updated' => $updated, 'failed' => $failed];
    }

    private function resolveProductId(string $identifier): ?string
    {
        // 1. Direct ID match
        if (ctype_xdigit($identifier) && \strlen($identifier) === 32) {
            return strtolower($identifier);
        }

        // 2. Product number match
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(id)) FROM product WHERE product_number = :number LIMIT 1',
            ['number' => $identifier]
        );

        return \is_string($id) && $id !== '' ? $id : null;
    }
}
