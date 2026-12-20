from __future__ import annotations

import json
import re
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
PERF_SRC = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
SUBSCRIBER = PERF_SRC / "Storefront/Subscriber/AddressHouseNumberValidationSubscriber.php"
SERVICES_XML = PERF_SRC / "Resources/config/services.xml"


def _extract_pattern(source: str) -> re.Pattern[str]:
    match = re.search(
        r"STREET_HOUSE_NUMBER_PATTERN = '(.+)'",
        source,
    )
    assert match
    pattern = match.group(1)
    pattern = re.sub(r"/[a-zA-Z]*$", "", pattern.removeprefix("/"))
    pattern = pattern.replace("\\/", "/")
    return re.compile(pattern)


def test_address_house_number_validation_is_registered() -> None:
    source = SUBSCRIBER.read_text()
    services = SERVICES_XML.read_text()

    assert "framework.validation.address.create" in source
    assert "framework.validation.address.update" in source
    assert "VIOLATION::STREET_HOUSE_NUMBER_MISSING" in source
    assert "AddressHouseNumberValidationSubscriber" in services
    assert '<tag name="kernel.event_subscriber" />' in services


def test_contact_short_form_listener_is_registered_and_scoped() -> None:
    source = SUBSCRIBER.read_text()

    assert "'framework.validation.contact_form.create' => 'allowShortContactFields'" in source
    # The listener touches exactly one slot on the native contact route, only
    # on POST, and leaves the address registrations above untouched.
    assert "$request?->attributes->get('_route') !== 'frontend.form.contact.send'" in source
    assert "$request->isMethod('POST')" in source
    assert "'019d8c8dbec67048a1bb671eea0fe235'" in source
    assert "'019d8c8db6e8720e9588d955ac330a15'" in source
    # Only the native NotBlank is filtered for the two optional fields; the
    # retained constraints stay the same objects.
    assert "['lastName', 'phone']" in source
    assert "NotBlank" in source
    assert "getMainRequest()" in source


def test_street_house_number_pattern_accepts_common_eu_formats() -> None:
    pattern = _extract_pattern(SUBSCRIBER.read_text())

    accepted = [
        "Ahornerstrasse 59",
        "Ahornerstrasse 59A",
        "59 Ahornerstrasse",
        "Rue de Rivoli 1",
        "Main Street 12-14",
        "Main Street 12/1",
        "Godefriduskaai 20 bus A402",
        "Rue de la Loi 16 box 4",
    ]
    rejected = [
        "Ahornerstrasse",
        "Rue de Rivoli",
        "Packstation",
        "Main Street Floor 2",
        "Main Street Apt 2",
        "Main Street Wohnung 2",
    ]

    for street in accepted:
        assert pattern.search(street), street
    for street in rejected:
        assert not pattern.search(street), street


def test_house_number_violation_snippet_exists_in_all_storefront_locales() -> None:
    snippet_paths = sorted((PERF_SRC / "Resources/snippet").glob("storefront.*.json"))

    assert snippet_paths
    for path in snippet_paths:
        data = json.loads(path.read_text())
        # The storefront renders the violation through the "error.*" namespace;
        # a top-level key shows up as the raw "error.VIOLATION::..." string.
        assert "VIOLATION::STREET_HOUSE_NUMBER_MISSING" not in data, path
        assert data["error"]["VIOLATION::STREET_HOUSE_NUMBER_MISSING"], path


VALIDATOR = PERF_SRC / "Cart/PlaceholderAddressCartValidator.php"
ERROR = PERF_SRC / "Cart/PlaceholderAddressError.php"

# Minimal stand-ins for the Shopware/Symfony types the two classes touch, so the
# real PHP runs under the CLI without a Shopware install.
PHP_STUBS = r"""
namespace Shopware\Core\Checkout\Cart { class Cart {} interface CartValidatorInterface {} }
namespace Shopware\Core\Checkout\Cart\Error {
    abstract class Error { public const LEVEL_ERROR = 20; public function __construct(string $m = '') {} }
    class ErrorCollection { public array $items = []; public function add($e): void { $this->items[] = $e; } }
}
namespace Shopware\Core\System\SalesChannel {
    class Address { public function __construct(private string $s, private ?string $z) {}
        public function getStreet(): string { return $this->s; } public function getZipcode(): ?string { return $this->z; } }
    class Customer { public function __construct(private ?Address $b) {} public function getActiveBillingAddress(): ?Address { return $this->b; } }
    class Location { public function __construct(private ?Address $a) {} public function getAddress(): ?Address { return $this->a; } }
    class SalesChannelContext { public function __construct(private ?Customer $c, private Location $l) {}
        public function getCustomer(): ?Customer { return $this->c; } public function getShippingLocation(): Location { return $this->l; } }
}
namespace Shopware\Core\Framework\Validation {
    class Definition { public array $p = ['zipcode' => ['CustomerZipCode'], 'street' => ['NotBlank']];
        public function add(string $n, ...$c) { array_push($this->p[$n], ...$c); return $this; }
        public function set(string $n, ...$c) { $this->p[$n] = $c; return $this; } }
    class BuildValidationEvent { public function __construct(private string $n, private Definition $d) {}
        public function getName(): string { return $this->n; } public function getDefinition(): Definition { return $this->d; } }
}
namespace Symfony\Component\EventDispatcher { interface EventSubscriberInterface {} }
namespace Symfony\Component\Validator\Constraints { class Regex { public function __construct(...$a) {} } class NotBlank {} }
namespace Symfony\Component\HttpFoundation {
    class Bag { public function __construct(private array $a) {} public function get($k) { return $this->a[$k] ?? null; } }
    class Request { public Bag $attributes; public function __construct(string $route) { $this->attributes = new Bag(['_route' => $route]); } }
    class RequestStack { public function __construct(private ?Request $r) {} public function getMainRequest(): ?Request { return $this->r; } }
}
"""


def _run_php(body: str, *sources: Path) -> str:
    import shutil
    import subprocess

    php = shutil.which("php")
    if php is None:
        import pytest

        pytest.skip("php CLI not installed")
    code = ["<?php", PHP_STUBS]
    for source in sources:
        text = source.read_text().replace("<?php declare(strict_types=1);", "", 1)
        code.append(text.replace(";\n\nuse", " {\nuse", 1) + "\n}")  # file namespace -> bracketed, so several files share one -r script
    code.append("namespace { use Shopware\\Core\\System\\SalesChannel as S; use Shopware\\Core\\Framework\\Validation as V;\n" + body + "\n}")
    done = subprocess.run([php, "-d", "error_reporting=E_ALL", "-r", "\n".join(code)[5:]], capture_output=True, text=True, check=False)
    assert done.returncode == 0, done.stderr + done.stdout
    return done.stdout.strip()


def test_placeholder_address_blocks_the_order_and_real_address_passes() -> None:
    body = r"""
    $v = new Hollywool\Perf\Cart\PlaceholderAddressCartValidator();
    $real = new S\Address('Ahornerstrasse 59', '10115');
    $cases = [
        'placeholder-billing' => new S\SalesChannelContext(new S\Customer(new S\Address('-', '-')), new S\Location($real)),
        'placeholder-shipping' => new S\SalesChannelContext(new S\Customer($real), new S\Location(new S\Address('-', '-'))),
        'placeholder-zip-only' => new S\SalesChannelContext(new S\Customer(new S\Address('Main 1', '-')), new S\Location($real)),
        'real' => new S\SalesChannelContext(new S\Customer($real), new S\Location($real)),
        'guest' => new S\SalesChannelContext(null, new S\Location($real)),
    ];
    foreach ($cases as $name => $ctx) {
        $errors = new Shopware\Core\Checkout\Cart\Error\ErrorCollection();
        $v->validate(new Shopware\Core\Checkout\Cart\Cart(), $errors, $ctx);
        $e = $errors->items[0] ?? null;
        echo $name, '=', $e ? $e->getMessageKey() . ($e->blockOrder() ? ':block' : ':pass') : 'none', "\n";
    }
    """
    out = _run_php(body, ERROR, VALIDATOR)

    assert out.splitlines() == [
        "placeholder-billing=placeholder-address:block",
        "placeholder-shipping=placeholder-address:block",
        "placeholder-zip-only=placeholder-address:block",
        "real=none",
        "guest=none",
    ]


def test_google_callback_registration_skips_street_and_zip_checks_only_there() -> None:
    body = r"""
    $cases = [
        'callback-create' => ['tinect.oauth.callback', 'framework.validation.address.create'],
        'callback-update' => ['tinect.oauth.callback', 'framework.validation.address.update'],
        'register-create' => ['frontend.account.register.save', 'framework.validation.address.create'],
    ];
    foreach ($cases as $name => [$route, $event]) {
        $s = new Hollywool\Perf\Storefront\Subscriber\AddressHouseNumberValidationSubscriber(
            new Symfony\Component\HttpFoundation\RequestStack(new Symfony\Component\HttpFoundation\Request($route)));
        $d = new V\Definition();
        $s->addStreetHouseNumberConstraint(new V\BuildValidationEvent($event, $d));
        echo $name, '=zip:', count($d->p['zipcode']), ',street:', count($d->p['street']), "\n";
    }
    """
    out = _run_php(body, SUBSCRIBER)

    assert out.splitlines() == [
        "callback-create=zip:0,street:1",
        "callback-update=zip:1,street:2",
        "register-create=zip:1,street:2",
    ]


def test_placeholder_address_validator_is_registered_with_snippets() -> None:
    services = SERVICES_XML.read_text()

    assert re.search(
        r'<service id="Hollywool\\Perf\\Cart\\PlaceholderAddressCartValidator">\s*'
        r'<tag name="shopware.cart.validator" />',
        services,
    )
    for locale in ("de-DE", "en-GB", "fr-FR", "ru-RU"):
        data = json.loads((PERF_SRC / f"Resources/snippet/checkout-errors.{locale}.json").read_text())
        assert data["checkout"]["placeholder-address"], locale
