<?php declare(strict_types=1);

/**
 * Pure runtime for the review language fuse (reviews-language-1003): runs the
 * REAL ReviewLanguageDefaultSubscriber against minimal Symfony request stubs,
 * the same pattern as delivery_response_chain_runtime.php. No Shopware kernel,
 * no database: only the decision the subscriber makes is proven here.
 *
 * Usage: php reviews_language_fuse_runtime.php  (exit 0 = all cases hold)
 */

namespace Symfony\Component\HttpFoundation {
    final class HwParameterBagFake
    {
        public function __construct(private array $data = []) {}

        public function get(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }

        public function has(string $key): bool
        {
            return \array_key_exists($key, $this->data);
        }

        public function set(string $key, mixed $value): void
        {
            $this->data[$key] = $value;
        }

        public function all(): array
        {
            return $this->data;
        }
    }

    final class Request
    {
        public HwParameterBagFake $query;
        public HwParameterBagFake $request;
        public HwParameterBagFake $attributes;

        public function __construct(array $query = [], array $post = [], array $attributes = [])
        {
            $this->query = new HwParameterBagFake($query);
            $this->request = new HwParameterBagFake($post);
            $this->attributes = new HwParameterBagFake($attributes);
        }
    }
}

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface
    {
        public static function getSubscribedEvents(): array;
    }
}

namespace Symfony\Component\HttpKernel {
    final class KernelEvents
    {
        public const REQUEST = 'kernel.request';
    }
}

namespace Symfony\Component\HttpKernel\Event {
    use Symfony\Component\HttpFoundation\Request;

    final class RequestEvent
    {
        public function __construct(private Request $request, private bool $main = true) {}

        public function isMainRequest(): bool
        {
            return $this->main;
        }

        public function getRequest(): Request
        {
            return $this->request;
        }
    }
}

namespace {
    use Hollywool\Perf\Storefront\Subscriber\ReviewLanguageDefaultSubscriber;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpKernel\Event\RequestEvent;

    require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ReviewLanguageDefaultSubscriber.php';

    $failures = [];
    $check = function (string $name, bool $holds) use (&$failures): void {
        if (!$holds) {
            $failures[] = $name;
            echo "FAIL {$name}\n";

            return;
        }
        echo "ok   {$name}\n";
    };

    $subscriber = new ReviewLanguageDefaultSubscriber();

    // The gate fixture state: a PDP GET without any choice arms the filter.
    $event = new RequestEvent(new Request(attributes: ['_route' => 'frontend.detail.page']));
    $subscriber->onKernelRequest($event);
    $check(
        'pdp get without choice defaults to filter-language',
        $event->getRequest()->query->get('language') === 'filter-language'
    );

    // AJAX pagination POST without a choice arms the filter the same way.
    $event = new RequestEvent(new Request(post: ['p' => '2'], attributes: ['_route' => 'frontend.product.reviews']));
    $subscriber->onKernelRequest($event);
    $check(
        'ajax post without choice defaults to filter-language',
        $event->getRequest()->query->get('language') === 'filter-language'
    );

    // Explicit buyer opt-out must survive: "all languages" stays untouched.
    $event = new RequestEvent(new Request(query: ['language' => 'all'], attributes: ['_route' => 'frontend.product.reviews']));
    $subscriber->onKernelRequest($event);
    $check(
        'explicit all-languages choice is not overridden',
        $event->getRequest()->query->get('language') === 'all'
        && $event->getRequest()->request->get('language') === null
    );

    // The core's own parameter passes through without a duplicate.
    $event = new RequestEvent(new Request(query: ['language' => 'filter-language'], attributes: ['_route' => 'frontend.detail.page']));
    $subscriber->onKernelRequest($event);
    $check(
        'explicit filter-language choice is not overridden',
        $event->getRequest()->query->get('language') === 'filter-language'
    );

    // An explicit POST choice wins over the fuse.
    $event = new RequestEvent(new Request(post: ['language' => 'all'], attributes: ['_route' => 'frontend.product.reviews']));
    $subscriber->onKernelRequest($event);
    $check(
        'explicit post choice is not overridden',
        $event->getRequest()->query->get('language') === null
        && $event->getRequest()->request->get('language') === 'all'
    );

    // Other storefront surfaces are not touched (listing, cms page, search).
    foreach (['frontend.cms.page', 'frontend.product.list', 'frontend.search'] as $route) {
        $event = new RequestEvent(new Request(attributes: ['_route' => $route]));
        $subscriber->onKernelRequest($event);
        $check(
            "route {$route} is left alone",
            $event->getRequest()->query->get('language') === null
        );
    }

    // Sub-requests DO carry the fuse on the review routes: the review-save
    // forward (frontend.product.reviews as a sub-request after a logged-in
    // shopper submits) must not fall back to all translations (returned PR
    // thread). Non-review routes stay untouched in both request types.
    $event = new RequestEvent(new Request(attributes: ['_route' => 'frontend.product.reviews']), main: false);
    $subscriber->onKernelRequest($event);
    $check(
        'review-save forward (sub-request) still gets the default',
        $event->getRequest()->query->get('language') === 'filter-language'
    );
    $event = new RequestEvent(new Request(attributes: ['_route' => 'frontend.cms.page']), main: false);
    $subscriber->onKernelRequest($event);
    $check(
        'sub-request of a non-review route is left alone',
        $event->getRequest()->query->get('language') === null
    );

    // The event subscription is wired at all.
    $check(
        'subscribes to kernel.request',
        ReviewLanguageDefaultSubscriber::getSubscribedEvents() === [
            \Symfony\Component\HttpKernel\KernelEvents::REQUEST => 'onKernelRequest',
        ]
    );

    if ($failures !== []) {
        fwrite(STDERR, 'reviews language fuse runtime FAILED: ' . implode('; ', $failures) . "\n");
        exit(1);
    }

    echo "reviews language fuse runtime: all cases hold\n";
}
