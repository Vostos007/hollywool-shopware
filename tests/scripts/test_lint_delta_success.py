"""Ensure lint delta ignores Ruff's success banner without hiding violations."""

import os
import subprocess
from pathlib import Path

import pytest

SCRIPT = Path(__file__).resolve().parents[2] / "scripts/lint_delta.sh"


@pytest.mark.parametrize("clean, expected", [(True, 0), (False, 1)])
def test_ruff_success_banner(tmp_path, clean, expected):
    subprocess.run(["git", "init", "-q", str(tmp_path)], check=True)
    subprocess.run(["git", "-C", str(tmp_path), "config", "user.name", "Test"], check=True)
    subprocess.run(["git", "-C", str(tmp_path), "config", "user.email", "test@example.invalid"], check=True)
    file = tmp_path / "example.py"
    file.write_text("old\n")
    subprocess.run(["git", "-C", str(tmp_path), "add", "example.py"], check=True)
    subprocess.run(["git", "-C", str(tmp_path), "commit", "-qm", "base"], check=True)
    file.write_text("new\n")
    bin_dir = tmp_path / "bin"
    bin_dir.mkdir()
    ruff = bin_dir / "ruff"
    after = "All checks passed!" if clean else "example.py:1:1: F401 unused"
    before = "example.py:1:1: F401 unused" if clean else "All checks passed!"
    ruff.write_text(f'#!/bin/sh\ncase "$*" in *stdin-filename*) echo "{before}";; '
                    f'*) echo "{after}";; esac\n')
    ruff.chmod(0o755)
    env = {**os.environ, "PATH": f"{bin_dir}{os.pathsep}{os.environ['PATH']}"}
    result = subprocess.run(["bash", str(SCRIPT), "example.py"], cwd=tmp_path,
                            env=env, capture_output=True, text=True)
    assert result.returncode == expected, result.stdout
