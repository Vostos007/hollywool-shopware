"""PDP shipping destination selector: native route and real Twig output."""

from __future__ import annotations

import re
import subprocess
from html.parser import HTMLParser
from pathlib import Path

from tests.shopware.pdp_v2_render import build_page_context, render_page_html

ROOT = Path(__file__).resolve().parents[2]
EXTENSION = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ShippingEstimateTwigExtension.php"
CACHE_SUBSCRIBER = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ShippingCountryCacheSubscriber.php"
SERVICES = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/services.xml"


class _FormParser(HTMLParser):
    def __init__(self) -> None:
        super().__init__()
        self.forms: list[dict[str, str]] = []
        self.depth = 0
        self.nested_form = False
        self.inputs: list[dict[str, str]] = []
        self.options: list[dict[str, str]] = []
        self.selects: list[dict[str, str]] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        values = {key: value or "" for key, value in attrs}
        if tag == "form":
            self.nested_form |= self.depth > 0
            self.depth += 1
            self.forms.append(values)
        elif tag == "input":
            self.inputs.append(values)
        elif tag == "option":
            self.options.append(values)
        elif tag == "select":
            self.selects.append(values)

    def handle_endtag(self, tag: str) -> None:
        if tag == "form" and self.depth:
            self.depth -= 1


def _render(*, customer: bool) -> str:
    context = build_page_context(locale="en", product_type="yarn")
    if customer:
        context["context"]["customer"] = {"email": "buyer@example.test"}
    output = ROOT / ".agent/artifacts/pdp-shipping-country-test"
    output.mkdir(parents=True, exist_ok=True)
    return render_page_html(context, output)


def test_guest_pdp_renders_native_country_form_and_preserves_detail_redirect() -> None:
    html = _render(customer=False)
    parser = _FormParser()
    parser.feed(html)

    country_forms = [form for form in parser.forms if form.get("action") == "#/frontend.checkout.configure"]
    assert len(country_forms) == 1
    assert country_forms[0].get("method") == "post"
    assert not parser.nested_form
    assert any(item.get("name") == "countryId" and "required" in item for item in parser.selects)
    assert any(item.get("name") == "redirectTo" and item.get("value") == "frontend.detail.page" for item in parser.inputs)
    redirect_parameters = next(item["value"] for item in parser.inputs if item.get("name") == "redirectParameters")
    assert re.search(r'"productId"', redirect_parameters)
    assert {option.get("value") for option in parser.options} >= {"country-de", "country-fr"}


def test_customer_pdp_does_not_render_country_selector() -> None:
    html = _render(customer=True)
    assert "frontend.checkout.configure" not in html
    assert 'name="countryId"' not in html


def test_shipping_countries_uses_native_route_once_for_guest_and_skips_customer() -> None:
    """Execute the Twig extension with small Shopware boundary stubs."""
    harness = r'''
namespace Twig\Extension { class AbstractExtension {} }
namespace Twig { class TwigFunction { public function __construct(...$args) {} } }
namespace Hollywool\Perf\Service { class ShippingEstimateService {} }
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria { public array $sortings = []; public function addSorting(...$sortings): void { $this->sortings = $sortings; } }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting {
    class FieldSorting { public function __construct(public string $field) {} }
}
namespace Shopware\Core\System\Country {
    class CountryCollection {}
}
namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext { public function __construct(private mixed $customer) {} public function getCustomer(): mixed { return $this->customer; } }
}
namespace Shopware\Core\System\Country\SalesChannel {
    class CountryRouteResult { public function __construct(private \Shopware\Core\System\Country\CountryCollection $countries) {} public function getCountries(): \Shopware\Core\System\Country\CountryCollection { return $this->countries; } }
    class AbstractCountryRoute {
        public int $calls = 0;
        public mixed $request = null; public mixed $criteria = null; public mixed $context = null;
        public function load(\Symfony\Component\HttpFoundation\Request $request, \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $criteria, \Shopware\Core\System\SalesChannel\SalesChannelContext $context): CountryRouteResult {
            ++$this->calls; $this->request = $request; $this->criteria = $criteria; $this->context = $context;
            return new CountryRouteResult(new \Shopware\Core\System\Country\CountryCollection());
        }
    }
}
namespace Symfony\Component\HttpFoundation { class Request {} }
namespace {
    require $argv[1];
    $route = new \Shopware\Core\System\Country\SalesChannel\AbstractCountryRoute();
    $extension = new \Hollywool\Perf\Storefront\Twig\ShippingEstimateTwigExtension(new \Hollywool\Perf\Service\ShippingEstimateService(), $route);
    $guest = new \Shopware\Core\System\SalesChannel\SalesChannelContext(null);
    $result = $extension->shippingCountries($guest);
    assert($result instanceof \Shopware\Core\System\Country\CountryCollection);
    assert($route->calls === 1);
    assert($route->context === $guest);
    assert(count($route->criteria->sortings) === 2);
    assert($route->criteria->sortings[0]->field === 'position');
    assert($route->criteria->sortings[1]->field === 'name');
    $customer = new \Shopware\Core\System\SalesChannel\SalesChannelContext((object) ['id' => 'customer']);
    $empty = $extension->shippingCountries($customer);
    assert($empty instanceof \Shopware\Core\System\Country\CountryCollection);
    assert($route->calls === 1);
}
'''
    result = subprocess.run(
        ["php", "-d", "zend.assertions=1", "-d", "assert.exception=1", "-r", harness, str(EXTENSION)],
        check=False,
        capture_output=True,
        text=True,
    )
    assert result.returncode == 0, result.stdout + result.stderr


def test_shipping_country_cache_subscriber_separates_country_cache_and_preserves_hash() -> None:
    harness = r'''
namespace Symfony\Component\EventDispatcher { interface EventSubscriberInterface {} }
namespace Shopware\Core\Framework\Adapter\Cache\Http\Extension {
    class CacheHashRequiredExtension { public const NAME = 'kernel.shopware.cache_hash'; public bool $result; public mixed $salesChannelContext; public function __construct($context, bool $result = false) { $this->salesChannelContext = $context; $this->result = $result; } }
}
namespace Shopware\Core\Framework\Adapter\Cache\Event {
    class HttpCacheCookieEvent { public mixed $context; public array $parts = []; public function __construct($context) { $this->context = $context; } public function add(string $name, string $value): void { $this->parts[$name] = $value; } }
}
namespace {
    require $argv[1];
    $subscriber = new \Hollywool\Perf\Storefront\Subscriber\ShippingCountryCacheSubscriber();
    $makeContext = static function (string $shippingCountry) {
        return new class($shippingCountry) {
            public function __construct(private string $shippingCountry) {}
            public function getShippingLocation() { return new class($this->shippingCountry) { public function __construct(private string $id) {} public function getCountry() { return new class($this->id) { public function __construct(private string $id) {} public function getId(): string { return $this->id; } }; } }; }
            public function getSalesChannel() { return new class { public function getCountryId(): string { return 'country-de'; } }; }
        };
    };
    $fr = $makeContext('country-fr');
    $frHash = new \Shopware\Core\Framework\Adapter\Cache\Http\Extension\CacheHashRequiredExtension($fr);
    $subscriber->onRequireCacheHash($frHash);
    assert($frHash->result === true);
    $de = $makeContext('country-de');
    $deHash = new \Shopware\Core\Framework\Adapter\Cache\Http\Extension\CacheHashRequiredExtension($de);
    $subscriber->onRequireCacheHash($deHash);
    assert($deHash->result === false);
    $existingHash = new \Shopware\Core\Framework\Adapter\Cache\Http\Extension\CacheHashRequiredExtension($de, true);
    $subscriber->onRequireCacheHash($existingHash);
    assert($existingHash->result === true);
    $frCookie = new \Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheCookieEvent($fr);
    $deCookie = new \Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheCookieEvent($de);
    $subscriber->onCacheCookie($frCookie);
    $subscriber->onCacheCookie($deCookie);
    assert($frCookie->parts === ['shipping-country-id' => 'country-fr']);
    assert($deCookie->parts === ['shipping-country-id' => 'country-de']);
    assert($frCookie->parts !== $deCookie->parts);
    $events = $subscriber::getSubscribedEvents();
    assert($events['kernel.shopware.cache_hash.post'] === 'onRequireCacheHash');
    assert($events[\Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheCookieEvent::class] === 'onCacheCookie');
}
'''
    result = subprocess.run(
        ["php", "-d", "zend.assertions=1", "-d", "assert.exception=1", "-r", harness, str(CACHE_SUBSCRIBER)],
        check=False,
        capture_output=True,
        text=True,
    )
    assert result.returncode == 0, result.stdout + result.stderr

    services = SERVICES.read_text(encoding="utf-8")
    assert '<service id="Hollywool\\Perf\\Storefront\\Subscriber\\ShippingCountryCacheSubscriber">' in services
    assert '<tag name="kernel.event_subscriber" />' in services
