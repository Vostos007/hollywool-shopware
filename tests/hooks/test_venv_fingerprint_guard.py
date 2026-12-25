"""The guard that notices site-packages changing underneath a running suite."""

from __future__ import annotations

from tests.conftest import (
    describe_venv_change,
    installed_distributions,
    venv_fingerprint,
)


def test_fingerprint_is_stable_while_the_environment_stands_still() -> None:
    state = installed_distributions()
    assert state, "the suite interpreter must see at least one installed distribution"
    assert venv_fingerprint(state) == venv_fingerprint(installed_distributions())


def test_fingerprint_moves_when_the_package_set_moves() -> None:
    before = {"pytest": "8.0.0"}
    after = {**before, "arrived-mid-run": "1.0.0"}
    assert venv_fingerprint(before) != venv_fingerprint(after)


def test_unchanged_environment_reports_no_delta() -> None:
    state = {"pytest": "8.0.0", "pluggy": "1.4.0"}
    assert describe_venv_change(state, state) == []


def test_delta_names_added_removed_and_changed_packages() -> None:
    before = {"kept": "1.0", "gone": "2.0", "bumped": "3.0"}
    after = {"kept": "1.0", "new": "0.1", "bumped": "4.0"}
    assert describe_venv_change(before, after) == [
        "added: new==0.1",
        "removed: gone==2.0",
        "changed: bumped==4.0",
    ]


def test_delta_collapses_long_lists_behind_a_counter() -> None:
    before: dict[str, str] = {}
    after = {f"pkg-{index:02d}": "1.0" for index in range(12)}
    lines = describe_venv_change(before, after)
    assert len(lines) == 1
    assert lines[0].startswith("added: pkg-00==1.0")
    assert lines[0].endswith("(+2 more)")
