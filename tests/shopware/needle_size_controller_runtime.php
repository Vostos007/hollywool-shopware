<?php declare(strict_types=1);

namespace Doctrine\DBAL {
    class Connection
    {
        /** @param array<string, mixed> $params */
        public function fetchOne(string $sql, array $params = [], array $types = []): string|false
        {
            return str_contains($sql, 'FROM seo_url seo') ? 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' : false;
        }
    }

    class ArrayParameterType
    {
        public const STRING = 102;
        public const BINARY = 116;
    }

    class ParameterType
    {
        public const STRING = 2;
        public const BINARY = 16;
    }
}

namespace Shopware\Core {
    class PlatformRequest
    {
        public const ATTRIBUTE_ROUTE_SCOPE = '_routeScope';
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
        public static string $locale = 'ru-RU';

        public function getLanguageInfo(): object
        {
            return new class(self::$locale) {
                public function __construct(public string $localeCode) {}
            };
        }

        public function getSalesChannelId(): string
        {
            return 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        }

        public function getLanguageId(): string
        {
            return 'cccccccccccccccccccccccccccccccc';
        }

        public function getSalesChannel(): object
        {
            return new class {
                /** @return list<object> */
                public function getDomains(): array
                {
                    return [new class {
                        public function getLanguageId(): string
                        {
                            return 'cccccccccccccccccccccccccccccccc';
                        }

                        public function getUrl(): string
                        {
                            return 'https://hollywool.eu/ru';
                        }
                    }];
                }
            };
        }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel\Listing {
    abstract class AbstractProductListingRoute
    {
    }

    class ProductListingRoute extends AbstractProductListingRoute
    {
        public function __construct(public int $total) {}

        public function load(string $categoryId, object $request, object $context, \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $criteria): ProductListingRouteResponse
        {
            return new ProductListingRouteResponse(new \Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult($this->total));
        }
    }

    class ProductListingResult
    {
        public function __construct(private int $total) {}

        public function getTotal(): int
        {
            return $this->total;
        }
    }

    class ProductListingRouteResponse
    {
        public function __construct(private ProductListingResult $result) {}

        public function getResult(): ProductListingResult
        {
            return $this->result;
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {}
}

namespace Shopware\Storefront\Framework\Routing {
    class StorefrontRouteScope
    {
        public const ID = 'storefront';
    }
}

namespace Shopware\Storefront\Controller {
    class StorefrontController
    {
        /** @var array<string, mixed> */
        public static array $lastRender = [];
        public static string $lastRouteName = '';

        /** @param array<string, mixed> $parameters */
        public function generateUrl(string $route, array $parameters = [], int $referenceType = 1): string
        {
            self::$lastRouteName = $route;
            // Like the Shopware router: the path already carries the language prefix.
            $path = '/ru/needle-size/' . $parameters['kindSlug'] . '/' . $parameters['sizeMm'] . '/';

            return $referenceType === 0 ? 'https://hollywool.eu' . $path : $path;
        }

        /** @param array<string, mixed> $parameters */
        public function renderStorefront(string $template, array $parameters = []): \Symfony\Component\HttpFoundation\Response
        {
            self::$lastRender = ['template' => $template, 'parameters' => $parameters];

            return new \Symfony\Component\HttpFoundation\Response();
        }
    }
}

namespace Shopware\Storefront\Page {
    interface GenericPageLoaderInterface
    {
        public function load(object $request, object $context): object;
    }
}

namespace Shopware\Storefront\Page\Search {
    class SearchPage
    {
        public object $listing;
        public string $searchTerm = '';
        private object $meta;

        public function __construct()
        {
            $this->meta = new class {
                public string $title = '';
                public string $description = '';
                public string $robots = '';
                public string $canonical = '';

                public function setMetaTitle(string $value): void { $this->title = $value; }
                public function setMetaDescription(string $value): void { $this->description = $value; }
                public function setRobots(string $value): void { $this->robots = $value; }
                public function setCanonical(string $value): void { $this->canonical = $value; }
            };
        }

        public static function createFrom(object $page): self
        {
            return new self();
        }

        public function setListing(\Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult $listing): void
        {
            $this->listing = $listing;
        }

        public function setSearchTerm(string $searchTerm): void
        {
            $this->searchTerm = $searchTerm;
        }

        public function getMetaInformation(): object
        {
            return $this->meta;
        }
    }
}

namespace Symfony\Component\HttpFoundation {
    class ParameterBag
    {
        /** @var array<string, string> */
        public array $values = [];

        public function set(string $key, string $value): void
        {
            $this->values[$key] = $value;
        }
    }

    class Request
    {
        public ParameterBag $query;

        public function __construct()
        {
            $this->query = new ParameterBag();
        }

        public function duplicate(): self
        {
            return clone $this;
        }

        public function getSchemeAndHttpHost(): string
        {
            return 'https://hollywool.eu';
        }

        public function getBaseUrl(): string
        {
            return '';
        }
    }

    class Response {}
}

namespace Symfony\Component\HttpKernel\Exception {
    class NotFoundHttpException extends \RuntimeException {}
}

namespace Symfony\Component\Routing\Generator {
    interface UrlGeneratorInterface
    {
        public const ABSOLUTE_URL = 0;
    }
}

namespace Symfony\Component\Routing\Attribute {
    #[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
    class Route
    {
        /** @var array<string, mixed> */
        public array $arguments;

        public function __construct(mixed ...$arguments)
        {
            $this->arguments = $arguments;
        }
    }
}

namespace {
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Needle/NeedleSizeCategoryResolver.php';
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Controller/NeedleSizeController.php';

    final class HwGenericPageLoader implements \Shopware\Storefront\Page\GenericPageLoaderInterface
    {
        public function load(object $request, object $context): object
        {
            return new \stdClass();
        }
    }

    $tmp = sys_get_temp_dir() . '/needle-controller-' . bin2hex(random_bytes(4));
    mkdir($tmp, 0777, true);
    $tableFile = $tmp . '/needle_links.json';
    file_put_contents(
        $tableFile,
        json_encode([
            'kind_base' => ['круговые' => 'https://hollywool.eu/ru/tools/circular/'],
            'size_mm' => ['4' => ['dddddddddddddddddddddddddddddddd']],
        ], JSON_THROW_ON_ERROR),
    );

    $connection = new \Doctrine\DBAL\Connection();
    $resolver = new \Hollywool\Perf\Storefront\Needle\NeedleSizeCategoryResolver($connection);
    $context = new \Shopware\Core\System\SalesChannel\SalesChannelContext();
    $request = new \Symfony\Component\HttpFoundation\Request();

    $emptyController = new \Hollywool\Perf\Storefront\Controller\NeedleSizeController(
        new HwGenericPageLoader(),
        new \Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingRoute(0),
        $resolver,
        $tableFile,
    );
    $emptyController->size('krugovye', '4', $request, $context);
    $emptyPage = \Shopware\Storefront\Controller\StorefrontController::$lastRender['parameters']['page'];
    if (
        $emptyPage->searchTerm !== 'Круговые спицы 4 мм'
        || $emptyPage->getMetaInformation()->title !== 'Круговые спицы 4 мм — купить в интернет-магазине Hollywool'
        || $emptyPage->getMetaInformation()->robots !== 'noindex,follow'
    ) {
        fwrite(STDERR, "empty listing must title/H1 in UTF-8 and be noindex\n");
        exit(1);
    }

    $liveController = new \Hollywool\Perf\Storefront\Controller\NeedleSizeController(
        new HwGenericPageLoader(),
        new \Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingRoute(1),
        $resolver,
        $tableFile,
    );
    $liveController->size('krugovye', '4', $request, $context);
    $livePage = \Shopware\Storefront\Controller\StorefrontController::$lastRender['parameters']['page'];
    if ($livePage->getMetaInformation()->robots !== 'index,follow') {
        fwrite(STDERR, "nonempty listing must remain indexable\n");
        exit(1);
    }

    // A3: outside ru-RU the Russian-only page is never indexable, even with products.
    \Shopware\Core\System\SalesChannel\SalesChannelContext::$locale = 'en-GB';
    $liveController->size('krugovye', '4', $request, $context);
    $enPage = \Shopware\Storefront\Controller\StorefrontController::$lastRender['parameters']['page'];
    if ($enPage->getMetaInformation()->robots !== 'noindex,follow') {
        fwrite(STDERR, "non-ru locale must be noindex,follow even with products\n");
        exit(1);
    }
    $emptyController->size('krugovye', '4', $request, $context);
    $enEmpty = \Shopware\Storefront\Controller\StorefrontController::$lastRender['parameters']['page'];
    if ($enEmpty->getMetaInformation()->robots !== 'noindex,follow') {
        fwrite(STDERR, "non-ru empty listing must be noindex,follow\n");
        exit(1);
    }
    \Shopware\Core\System\SalesChannel\SalesChannelContext::$locale = 'ru-RU';

    // A1: both the slash and the slash-less address are routed; canonical keeps slash + language prefix.
    $routes = array_map(
        static fn (\ReflectionAttribute $a): array => $a->newInstance()->arguments,
        (new \ReflectionMethod($liveController, 'size'))->getAttributes(\Symfony\Component\Routing\Attribute\Route::class),
    );
    $byPath = [];
    foreach ($routes as $route) {
        $byPath[$route['path']] = $route;
    }
    $slashPath = '/needle-size/{kindSlug}/{sizeMm}/';
    $plainPath = '/needle-size/{kindSlug}/{sizeMm}';
    if (count($routes) !== 2 || !isset($byPath[$slashPath], $byPath[$plainPath])) {
        fwrite(STDERR, "needle size needs one route with and one without trailing slash\n");
        exit(1);
    }
    if ($byPath[$slashPath]['name'] !== 'frontend.hw.needle.size' || $byPath[$plainPath]['name'] === 'frontend.hw.needle.size') {
        fwrite(STDERR, "frontend.hw.needle.size must stay the slash route; slash-less route needs its own name\n");
        exit(1);
    }
    foreach (['requirements', 'defaults', 'methods', 'options'] as $key) {
        if (($byPath[$slashPath][$key] ?? null) !== ($byPath[$plainPath][$key] ?? null)) {
            fwrite(STDERR, "both needle routes must share $key\n");
            exit(1);
        }
    }
    $canonical = $livePage->getMetaInformation()->canonical;
    if ($canonical !== 'https://hollywool.eu/ru/needle-size/krugovye/4/' || \Shopware\Storefront\Controller\StorefrontController::$lastRouteName !== 'frontend.hw.needle.size') {
        fwrite(STDERR, "canonical must be language domain + slash path from frontend.hw.needle.size\n");
        exit(1);
    }

    // Missing table is a 404, not a warning.
    unlink($tableFile);
    $missing = new \Hollywool\Perf\Storefront\Controller\NeedleSizeController(
        new HwGenericPageLoader(),
        new \Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingRoute(1),
        $resolver,
        $tableFile,
    );
    try {
        $missing->size('krugovye', '4', $request, $context);
        fwrite(STDERR, "missing table must 404\n");
        exit(1);
    } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
    }

    rmdir($tmp);
    echo 'ok';
}
