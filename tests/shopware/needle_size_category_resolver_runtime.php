<?php declare(strict_types=1);

namespace Doctrine\DBAL {
    class Connection
    {
        /** @var list<array{sql: string, params: array<string, mixed>}> */
        public array $calls = [];

        /** @param array<string, mixed> $params */
        public function fetchOne(string $sql, array $params = [], array $types = []): string|false
        {
            $this->calls[] = ['sql' => $sql, 'params' => $params];
            if (
                !str_contains($sql, 'seo.is_canonical = 1')
                || !str_contains($sql, 'seo.is_deleted = 0')
                || !str_contains($sql, 'LOWER(locale.code) LIKE :sourceLocale')
                || ($params['sourceLocale'] ?? null) !== 'ru-%'
                // seo_url stores category paths with a trailing slash (live row, 05.11).
                || !str_contains($sql, 'seo.seo_path_info IN (:paths)')
                || !in_array('Spicy-kryuchki-i-instrumenty/Po-tipu/Krugovye-spicy/', $params['paths'] ?? [], true)
            ) {
                return false;
            }

            return 'category-for-ru-kind';
        }
    }

    class ArrayParameterType
    {
        public const STRING = 102;
    }

    class ParameterType
    {
        public const STRING = 2;
        public const BINARY = 16;
    }
}

namespace Shopware\Core\Framework\Uuid {
    class Uuid
    {
        public static function fromHexToBytes(string $id): string
        {
            return $id;
        }
    }
}

namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext
    {
        public function getSalesChannelId(): string
        {
            return 'sales-channel-id';
        }

        public function getLanguageId(): string
        {
            return 'current-language-id';
        }
    }
}

namespace {
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Needle/NeedleSizeCategoryResolver.php';

    $connection = new \Doctrine\DBAL\Connection();
    $resolver = new \Hollywool\Perf\Storefront\Needle\NeedleSizeCategoryResolver($connection);
    $categoryId = $resolver->resolve(
        'https://hollywool.eu/ru/Spicy-kryuchki-i-instrumenty/Po-tipu/Krugovye-spicy/',
        new \Shopware\Core\System\SalesChannel\SalesChannelContext(),
    );

    if ($categoryId !== 'category-for-ru-kind') {
        fwrite(STDERR, "resolver must select the canonical source-language category row\n");
        exit(1);
    }
    if (count($connection->calls) !== 1) {
        fwrite(STDERR, "resolver must issue one scoped category lookup\n");
        exit(1);
    }

    echo 'ok';
}
