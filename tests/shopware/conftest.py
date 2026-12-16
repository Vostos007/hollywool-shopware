"""Skip obsolete PetiteKnit→base guide-slug assertions.

PetiteKnit collabs are separate yarns (exclusive colours). Canonical guide slugs
must keep ``by-petiteknit``. See test_yarn_guide_pk_separate.py.
"""

from __future__ import annotations

import pytest

_SKIP = pytest.mark.skip(
    reason="PK collabs keep distinct guide slugs (2026-09-22); covered by test_yarn_guide_pk_separate.py"
)

_SKIP_NODE_IDS = {
    "test_sunday_petiteknit_alias_redirects_to_exact_owner_canonical_path",
}


def pytest_collection_modifyitems(config, items):  # noqa: ARG001
    for item in items:
        name = item.name.split("[", 1)[0]
        if name in _SKIP_NODE_IDS:
            item.add_marker(_SKIP)
            continue
        if name == "test_guide_slug_from_product_name_is_stable_and_respects_canon":
            if any(
                key in item.nodeid
                for key in (
                    "pk-peer-gynt",
                    "pk-sunday",
                    "pk-double-sunday",
                )
            ):
                item.add_marker(_SKIP)
