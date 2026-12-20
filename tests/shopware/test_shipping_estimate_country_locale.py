"""Localized country name in the shipping estimate (lane fix/shipping-country-locale).

Live evidence 15.11: the FR product card said «Livraison vers Germany» and the
/fr/hollywool/shipping-quote JSON answered `countryName: "Austria"` — English.
The shipping-location country entity inside a (transient) sales-channel
context is not language-overlaid, so its translated name answers in the system
fallback language. The native country route loads countries with the context's
language — the same names the native checkout country select shows — so the
localized name is resolved there, in ONE place (ShippingEstimateService), for
both the server-rendered estimate and the transient destination quote.

Source contracts pin the wiring; a php harness executes the real service file
under stubs (same pattern as test_transient_destination_quote.py).
"""

from __future__ import annotations

import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SERVICE = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Service/ShippingEstimateService.php"
SERVICES = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/services.xml"


def test_the_estimate_country_name_flows_through_the_localized_resolver() -> None:
    source = SERVICE.read_text(encoding="utf-8")
    # One resolver, used by country(): the estimate payload cannot bypass it.
    assert "public function localizedCountryName(" in source
    assert re.search(r"localizedCountryName\(\s*\$context", source), (
        "country()/estimate() must resolve the name through localizedCountryName()"
    )
    # The resolver reads the native country route — never a hand-written
    # country-name table and no client input.
    assert "AbstractCountryRoute" in source
    assert "countryRoute->load(" in source
    for forbidden in ("query->get(", "headers->get(", "cookies->get("):
        assert forbidden not in source, f"client-supplied value read via {forbidden}"


def test_the_service_is_wired_with_the_native_country_route() -> None:
    xml = SERVICES.read_text(encoding="utf-8")
    assert xml.count('<service id="Hollywool\\Perf\\Service\\ShippingEstimateService">') == 2
    blocks = re.findall(
        r'<service id="Hollywool\\Perf\\Service\\ShippingEstimateService">.*?</service>',
        xml,
        flags=re.S,
    )
    assert len(blocks) == 2
    for block in blocks:
        assert (
            '<argument type="service" id="Shopware\\Core\\System\\Country\\SalesChannel\\CountryRoute" />'
            in block
        ), "every ShippingEstimateService wiring must carry the country route"


_PHP_STUBS = r"""
namespace Shopware\Core\System\SystemConfig { class SystemConfigService {} }
namespace Shopware\Core\Framework\DataAbstractionLayer { class EntityRepository {} }
namespace Shopware\Core\Framework\DataAbstractionLayer\Search { class Criteria {} }
namespace Symfony\Component\HttpFoundation { class Request {} }
namespace Shopware\Core\System\Country {
    class CountryEntity {
        public function __construct(private string $iso, private array $translated = []) {}
        public function getIso(): string { return $this->iso; }
        public function getTranslated(): array { return $this->translated; }
    }
    class CountryCollection implements \IteratorAggregate {
        public function __construct(private array $countries) {}
        public function getIterator(): \Traversable { return new \ArrayIterator($this->countries); }
    }
}
namespace Shopware\Core\System\Country\SalesChannel {
    abstract class AbstractCountryRoute {
        /** @var list<\Shopware\Core\System\Country\CountryEntity> */
        public array $countries = [];
        /** @var array<string, list<\Shopware\Core\System\Country\CountryEntity>> languageId => countries, like the DAL language overlay */
        public array $byLanguage = [];
        public int $loads = 0;
        public function load(\Symfony\Component\HttpFoundation\Request $request, \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $criteria, mixed $context): CountryRouteResult {
            $this->loads++;
            $countries = $this->byLanguage[$context->getLanguageId()] ?? $this->countries;
            return new CountryRouteResult(new \Shopware\Core\System\Country\CountryCollection($countries));
        }
    }
    class CountryRouteResult {
        public function __construct(private \Shopware\Core\System\Country\CountryCollection $countries) {}
        public function getCountries(): \Shopware\Core\System\Country\CountryCollection { return $this->countries; }
    }
}
namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext {
        public function __construct(private string $languageId = 'fr', private string $salesChannelId = 'sc') {}
        public function getLanguageId(): string { return $this->languageId; }
        public function getSalesChannelId(): string { return $this->salesChannelId; }
    }
}
"""


def _run_harness(body: str) -> None:
    result = subprocess.run(
        [
            "php",
            "-d",
            "zend.assertions=1",
            "-d",
            "assert.exception=1",
            "-r",
            _PHP_STUBS + body,
            str(SERVICE),
        ],
        check=False,
        capture_output=True,
        text=True,
    )
    assert result.returncode == 0, result.stdout + result.stderr


def test_fr_context_answers_french_country_names_not_english() -> None:
    """FR storefront context: the route entities carry the FR translations the
    native checkout select shows; the shipping-location entity (English
    fallback) must NOT win."""
    _run_harness(r"""
namespace {
    require $argv[1];
    $route = new class extends \Shopware\Core\System\Country\SalesChannel\AbstractCountryRoute {};
    $route->countries = [
        new \Shopware\Core\System\Country\CountryEntity('DE', ['name' => 'Allemagne']),
        new \Shopware\Core\System\Country\CountryEntity('FR', ['name' => 'France']),
        new \Shopware\Core\System\Country\CountryEntity('AT', ['name' => 'Autriche']),
    ];
    $service = new \Hollywool\Perf\Service\ShippingEstimateService(
        new \Shopware\Core\System\SystemConfig\SystemConfigService(),
        new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
        new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
        $route,
    );
    $fr = new \Shopware\Core\System\SalesChannel\SalesChannelContext();

    // The transient quote's shipping-location entity answers in English...
    $germanFromTransientContext = new \Shopware\Core\System\Country\CountryEntity('DE', ['name' => 'Germany']);
    assert($service->localizedCountryName($fr, $germanFromTransientContext) === 'Allemagne');
    $austrianFromTransientContext = new \Shopware\Core\System\Country\CountryEntity('AT', ['name' => 'Austria']);
    assert($service->localizedCountryName($fr, $austrianFromTransientContext) === 'Autriche');
    $french = new \Shopware\Core\System\Country\CountryEntity('FR', ['name' => 'France']);
    assert($service->localizedCountryName($fr, $french) === 'France');
}
""")


def test_fallbacks_stay_honest_when_the_route_cannot_answer() -> None:
    _run_harness(r"""
namespace {
    require $argv[1];
    $route = new class extends \Shopware\Core\System\Country\SalesChannel\AbstractCountryRoute {};
    $route->countries = [];  // sales channel delivers nowhere / route empty
    $service = new \Hollywool\Perf\Service\ShippingEstimateService(
        new \Shopware\Core\System\SystemConfig\SystemConfigService(),
        new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
        new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
        $route,
    );
    $fr = new \Shopware\Core\System\SalesChannel\SalesChannelContext();

    // Country missing from the route: keep the entity's own translated name,
    // not an invented one.
    $named = new \Shopware\Core\System\Country\CountryEntity('DE', ['name' => 'Germany']);
    assert($service->localizedCountryName($fr, $named) === 'Germany');
    // No translated name at all: degrade to the ISO code, never to an empty string.
    $bare = new \Shopware\Core\System\Country\CountryEntity('DE', []);
    assert($service->localizedCountryName($fr, $bare) === 'DE');
}
""")


def test_the_name_follows_the_context_language_and_loads_once_per_language() -> None:
    """The route answers per language (DAL overlay); the service must pass the
    context through, and must not reload all countries for every estimate on
    one page (buy widget + JSON-LD ask several times)."""
    _run_harness(r"""
namespace {
    require $argv[1];
    $route = new class extends \Shopware\Core\System\Country\SalesChannel\AbstractCountryRoute {};
    $route->byLanguage = [
        'fr' => [new \Shopware\Core\System\Country\CountryEntity('DE', ['name' => 'Allemagne'])],
        'de' => [new \Shopware\Core\System\Country\CountryEntity('DE', ['name' => 'Deutschland'])],
    ];
    $service = new \Hollywool\Perf\Service\ShippingEstimateService(
        new \Shopware\Core\System\SystemConfig\SystemConfigService(),
        new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
        new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
        $route,
    );
    $germany = new \Shopware\Core\System\Country\CountryEntity('DE', ['name' => 'Germany']);
    $fr = new \Shopware\Core\System\SalesChannel\SalesChannelContext('fr');
    $de = new \Shopware\Core\System\SalesChannel\SalesChannelContext('de');

    assert($service->localizedCountryName($fr, $germany) === 'Allemagne');
    assert($service->localizedCountryName($de, $germany) === 'Deutschland');
    assert($service->localizedCountryName($fr, $germany) === 'Allemagne');
    assert($service->localizedCountryName(new \Shopware\Core\System\SalesChannel\SalesChannelContext('fr'), $germany) === 'Allemagne');
    assert($route->loads === 2, 'one route load per language/channel, got ' . $route->loads);
}
""")


def test_a_container_compiled_before_the_route_existed_still_builds_the_service() -> None:
    """The deploy preflight runs console commands on the previously compiled
    container, which passes three arguments. The service must construct and
    keep its previous answer (the entity's own name) until the container is
    rebuilt — on 15.11 a required fourth argument stopped the deploy."""
    _run_harness(r"""
namespace {
    require $argv[1];
    $service = new \Hollywool\Perf\Service\ShippingEstimateService(
        new \Shopware\Core\System\SystemConfig\SystemConfigService(),
        new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
        new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
    );
    $fr = new \Shopware\Core\System\SalesChannel\SalesChannelContext();
    $germany = new \Shopware\Core\System\Country\CountryEntity('DE', ['name' => 'Germany']);
    assert($service->localizedCountryName($fr, $germany) === 'Germany');
}
""")
