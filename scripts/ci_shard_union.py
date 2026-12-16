#!/usr/bin/env python3
"""Сверь полный сбор тестов с объединением шардов.

Вход: файл ``pytest --collect-only --collect-ids-out=PATH`` без шарда и по файлу
на каждый шард (текстовый вывод pytest не разбирается). Сравнение по множеству
id и по количеству (с повторами): тест, попавший в два шарда, или потерянный, или лишний даёт код 1 и первые имена.

Коды: 0 совпало; 1 расхождение; 2 отказ (нет маркера, пусто, нет файла, мало шардов).
"""

from __future__ import annotations

import argparse
import sys
from collections import Counter
from pathlib import Path

SHOW = 10
DONE = "# collect-ids-complete"  # тот же маркер пишет tests/conftest.py


def read_ids(path: Path) -> list[str]:
    """id из файла ``--collect-ids-out``: по одному в строке, последняя строка маркер.

    Нет маркера (сборка оборвалась или файл не от этой опции) это отказ
    ``ValueError``, а не пустой набор.
    """
    lines = path.read_text(encoding="utf-8").split("\n")
    if len(lines) < 2 or lines[-2] != DONE or lines[-1] != "":
        raise ValueError(f"в {path} нет маркера завершённой сборки")
    return lines[:-2]


def compare(full: list[str], shards: list[list[str]]) -> list[str]:
    """Список строк-проблем; пустой список значит совпадение."""
    merged = [i for shard in shards for i in shard]
    problems = []
    if len(merged) != len(full):
        problems.append(f"количество: полный набор {len(full)}, шарды вместе {len(merged)}")
    full_count, merged_count = Counter(full), Counter(merged)
    missing = sorted(set(full_count) - set(merged_count))
    extra = sorted(set(merged_count) - set(full_count))
    doubled = sorted(i for i, n in merged_count.items() if n > full_count.get(i, 0) and i in full_count)
    for label, names in (
        ("нет в шардах", missing),
        ("лишнее в шардах", extra),
        ("в нескольких шардах", doubled),
    ):
        if names:
            more = f" (+{len(names) - SHOW} ещё)" if len(names) > SHOW else ""
            problems.append(f"{label} ({len(names)}): {', '.join(names[:SHOW])}{more}")
    return problems


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--full", required=True, type=Path, help="файл --collect-ids-out без шарда")
    parser.add_argument("shards", nargs="+", type=Path, help="файл --collect-ids-out каждого шарда")
    args = parser.parse_args(argv)
    try:
        full = read_ids(args.full)
        shards = [read_ids(p) for p in args.shards]
    except (OSError, ValueError) as exc:
        print(f"отказ: {exc}", file=sys.stderr)
        return 2
    if not full:
        print(f"отказ: в {args.full} нет ни одного test id", file=sys.stderr)
        return 2
    if len(shards) < 2:
        print("отказ: нужно не меньше двух шардов", file=sys.stderr)
        return 2
    if not any(shards):
        print("отказ: ни в одном шарде нет test id", file=sys.stderr)
        return 2
    problems = compare(full, shards)
    if problems:
        print("РАСХОЖДЕНИЕ\n" + "\n".join(problems), file=sys.stderr)
        return 1
    print(f"совпало: {len(full)} тестов, шардов {len(shards)}: {[len(s) for s in shards]}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
