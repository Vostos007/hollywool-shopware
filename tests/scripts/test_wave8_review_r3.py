"""Wave 8, Codex review round 3 (06.12.2026): one P1 and one P2, each with a test that fails without its fix.

P1 a guest gets a photo only from the published copy of the work; the privacy revoke is one step under the row lock.
P2 the "in stock" analogue is a concrete sellable variant of the channel: link and price come from it.
"""

from __future__ import annotations

import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolProjects"
SRC = PLUGIN / "src"


def test_revoke_race_and_variant_analogue_run_against_the_stateful_fake() -> None:
    if shutil.which("php") is None:
        pytest.skip("PHP is unavailable")
    done = subprocess.run(["php", str(PLUGIN / "tests/Unit/ProjectStoreRound3SelfTest.php")], capture_output=True, text=True, timeout=60, check=False)
    assert done.returncode == 0, done.stderr or done.stdout


def test_guest_decision_does_not_read_photo_flags() -> None:
    store = (SRC / "Service/ProjectStore.php").read_text("utf-8")
    assert "is_published" not in store.replace("`is_published`", "is_published").split("function photoFile")[1].split("// --- reactions")[0]
    # Nothing writes the per-photo published flag any more: the copy is the only truth.
    assert "SET `is_published`" not in store


def test_revoke_takes_the_lock_before_changing_the_flag() -> None:
    store = (SRC / "Service/ProjectStore.php").read_text("utf-8")
    for name in ("function setPhotoPublic", "function setUpdatePublic"):
        body = store[store.index(name) : store.index(name) + 1400]
        assert body.index("transactional(") < body.index("lockRevisions(") < body.index("SET `is_public`"), name


def test_subscriber_hands_the_variant_over_not_the_parent() -> None:
    sub = (SRC / "Storefront/Subscriber/RestockAnalogsSubscriber.php").read_text("utf-8")
    assert "$variants[$parentId] = $variant" in sub and "sellableVariants(" in sub
    assert "sellableFamilies" not in sub
