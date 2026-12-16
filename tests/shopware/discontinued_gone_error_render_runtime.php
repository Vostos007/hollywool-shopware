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

        public function __construct(array $attributes = [])
        {
            $this->attributes = new ParameterBag($attributes);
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

    // Deterministic double: first the seo lookup (product id), then the
    // product row (active = 0 → retired). Any other query → null.
    $GLOBALS['hw_fake_fetch_one'] = static function (string $sql, array $params = []) {
        if (str_contains($sql, 'FROM seo_url')) {
            return $GLOBALS['hw_probe_product_id'];
        }
        if (str_contains($sql, 'FROM product')) {
            return 0;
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

    echo "ok";
}
