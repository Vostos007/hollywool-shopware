<?php declare(strict_types=1);

namespace Doctrine\DBAL {
    class Connection
    {
        /** @var array<string, int|false> */
        public array $activeById;
        /** @var list<array{sql: string, params: array<string, mixed>}> */
        public array $calls = [];

        /** @param array<string, int|false> $activeById */
        public function __construct(array $activeById)
        {
            $this->activeById = $activeById;
        }

        /** @param array<string, mixed> $params */
        public function fetchOne(string $sql, array $params = [], array $types = []): int|false
        {
            $this->calls[] = ['sql' => $sql, 'params' => $params];

            return $this->activeById[(string) ($params['id'] ?? '')] ?? false;
        }
    }

    class ParameterType
    {
        public const BINARY = 16;
    }
}

namespace Shopware\Core {
    class Defaults
    {
        public const LIVE_VERSION = 'live-version';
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

namespace Shopware\Core\Framework\Struct {
    class ArrayEntity
    {
        /** @param array<string, mixed> $data */
        public function __construct(private array $data) {}

        public function get(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }
    }
}

namespace Shopware\Core\Content\Product {
    class ProductEntity
    {
        private ?self $parent = null;
        /** @var array<string, object> */
        private array $extensions = [];

        public function __construct(
            private ?string $parentId = null,
            private ?string $canonicalProductId = null,
            ?self $parent = null,
        ) {
            $this->parent = $parent;
        }

        public function getParentId(): ?string
        {
            return $this->parentId;
        }

        public function getCanonicalProductId(): ?string
        {
            return $this->canonicalProductId;
        }

        public function getParent(): ?self
        {
            return $this->parent;
        }

        public function setParent(self $parent): void
        {
            $this->parent = $parent;
        }

        public function setId(string $id): void {}

        public function setActive(bool $active): void {}

        public function addExtension(string $name, object $extension): void
        {
            $this->extensions[$name] = $extension;
        }

        public function getExtension(string $name): ?object
        {
            return $this->extensions[$name] ?? null;
        }
    }
}

namespace Shopware\Storefront\Page\Product {
    class ProductPageLoadedEvent
    {
        public function __construct(private object $product) {}

        public function getPage(): object
        {
            return new class($this->product) {
                public function __construct(private object $product) {}

                public function getProduct(): object
                {
                    return $this->product;
                }
            };
        }
    }
}

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}

namespace {
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ParentLivenessSubscriber.php';

    $connection = new \Doctrine\DBAL\Connection([
        'dead-parent' => 0,
        'live-canonical' => 1,
    ]);
    $subscriber = new \Hollywool\Perf\Storefront\Subscriber\ParentLivenessSubscriber($connection);
    $product = new \Shopware\Core\Content\Product\ProductEntity('dead-parent', 'live-canonical');
    $subscriber->exposeParentLiveness(new \Shopware\Storefront\Page\Product\ProductPageLoadedEvent($product));

    if ($product->getParent() !== null) {
        fwrite(STDERR, "subscriber must not replace an unloaded parent association\n");
        exit(1);
    }
    $liveness = $product->getExtension('hollywoolParentLiveness');
    if ($liveness === null || $liveness->get('parentActive') !== false || $liveness->get('canonicalProductActive') !== true) {
        fwrite(STDERR, "subscriber must expose both parent and canonical liveness\n");
        exit(1);
    }

    $nativeParent = new \Shopware\Core\Content\Product\ProductEntity();
    $productWithNativeParent = new \Shopware\Core\Content\Product\ProductEntity('dead-parent', null, $nativeParent);
    $subscriber->exposeParentLiveness(new \Shopware\Storefront\Page\Product\ProductPageLoadedEvent($productWithNativeParent));
    if ($productWithNativeParent->getParent() !== $nativeParent) {
        fwrite(STDERR, "subscriber must preserve a fully hydrated native parent association\n");
        exit(1);
    }

    echo 'ok';
}
