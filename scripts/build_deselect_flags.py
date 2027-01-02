#!/usr/bin/env python3
"""Валидируй реестр исключений и собери из него pytest-флаги.

Юнит-гейт CI не держит исключения в себе:
этот скрипт читает tests/deselect_ledger.yaml и пишет shell-файл с массивом
``DESELECT_FLAGS``, который шаг pytest подключает через ``. <file>`` и
передаёт pytest как ``"${DESELECT_FLAGS[@]}"``.

Порядок обязателен: сначала валидация, потом генерация (возврат #591, P1:
реестр не может применяться непроверенным). При провале валидации прогон
падает закрыто — файл флагов не записывается вовсе:

0. сторож общего venv: editable-ссылка ``_editable_impl_hollywool_middleware``
   в purelib активного интерпретатора указывает на живой каталог проекта с
   ``pyproject.toml``; мёртвая ссылка (помеха 13.09) закрывает прогон кодом 1;

1. структурная валидация: все поля записей заполнены (selector, kind, date,
   reason, deadline, owner); kind — ``deselect`` (селектор одного теста, с
   ``::``) или ``ignore`` (файл .py целиком, без ``::``) и согласован с
   формой селектора; селекторы уникальны; файл по пути селектора существует;
   необязательное поле ``environments`` (список из self-hosted /
   github-hosted) ограничивает запись перечисленными средами раннера —
   флаги генерируются из записей активной среды (``--environment``);
2. точное разрешение селектора: сухой сбор ``pytest --collect-only`` с
   сгенерированными флагами — tests/conftest.py красит селектор, который не
   звал ровно один собранный тест (устаревший или префиксный), и этот шаг
   падает вместе с ним. Сухой сбор проходит ВСЕ записи реестра, включая
   записи чужой среды: устаревший облачный селектор не может тихо гнить.

Только после обеих стадий пишется итоговый shell-файл. Каким флагом стать
записи, говорит её поле ``kind`` — генератор не гадает по строке селектора.
"""

from __future__ import annotations

import argparse
import os
import subprocess
import sys
import sysconfig
from pathlib import Path

import yaml

REPO_ROOT = Path(__file__).resolve().parents[1]
KINDS = ("deselect", "ignore")
REQUIRED_FIELDS = ("selector", "kind", "date", "reason", "deadline", "owner")
# Среды раннеров гейта (значения runner.environment в GitHub Actions).
# Запись с environments применяется только в перечисленных средах; без поля —
# во всех. Нужно для исключений, легитимных только в облаке ubuntu-latest
# (09.11: самотест MailKill и coreutils <9.5) — на своих раннерах тест идёт.
ENVIRONMENTS = ("self-hosted", "github-hosted")
EDITABLE_PTH = "_editable_impl_hollywool_middleware.pth"


def venv_guard_problem(purelib: Path) -> str | None:
    """Сторож общего venv (помеха 13.09).

    ``uv sync``/``uv run`` из дерева полосы считает проектом своё дерево и
    переписывает editable-ссылку общего venv главного чекаута; после снятия
    дерева полосы ``import src`` в дочерних процессах тестов падает двадцатью
    ложными красными. Ссылка обязана указывать на живой каталог проекта.

    Файл с таким именем создаёт uv; CI ставит проект ``pip install -e`` и файла
    не имеет — там сторож молчит и прогон идёт дальше.
    """
    pth = purelib / EDITABLE_PTH
    if not pth.is_file():
        return None
    targets = [
        line.strip()
        for line in pth.read_text(encoding="utf-8").splitlines()
        if line.strip() and not line.strip().startswith("import ")
    ]
    for target in targets:
        root = Path(target)
        if root.is_dir() and (root / "pyproject.toml").is_file():
            return None
    # purelib = <чекут>/.venv/lib/pythonX.Y/site-packages
    venv_root = purelib.parent.parent.parent
    checkout = venv_root.parent
    listed = ", ".join(targets) or "<пусто>"
    return (
        f"venv-помеха: {pth} указывает на {listed} — это не живой каталог проекта "
        "с pyproject.toml. Общий venv переписан uv sync/uv run из чужого дерева "
        f"(помеха 13.09). Лечение: из главного чекаута «{checkout}» выполнить "
        "uv sync --frozen --all-extras. Прогон закрыт, чтобы не собирать ложные "
        "красные."
    )


def _entry_problems(index: int, entry: dict, repo_root: Path) -> list[str]:
    selector = str(entry.get("selector") or "").strip()
    kind = str(entry.get("kind") or "").strip()
    label = f"#{index} {selector or '<нет селектора>'}"

    problems = [
        f"{label}: пустое поле {field}"
        for field in REQUIRED_FIELDS
        if not str(entry.get(field) or "").strip()
    ]

    if kind not in KINDS:
        problems.append(f"{label}: kind обязан быть deselect или ignore, получено {kind!r}")
    elif kind == "deselect" and "::" not in selector:
        problems.append(f"{label}: kind: deselect требует селектор одного теста с '::'")
    elif kind == "ignore" and "::" in selector:
        problems.append(f"{label}: kind: ignore требует путь к файлу .py без '::'")

    environments = entry.get("environments")
    if environments is not None:
        if not isinstance(environments, list) or not environments:
            problems.append(
                f"{label}: environments обязан быть непустым списком из "
                f"{ENVIRONMENTS}, получено {environments!r}"
            )
        else:
            unknown = sorted({str(e) for e in environments if str(e) not in ENVIRONMENTS})
            if unknown:
                problems.append(
                    f"{label}: неизвестные среды {unknown} — допустимы только {ENVIRONMENTS}: "
                    "опечатка молча применила бы запись не в той среде"
                )

    path_part = selector.split("::", 1)[0]
    if path_part and not (repo_root / path_part).is_file():
        problems.append(f"{label}: файла не существует — {path_part}")
    return problems


def structural_problems(data: object, repo_root: Path) -> list[str]:
    if not isinstance(data, dict):
        return ["реестр должен быть отображением верхнего уровня"]
    entries = data.get("entries")
    if not isinstance(entries, list):
        return ["реестр должен содержать список entries"]

    problems: list[str] = []
    first_seen: dict[str, int] = {}
    for index, entry in enumerate(entries, start=1):
        if not isinstance(entry, dict):
            problems.append(f"#{index}: запись не отображение")
            continue
        problems.extend(_entry_problems(index, entry, repo_root))
        selector = str(entry.get("selector") or "").strip()
        if not selector:
            continue
        if selector in first_seen:
            duplicate_of = first_seen[selector]
            problems.append(f"#{index} {selector}: дубликат селектора записи #{duplicate_of}")
        else:
            first_seen[selector] = index
    return problems


def present_entries(entries: list, repo_root: Path) -> tuple[list, list[str]]:
    """Записи, файл селектора которых есть в дереве, и селекторы пропущенных."""
    kept: list = []
    absent: list[str] = []
    for entry in entries:
        selector = str(entry.get("selector") or "").strip() if isinstance(entry, dict) else ""
        path = selector.split("::", 1)[0]
        if path and not (repo_root / path).is_file():
            absent.append(selector)
        else:
            kept.append(entry)
    return kept, absent


def flags_args(entries: list[dict]) -> list[str]:
    """Флаги как argv для subprocess (без shell-кавычек)."""
    flags: list[str] = []
    for entry in entries:
        selector = str(entry.get("selector") or "").strip()
        if str(entry.get("kind") or "").strip() == "ignore":
            flags.append(f"--ignore={selector}")
        else:
            flags.extend(["--deselect", selector])
    return flags


def active_entries(entries: list[dict], environment: str) -> list[dict]:
    """Записи, применяемые в данной среде раннера.

    Запись без поля environments действует во всех средах; запись со списком
    сред — только в перечисленных. Сухой сбор (collection_check) прогоняет
    ВСЕ записи: селектор обязан звать ровно один тест в любой среде,
    устаревший облачный селектор не может тихо гнить на своих раннерах.
    """
    if environment not in ENVIRONMENTS:
        raise SystemExit(f"неизвестная среда раннера: {environment!r} (допустимы {ENVIRONMENTS})")
    return [
        entry
        for entry in entries
        if not isinstance(entry.get("environments"), list)
        or environment in [str(item) for item in entry["environments"]]
    ]


def flags_shell(entries: list[dict]) -> list[str]:
    """Флаги для shell-массива: каждый селектор в одинарных кавычках."""
    flags: list[str] = []
    for entry in entries:
        selector = str(entry.get("selector") or "").strip()
        if "'" in selector:
            raise SystemExit(f"селектор содержит одинарную кавычку: {selector}")
        if str(entry.get("kind") or "").strip() == "ignore":
            flags.append(f"--ignore='{selector}'")
        else:
            flags.append(f"--deselect='{selector}'")
    return flags


def collection_check(repo_root: Path, args: list[str]) -> subprocess.CompletedProcess[str]:
    """Сухой сбор с флагами: conftest красит не-точный селектор, шаг падает."""
    env = dict(os.environ, PYTEST_ADDOPTS="--no-cov")
    return subprocess.run(
        [
            sys.executable,
            "-m",
            "pytest",
            "-q",
            "tests/",
            "-m",
            "not integration",
            *args,
            "--collect-only",
        ],
        capture_output=True,
        text=True,
        cwd=repo_root,
        env=env,
        check=False,
    )


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("ledger", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument(
        "--environment",
        choices=ENVIRONMENTS,
        default="self-hosted",
        help="среда раннера (runner.environment): записи с environments "
        "применяются только в перечисленных средах (по умолчанию self-hosted, "
        "как в локальном рецепте прогона)",
    )
    parser.add_argument(
        "--skip-absent-files",
        action="store_true",
        help="только для открытой копии репозитория: запись, файла которой в дереве нет, "
        "пропускается с печатью имени (закрытый CI этот флаг не передаёт)",
    )
    args = parser.parse_args(argv)
    if args.ledger.resolve() == args.output.resolve() or (
        args.output.exists() and args.ledger.samefile(args.output)
    ):
        parser.error("output must be a different file from the input ledger")

    guard = venv_guard_problem(Path(sysconfig.get_paths()["purelib"]))
    if guard:
        print(guard)
        return 1

    data = yaml.safe_load(args.ledger.read_text(encoding="utf-8"))
    entries = data.get("entries") or [] if isinstance(data, dict) else []
    if args.skip_absent_files and isinstance(data, dict):
        entries, absent = present_entries(entries, REPO_ROOT)
        for selector in absent:
            print(f"deselect_ledger: файла нет в этом дереве, запись пропущена: {selector}")
        data = {**data, "entries": entries}

    problems = structural_problems(data, REPO_ROOT)
    if problems:
        print(f"deselect_ledger: структурная валидация провалена ({len(problems)}):")
        for problem in problems:
            print(f"  - {problem}")
        print("флаги не сгенерированы — прогон закрыт")
        return 2

    dry_args = flags_args(entries)
    collected = collection_check(REPO_ROOT, dry_args)
    if collected.returncode != 0:
        combined = (collected.stdout + collected.stderr).splitlines()
        reasons = [
            line
            for line in combined
            if "matches no collected test" in line
            or "more than its one intended test" in line
            or line.startswith("ERROR")
        ]
        print("deselect_ledger: сухой сбор с флагами провален (селектор не звал ровно один тест):")
        for line in reasons or combined[-20:]:
            print(f"  {line}")
        print("флаги не сгенерированы — прогон закрыт")
        return 3

    active = active_entries(entries, args.environment)
    lines = [
        "# Сгенерировано scripts/build_deselect_flags.py — не правь руками.",
        "# Источник: tests/deselect_ledger.yaml (валидация прошла до генерации)",
        "DESELECT_FLAGS=(",
        *(f"  {flag}" for flag in flags_shell(active)),
        ")",
    ]
    args.output.write_text("\n".join(lines) + "\n", encoding="utf-8")
    print(
        f"deselect_flags: {len(active)} записей из {len(entries)} "
        f"(environment={args.environment}, валидация+сухой сбор ок) -> {args.output}"
    )
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
