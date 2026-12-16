<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Needle;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

final class NeedleSizeCategoryResolver
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function resolve(string $kindBase, SalesChannelContext $context): ?string
    {
        $path = \trim((string) \parse_url($kindBase, \PHP_URL_PATH), '/');
        $segments = \explode('/', $path);
        $sourceLocalePrefix = null;
        if (isset($segments[0]) && \preg_match('/^[a-z]{2}$/i', $segments[0]) === 1) {
            $sourceLocalePrefix = \strtolower(\array_shift($segments));
            $path = \implode('/', $segments);
        }
        if ($path === '') {
            return null;
        }

        // kindBase is a locale-specific source URL; its category UUID is not.
        // Select that source locale before reusing the UUID in this request.
        $languageCondition = 'seo.language_id = :languageId';
        $params = [
            // Category SEO paths are stored with a trailing slash.
            'paths' => [$path, $path . '/'],
            'route' => 'frontend.navigation.page',
            'salesChannelId' => Uuid::fromHexToBytes($context->getSalesChannelId()),
            'languageId' => Uuid::fromHexToBytes($context->getLanguageId()),
        ];
        $types = [
            'paths' => ArrayParameterType::STRING,
            'route' => ParameterType::STRING,
            'salesChannelId' => ParameterType::BINARY,
            'languageId' => ParameterType::BINARY,
        ];
        if ($sourceLocalePrefix !== null) {
            $languageCondition = 'LOWER(locale.code) LIKE :sourceLocale';
            $params['sourceLocale'] = $sourceLocalePrefix . '-%';
            $types['sourceLocale'] = ParameterType::STRING;
        }

        $foreignKey = $this->connection->fetchOne(
            'SELECT LOWER(HEX(seo.foreign_key))
               FROM seo_url seo
               INNER JOIN language language ON language.id = seo.language_id
               INNER JOIN locale locale ON locale.id = language.locale_id
              WHERE seo.seo_path_info IN (:paths)
                AND seo.route_name = :route
                AND seo.sales_channel_id = :salesChannelId
                AND seo.is_canonical = 1
                AND seo.is_deleted = 0
                AND ' . $languageCondition . '
              LIMIT 1',
            $params,
            $types,
        );

        return \is_string($foreignKey) && $foreignKey !== '' ? $foreignKey : null;
    }
}
