"""HollywoolExport StreamingProductExportFileHandler: runtime + DI gates.

Covers the coordinator checklist for the feed-variants-1010 memory fix:
byte equality, streaming (no whole-file read), >64MB at 512M with metrics,
negative mutation turning red, failure semantics, DI routing through the
decorator. The PHP harness is standalone (no Shopware vendor needed).
"""

from __future__ import annotations

import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).resolve().parent / "export_append_streaming_runtime.php"
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolExport"
PLUGIN_FILES = [
    PLUGIN / "composer.json",
    PLUGIN / "src/HollywoolExport.php",
    PLUGIN / "src/Service/StreamingProductExportFileHandler.php",
    PLUGIN / "src/Resources/config/services.xml",
]


def _php() -> str:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail(
                "CI prerequisite missing: native PHP is required for the export streaming harness"
            )
        pytest.skip("NOT RUN: native PHP is unavailable; CI must execute the streaming harness")
    return php


def _run(runtime_args: list[str]) -> str:
    result = subprocess.run(
        ["php", "-d", "memory_limit=512M", str(RUNTIME), *runtime_args],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=False,
        timeout=300,
    )
    assert result.returncode == 0, result.stderr or result.stdout
    assert result.stdout.strip().endswith("ok"), result.stdout
    return result.stdout


def test_export_append_streaming_runtime_gates() -> None:
    out = _run([])
    # The harness prints each gate; make sure the key ones actually ran.
    for marker in (
        "ok: equality[append_existing]",
        "ok: equality[finalize_basic]",
        "ok: append never calls read()",
        "metric: big64",
        "ok: append torn-write keeps PREVIOUS valid XML byte-identical",
        "ok: append commit-failure keeps PREVIOUS valid XML byte-identical",
        "ok: finalize commit-failure keeps PREVIOUS valid final byte-identical",
        "ok: finalize retry after delete-failure succeeds (idempotent)",
        "ok: decorates targets the CONCRETE core handler id, not the interface",
        "ok: decorator writes to the SAME filesystem as the core handler",
        "ok: interface alias points at the decorated concrete id (interface adapter)",
    ):
        assert marker in out, f"missing gate output: {marker}\n{out}"


def test_export_append_big_file_metrics_at_512m() -> None:
    out = _run([])
    metric_line = next((l for l in out.splitlines() if l.startswith("metric: big64")), None)
    assert metric_line, out
    peak = float(metric_line.split("peak=")[1].split("MiB")[0])
    file_size = float(metric_line.split("(file=")[1].split("MiB")[0])
    read_calls = int(metric_line.split("read_calls=")[1].split()[0].rstrip())
    assert file_size > 64.0, f"expected >64MB file, got {file_size}MiB"
    # Constant-memory proof: peak must stay far below the file size at 512M.
    assert peak < 16.0, f"peak {peak}MiB for a {file_size}MiB file is not streaming"
    assert read_calls == 0, "append must not read the whole file"


def test_export_append_negative_mutation_turns_gate_red() -> None:
    out = _run(["--mutate"])
    assert "ok: mutation actually applied" in out
    assert "ok: negative mutation (dropped prefix) turns the byte-equality gate RED" in out


def test_export_plugin_scope_is_exact() -> None:
    """Only the four coordinator-approved plugin files exist; no perf/promo bleed."""
    actual = sorted(p for p in PLUGIN.rglob("*") if p.is_file())
    assert actual == sorted(PLUGIN_FILES), f"unexpected plugin files: {actual}"
    for path in PLUGIN_FILES:
        text = path.read_text(encoding="utf-8")
        assert "HollywoolPerf" not in text, f"{path} references HollywoolPerf"
        assert "promo" not in text.lower(), f"{path} references promo"
