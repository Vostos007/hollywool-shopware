<?php declare(strict_types=1);

namespace Hollywool\Perf\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

class SearchTelemetryService
{
    private const EVENT_TYPES = ['impression' => true, 'click' => true, 'refine' => true, 'fallback' => true];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function track(
        string $eventType,
        string $query,
        ?string $canonicalQuery,
        ?int $resultCount,
        ?string $productId,
        ?string $productNumber,
        ?int $resultPosition,
        ?string $source,
        ?string $visitorContext,
        ?string $pageContext,
        ?string $referrerHost,
        ?string $utmSource,
        ?string $deviceType,
        string $salesChannelId,
        string $languageId
    ): void {
        if (!isset(self::EVENT_TYPES[$eventType])) {
            return;
        }

        $query = $this->sanitizeText($query, 120);
        if (mb_strlen($query) < 2) {
            return;
        }

        $canonicalQuery = $this->sanitizeNullableText($canonicalQuery, 120);
        $productNumber = $this->sanitizeNullableText($productNumber, 128);
        $source = $this->sanitizeNullableText($source, 64);
        $visitorContext = $this->sanitizeNullableText($visitorContext, 64);
        $pageContext = $this->sanitizeNullableText($pageContext, 64);
        $referrerHost = $this->sanitizeNullableText($referrerHost, 120);
        $utmSource = $this->sanitizeNullableText($utmSource, 80);
        $deviceType = $this->sanitizeNullableText($deviceType, 24);
        $productIdBytes = $productId && Uuid::isValid($productId) ? Uuid::fromHexToBytes($productId) : null;
        $resultCount = $resultCount !== null && $resultCount >= 0 ? min($resultCount, 1000000) : null;
        $resultPosition = $resultPosition !== null && $resultPosition > 0 ? min($resultPosition, 1000) : null;

        $this->connection->executeStatement(
            <<<'SQL'
INSERT INTO `hollywool_search_telemetry`
    (`id`, `event_type`, `query`, `canonical_query`, `result_count`, `product_id`, `product_number`, `result_position`, `source`, `visitor_context`, `page_context`, `referrer_host`, `utm_source`, `device_type`, `sales_channel_id`, `language_id`, `created_at`)
VALUES
    (:id, :eventType, :query, :canonicalQuery, :resultCount, :productId, :productNumber, :resultPosition, :source, :visitorContext, :pageContext, :referrerHost, :utmSource, :deviceType, :salesChannelId, :languageId, NOW(3))
SQL,
            [
                'id' => Uuid::randomBytes(),
                'eventType' => $eventType,
                'query' => $query,
                'canonicalQuery' => $canonicalQuery,
                'resultCount' => $resultCount,
                'productId' => $productIdBytes,
                'productNumber' => $productNumber,
                'resultPosition' => $resultPosition,
                'source' => $source,
                'visitorContext' => $visitorContext,
                'pageContext' => $pageContext,
                'referrerHost' => $referrerHost,
                'utmSource' => $utmSource,
                'deviceType' => $deviceType,
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'languageId' => Uuid::fromHexToBytes($languageId),
            ]
        );
    }

    private function sanitizeNullableText(?string $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = $this->sanitizeText($value, $limit);

        return $value !== '' ? $value : null;
    }

    private function sanitizeText(string $value, int $limit): string
    {
        $value = preg_replace('/\s+/u', ' ', trim($value)) ?? '';

        return mb_substr($value, 0, $limit);
    }
}
