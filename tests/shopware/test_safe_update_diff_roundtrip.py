"""Ревью-3 P2: дифф артефакта полосы обязан соответствовать ТОЧНЫМ orig/proposed
и восстанавливать proposed байт-в-байт (patch к orig). Иначе применитель
«рекламированного» патча получает не ту версию, которую ревьюили.

Ревью-5 P1 (PR-тред ...191): поставляемый установщик
scripts/server/hollywool_safe_update_v2.sh обязан быть байт-в-байт зеркалом
артефакта proposed — иначе тесты барьера проверяют отключённый от развёртывания
файл, а прод получает старую версию.
"""

import subprocess
from pathlib import Path

import pytest

PROJECT_ROOT = Path(__file__).resolve().parents[2]
ART = PROJECT_ROOT / ".agent/artifacts/task_73e77b70a2a3"
ORIG = ART / "safe-update-v2.orig"
PROPOSED = ART / "safe-update-v2.proposed"
DIFF = ART / "safe-update-v2.diff"
INSTALLER = PROJECT_ROOT / "scripts/server/hollywool_safe_update_v2.sh"


def test_diff_matches_exact_orig_proposed_bytes() -> None:
    """Артефакт diff байт-в-байт равен свежему `diff -u` той же пары —
    устаревший дифф (старый сэмплер, без BG-гейтов) не проходит. Заголовки
    фиксируются --label (без mtime): дифф обязан совпадать байт-в-байт в ЛЮБОМ
    свежем чекауте (красный CI 38093254506: mtime-заголовки зависели от
    рабочего каталога — латентная непортируемость, пойманная чистым чекаутом)."""
    fresh = subprocess.run(
        [
            "diff", "-u",
            "--label", "safe-update-v2.orig",
            "--label", "safe-update-v2.proposed",
            "safe-update-v2.orig", "safe-update-v2.proposed",
        ],
        cwd=ART,
        capture_output=True,
    )
    assert fresh.returncode == 1, "между orig и proposed обязаны быть различия"
    assert DIFF.read_bytes() == fresh.stdout, (
        "safe-update-v2.diff устарел — перегенерируй: "
        "cd .agent/artifacts/task_73e77b70a2a3 && "
        "diff -u --label safe-update-v2.orig --label safe-update-v2.proposed "
        "safe-update-v2.orig safe-update-v2.proposed > safe-update-v2.diff"
    )


def test_patch_roundtrip_reconstructs_proposed_bytes(tmp_path) -> None:
    """Round-trip: применённый к orig дифф восстанавливает proposed байт-в-байт."""
    copy = tmp_path / "orig.sh"
    copy.write_bytes(ORIG.read_bytes())
    out = tmp_path / "reconstructed.sh"
    proc = subprocess.run(
        ["patch", "-s", "-o", str(out), str(copy), str(DIFF)],
        capture_output=True,
        text=True,
    )
    assert proc.returncode == 0, proc.stderr
    assert out.read_bytes() == PROPOSED.read_bytes(), (
        "patch(orig + diff) != proposed — дифф не соответствует паре файлов"
    )


def test_installer_is_exact_proposed_mirror() -> None:
    """Ревью-5 P1 (PR-тред ...191): установщик = proposed байт-в-байт.
    Расхождение означает: правки внесены в артефакт, но установщик остался старым."""
    assert INSTALLER.exists(), f"установщик отсутствует: {INSTALLER}"
    assert INSTALLER.read_bytes() == PROPOSED.read_bytes(), (
        "scripts/server/hollywool_safe_update_v2.sh != артефакт proposed — "
        "перенеси правки: cp артефакт → установщик, перегенерируй diff"
    )
    rc = subprocess.run(["bash", "-n", str(INSTALLER)], capture_output=True, text=True)
    assert rc.returncode == 0, rc.stderr


def test_proposed_and_diff_carry_reviewed_mechanics() -> None:
    """В proposed и в самом диффе присутствует ровно та механика, которую ревьюили
    (реальный сэмплер дренажа, BG-гейты, агрегат restore) — защита от «дифф от
    старой версии» без перечитывания 800 строк."""
    src = PROPOSED.read_text(encoding="utf-8")
    for marker in (
        "/proc/net/unix",
        "must bind exactly bg_dir",
        "steps_failed",
        "BG-PREPARED",
        "switch_ready",
    ):
        assert marker in src, f"в proposed нет {marker!r}"
    diff_text = DIFF.read_text(encoding="utf-8")
    for marker in ("/proc/net/unix", "must bind exactly bg_dir", "steps_failed", "BG-PREPARED"):
        assert marker in diff_text, f"в диффе нет {marker!r} — дифф от старой версии?"
