#!/usr/bin/env python3
"""Реестр версий инструментов парка: check / update.

Только стандартная библиотека. Реестр — tool fleet (плоский список,
разбирается своим маленьким читателем, PyYAML не нужен).

    python3 scripts/tool_fleet.py check [--json] [--fail-on-stale]
    python3 scripts/tool_fleet.py update [--apply]

``check`` только читает реестры npm/GitHub/PyPI; отказ сети — «неизвестно», rc 0.
``update`` без ``--apply`` ничего не выполняет; при ``--apply`` трогает только
``policy: auto`` и после каждой команды перечитывает версию.
"""

from __future__ import annotations

import argparse
import json
import re
import subprocess
import sys
import urllib.request
from pathlib import Path
from typing import Any

REPO = Path(__file__).resolve().parent.parent
REGISTRY = REPO / "config" / "tool_fleet.yaml"
TIMEOUT = 10
VERSION_RE = re.compile(r"\d+(?:\.\d+)+")


# ---------------------------------------------------------------- реестр


def parse_registry(text: str) -> list[dict[str, Any]]:
    """Плоский список записей ``- name: …``; значения — скаляры. Комментарии и пустые — мимо."""
    tools: list[dict[str, Any]] = []
    cur: dict[str, Any] | None = None
    for raw in text.splitlines():
        line = raw.strip()
        if not line or line.startswith("#"):
            continue
        if line.startswith("-"):
            line = line[1:].strip()
            cur = {}
            tools.append(cur)
            if not line:
                continue
        if cur is None:
            continue
        key, sep, val = line.partition(":")
        if not sep:
            continue
        val = val.strip()
        if val and val[0] == val[-1] and val[0] in "\"'" and len(val) > 1:
            val = val[1:-1]
        cur[key.strip()] = None if val in ("", "null", "~") else val
    return tools


def load_registry(path: Path | str = REGISTRY) -> list[dict[str, Any]]:
    return parse_registry(Path(path).read_text(encoding="utf-8"))


# ---------------------------------------------------------------- версии


def parse_version(text: str | None) -> tuple[int, ...] | None:
    """Первое числовое `x.y[.z]` в тексте: ``v0.9.0``, ``herdr 0.9.0``, ``0.85.1``."""
    if not text:
        return None
    m = VERSION_RE.search(text)
    if not m:
        return None
    return tuple(int(part) for part in m.group(0).split("."))


def fmt_version(v: tuple[int, ...] | None) -> str | None:
    return ".".join(str(p) for p in v) if v else None


def is_stale(installed: tuple[int, ...] | None, latest: tuple[int, ...] | None) -> bool | None:
    if installed is None or latest is None:
        return None
    return latest > installed


# ---------------------------------------------------------------- команды


def get_installed(cmd: str | None) -> tuple[tuple[int, ...] | None, str]:
    if not cmd:
        return None, ""
    try:
        res = subprocess.run(
            cmd,
            shell=True,
            capture_output=True,
            text=True,
            timeout=30,
            check=False,
        )
    except Exception as exc:
        return None, f"ошибка запуска: {type(exc).__name__}"
    return parse_version(res.stdout), res.stdout


# ---------------------------------------------------------------- сеть


def _url_json(url: str) -> Any:
    req = urllib.request.Request(url, headers={"User-Agent": "tool-fleet/1.0"})
    with urllib.request.urlopen(req, timeout=TIMEOUT) as resp:
        return json.loads(resp.read().decode("utf-8"))


def latest_version(source: str | None) -> tuple[tuple[int, ...] | None, str | None]:
    """(версия | None, причина | None). Любой отказ → «неизвестно», не исключение."""
    if not source:
        return None, "нет источника"
    kind, _, ref = source.partition(":")
    if not ref:
        return None, f"источник не распознан: {source}"
    try:
        if kind == "npm":
            data = _url_json(f"https://registry.npmjs.org/{ref}/latest")
            raw = data.get("version")
        elif kind == "github":
            data = _url_json(f"https://api.github.com/repos/{ref}/releases/latest")
            raw = data.get("tag_name")
        elif kind == "pypi":
            data = _url_json(f"https://pypi.org/pypi/{ref}/json")
            raw = (data.get("info") or {}).get("version")
        elif kind == "cmd":
            res = subprocess.run(
                ref,
                shell=True,
                capture_output=True,
                text=True,
                timeout=TIMEOUT,
                check=False,
            )
            if res.returncode != 0:
                return None, f"неизвестно (ошибка команды: код {res.returncode})"
            raw = res.stdout
        else:
            return None, f"неизвестный источник: {kind}"
    except Exception as exc:
        return None, f"неизвестно (отказ сети: {type(exc).__name__})"
    return parse_version(raw), None


# ---------------------------------------------------------------- check


def check_tools(registry: list[dict[str, Any]]) -> list[dict[str, Any]]:
    rows: list[dict[str, Any]] = []
    for tool in registry:
        installed, _ = get_installed(tool.get("installed"))
        latest = None
        note = None
        if tool.get("latest"):
            latest, note = latest_version(tool["latest"])
        stale = is_stale(installed, latest)
        if installed is None:
            note = note or "версия не читается"
        rows.append(
            {
                "name": tool.get("name"),
                "installed": fmt_version(installed),
                "latest": fmt_version(latest),
                "policy": tool.get("policy"),
                "stale": stale,
                "note": note,
            }
        )
    return rows


def print_table(rows: list[dict[str, Any]]) -> None:
    headers = ["инструмент", "стоит", "последняя", "политика", "отстал?"]
    table = []
    for r in rows:
        mark = "неизвестно" if r["stale"] is None else ("ДА" if r["stale"] else "нет")
        table.append(
            [
                r["name"] or "?",
                r["installed"] or "неизвестно",
                r["latest"] or "неизвестно",
                r["policy"] or "?",
                mark,
            ]
        )
    widths = [
        max(len(h), *(len(row[i]) for row in table)) if table else len(h)
        for i, h in enumerate(headers)
    ]
    print(" | ".join(h.ljust(widths[i]) for i, h in enumerate(headers)))
    for row in table:
        print(" | ".join(cell.ljust(widths[i]) for i, cell in enumerate(row)))


# ---------------------------------------------------------------- update


def run_updates(registry: list[dict[str, Any]], apply: bool) -> tuple[list[str], int]:
    lines: list[str] = []
    errors = 0
    for tool in registry:
        name = tool.get("name") or "?"
        if tool.get("policy") != "auto":
            lines.append(f"{name}: manual — ждёт владельца")
            continue
        cmd = tool.get("update")
        if not cmd:
            lines.append(f"{name}: нет команды обновления — ждёт владельца")
            continue
        before, _ = get_installed(tool.get("installed"))
        # свежий инструмент не трогаем: команда обновления ничего не даст,
        # а «версия не выросла» была бы ложной ошибкой (живой прогон 13.09)
        if tool.get("latest"):
            latest, _ = latest_version(tool["latest"])
            if is_stale(before, latest) is False:
                lines.append(f"{name}: уже свежий ({fmt_version(before)})")
                continue
        if not apply:
            lines.append(f"{name}: выполнил бы: {cmd}")
            continue
        try:
            res = subprocess.run(
                cmd,
                shell=True,
                capture_output=True,
                text=True,
                timeout=600,
                check=False,
            )
            rc = res.returncode
        except Exception as exc:
            lines.append(f"{name}: ОШИБКА — {type(exc).__name__}: {exc}")
            errors += 1
            continue
        after, _ = get_installed(tool.get("installed"))
        if rc != 0:
            lines.append(f"{name}: ОШИБКА — команда вернула код {rc}")
            errors += 1
        elif before is not None and after is not None and after <= before:
            lines.append(f"{name}: ОШИБКА — версия не выросла ({fmt_version(after)})")
            errors += 1
        else:
            lines.append(f"{name}: обновлён {fmt_version(before)} -> {fmt_version(after)}")
    return lines, errors


# ---------------------------------------------------------------- CLI


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(prog="tool_fleet.py")
    sub = parser.add_subparsers(dest="mode")
    chk = sub.add_parser("check")
    chk.add_argument("--json", action="store_true")
    chk.add_argument("--fail-on-stale", action="store_true")
    upd = sub.add_parser("update")
    upd.add_argument("--apply", action="store_true")
    args = parser.parse_args(argv)

    registry = load_registry()

    if args.mode == "update":
        lines, errors = run_updates(registry, apply=args.apply)
        for line in lines:
            print(line)
        return 1 if errors else 0

    rows = check_tools(registry)
    if getattr(args, "json", False):
        print(json.dumps(rows, ensure_ascii=False, indent=2))
    else:
        print_table(rows)
    if getattr(args, "fail_on_stale", False) and any(r["stale"] is True for r in rows):
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
