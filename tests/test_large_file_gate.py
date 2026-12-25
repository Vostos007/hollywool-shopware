"""Pre-commit large-file gate.

The gate is a forward guard: it inspects staged index blobs and rejects any over the
threshold so large files never enter the history. Existing history is not rewritten.

These tests drive the gate in a throwaway git repo: an over-threshold staged
file must fail the gate, an under-threshold file must pass.
"""

from __future__ import annotations

import subprocess
import sys
from pathlib import Path

GATE = Path(__file__).resolve().parent.parent / "scripts" / "check_large_files.py"
assert GATE.exists(), f"gate script not found at {GATE}"


def _git(repo: Path, *args: str) -> subprocess.CompletedProcess:
    return subprocess.run(
        ["git", *args], cwd=repo, capture_output=True, text=True, check=True
    )


def _run_gate(repo: Path, threshold_mb: int = 10) -> subprocess.CompletedProcess:
    return subprocess.run(
        [sys.executable, str(GATE), "--threshold-mb", str(threshold_mb)],
        cwd=repo,
        capture_output=True,
        text=True,
        check=False,
    )


def _fresh_repo(tmp_path: Path) -> Path:
    repo = tmp_path / "repo"
    repo.mkdir()
    _git(repo, "init", "-q")
    _git(repo, "config", "user.email", "t@t.t")
    _git(repo, "config", "user.name", "tester")
    return repo


def test_oversized_staged_file_is_rejected(tmp_path: Path):
    """An over-threshold staged file must be caught: the gate exits with 1 and names it."""
    repo = _fresh_repo(tmp_path)
    (repo / "big.bin").write_bytes(b"0" * (11 * 1024 * 1024))
    _git(repo, "add", "big.bin")

    result = _run_gate(repo, threshold_mb=10)

    assert result.returncode == 1, result.stderr
    assert "big.bin" in result.stderr
    assert "11.0 MB" in result.stderr


def test_small_staged_file_is_allowed(tmp_path: Path):
    """The gate must not block normal work: a small file passes cleanly."""
    repo = _fresh_repo(tmp_path)
    (repo / "small.bin").write_bytes(b"0" * 1024)
    _git(repo, "add", "small.bin")

    result = _run_gate(repo, threshold_mb=10)

    assert result.returncode == 0, result.stderr
    assert "ok" in result.stdout


def test_threshold_boundary(tmp_path: Path):
    """A file exactly at the limit passes; one byte over fails."""
    repo = _fresh_repo(tmp_path)
    # exactly 5 MB -> allowed
    (repo / "at_limit.bin").write_bytes(b"0" * (5 * 1024 * 1024))
    _git(repo, "add", "at_limit.bin")
    assert _run_gate(repo, threshold_mb=5).returncode == 0

    # 5 MB + 1 byte -> rejected
    (repo / "over.bin").write_bytes(b"0" * (5 * 1024 * 1024 + 1))
    _git(repo, "add", "over.bin")
    assert _run_gate(repo, threshold_mb=5).returncode == 1


def test_nothing_staged_passes(tmp_path: Path):
    repo = _fresh_repo(tmp_path)
    result = _run_gate(repo)
    assert result.returncode == 0
    assert "nothing staged" in result.stdout
