<?php declare(strict_types=1);

/**
 * Рантайм ConfigureRedirectTargetSubscriber — без Shopware и Symfony.
 *
 * Классы ядра и Symfony объявлены заглушками ДО require_once подписчика:
 * исполняется настоящий код HollywoolPerf, заглушки повторяют только
 * то поведение, на которое он опирается (порядок attributes → query → request
 * у RequestParamHelper::get, как у Request::get Symfony).
 */

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface
    {
        public static function getSubscribedEvents();
    }
}

namespace Symfony\Component\HttpFoundation {
    final class ParameterBag
    {
        public function __construct(private array $p = [])
        {
        }

        public function has(string $k): bool
        {
            return \array_key_exists($k, $this->p);
        }

        public function get(string $k, mixed $d = null): mixed
        {
            return $this->p[$k] ?? $d;
        }
    }

    final class Request
    {
        public ParameterBag $attributes;
        public ParameterBag $query;
        public ParameterBag $request;

        public function __construct(private string $method, array $attributes, array $query = [], array $body = [])
        {
            $this->attributes = new ParameterBag($attributes);
            $this->query = new ParameterBag($query);
            $this->request = new ParameterBag($body);
        }

        public function isMethod(string $m): bool
        {
            return strtoupper($m) === $this->method;
        }
    }

    class Response
    {
        public const HTTP_BAD_REQUEST = 400;

        public function __construct(public string $content = '', public int $status = 200, public array $headers = [])
        {
        }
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
    use Symfony\Component\HttpFoundation\Response;

    final class RequestEvent
    {
        private ?Response $response = null;

        public function __construct(private Request $request, private bool $main = true, ?Response $preset = null)
        {
            $this->response = $preset;
        }

        public function isMainRequest(): bool
        {
            return $this->main;
        }

        public function hasResponse(): bool
        {
            return $this->response !== null;
        }

        public function getRequest(): Request
        {
            return $this->request;
        }

        public function setResponse(Response $r): void
        {
            $this->response = $r;
        }

        public function getResponse(): ?Response
        {
            return $this->response;
        }
    }
}

namespace Symfony\Component\Routing {
    final class RouteCollection
    {
        public function __construct(private array $names)
        {
        }

        public function get(string $name): ?object
        {
            return \in_array($name, $this->names, true) ? new \stdClass() : null;
        }
    }

    interface RouterInterface
    {
        public function getRouteCollection(): RouteCollection;
    }
}

namespace Shopware\Core\Framework\Adapter\Request {
    use Symfony\Component\HttpFoundation\Request;

    final class RequestParamHelper
    {
        public static function get(Request $request, string $key, mixed $default = null): mixed
        {
            foreach ([$request->attributes, $request->query, $request->request] as $bag) {
                if ($bag->has($key)) {
                    return $bag->get($key);
                }
            }

            return $default;
        }
    }
}

namespace {
    use Hollywool\Perf\Storefront\Subscriber\ConfigureRedirectTargetSubscriber;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\Response;
    use Symfony\Component\HttpKernel\Event\RequestEvent;
    use Symfony\Component\Routing\RouteCollection;
    use Symfony\Component\Routing\RouterInterface;

    require_once __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ConfigureRedirectTargetSubscriber.php';

    $router = new class implements RouterInterface {
        public function getRouteCollection(): RouteCollection
        {
            return new RouteCollection(['frontend.checkout.confirm.page', 'frontend.detail.page']);
        }
    };
    $subscriber = new ConfigureRedirectTargetSubscriber($router);

    $fail = 0;
    $check = static function (string $name, bool $ok) use (&$fail): void {
        echo ($ok ? 'ok   ' : 'FAIL ') . $name . PHP_EOL;
        if (!$ok) {
            $fail++;
        }
    };
    $run = static function (Request $req, bool $main = true, ?Response $preset = null) use ($subscriber): RequestEvent {
        $event = new RequestEvent($req, $main, $preset);
        $subscriber->onKernelRequest($event);

        return $event;
    };
    $configure = ['_route' => 'frontend.checkout.configure'];

    $events = ConfigureRedirectTargetSubscriber::getSubscribedEvents();
    $check('subscribes kernel.request at priority 16 (after router 32)', $events === ['kernel.request' => ['onKernelRequest', 16]]);

    $e = $run(new Request('POST', $configure, [], ['redirectTo' => 'https://evil.example/']));
    $r = $e->getResponse();
    $check('unknown target in body -> 400', $r !== null && $r->status === 400);
    $check('400 body does not reflect the target', $r !== null && $r->content === 'Invalid redirect target.' && !str_contains($r->content, 'evil'));
    $check('400 is not cached', $r !== null && ($r->headers['Cache-Control'] ?? '') === 'no-store');

    $e = $run(new Request('POST', $configure, ['redirectTo' => 'nope.route'], []));
    $check('unknown target in query -> 400', $e->getResponse()?->status === 400);

    $e = $run(new Request('POST', $configure, ['redirectTo' => 'frontend.checkout.confirm.page'], ['redirectTo' => 'evil']));
    $check('query wins over body like core (known -> pass)', !$e->hasResponse());

    $e = $run(new Request('POST', $configure, [], ['redirectTo' => 'frontend.detail.page']));
    $check('known (parameterized) route passes to core', !$e->hasResponse());

    foreach (['missing' => [], 'empty' => ['redirectTo' => ''], 'zero' => ['redirectTo' => '0'], 'array' => ['redirectTo' => ['x']]] as $label => $body) {
        $e = $run(new Request('POST', $configure, [], $body));
        $check("falsey/non-string target ($label) left to core", !$e->hasResponse());
    }

    $e = $run(new Request('GET', $configure, [], ['redirectTo' => 'evil']));
    $check('GET is not touched', !$e->hasResponse());

    $e = $run(new Request('POST', ['_route' => 'frontend.account.login'], [], ['redirectTo' => 'evil']));
    $check('other routes are not touched', !$e->hasResponse());

    $e = $run(new Request('POST', $configure, [], ['redirectTo' => 'evil']), false);
    $check('sub-request is not touched', !$e->hasResponse());

    $preset = new Response('earlier', 302);
    $e = $run(new Request('POST', $configure, [], ['redirectTo' => 'evil']), true, $preset);
    $check('existing response is kept', $e->getResponse() === $preset);

    exit($fail === 0 ? 0 : 1);
}
