"""Delivery country from the visitor's connection (owner decision 07.12, V109-PLAN.md).

The owner decided that the delivery country is detected automatically (it decides the shipping
cost) and that the buyer changes it in the cart and at checkout. Shopware 6.7 has no native
GeoIP (knowledge notebook and Shopware Copilot, 07.12); the native part is the context switch
route, which is what the cart's country form posts to. VisitorShippingCountrySubscriber sets the
context country through that route, once per guest session.

The subscriber runs here against stubbed Shopware/Symfony types with a fixed country source,
so every branch is exercised without a kernel and without a GeoIP database.
"""

from __future__ import annotations

import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PERF = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
SUBSCRIBER = PERF / "Storefront/Subscriber/VisitorShippingCountrySubscriber.php"
LOOKUP = PERF / "Storefront/GeoIp/SalesCountryLookup.php"
SOURCE = PERF / "Storefront/GeoIp/VisitorCountrySource.php"
WIRING = PERF / "Resources/config/locale_suggestion.xml"
CONFIG = PERF / "Resources/config/config.xml"
CACHE_SUBSCRIBER = PERF / "Storefront/Subscriber/ShippingCountryCacheSubscriber.php"

DE = "de000000000000000000000000000000"
FR = "fr000000000000000000000000000000"

_HARNESS = r'''
namespace Symfony\Component\EventDispatcher { interface EventSubscriberInterface { public static function getSubscribedEvents(): array; } }
namespace Symfony\Component\HttpKernel { final class KernelEvents { public const CONTROLLER = 'kernel.controller'; } }
namespace Symfony\Component\HttpFoundation {
    class ParameterBag { public function __construct(public array $p = []) {} public function get(string $k, mixed $d = null): mixed { return $this->p[$k] ?? $d; } public function set(string $k, mixed $v): void { $this->p[$k] = $v; } }
    class Session { public array $data = []; public function get(string $k, mixed $d = null): mixed { return $this->data[$k] ?? $d; } public function set(string $k, mixed $v): void { $this->data[$k] = $v; } public function remove(string $k): mixed { $v = $this->data[$k] ?? null; unset($this->data[$k]); return $v; } }
    class Request {
        public ParameterBag $attributes;
        public function __construct(array $attributes = [], public ?Session $session = null, public bool $previous = false) { $this->attributes = new ParameterBag($attributes); }
        public function hasSession(): bool { return $this->session !== null; }
        public function getSession(): Session { return $this->session; }
        public function hasPreviousSession(): bool { return $this->previous; }
        public function getClientIp(): ?string { return '203.0.113.7'; }
    }
    class RequestStack { public function __construct(public ?Request $main = null) {} public function getMainRequest(): ?Request { return $this->main; } }
}
namespace Symfony\Component\HttpKernel\Event {
    class ControllerEvent { public function __construct(private \Symfony\Component\HttpFoundation\Request $r, private bool $main = true) {} public function getRequest(): \Symfony\Component\HttpFoundation\Request { return $this->r; } public function isMainRequest(): bool { return $this->main; } }
}
namespace Psr\Log { interface LoggerInterface { public function error(string|\Stringable $message, array $context = []): void; public function warning(string|\Stringable $message, array $context = []): void; } }
namespace Shopware\Core\Framework\Routing { final class KernelListenerPriorities { public const KERNEL_CONTROLLER_EVENT_CONTEXT_RESOLVE = -10; } }
namespace Shopware\Core\Framework\Validation\DataBag { class RequestDataBag { public function __construct(public array $all = []) {} public function get(string $k, mixed $d = null): mixed { return $this->all[$k] ?? $d; } } }
namespace Shopware\Core\System\SalesChannel\Event {
    class SalesChannelContextSwitchEvent { public function __construct(private $context, private $data) {} public function getSalesChannelContext() { return $this->context; } public function getRequestDataBag() { return $this->data; } }
}
namespace Shopware\Core { final class PlatformRequest { public const ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT = 'sw-sales-channel-context'; public const ATTRIBUTE_ROUTE_SCOPE = '_routeScope'; } }
namespace Shopware\Storefront\Framework\Routing { final class StorefrontRouteScope { public const ID = 'storefront'; } }
namespace Shopware\Core\Framework\DataAbstractionLayer\Search { class Criteria {} }
namespace Shopware\Core\System\Country {
    class CountryEntity { public function __construct(private string $id, private string $iso, private bool $ship = true) {} public function getShippingAvailable(): bool { return $this->ship; } public function getId(): string { return $this->id; } public function getIso(): string { return $this->iso; } }
}
namespace Shopware\Core\System\Country\SalesChannel {
    abstract class AbstractCountryRoute { abstract public function load(\Symfony\Component\HttpFoundation\Request $r, \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $c, $ctx): object; }
}
namespace Shopware\Core\System\SalesChannel\SalesChannel {
    abstract class AbstractContextSwitchRoute { abstract public function switchContext(\Shopware\Core\Framework\Validation\DataBag\RequestDataBag $data, \Shopware\Core\System\SalesChannel\SalesChannelContext $context): mixed; }
}
namespace Shopware\Core\System\SalesChannel\Context {
    class SalesChannelContextServiceParameters {
        public function __construct(public string $salesChannelId, public string $token, public ?string $languageId = null, public ?string $currencyId = null, public ?string $domainId = null, public mixed $originalContext = null, public ?string $customerId = null, public ?string $imitatingUserId = null, public ?string $overwriteCurrencyId = null) {}
    }
    interface SalesChannelContextServiceInterface { public function get(SalesChannelContextServiceParameters $parameters): \Shopware\Core\System\SalesChannel\SalesChannelContext; }
}
namespace Shopware\Core\System\SystemConfig { class SystemConfigService { public function __construct(public mixed $on) {} public function get(string $k, ?string $sc = null): mixed { return $this->on; } public function getBool(string $k, ?string $sc = null): bool { return (bool) $this->on; } } }
namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext {
        public function __construct(private string $country, private string $default, private ?object $customer) {}
        public function getShippingLocation(): object { $c = $this->country; return new class($c) { public function __construct(private string $c) {} public function getCountry(): object { $c = $this->c; return new class($c) { public function __construct(private string $c) {} public function getId(): string { return $this->c; } }; } }; }
        public function getSalesChannel(): object { $d = $this->default; return new class($d) { public function __construct(private string $d) {} public function getCountryId(): string { return $this->d; } }; }
        public function getCustomer(): ?object { return $this->customer; }
        public function getSalesChannelId(): string { return 'sc'; } public function getToken(): string { return 'tok'; } public function getLanguageId(): string { return 'lang-ru'; } public function getCurrencyId(): string { return 'cur-eur'; } public function getDomainId(): ?string { return 'dom-ru'; }
    }
}
namespace {
    $dir = $argv[1];
    require $dir . '/Storefront/EmergencySwitch.php';
    require $dir . '/Storefront/GeoIp/VisitorCountrySource.php';
    require $dir . '/Storefront/GeoIp/GeoIpCountryReader.php';
    require $dir . '/Storefront/GeoIp/SalesCountryLookup.php';
    require $dir . '/Storefront/GeoIp/ShippingCountryChoice.php';
    require $dir . '/Storefront/Subscriber/VisitorShippingCountrySubscriber.php';

    final class FixedSource implements \Hollywool\Perf\Storefront\GeoIp\VisitorCountrySource {
        public int $asked = 0;
        public function __construct(private ?string $iso) {}
        public bool $throws = false;
        public function countryIso(\Symfony\Component\HttpFoundation\Request $request): ?string { $this->asked++; if ($this->throws) { throw new \RuntimeException('lookup failed for 203.0.113.7'); } return $this->iso; }
    }
    final class Countries extends \Shopware\Core\System\Country\SalesChannel\AbstractCountryRoute {
        public function load(\Symfony\Component\HttpFoundation\Request $r, \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $c, $ctx): object {
            return new class { public function getCountries(): array { return [
                new \Shopware\Core\System\Country\CountryEntity('%DE%', 'DE'),
                new \Shopware\Core\System\Country\CountryEntity('%FR%', 'FR'),
                new \Shopware\Core\System\Country\CountryEntity('ca-pdf-only', 'CA', false),
            ]; } };
        }
    }
    // Like the native service: builds the context and puts it on the current request.
    final class ContextService implements \Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface {
        public array $calls = [];
        public ?\Symfony\Component\HttpFoundation\Request $request = null;
        public function get(\Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters $parameters): \Shopware\Core\System\SalesChannel\SalesChannelContext {
            $this->calls[] = [$parameters->salesChannelId, $parameters->token, $parameters->languageId, $parameters->currencyId, $parameters->domainId];
            $rebuilt = new \Shopware\Core\System\SalesChannel\SalesChannelContext('rebuilt', '%DE%', null);
            $this->request?->attributes->set('sw-sales-channel-context', $rebuilt);
            return $rebuilt;
        }
    }
    final class SwitchRoute extends \Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute {
        public array $calls = [];
        public bool $throws = false;
        public ?\Closure $dispatch = null;
        // Like the native route: saves, then dispatches SalesChannelContextSwitchEvent.
        public function switchContext(\Shopware\Core\Framework\Validation\DataBag\RequestDataBag $data, \Shopware\Core\System\SalesChannel\SalesChannelContext $context): mixed { if ($this->throws) { throw new \RuntimeException('switch failed for 203.0.113.7'); } $this->calls[] = $data->all; if ($this->dispatch) { ($this->dispatch)(new \Shopware\Core\System\SalesChannel\Event\SalesChannelContextSwitchEvent($context, $data)); } return null; }
    }

    final class RecordingLogger implements \Psr\Log\LoggerInterface {
        public array $lines = [];
        public function error(string|\Stringable $message, array $context = []): void { $this->lines[] = ['error', (string) $message, $context]; }
        public function warning(string|\Stringable $message, array $context = []): void { $this->lines[] = ['warning', (string) $message, $context]; }
    }

    $s = json_decode($argv[2], true);
    $logger = new RecordingLogger();
    $source = ($s['geoipDir'] ?? null) !== null
        ? new \Hollywool\Perf\Storefront\GeoIp\GeoIpCountryReader($logger, $s['geoipDir'])
        : new FixedSource($s['geo']);
    $route = new SwitchRoute();
    $route->throws = ($s['throw'] ?? null) === 'switch';
    if ($source instanceof FixedSource) { $source->throws = ($s['throw'] ?? null) === 'source'; }
    $session = $s['session'] ? new \Symfony\Component\HttpFoundation\Session() : null;
    if ($session && $s['decided']) { $session->set(\Hollywool\Perf\Storefront\Subscriber\VisitorShippingCountrySubscriber::SESSION_KEY, true); }
    if ($session && ($s['failures'] ?? 0) > 0) { $session->set(\Hollywool\Perf\Storefront\Subscriber\VisitorShippingCountrySubscriber::FAILURES_KEY, $s['failures']); }
    $ctx = new \Shopware\Core\System\SalesChannel\SalesChannelContext($s['country'], '%DE%', $s['customer'] ? new \stdClass() : null);
    $request = new \Symfony\Component\HttpFoundation\Request(
        ['sw-sales-channel-context' => $ctx, '_routeScope' => [$s['scope']]], $session, $s['previous'],
    );
    $contextService = new ContextService();
    $contextService->request = $request;
    $sub = new \Hollywool\Perf\Storefront\Subscriber\VisitorShippingCountrySubscriber(
        $source, new \Hollywool\Perf\Storefront\GeoIp\SalesCountryLookup(new Countries()), $route,
        new \Shopware\Core\System\SystemConfig\SystemConfigService($s['enabled']),
        $logger,
        new \Symfony\Component\HttpFoundation\RequestStack($request),
        $contextService,
    );
    $route->dispatch = static function ($event) use ($sub): void { $sub->onContextSwitched($event); };
    $thrown = null;
    try {
        $sub->onController(new \Symfony\Component\HttpKernel\Event\ControllerEvent($request, $s['main']));
    } catch (\Throwable $e) {
        $thrown = $e->getMessage();
    }
    if (($s['buyerPicks'] ?? null) !== null) {
        // The cart country form posts to the native configure route, which switches and dispatches.
        $buyerCtx = new \Shopware\Core\System\SalesChannel\SalesChannelContext($s['buyerPicks'], '%DE%', $s['customer'] ? new \stdClass() : null);
        $sub->onContextSwitched(new \Shopware\Core\System\SalesChannel\Event\SalesChannelContextSwitchEvent($buyerCtx, new \Shopware\Core\Framework\Validation\DataBag\RequestDataBag(['countryId' => $s['buyerPicks']])));
    }
    echo json_encode([
        'switched' => $route->calls,
        'decided' => $session ? (bool) $session->get(\Hollywool\Perf\Storefront\Subscriber\VisitorShippingCountrySubscriber::SESSION_KEY, false) : null,
        'asked' => $source instanceof FixedSource ? $source->asked : null,
        'logged' => $logger->lines,
        'thrown' => $thrown,
        'rebuilt' => $contextService->calls,
        'requestContext' => $request->attributes->get('sw-sales-channel-context')->getShippingLocation()->getCountry()->getId(),
        'chosen' => $session ? $session->get('hollywool.shipping_country_chosen') : null,
        'failures' => $session ? $session->get(\Hollywool\Perf\Storefront\Subscriber\VisitorShippingCountrySubscriber::FAILURES_KEY) : null,
    ]);
}
'''


def _run(**overrides: object) -> dict:
    import json

    if shutil.which("php") is None:
        pytest.fail("PHP is required (php missing is a FAIL, not a skip)")
    scenario = {
        "geo": "FR", "enabled": True, "session": True, "previous": True, "decided": False,
        "customer": False, "country": DE, "scope": "storefront", "main": True,
    }
    scenario.update(overrides)
    harness = _HARNESS.replace("%DE%", DE).replace("%FR%", FR)
    result = subprocess.run(
        ["php", "-r", harness, str(PERF), json.dumps(scenario)],
        capture_output=True, text=True, timeout=60, check=False,
    )
    assert result.returncode == 0, result.stdout + result.stderr
    return json.loads(result.stdout)


def test_a_new_guest_from_a_sales_country_gets_it_through_the_native_switch_route() -> None:
    out = _run()
    assert out["switched"] == [{"countryId": FR}]
    assert out["decided"] is True


def test_the_decision_is_kept_so_a_buyer_who_picks_the_default_country_keeps_it() -> None:
    # Session already decided (the buyer went back to Germany in the cart): no second switch.
    out = _run(decided=True)
    assert out == {"switched": [], "decided": True, "asked": 0, "logged": [], "thrown": None, "failures": None,
                   "chosen": None, "rebuilt": [], "requestContext": DE}


@pytest.mark.parametrize("geo", [None, "US", "CA", "DE"], ids=["unknown", "not-a-sales-country", "pdf-only-country", "default-country"])
def test_unknown_foreign_or_default_origin_changes_nothing_but_is_decided_once(geo: str | None) -> None:
    out = _run(geo=geo)
    assert out["switched"] == []
    assert out["decided"] is True
    assert out["asked"] == 1


@pytest.mark.parametrize(
    "overrides",
    [
        {"previous": False},  # first request, no session cookie (crawlers never get a context row)
        {"session": False},
        {"customer": True},  # a customer's delivery country follows their address
        {"country": FR},  # a country already chosen (cart form or checkout)
        {"scope": "store-api"},
        {"main": False},
        {"enabled": False},  # emergency switch
        {"enabled": "false"},  # emergency switch set from the command line
    ],
    ids=["no-session-cookie", "no-session", "customer", "chosen-country", "store-api", "sub-request", "flag-off",
         "flag-off-string"],
)
def test_nothing_is_asked_or_switched_outside_a_new_guest_storefront_session(overrides: dict) -> None:
    out = _run(**overrides)
    assert out["switched"] == []
    assert out["asked"] == 0
    if overrides.get("session") is not False and "enabled" not in overrides:
        assert out["decided"] is False


def test_the_country_comes_only_from_the_source_never_from_client_input() -> None:
    source = SUBSCRIBER.read_text(encoding="utf-8")
    # "logger" used to be banned here as a proxy for "nothing about the visitor is logged"; the
    # subscriber now logs a failed switch (review round 3, finding 3), and what it logs is checked
    # by behaviour in test_a_failing_lookup_or_switch_never_breaks_the_request.
    for forbidden in ("query->", "headers->", "cookies->", "request->get(", "getClientIp"):
        assert forbidden not in source, forbidden
    # The address country is not touched: only the context's delivery country (L366).
    assert "countryId" in source and "billingAddress" not in source and "shippingAddress" not in source


def test_wiring_flag_and_cache_key() -> None:
    wiring = WIRING.read_text(encoding="utf-8")
    assert re.search(
        r'<service id="Hollywool\\Perf\\Storefront\\GeoIp\\VisitorCountrySource"\s+'
        r'alias="Hollywool\\Perf\\Storefront\\GeoIp\\GeoIpCountryReader"', wiring
    )
    block = re.search(
        r'<service id="Hollywool\\Perf\\Storefront\\Subscriber\\VisitorShippingCountrySubscriber">.*?</service>',
        wiring, flags=re.S,
    )
    assert block
    assert 'id="Shopware\\Core\\System\\SalesChannel\\SalesChannel\\ContextSwitchRoute"' in block.group(0)
    assert '<tag name="kernel.event_subscriber" />' in block.group(0)
    config = CONFIG.read_text(encoding="utf-8")
    assert "<name>visitorShippingCountryEnabled</name>" in config
    # A switched country must reach the native page-cache key, or one visitor's page would be
    # served to another country's visitors.
    cache = CACHE_SUBSCRIBER.read_text(encoding="utf-8")
    assert "shipping-country-id" in cache and "getCountry()->getId() !== $context->getSalesChannel()->getCountryId()" in cache


def test_a_flag_never_stored_is_on() -> None:
    """Owner 06.12/07.12: V109 functions ship on; the flag is only an emergency switch. Files
    deployed without a plugin update leave the key unstored (null): that must read as on."""
    out = _run(enabled=None)
    assert out["switched"] == [{"countryId": FR}]


def test_config_ships_every_v109_function_on() -> None:
    from xml.etree import ElementTree

    tree = ElementTree.parse(CONFIG)
    for name in ("visitorShippingCountryEnabled", "cartShippingScaleEnabled", "cartCrossSellEnabled",
                 "checkoutRegisterMethodsEnabled", "catalogListingToolsEnabled"):
        assert tree.findtext(f".//input-field[name='{name}']/defaultValue") == "true", name


def test_without_a_geoip_database_nothing_happens_quietly(tmp_path: Path) -> None:
    """Default on (owner 07.12) must be safe where no GeoIP database was installed: the real
    reader finds no file, answers unknown, nothing is switched and nothing is logged."""
    assert not (tmp_path / "var/geoip/GeoLite2-Country.mmdb").exists()
    out = _run(geoipDir=str(tmp_path))
    assert out["switched"] == []
    assert out["logged"] == []
    assert out["decided"] is True


@pytest.mark.parametrize("where", ["source", "switch"])
def test_a_failing_lookup_or_switch_never_breaks_the_request(where: str) -> None:
    """Review round 3, finding 3: an exception in the lookup or the native switch is caught and
    logged, the request goes on, and the session is not marked decided, so the next request
    tries again. The log names the failure only: no address, no message (a GeoIP message can
    carry the address), no request."""
    out = _run(throw=where)
    assert out["thrown"] is None
    assert out["switched"] == []
    assert out["decided"] is False
    assert out["failures"] == 1
    assert len(out["logged"]) == 1
    level, message, context = out["logged"][0]
    assert level == "warning" and message == "hollywool.visitor_country.failed"
    flat = json.dumps(out["logged"])
    assert "203.0.113.7" not in flat and "failed for" not in flat
    assert set(context) == {"error", "attempt"}


def test_retries_are_bounded() -> None:
    out = _run(throw="switch", failures=2)
    assert out["thrown"] is None
    assert out["failures"] == 3
    assert out["decided"] is True, "after the last attempt the session stops asking"


def test_the_session_is_marked_only_after_the_switch_went_through() -> None:
    out = _run(failures=1)
    assert out["switched"] == [{"countryId": FR}]
    assert out["decided"] is True
    assert out["failures"] is None, "a success clears the failure count"


def test_the_automatic_switch_is_not_the_buyers_choice() -> None:
    out = _run()
    assert out["switched"] == [{"countryId": FR}]
    assert out["chosen"] is None


def test_a_country_the_buyer_submits_is_marked_chosen_even_the_default() -> None:
    """Review round 3, finding 1: a guest from France picks Germany in the cart. The context is the
    default again; the mark tells the card's quote that Germany was chosen, not left by default."""
    out = _run(buyerPicks=DE)
    assert out["chosen"] is True
    assert out["decided"] is True


def test_a_customer_switch_leaves_no_guest_mark() -> None:
    out = _run(customer=True, buyerPicks=DE)
    assert out["chosen"] is None


def test_the_switching_request_keeps_the_domain_language_currency_and_domain() -> None:
    """Stand run 07.12: the native switch route reloads the context with only the sales channel
    and the token, so the request that switched got the sales channel's DEFAULT language (en-GB on
    a ru-RU domain): its page rendered with lang="en-GB" and was cached under the new country's
    cache hash for every later visitor of that country. After the switch the context is built
    again with the request's own language, currency and domain, as the native resolver does."""
    out = _run()
    assert out["switched"] == [{"countryId": FR}]
    assert out["rebuilt"] == [["sc", "tok", "lang-ru", "cur-eur", "dom-ru"]]
    assert out["requestContext"] == "rebuilt", "the current request carries the rebuilt context"


def test_nothing_is_rebuilt_without_a_switch() -> None:
    out = _run(geo="US")
    assert out["switched"] == [] and out["rebuilt"] == []
