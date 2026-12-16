"""Boundary coverage for the scoped three-visible-field contact form draft.

Runs the repository subscriber against the frozen native Shopware event and
definition snapshots through the PHP harness in ``fixtures/contact_shortform``.
The harness uses explicit dependency doubles, so passing here proves the
listener contract (guards, exact constraint filtering, untouched address
method) and NOT a full Symfony DataValidator or compiled-autowiring run; those
stay labeled gaps for the qualified release.
"""

from __future__ import annotations

import hashlib
import json
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PERF_SRC = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
SUBSCRIBER = PERF_SRC / "Storefront/Subscriber/AddressHouseNumberValidationSubscriber.php"
TWIG_LEAF = (
    PERF_SRC
    / "Resources/views/storefront/element/cms-element-form/form-types/contact-form.html.twig"
)
FIXTURES = Path(__file__).resolve().parent / "fixtures/contact_shortform"

# 2026-10-23: Google sign-up branch (zipcode optional on tinect.oauth.callback)
# added ahead of the contact-form path, superseding a51f0b7d….
FROZEN_SUBSCRIBER_SHA256 = (
    "6a1344d08f85038259b1b232af83a23cf0eeb67b092c5e0cd0f21ad46bc71df6"
)
# Root vet 2026-10-02 repair 5: the hidden subject is rendered as plain text
# through striptags and html_attr escaping (translated fallback included),
# superseding the first frozen draft 94ef96ef….
# 2026-12-05 (#2191): the short-form CMS slot id moved from a literal to the
# plugin setting shortContactCmsSlot (same default), superseding a14c0fe8….
FROZEN_TWIG_SHA256 = "edc51c8ff3315f9378deb652d7455c580283782c8026a770119b28e6fd0b2b2d"
NATIVE_EVENT_SHA256 = "9bb4470e366ae3cbbcc2f28c4cb8f27587baa465b34d8d9d58f0d99be7a3b557"
NATIVE_DEFINITION_SHA256 = (
    "9b78f2649ec75bda66e98495a14bec1354638513cbbbc2214668a83ff64b2991"
)

# The four frozen negative controls: identical to the accepted draft except
# for one minimal mutation that must break the boundary contract.
NEGATIVE_CONTROLS = {
    "missing-event-guard": (
        "if ($event->getName() !== 'framework.validation.contact_form.create'",
        "if (false",
    ),
    "missing-slot-guard": (
        "|| $request->request->get('slotId') !== '019d8c8dbec67048a1bb671eea0fe235'",
        "|| false",
    ),
    "invert-optional-rule": (
        "static fn ($constraint) => !($constraint instanceof \\Symfony\\Component\\Validator\\Constraints\\NotBlank),",
        "static fn ($constraint) => ($constraint instanceof \\Symfony\\Component\\Validator\\Constraints\\NotBlank),",
    ),
    "drop-retained-constraints": (
        "static fn ($constraint) => !($constraint instanceof \\Symfony\\Component\\Validator\\Constraints\\NotBlank),",
        "static fn ($constraint) => false,",
    ),
}


def _sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def _php() -> str:
    binary = shutil.which("php")
    assert binary, "native php binary is required for the contact short-form boundary"
    return binary


def _run_harness(subscriber: Path) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        [_php(), str(FIXTURES / "boundary_runtime.php"), str(subscriber)],
        capture_output=True,
        text=True,
        check=False,
        timeout=120,
    )


def test_frozen_sources_match_the_accepted_draft_bytes() -> None:
    assert _sha256(SUBSCRIBER) == FROZEN_SUBSCRIBER_SHA256
    assert _sha256(TWIG_LEAF) == FROZEN_TWIG_SHA256
    assert _sha256(FIXTURES / "BuildValidationEvent.php") == NATIVE_EVENT_SHA256
    assert _sha256(FIXTURES / "DataValidationDefinition.php") == NATIVE_DEFINITION_SHA256


def test_boundary_harness_passes_on_repository_subscriber() -> None:
    result = _run_harness(SUBSCRIBER)

    assert result.returncode == 0, result.stderr
    payload = json.loads(result.stdout)
    assert len(payload["cases"]) == 12
    assert all(case["result"] == "PASS" for case in payload["cases"])
    assert [case["case"] for case in payload["cases"] if case["changed"]] == ["target"]
    assert payload["existingAddressMethod"] == "PASS"
    assert payload["actualNativeEventAndDefinition"] is True
    # Explicitly labeled gap: dependency doubles, not a Symfony validator run.
    assert payload["symfonyValidatorExecution"] is False


@pytest.mark.parametrize("control", sorted(NEGATIVE_CONTROLS))
def test_boundary_harness_rejects_regression_controls(
    tmp_path: Path, control: str
) -> None:
    original, mutation = NEGATIVE_CONTROLS[control]
    source = SUBSCRIBER.read_text(encoding="utf-8")
    assert original in source, f"control {control} no longer matches the draft"
    mutated = tmp_path / f"{control}.php"
    mutated.write_text(source.replace(original, mutation), encoding="utf-8")

    result = _run_harness(mutated)

    assert result.returncode != 0, f"control {control} passed the boundary"


def test_twig_leaf_keeps_hidden_attributes_escaped_and_parent_behavior() -> None:
    source = TWIG_LEAF.read_text(encoding="utf-8")

    # Only the five scoped blocks are overridden; every other parent block
    # (CAPTCHA, honeypot, CSRF, submit, route) is inherited untouched.
    blocks = sorted(
        line.strip().removeprefix("{% block ").removesuffix(" %}")
        for line in source.splitlines()
        if line.strip().startswith("{% block ")
    )
    assert blocks == [
        "cms_form_contact_input_first_name",
        "cms_form_contact_input_last_name",
        "cms_form_contact_input_phone",
        "cms_form_contact_input_subject",
        "cms_form_contact_select_salutation",
    ]
    # The draft declares no form of its own: the native form action, method,
    # CSRF and submit stay exactly the parent's.
    assert "<form" not in source
    # Every overridden block falls back to the parent for every other slot.
    assert source.count("{% else %}{{ parent() }}{% endif %}") == 5
    # Hidden attribute values go through Twig's default autoescaping: plain
    # {{ }} output only, never raw. This is what keeps native CMS rich text in
    # the translated subject/title from injecting into the hidden attributes.
    assert "|raw" not in source
    assert "autoescape false" not in source
    hidden_values = [
        line.strip().split('value="', 1)[1].rsplit('"', 1)[0]
        for line in source.splitlines()
        if "<input type=\"hidden\"" in line and "value=" in line
    ]
    assert len(hidden_values) == 4
    dynamic = [value for value in hidden_values if "{{" in value]
    # salutationId and subject are the only dynamic hidden values; both go
    # through plain autoescaped {{ }} output.
    assert len(dynamic) == 2
    for value in dynamic:
        assert value.startswith("{{ ") and value.endswith(" }}"), value
    # The two optional fields stay empty hidden inputs; their optionality is
    # owned by the subscriber, not by authored values.
    assert '<input type="hidden" name="lastName" value="">' in source
    assert '<input type="hidden" name="phone" value="">' in source
    # Root vet repair 5: the hidden subject goes through striptags and the
    # html_attr escaping strategy, covering both the CMS rich-text title and
    # the translated fallback, before it lands in the attribute.
    subject_line = next(
        line for line in source.splitlines() if 'name="subject"' in line
    )
    assert "{{ shortContactSubject|striptags|escape('html_attr') }}" in subject_line
    set_line = next(
        line for line in source.splitlines() if "shortContactSubject =" in line
    )
    assert "element.config.title.value" in set_line
    assert "'contact.headline'|trans" in set_line
