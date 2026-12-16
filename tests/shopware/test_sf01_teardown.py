"""Unit checks for sf-01 teardown (docker failures must be non-zero)."""

from __future__ import annotations

import subprocess
import uuid
from unittest import mock

from tests.shopware import sf01_teardown


def test_main_returns_nonzero_when_docker_list_fails() -> None:
    run_id = str(uuid.uuid4())

    def fake_run(cmd, **kwargs):
        if cmd[:3] == ["docker", "ps", "-aq"]:
            return subprocess.CompletedProcess(cmd, 1, "", "docker daemon down")
        raise AssertionError(f"unexpected command: {cmd}")

    with mock.patch.object(sf01_teardown.subprocess, "run", side_effect=fake_run):
        assert sf01_teardown.main([run_id]) == 1


def test_main_returns_nonzero_when_docker_inspect_fails() -> None:
    run_id = str(uuid.uuid4())

    def fake_run(cmd, **kwargs):
        if cmd[:3] == ["docker", "ps", "-aq"]:
            return subprocess.CompletedProcess(cmd, 0, "abc123\n", "")
        if cmd[:2] == ["docker", "inspect"]:
            return subprocess.CompletedProcess(cmd, 1, "", "inspect failed")
        raise AssertionError(f"unexpected command: {cmd}")

    with mock.patch.object(sf01_teardown.subprocess, "run", side_effect=fake_run):
        assert sf01_teardown.main([run_id]) == 1


def _fake_docker(run_id: str, calls: list[list[str]], *, final_check_fails: bool = False):
    """Docker with one labeled container, one foreign named volume, one other-run volume."""
    state = {"removed": False}

    def fake_run(cmd, **kwargs):
        calls.append(list(cmd))
        if cmd[:2] == ["docker", "rm"] or cmd[:3] in (
            ["docker", "network", "rm"],
            ["docker", "volume", "rm"],
        ):
            state["removed"] = True
            return subprocess.CompletedProcess(cmd, 0, "", "")
        if cmd[:3] == ["docker", "ps", "-aq"] or cmd[:3] in (
            ["docker", "network", "ls"],
            ["docker", "volume", "ls"],
        ):
            if state["removed"] and final_check_fails:
                return subprocess.CompletedProcess(cmd, 1, "", "daemon unreachable")
            if cmd[:3] == ["docker", "ps", "-aq"] and not state["removed"]:
                return subprocess.CompletedProcess(cmd, 0, "c1\n", "")
            return subprocess.CompletedProcess(cmd, 0, "", "")
        if cmd[:2] == ["docker", "inspect"]:
            return subprocess.CompletedProcess(cmd, 0, f"{run_id}\n", "")
        raise AssertionError(f"unexpected command: {cmd}")

    return fake_run


def test_teardown_never_removes_unlabeled_or_foreign_volumes() -> None:
    run_id = str(uuid.uuid4())
    calls: list[list[str]] = []
    with mock.patch.object(
        sf01_teardown.subprocess, "run", side_effect=_fake_docker(run_id, calls)
    ):
        assert sf01_teardown.main([run_id]) == 0
    removed = [c for c in calls if "rm" in c]
    assert removed == [["docker", "rm", "-f", "-v", "c1"]]


def test_teardown_fails_when_final_check_cannot_reach_docker() -> None:
    run_id = str(uuid.uuid4())
    calls: list[list[str]] = []
    with mock.patch.object(
        sf01_teardown.subprocess,
        "run",
        side_effect=_fake_docker(run_id, calls, final_check_fails=True),
    ):
        assert sf01_teardown.main([run_id]) == 1
