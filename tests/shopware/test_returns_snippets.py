"""Snippets hollywool.returns.* : 8 файлов, пары побайтно одинаковы, нет дублей, ключи config.xml."""

from __future__ import annotations

import json
import re
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
SNIP = PLUGIN / "Resources/snippet"
PAIRS = [("de-DE", "de"), ("en-GB", "en"), ("fr-FR", "fr"), ("ru-RU", "ru")]
REQUIRED = [
    "title", "intro", "steps", "find", "type", "reason", "note", "quantity", "digitalNote", "unknownWarehouse",
    "shipping.costNote", "photoHint", "addressHint", "confirm", "done", "status", "mail.sent", "mail.notSentYet",
    "mail.inFlight", "mail.exhausted", "account", "footer.returnsLink", "footer.withdrawLink", "withdraw", "resend",
    "error.rateLimited", "error.rejected_withdrawal_daily", "electronicNote",
]


def _dup_free(pairs: list[tuple[str, object]]) -> dict:
    keys = [k for k, _ in pairs]
    dupes = {k for k in keys if keys.count(k) > 1}
    if dupes:
        raise ValueError(f"duplicate keys {dupes}")
    return dict(pairs)


def _returns_block(path: Path) -> dict:
    text = path.read_text(encoding="utf-8")
    data = json.loads(text)
    block = data["hollywool"]["returns"]
    # the returns subtree itself must be duplicate-free (other parts of the files carry old duplicates, BL-7e2124c0)
    start = text.index('"returns"')
    decoder = json.JSONDecoder(object_pairs_hook=_dup_free)
    brace = text.index("{", start)
    obj, _ = decoder.raw_decode(text[brace:])
    assert obj == block
    return block


def _dig(block: dict, dotted: str):
    cur = block
    for part in dotted.split("."):
        assert isinstance(cur, dict) and part in cur, f"missing key {dotted}"
        cur = cur[part]
    return cur


@pytest.mark.parametrize("pair", PAIRS)
def test_pairs_are_byte_identical(pair: tuple[str, str]) -> None:
    a, b = (SNIP / f"storefront.{x}.json" for x in pair)
    assert a.read_bytes() == b.read_bytes()


@pytest.mark.parametrize("locale", [p[0] for p in PAIRS])
def test_required_keys_present_and_non_empty(locale: str) -> None:
    block = _returns_block(SNIP / f"storefront.{locale}.json")
    for key in REQUIRED:
        value = _dig(block, key)
        assert value not in ("", None, {}), key
    for status in ("submitted", "address_sent", "received", "closed", "rejected", "legend"):
        assert _dig(block, f"status.{status}")


@pytest.mark.parametrize("locale", [p[0] for p in PAIRS])
def test_no_forbidden_dashes_and_no_markup(locale: str) -> None:
    text = json.dumps(_returns_block(SNIP / f"storefront.{locale}.json"), ensure_ascii=False)
    assert "—" not in text and "–" not in text, "humaniser: no em/en dash between words"
    assert "<script" not in text.lower()


def test_withdraw_button_is_in_snippet_on_four_languages() -> None:
    texts = {loc: _dig(_returns_block(SNIP / f"storefront.{loc}.json"), "withdraw.button") for loc, _ in PAIRS}
    assert "widerrufen" in texts["de-DE"].lower()
    assert "withdraw" in texts["en-GB"].lower()
    assert len(set(texts.values())) == 4


def test_keys_identical_across_languages() -> None:
    def flat(d: dict, prefix: str = "") -> set[str]:
        out: set[str] = set()
        for k, v in d.items():
            out |= flat(v, f"{prefix}{k}.") if isinstance(v, dict) else {f"{prefix}{k}"}
        return out

    sets = {loc: flat(_returns_block(SNIP / f"storefront.{loc}.json")) for loc, _ in PAIRS}
    base = sets["de-DE"]
    for loc, keys in sets.items():
        assert keys == base, f"{loc} differs: {keys ^ base}"


def test_config_xml_has_the_four_return_keys() -> None:
    xml = (PLUGIN / "Resources/config/config.xml").read_text(encoding="utf-8")
    for name in ("returnsEnabled", "returnsPreviewEmails", "returnsCopyEmail", "returnsFpmTerminateSeconds"):
        assert f"<name>{name}</name>" in xml, name
    enabled = re.search(r"<name>returnsEnabled</name>.*?</input-field>", xml, re.S)
    # Owner 06.12: returns ship switched on; the flag stays as the emergency switch.
    assert enabled and "<defaultValue>true</defaultValue>" in enabled.group(0)
    copy = re.search(r"<name>returnsCopyEmail</name>.*?</input-field>", xml, re.S)
    assert copy and "info@hollywool.eu" in copy.group(0)
    fpm = re.search(r"<name>returnsFpmTerminateSeconds</name>.*?</input-field>", xml, re.S)
    assert fpm and "<defaultValue>0</defaultValue>" in fpm.group(0)
