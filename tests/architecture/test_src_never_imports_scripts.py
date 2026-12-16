"""Гейт ADR-030 фазы 4: ни один модуль ``src/`` не импортирует ``scripts.*``.

Колесо собирается только из ``src`` (метаданные hatch-wheel с
``packages = ["src"]``), поэтому импорт
``scripts.*`` изнутри ``src/`` работает в чекауте и падает
``ModuleNotFoundError: scripts`` в установленном пакете. Полный прогон тестов
этого не ловит: в чекауте оба дерева на пути, и зелёный CI пропустил пачку 1
(PR #633) с ровно таким дефектом — он нашёлся только ручным перемером
координатора 04.09, пробой «как из колеса».

Скан ast-овый: текстовый поиск увидел бы упоминание в строке или комментарии и
пропустил бы импорт внутри функции. Направление одностороннее: ``scripts/``
импортировать ``src.*`` можно и нужно — на этом стоят шимы фазы 4.
"""

from __future__ import annotations

import ast
from pathlib import Path

REPO = Path(__file__).resolve().parents[2]
SRC = REPO / "src"


def _scripts_imports(path: Path) -> list[str]:
    tree = ast.parse(path.read_text(encoding="utf-8"))
    try:
        where = path.relative_to(REPO)
    except ValueError:  # файл вне репозитория — так зовёт отрицательный прогон
        where = path
    hits: list[str] = []
    for node in ast.walk(tree):
        if isinstance(node, ast.Import):
            names = [alias.name for alias in node.names]
        elif isinstance(node, ast.ImportFrom) and not node.level:
            names = [node.module or ""]
        else:
            continue
        for name in names:
            if name == "scripts" or name.startswith("scripts."):
                hits.append(f"{where}:{node.lineno}: {name}")
    return hits


def test_src_never_imports_scripts() -> None:
    violations: list[str] = []
    for path in sorted(SRC.rglob("*.py")):
        if "__pycache__" in path.parts:
            continue
        violations.extend(_scripts_imports(path))
    assert not violations, (
        "модуль в src/ импортирует scripts.* — установка из колеса даст "
        "ModuleNotFoundError: scripts. Зависимость переезжает в src/ вместе с "
        "модулем, на старом пути остаётся шим:\n  " + "\n  ".join(violations)
    )


def test_gate_catches_a_planted_violation(tmp_path: Path) -> None:
    """Отрицательный прогон гейта: подложенный импорт обязан быть найден."""
    planted = tmp_path / "planted.py"
    planted.write_text(
        "import os\n"
        "from scripts.shopctl.client import ShopwareClient\n"
        "\n"
        "def f():\n"
        "    import scripts.media_sourcing.pipeline\n",
        encoding="utf-8",
    )
    hits = _scripts_imports(planted)
    assert len(hits) == 2, hits
    assert "scripts.shopctl.client" in hits[0] or "scripts.shopctl.client" in hits[1]
