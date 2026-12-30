<?php declare(strict_types=1);

/**
 * EU-CHECKOUT-02 side-fix / backlog 72e1e9bc (draft): the retired-product 410
 * must never be stamped onto the error-render duplicate, because
 * NotFoundSubscriber caches that copy as the WHOLE domain+language not-found
 * bucket (error-page-<sc><domain><language>) — one retired-product hit then
 * answers every unknown /de path 410 until the pool TTL expires, which is how
 * /de/Impressum served 410 while its page was alive at /page/cms/<id>.
 *
 * Drives the REAL DiscontinuedProductGoneSubscriber against minimal stubs:
 *   case A — error-render duplicate ('exception' attribute): status stays 404;
 *   case B — real main request, same retired product: converted to 410;
 *   case C — real main request, unknown non-product path: stays 404.
 * Case B is the negative control: the per-path conversion must survive the fix.
 *
 * Usage: php discontinued_gone_error_render_runtime.php  (exit 0 = all hold)
 */

namespace Psr\Log {
    interface LoggerInterface
    {
        public function emergency($m, array $c = []): void;
        public function alert($m, array $c = []): void;
        public function critical($m, array $c = []): void;
        public function error($m, array $c = []): void;
        public function warning($m, array $c = []): void;
        public function notice($m, array $c = []): void;
        public function info($m, array $c = []): void;
        public function debug($m, array $c = []): void;
        public function log($level, $m, array $c = []): void;
    }
}

namespace Doctrine\DBAL {
    class Connection
    {
        public function fetchOne(string $query, array $params = [], array $types = [])
        {
            return ($GLOBALS['hw_fake_fetch_one'])($query, $params);
        }

        public function fetchFirstColumn(string $query, array $params = [], array $types = []): array
        {
            return ($GLOBALS['hw_fake_fetch_first_column'])($query, $params);
        }
    }
}

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface
    {
        public static function getSubscribedEvents(): array;
    }
}

namespace Symfony\Component\HttpFoundation {
    class ServerBag extends \ArrayObject
    {
    }

    class ParameterBag extends \ArrayObject
    {
        public function get(string $key, mixed $default = null): mixed
        {
            return isset($this[$key]) ? $this[$key] : $default;
        }

        public function has(string $key): bool
        {
            return isset($this[$key]);
        }
    }

    class Request
    {
        public ParameterBag $attributes;
        public ParameterBag $headers;

        public function __construct(array $attributes = [], array $headers = [])
        {
            $this->attributes = new ParameterBag($attributes);
            $this->headers = new ParameterBag($headers);
        }

        public function getPathInfo(): string
        {
            return (string) ($this->attributes['PATH_INFO'] ?? '/');
        }
    }

    class Response
    {
        public const HTTP_OK = 200;
        public const HTTP_NOT_FOUND = 404;
        public const HTTP_GONE = 410;

        private int $status;

        public function __construct(int $status = 200)
        {
            $this->status = $status;
        }

        public function getStatusCode(): int
        {
            return $this->status;
        }

        public function setStatusCode(int $status): void
        {
            $this->status = $status;
        }

        public function setContent(mixed $content): void
        {
        }
    }
}

namespace Symfony\Component\HttpKernel {
    final class KernelEvents
    {
        public const RESPONSE = 'kernel.response';
    }
}

namespace Symfony\Component\HttpKernel\Event {
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\Response;

    class ResponseEvent
    {
        public function __construct(private Request $request, private Response $response, private bool $main = true) {}

        public function isMainRequest(): bool
        {
            return $this->main;
        }

        public function getRequest(): Request
        {
            return $this->request;
        }

        public function getResponse(): Response
        {
            return $this->response;
        }
    }
}

namespace Shopware\Core {
    final class PlatformRequest
    {
        public const ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT = 'sw-sales-channel-context';
        public const ATTRIBUTE_SALES_CHANNEL_ID = 'sw-sales-channel-id';
        public const HEADER_LANGUAGE_ID = 'sw-language-id';
    }
}

namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext
    {
        public function __construct(private string $salesChannelId, private string $languageId) {}

        public function getSalesChannelId(): string
        {
            return $this->salesChannelId;
        }

        public function getLanguageId(): string
        {
            return $this->languageId;
        }
    }
}

namespace Shopware\Storefront\Framework\Routing {
    final class RequestTransformer
    {
        public const SALES_CHANNEL_RESOLVED_URI = 'sw-storefront-resolution';
    }
}

namespace {
    use Hollywool\Perf\Storefront\Subscriber\DiscontinuedProductGoneSubscriber;
    use Doctrine\DBAL\Connection;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\Response;
    use Shopware\Core\PlatformRequest;
    use Shopware\Storefront\Framework\Routing\RequestTransformer;

    const HW_RETIRED_ID = 'aa0b1c2d3e4f5061728394a5b6c7d8e9';
    const HW_ACTIVE_ID = 'bb0b1c2d3e4f5061728394a5b6c7d8ea';
    const HW_LANG_EN = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
    const HW_LANG_DE = '019d8c8dfbfe7122bd5ce54cb7a3dd99';
    const HW_SALES_CHANNEL = '019d8c8dfbfe7122bd5ce54cb7a3dd58';

    // Deterministic double: language list, then indexed seo lookup (multi-row
    // fixtures support real ORDER BY evaluation), then the product active row.
    $GLOBALS['hw_seo_sqls'] = [];
    $GLOBALS['hw_seo_rows'] = null;
    $GLOBALS['hw_product_active'] = [HW_RETIRED_ID => 0, HW_ACTIVE_ID => 1];
    $GLOBALS['hw_fake_fetch_first_column'] = static function (string $sql, array $params = []): array {
        if (str_contains($sql, 'FROM language')) {
            return [HW_LANG_EN, HW_LANG_DE];
        }

        return [];
    };
    $GLOBALS['hw_fake_fetch_one'] = static function (string $sql, array $params = []) {
        if (str_contains($sql, 'FROM seo_url')) {
            $GLOBALS['hw_seo_sqls'][] = [$sql, $params];
            if ($GLOBALS['hw_seo_rows'] !== null) {
                $rows = array_values(array_filter(
                    $GLOBALS['hw_seo_rows'],
                    static fn (array $r): bool => $r['path'] === ($params['path'] ?? null)
                        && $r['route'] === ($params['route'] ?? null)
                        && ($r['sales_channel_id'] === null || $r['sales_channel_id'] === ($params['salesChannelId'] ?? null))
                ));
                if ($rows === []) {
                    return null;
                }
                if (str_contains($sql, 'ORDER BY') && str_contains($sql, 'p.active = 1')) {
                    usort($rows, static function (array $a, array $b) use ($params): int {
                        $aActive = ($GLOBALS['hw_product_active'][$a['foreign_key']] ?? null) === 1 ? 0 : 1;
                        $bActive = ($GLOBALS['hw_product_active'][$b['foreign_key']] ?? null) === 1 ? 0 : 1;
                        $cmp = $aActive <=> $bActive;
                        if ($cmp !== 0) {
                            return $cmp;
                        }
                        $cmp = $a['is_deleted'] <=> $b['is_deleted'];
                        if ($cmp !== 0) {
                            return $cmp;
                        }
                        $aSc = $a['sales_channel_id'] === ($params['salesChannelId'] ?? null) ? 0 : 1;
                        $bSc = $b['sales_channel_id'] === ($params['salesChannelId'] ?? null) ? 0 : 1;
                        $cmp = $aSc <=> $bSc;
                        if ($cmp !== 0) {
                            return $cmp;
                        }
                        if (isset($params['currentLanguageId'])) {
                            $aLang = $a['language_id'] === $params['currentLanguageId'] ? 0 : 1;
                            $bLang = $b['language_id'] === $params['currentLanguageId'] ? 0 : 1;
                            $cmp = $aLang <=> $bLang;
                            if ($cmp !== 0) {
                                return $cmp;
                            }
                        }
                        return strcmp($a['id'], $b['id']);
                    });
                }
                return $rows[0]['foreign_key'];
            }
            return $GLOBALS['hw_probe_product_id'];
        }
        if (str_contains($sql, 'FROM product')) {
            $GLOBALS['hw_product_probes'][] = $params['id'] ?? '';
            return $GLOBALS['hw_product_active'][$params['id'] ?? ''] ?? 0;
        }

        return null;
    };

    require_once __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/DiscontinuedProductGoneSubscriber.php';

    final class NullLogger implements \Psr\Log\LoggerInterface
    {
        public function emergency($m, array $c = []): void {}
        public function alert($m, array $c = []): void {}
        public function critical($m, array $c = []): void {}
        public function error($m, array $c = []): void {}
        public function warning($m, array $c = []): void {}
        public function notice($m, array $c = []): void {}
        public function info($m, array $c = []): void {}
        public function debug($m, array $c = []): void {}
        public function log($level, $m, array $c = []): void {}
    }

    $connection = (new \ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
    $subscriber = new DiscontinuedProductGoneSubscriber($connection, new NullLogger());

    $GLOBALS['hw_probe_product_id'] = HW_RETIRED_ID;
    $retired = [
        RequestTransformer::SALES_CHANNEL_RESOLVED_URI => '/HW-RETIRED-product-url',
        PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID => '019d8c8dfbfe7122bd5ce54cb7a3dd58',
    ];

    // Case A: error-render duplicate — must stay 404 (the bucket holds 404).
    $requestA = new Request($retired + ['exception' => new \RuntimeException('original 404')]);
    $responseA = new Response(Response::HTTP_NOT_FOUND);
    $subscriber->markRetiredProductUrlsAsGone(new \Symfony\Component\HttpKernel\Event\ResponseEvent($requestA, $responseA, true));
    if ($responseA->getStatusCode() !== 404) {
        fwrite(STDERR, sprintf("case A: error-render duplicate must stay 404, got %d\n", $responseA->getStatusCode()));
        exit(1);
    }

    // Case B (negative control): the real main request still converts to 410.
    $requestB = new Request($retired);
    $responseB = new Response(Response::HTTP_NOT_FOUND);
    $subscriber->markRetiredProductUrlsAsGone(new \Symfony\Component\HttpKernel\Event\ResponseEvent($requestB, $responseB, true));
    if ($responseB->getStatusCode() !== 410) {
        fwrite(STDERR, sprintf("case B: real main request must convert to 410, got %d\n", $responseB->getStatusCode()));
        exit(1);
    }

    // Case C: unknown non-product path on the main request stays 404.
    $GLOBALS['hw_probe_product_id'] = null;
    $requestC = new Request([
        RequestTransformer::SALES_CHANNEL_RESOLVED_URI => '/Impressum',
        PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID => '019d8c8dfbfe7122bd5ce54cb7a3dd58',
    ]);
    $responseC = new Response(Response::HTTP_NOT_FOUND);
    $subscriber->markRetiredProductUrlsAsGone(new \Symfony\Component\HttpKernel\Event\ResponseEvent($requestC, $responseC, true));
    if ($responseC->getStatusCode() !== 404) {
        fwrite(STDERR, sprintf("case C: non-product path must stay 404, got %d\n", $responseC->getStatusCode()));
        exit(1);
    }

    // Index contract: every seo_url lookup must bind language_id explicitly so
    // MariaDB seeks uniq.seo_url.seo_path_info instead of scanning 538k rows,
    // and must specify an explicit ORDER BY before LIMIT 1.
    if ($GLOBALS['hw_seo_sqls'] === []) {
        fwrite(STDERR, "expected at least one seo_url query\n");
        exit(1);
    }
    foreach ($GLOBALS['hw_seo_sqls'] as [$sql, $params]) {
        if (!str_contains($sql, 'language_id = UNHEX(:lang0)') || !isset($params['lang0'])) {
            fwrite(STDERR, "seo_url lookup missing leading language_id index predicate: {$sql}\n");
            exit(1);
        }
        if (!str_contains($sql, 'ORDER BY') || !str_contains($sql, 'LIMIT 1')) {
            fwrite(STDERR, "seo_url lookup missing deterministic ORDER BY ... LIMIT 1: {$sql}\n");
            exit(1);
        }
    }

    // Case D: shared path with BOTH a discontinued product (matching sales-channel,
    // lower id, is_deleted=0) and an active product (global scope, other language,
    // higher id). Active product MUST win regardless of insertion order -> stays 404.
    $discontinuedRow = [
        'id' => '00000000000000000000000000000001',
        'path' => 'shared-yarn-url',
        'route' => 'frontend.detail.page',
        'sales_channel_id' => HW_SALES_CHANNEL,
        'language_id' => HW_LANG_DE,
        'is_deleted' => 0,
        'foreign_key' => HW_RETIRED_ID,
    ];
    $activeGlobalRow = [
        'id' => '00000000000000000000000000000002',
        'path' => 'shared-yarn-url',
        'route' => 'frontend.detail.page',
        'sales_channel_id' => null,
        'language_id' => HW_LANG_EN,
        'is_deleted' => 0,
        'foreign_key' => HW_ACTIVE_ID,
    ];
    foreach ([[$discontinuedRow, $activeGlobalRow], [$activeGlobalRow, $discontinuedRow]] as $orderIdx => $fixture) {
        $GLOBALS['hw_seo_rows'] = $fixture;
        $requestD = new Request([
            RequestTransformer::SALES_CHANNEL_RESOLVED_URI => '/shared-yarn-url',
            PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT => new \Shopware\Core\System\SalesChannel\SalesChannelContext(HW_SALES_CHANNEL, HW_LANG_DE),
        ]);
        $responseD = new Response(Response::HTTP_NOT_FOUND);
        $subscriber->markRetiredProductUrlsAsGone(new \Symfony\Component\HttpKernel\Event\ResponseEvent($requestD, $responseD, true));
        if ($responseD->getStatusCode() !== 404) {
            fwrite(STDERR, sprintf("case D (order %d): active product must win over discontinued and keep 404, got %d\n", $orderIdx, $responseD->getStatusCode()));
            exit(1);
        }
    }

    // The SQL of the last case-D lookup (shared path, DE context) feeds the SQL engine tests.
    if (($argv[1] ?? '') === '--dump-last-sql') {
        $last = end($GLOBALS['hw_seo_sqls']);
        echo json_encode(['sql' => $last[0], 'params' => $last[1]], JSON_THROW_ON_ERROR);
        exit(0);
    }

    // Case E: Shopware 6.7 RequestTransformer sets sw-language-id in the request HEADERS
    // (no SalesChannelContext object). Two rows of retired products differ only by language;
    // the lower id belongs to the NON-current language, so only a header-aware lookup picks
    // the current-language row (observed as the product id probed), in both insertion orders
    // and both directions.
    $GLOBALS['hw_product_active'][HW_ACTIVE_ID] = 0;
    $languageRow = static fn (string $id, string $lang, string $fk): array => [
        'id' => $id,
        'path' => 'lang-yarn-url',
        'route' => 'frontend.detail.page',
        'sales_channel_id' => HW_SALES_CHANNEL,
        'language_id' => $lang,
        'is_deleted' => 0,
        'foreign_key' => $fk,
    ];
    $headerCases = [
        // [current-language header, product that must win]: the DE row -> HW_RETIRED_ID, the EN row -> HW_ACTIVE_ID
        [strtoupper(HW_LANG_DE), HW_RETIRED_ID],
        [HW_LANG_EN, HW_ACTIVE_ID],
    ];
    foreach ($headerCases as [$headerLanguage, $expectedProduct]) {
        $lowerIdIsOtherLanguage = strtolower($headerLanguage) === HW_LANG_DE
            ? [$languageRow('00000000000000000000000000000001', HW_LANG_EN, HW_ACTIVE_ID), $languageRow('00000000000000000000000000000002', HW_LANG_DE, HW_RETIRED_ID)]
            : [$languageRow('00000000000000000000000000000001', HW_LANG_DE, HW_RETIRED_ID), $languageRow('00000000000000000000000000000002', HW_LANG_EN, HW_ACTIVE_ID)];
        foreach ([$lowerIdIsOtherLanguage, array_reverse($lowerIdIsOtherLanguage)] as $orderIdx => $fixture) {
            $GLOBALS['hw_seo_rows'] = $fixture;
            $GLOBALS['hw_seo_sqls'] = [];
            $GLOBALS['hw_product_probes'] = [];
            $requestE = new Request(
                [
                    RequestTransformer::SALES_CHANNEL_RESOLVED_URI => '/lang-yarn-url',
                    PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID => HW_SALES_CHANNEL,
                ],
                [PlatformRequest::HEADER_LANGUAGE_ID => $headerLanguage],
            );
            $responseE = new Response(Response::HTTP_NOT_FOUND);
            $subscriber->markRetiredProductUrlsAsGone(new \Symfony\Component\HttpKernel\Event\ResponseEvent($requestE, $responseE, true));
            [, $boundParams] = end($GLOBALS['hw_seo_sqls']) ?: [null, []];
            if (($boundParams['currentLanguageId'] ?? null) !== strtolower($headerLanguage)) {
                fwrite(STDERR, sprintf("case E (%s, order %d): header language not bound, params=%s\n", $headerLanguage, $orderIdx, json_encode($boundParams)));
                exit(1);
            }
            if (($GLOBALS['hw_product_probes'][0] ?? null) !== $expectedProduct) {
                fwrite(STDERR, sprintf("case E (%s, order %d): expected product %s, probed %s\n", $headerLanguage, $orderIdx, $expectedProduct, json_encode($GLOBALS['hw_product_probes'])));
                exit(1);
            }
            if ($responseE->getStatusCode() !== 410) {
                fwrite(STDERR, sprintf("case E (%s, order %d): retired product must answer 410, got %d\n", $headerLanguage, $orderIdx, $responseE->getStatusCode()));
                exit(1);
            }
        }
    }
    $GLOBALS['hw_seo_rows'] = null;
    $GLOBALS['hw_product_active'][HW_ACTIVE_ID] = 1;

    // Case D2 (attributes fallback): still honoured when the header is absent.
    $GLOBALS['hw_seo_sqls'] = [];
    $GLOBALS['hw_probe_product_id'] = HW_RETIRED_ID;
    $requestF = new Request([
        RequestTransformer::SALES_CHANNEL_RESOLVED_URI => '/HW-RETIRED-product-url',
        PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID => HW_SALES_CHANNEL,
        PlatformRequest::HEADER_LANGUAGE_ID => HW_LANG_DE,
    ]);
    $subscriber->markRetiredProductUrlsAsGone(new \Symfony\Component\HttpKernel\Event\ResponseEvent($requestF, new Response(Response::HTTP_NOT_FOUND), true));
    if ((end($GLOBALS['hw_seo_sqls'])[1]['currentLanguageId'] ?? null) !== HW_LANG_DE) {
        fwrite(STDERR, "case F: attribute fallback not honoured\n");
        exit(1);
    }

    echo "ok";
}
