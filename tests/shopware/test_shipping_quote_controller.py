"""The card's shipping quote answers with ONE country's whole tariff (review round 3, finding 1).

A guest from France gets the card out of the shared cache, rendered for Germany. While the card is
open the automatic delivery country (VisitorShippingCountrySubscriber) may already have switched
the context to France. Whichever way round, the quote endpoint must answer with a tariff the card
can redraw its visible scale from: country, price, tiers, ladder and weight bands of one country,
from one transient context. A country the buyer submitted is theirs, also when it is the default.

ShippingQuoteController runs here against stubbed Shopware/Symfony types: a fixed visitor country
source, the real SalesCountryLookup, a recording quote service.
"""

from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PERF = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
PRODUCT = "0123456789abcdef0123456789abcdef"
DE = "de000000000000000000000000000000"
FR = "fr000000000000000000000000000000"
US = "us000000000000000000000000000000"

_HARNESS = r'''
namespace Symfony\Component\HttpFoundation {
    class ParameterBag { public function __construct(public array $p = []) {} public function get(string $k, mixed $d = null): mixed { return $this->p[$k] ?? $d; } public function set(string $k, mixed $v): void { $this->p[$k] = $v; } }
    class Session { public array $data = []; public function get(string $k, mixed $d = null): mixed { return $this->data[$k] ?? $d; } }
    class Request {
        public ParameterBag $query;
        public function __construct(array $query = [], public ?Session $session = null) { $this->query = new ParameterBag($query); }
        public function hasSession(): bool { return $this->session !== null; }
        public function getSession(): Session { return $this->session; }
        public function getClientIp(): ?string { return '203.0.113.7'; }
    }
    class Response { public const HTTP_OK = 200; public const HTTP_BAD_REQUEST = 400; public const HTTP_TOO_MANY_REQUESTS = 429; }
    class JsonResponse extends Response { public ParameterBag $headers; public function __construct(public mixed $data = null, public int $status = 200) { $this->headers = new ParameterBag(); } }
}
namespace Symfony\Component\RateLimiter {
    class RateLimiterFactory { public function create(string $k): object { return new class { public function consume(): object { return new class { public function isAccepted(): bool { return true; } }; } }; } }
}
namespace Shopware\Storefront\Controller { abstract class StorefrontController {} }
namespace Shopware\Core\Framework\DataAbstractionLayer\Search { class Criteria { public function __construct(public array $ids = []) {} } }
namespace Shopware\Core\Content\Product\SalesChannel { class SalesChannelProductEntity {} }
namespace Shopware\Core\System\SalesChannel\Entity {
    class SalesChannelRepository { public function search($criteria, $context): object { return new class { public function first(): object { return new \Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity(); } }; } }
}
namespace Shopware\Core\System\Country {
    class CountryEntity { public function __construct(private string $id, private string $iso, private bool $ship = true) {} public function getShippingAvailable(): bool { return $this->ship; } public function getId(): string { return $this->id; } public function getIso(): string { return $this->iso; } }
}
namespace Shopware\Core\System\Country\SalesChannel {
    abstract class AbstractCountryRoute { abstract public function load(\Symfony\Component\HttpFoundation\Request $r, \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $c, $ctx): object; }
}
namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext {
        public function __construct(private string $country, private string $default, private ?object $customer) {}
        public function getShippingLocation(): object { $c = $this->country; return new class($c) { public function __construct(private string $c) {} public function getCountry(): object { $c = $this->c; return new class($c) { public function __construct(private string $c) {} public function getId(): string { return $this->c; } }; } }; }
        public function getSalesChannel(): object { $d = $this->default; return new class($d) { public function __construct(private string $d) {} public function getCountryId(): string { return $this->d; } }; }
        public function getCustomer(): ?object { return $this->customer; }
    }
}
namespace Hollywool\Perf\Service {
    class TransientDestinationQuoteService {
        public array $asked = [];
        public function quote($context, string $countryId, $product): array {
            $this->asked[] = $countryId;
            $tariffs = [
                '%DE%' => ['countryName' => 'Germany', 'price' => '7.70', 'ladder' => [['from' => 0, 'price' => 7.7], ['from' => 39, 'price' => 0]]],
                '%FR%' => ['countryName' => 'France', 'price' => '12.00', 'ladder' => [['from' => 0, 'price' => 12], ['from' => 20, 'price' => 10]]],
            ];
            return ['available' => true, 'currency' => 'EUR', 'bands' => [['start' => 0, 'end' => 10, 'ladder' => $tariffs[$countryId]['ladder']]]] + $tariffs[$countryId];
        }
    }
}
namespace {
    $dir = $argv[1];
    require $dir . '/Storefront/GeoIp/VisitorCountrySource.php';
    require $dir . '/Storefront/GeoIp/SalesCountryLookup.php';
    require $dir . '/Storefront/GeoIp/ShippingCountryChoice.php';
    require $dir . '/Storefront/Controller/ShippingQuoteController.php';

    final class FixedSource implements \Hollywool\Perf\Storefront\GeoIp\VisitorCountrySource {
        public int $asked = 0;
        public function __construct(private ?string $iso) {}
        public function countryIso(\Symfony\Component\HttpFoundation\Request $request): ?string { $this->asked++; return $this->iso; }
    }
    final class Countries extends \Shopware\Core\System\Country\SalesChannel\AbstractCountryRoute {
        public function load(\Symfony\Component\HttpFoundation\Request $r, \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $c, $ctx): object {
            return new class { public function getCountries(): array { return [
                new \Shopware\Core\System\Country\CountryEntity('%DE%', 'DE'),
                new \Shopware\Core\System\Country\CountryEntity('%FR%', 'FR'),
                // Bound to the channel for PDF patterns only (24.12): no delivery, so never a visitor country.
                new \Shopware\Core\System\Country\CountryEntity('%US%', 'US', false),
            ]; } };
        }
    }

    $s = json_decode($argv[2], true);
    $source = new FixedSource($s['geo']);
    $quotes = new \Hollywool\Perf\Service\TransientDestinationQuoteService();
    $controller = new \Hollywool\Perf\Storefront\Controller\ShippingQuoteController(
        $source,
        new \Hollywool\Perf\Storefront\GeoIp\SalesCountryLookup(new Countries()),
        new \Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository(),
        $quotes,
        new \Symfony\Component\RateLimiter\RateLimiterFactory(),
        'secret',
    );
    $session = new \Symfony\Component\HttpFoundation\Session();
    if ($s['chosen']) { $session->data[\Hollywool\Perf\Storefront\GeoIp\ShippingCountryChoice::SESSION_KEY] = true; }
    $ctx = new \Shopware\Core\System\SalesChannel\SalesChannelContext($s['country'], '%DE%', $s['customer'] ? new \stdClass() : null);
    $response = $controller->quote(new \Symfony\Component\HttpFoundation\Request(['productId' => $s['product']], $session), $ctx);
    echo json_encode(['status' => $response->status, 'body' => $response->data, 'geoAsked' => $source->asked, 'quoted' => $quotes->asked,
        'cache' => $response->headers->get('Cache-Control')]);
}
'''


def _run(**overrides: object) -> dict:
    if shutil.which("php") is None:
        pytest.fail("PHP is required (php missing is a FAIL, not a skip)")
    scenario = {"geo": "FR", "country": DE, "chosen": False, "customer": False, "product": PRODUCT}
    scenario.update(overrides)
    harness = _HARNESS.replace("%DE%", DE).replace("%FR%", FR).replace("%US%", US)
    result = subprocess.run(["php", "-r", harness, str(PERF), json.dumps(scenario)],
                            capture_output=True, text=True, timeout=60, check=False)
    assert result.returncode == 0, result.stdout + result.stderr
    return json.loads(result.stdout)


def _assert_one_country(estimate: dict, country_id: str, name: str, first_price: float) -> None:
    assert estimate["countryId"] == country_id
    assert estimate["countryName"] == name
    assert estimate["ladder"][0]["price"] == first_price
    assert estimate["bands"][0]["ladder"] == estimate["ladder"], "bands from the same tariff"


def test_a_guest_on_the_default_country_gets_the_visitor_country_tariff() -> None:
    out = _run()
    assert out["body"]["state"] == "quote"
    _assert_one_country(out["body"]["estimate"], FR, "France", 12)
    assert out["quoted"] == [FR]
    assert out["cache"] == "no-store, private"


def test_after_the_automatic_switch_persisted_carries_the_context_country_tariff() -> None:
    """The cart widget's request switched the context to France before the quote came in: the
    answer used to be a bare "persisted" and the card kept Germany."""
    out = _run(country=FR)
    assert out["body"]["state"] == "persisted"
    _assert_one_country(out["body"]["estimate"], FR, "France", 12)
    assert out["geoAsked"] == 0, "the context country wins; the origin is not read"


def test_a_default_country_the_buyer_chose_is_kept() -> None:
    """A guest from France who picked Germany in the cart: the context is Germany, the default,
    and the quote must not steer back to France."""
    out = _run(country=DE, chosen=True)
    assert out["body"]["state"] == "persisted"
    _assert_one_country(out["body"]["estimate"], DE, "Germany", 7.7)
    assert out["geoAsked"] == 0


@pytest.mark.parametrize("geo", [None, "US"], ids=["unknown", "digital-only-country"])
def test_unknown_origin_is_said_out_loud(geo: str | None) -> None:
    out = _run(geo=geo)
    assert out["body"] == {"state": "unknown"}
    assert out["quoted"] == []


def test_a_customer_keeps_the_server_render() -> None:
    out = _run(customer=True)
    assert out["body"] == {"state": "customer"}
    assert out["quoted"] == []


def test_an_invalid_product_is_rejected_before_anything_is_quoted() -> None:
    out = _run(product="nope", country=FR)
    assert out["status"] == 400
    assert out["quoted"] == []
