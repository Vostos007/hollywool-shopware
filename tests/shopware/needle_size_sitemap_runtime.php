<?php declare(strict_types=1);

namespace Doctrine\DBAL {
    class Connection
    {
        public bool $hasProducts = false;

        /** @return list<array<string, string>> */
        public function fetchAllAssociative(string $sql, array $params = [], array $types = []): array
        {
            return [['id' => 'aa11', 'name' => 'Some yarn']];
        }

        /** @param array<string, mixed> $params */
        public function fetchOne(string $sql, array $params = [], array $types = []): string|int|false
        {
            if (str_contains($sql, 'FROM seo_url seo')) {
                return 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
            }
            if (str_contains($sql, 'FROM product p')) {
                return $this->hasProducts ? 1 : false;
            }

            throw new \RuntimeException('unexpected query');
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

namespace Psr\Log {
    interface LoggerInterface {}
}

namespace Shopware\Core {
    class Defaults
    {
        public const LIVE_VERSION = 'live-version';
        public const LANGUAGE_SYSTEM = 'system-language';
    }
}

namespace Shopware\Core\Framework {
    class Context
    {
        public function __construct(public string $language = 'system') {}

        public static function createDefaultContext(): self
        {
            return new self();
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer {
    class EntityRepository
    {
        /** @var list<string> languages of the contexts the repository was searched with */
        public array $searchedWith = [];

        public function search(object $criteria, \Shopware\Core\Framework\Context $context): object
        {
            $this->searchedWith[] = $context->language;
            $product = new class($context->language) {
                public function __construct(public string $language) {}
            };

            return new class($product) {
                public function __construct(private object $product) {}

                public function getEntities(): object
                {
                    return new class($this->product) {
                        public function __construct(private object $product) {}

                        public function get(string $id): ?object
                        {
                            return $this->product;
                        }
                    };
                }
            };
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria
    {
        /** @param list<string> $ids */
        public function __construct(array $ids = []) {}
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
        public static string $languageId = 'cccccccccccccccccccccccccccccccc';
        public static string $domainUrl = 'https://hollywool.eu/ru';

        public function getContext(): \Shopware\Core\Framework\Context
        {
            return new \Shopware\Core\Framework\Context(self::$languageId);
        }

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
            return self::$languageId;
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
                            return \Shopware\Core\System\SalesChannel\SalesChannelContext::$languageId;
                        }

                        public function getUrl(): string
                        {
                            return \Shopware\Core\System\SalesChannel\SalesChannelContext::$domainUrl;
                        }
                    }];
                }
            };
        }
    }
}

namespace Shopware\Core\Content\Sitemap\Event {
    class SitemapGeneratedEvent {}
}

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}

namespace Shopware\Storefront\Framework\Routing {
    final class Router
    {
        // Value copied from the live class, Shopware 6.7.12.1 (05.11).
        public const PATH_INFO = 10;
    }
}

namespace Symfony\Component\Routing\Generator {
    class UrlGeneratorInterface
    {
        public const ABSOLUTE_PATH = 0;
    }
}

namespace Symfony\Component\Routing {
    interface RouterInterface {}
}

namespace Hollywool\Perf\Storefront\YarnSubstitute {
    require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/ExternalYarnAlternativesRegistry.php';

    class YarnGuideSourceResolver
    {
        public function resolveProductId(string $slug, string $languageId): ?string
        {
            return 'aa11';
        }

        public function resolveProductIds(array $slugs, string $languageId): array
        {
            return array_fill_keys($slugs, 'aa11');
        }
    }

    /** Stands in for the page's own read of the product, in the language of the sitemap. */
    class YarnGuideSourceLoader
    {
        public bool $found = true;

        public function withFallbackBatch(array $ids, callable $build): array { return $build(); }

        public function load(string $slug, object $context): ?object
        {
            if (!$this->found) {
                return null;
            }

            return new class($context->getLanguageId()) {
                public function __construct(public string $language) {}
            };
        }
    }

    class YarnSubstituteMatcher
    {
        public array $eligibleLanguages = ['cccccccccccccccccccccccccccccccc'];
        /** @var list<string> */
        public array $asked = [];

        public function withSharedPool(callable $build): mixed { return $build(); }
        public function hasSubstitutes(object $yarn): bool { return $this->findSubstitutes($yarn)->count() > 0; }

        /** The guide has substitutes only when the product was read in Russian. */
        public function findSubstitutes(object $yarn, int $limit = 6): object
        {
            $this->asked[] = $yarn->language;

            return new class(in_array($yarn->language, $this->eligibleLanguages, true) ? 1 : 0) {
                public function __construct(private int $count) {}

                public function count(): int
                {
                    return $this->count;
                }
            };
        }
    }

    class YarnGuideSlug
    {
        public static function fromProduct(object $product): string
        {
            // A translated name gives another slug, and that address would 301 to the canonical one.
            return $product->language === 'system' ? 'some-yarn' : 'translated-yarn';
        }
    }
}

namespace {
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Needle/NeedleSizeCategoryResolver.php';
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/SitemapGuideUrlsSubscriber.php';

    final class HwLogger implements \Psr\Log\LoggerInterface
    {
        /** @var list<string> */
        public array $warnings = [];

        public function warning(string $message, array $context = []): void { $this->warnings[] = $message; }
        public function debug(string $message, array $context = []): void {}
        public function info(string $message, array $context = []): void {}
    }

    /** Mirrors the live Storefront Router: only PATH_INFO leaves out the request's language prefix. */
    final class HwRouter implements \Symfony\Component\Routing\RouterInterface
    {
        public const REQUEST_BASE_URL = '/ru';

        /** @param array<string, string> $parameters */
        public function generate(string $route, array $parameters = [], int $referenceType = 0): string
        {
            $path = $route === 'frontend.guide.yarn_substitutes'
                ? '/Guides/Yarn-Substitutes/' . $parameters['yarnSlug']
                : '/needle-size/' . $parameters['kindSlug'] . '/' . $parameters['sizeMm'] . '/';

            return $referenceType === \Shopware\Storefront\Framework\Routing\Router::PATH_INFO
                ? $path
                : self::REQUEST_BASE_URL . $path;
        }
    }

    $tmp = sys_get_temp_dir() . '/needle-sitemap-' . bin2hex(random_bytes(4));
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
    $logger = new HwLogger();
    $repository = new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository();
    $matcher = new \Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher();
    $loader = new \Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceLoader();
    $external = new \Hollywool\Perf\Storefront\YarnSubstitute\ExternalYarnAlternativesRegistry();
    $externalData = new \ReflectionProperty($external, 'guides');
    $externalData->setValue($external, []);
    $subscriber = new \Hollywool\Perf\Storefront\Subscriber\SitemapGuideUrlsSubscriber(
        $connection,
        $logger,
        $tmp,
        new HwRouter(),
        $repository,
        $matcher,
        $external,
        new \Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceResolver(),
        $loader,
        new \Hollywool\Perf\Storefront\Needle\NeedleSizeCategoryResolver($connection),
        $tableFile,
    );
    $method = new \ReflectionMethod($subscriber, 'buildNeedleSizeUrls');
    $context = new \Shopware\Core\System\SalesChannel\SalesChannelContext();

    $emptyUrls = $method->invoke($subscriber, $context);
    if ($emptyUrls !== []) {
        fwrite(STDERR, "empty listing must not receive a sitemap URL\n");
        exit(1);
    }

    $connection->hasProducts = true;
    $liveUrls = $method->invoke($subscriber, $context);
    if ($liveUrls !== ['https://hollywool.eu/ru/needle-size/krugovye/4/']) {
        fwrite(STDERR, "a listing with a product must receive exactly its sitemap URL\n");
        exit(1);
    }

    // A4: needle pages are Russian only, so every other locale gets no needle URL.
    foreach (['en-GB', 'de-DE', 'fr-FR'] as $locale) {
        \Shopware\Core\System\SalesChannel\SalesChannelContext::$locale = $locale;
        if ($method->invoke($subscriber, $context) !== []) {
            fwrite(STDERR, "$locale sitemap must not list needle-size URLs\n");
            exit(1);
        }
    }
    \Shopware\Core\System\SalesChannel\SalesChannelContext::$locale = 'ru-RU';

    // The old entries are stripped before re-append, including language-prefixed ones.
    $strip = new \ReflectionMethod($subscriber, 'removeGuideEntries');
    $xml = '<urlset><url><loc>https://hollywool.eu/ru/needle-size/krugovye/4/</loc><priority>0.6</priority></url>'
        . '<url><loc>https://hollywool.eu/ru/Kryuchki/</loc></url></urlset>';
    $stripped = $strip->invoke($subscriber, $xml);
    if (str_contains($stripped, 'needle-size') || !str_contains($stripped, '/ru/Kryuchki/')) {
        fwrite(STDERR, "removeGuideEntries must drop only needle/guide entries\n");
        exit(1);
    }

    // A2: a missing table is logged and yields no URLs, never a warning/exception.
    unlink($tableFile);
    if ($method->invoke($subscriber, $context) !== [] || $logger->warnings !== ['hollywool.sitemap.needles.table_missing']) {
        fwrite(STDERR, "missing table must log table_missing and return []\n");
        exit(1);
    }

    // A5: a guide goes into a sitemap only when the page itself would be index,follow, i.e. when
    // substitutes exist for the product read in THIS language (the controller reads it in that
    // language too). A verdict for one language must not be reused for another.
    $guides = new \ReflectionMethod($subscriber, 'buildGuideUrls');
    $ru = $guides->invoke($subscriber, $context);
    if ($ru !== ['https://hollywool.eu/ru/Guides/Yarn-Substitutes/some-yarn']) {
        fwrite(STDERR, 'ru guide with substitutes must be listed, got ' . json_encode($ru) . "\n");
        exit(1);
    }
    if ($repository->searchedWith !== ['system']) {
        fwrite(STDERR, "slug must come from the system-language product, the verdict from the page's own loader\n");
        exit(1);
    }

    \Shopware\Core\System\SalesChannel\SalesChannelContext::$languageId = 'dddddddddddddddddddddddddddddddd';
    \Shopware\Core\System\SalesChannel\SalesChannelContext::$domainUrl = 'https://hollywool.eu/de';
    $de = $guides->invoke($subscriber, $context);
    if ($de !== []) {
        fwrite(STDERR, 'de guide without substitutes (noindex on the page) must not be listed, got ' . json_encode($de) . "\n");
        exit(1);
    }
    if ($matcher->asked !== ['cccccccccccccccccccccccccccccccc', 'dddddddddddddddddddddddddddddddd']) {
        fwrite(STDERR, "verdict cache must be keyed by language, not shared across languages\n");
        exit(1);
    }

    // A guide the page cannot load has no verdict and stays out of the sitemap.
    \Shopware\Core\System\SalesChannel\SalesChannelContext::$languageId = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    $loader->found = false;
    if ($guides->invoke($subscriber, $context) !== []) {
        fwrite(STDERR, "guide without a loaded source must not be listed\n");
        exit(1);
    }

    // B1: no blanket French gate in the PHP pipeline. SQL/DAL boundaries above
    // supply one source, the real subscriber must publish its French domain URL.
    \Shopware\Core\System\SalesChannel\SalesChannelContext::$languageId = 'ffffffffffffffffffffffffffffffff';
    \Shopware\Core\System\SalesChannel\SalesChannelContext::$locale = 'fr-FR';
    \Shopware\Core\System\SalesChannel\SalesChannelContext::$domainUrl = 'https://hollywool.eu/fr';
    $loader->found = true;
    $matcher->eligibleLanguages[] = 'ffffffffffffffffffffffffffffffff';
    $frenchCatalog = ['https://hollywool.eu/fr/Guides/Yarn-Substitutes/some-yarn'];
    if ($guides->invoke($subscriber, $context) !== $frenchCatalog) {
        throw new \RuntimeException('An indexable French catalog guide must enter its domain sitemap');
    }

    // B3: the same French-copy verdict used by the page controls sitemap inclusion.
    $entry = ['meta' => ['title_de' => 'Deutsch'], 'copy_de' => ['intro' => 'Deutsch']];
    $externalData->setValue($external, ['external-yarn' => $entry]);
    if ($guides->invoke($subscriber, $context) !== $frenchCatalog) {
        throw new \RuntimeException('Untranslated external guide must not enter the French sitemap');
    }
    $entry['meta']['title_fr'] = 'Français';
    $entry['copy_fr'] = ['intro' => 'Texte français'];
    $externalData->setValue($external, ['external-yarn' => $entry]);
    if ($guides->invoke($subscriber, $context) !== array_merge($frenchCatalog, ['https://hollywool.eu/fr/Guides/Yarn-Substitutes/external-yarn'])) {
        throw new \RuntimeException('Translated external guide must enter the French sitemap');
    }

    rmdir($tmp);
    echo 'ok';
}
