"""Конструкторы плагина принимают абстрактный маршрут Shopware, а не конкретный класс.

Сервисы маршрутов Shopware декорированы, и контейнер передаёт в конструктор декоратор,
а не конкретный класс: сборка контейнера падает, если тип — конкретный `*Route`.
Поэтому тип в конструкторе — только `Abstract*Route`.
"""

import re
from pathlib import Path

SRC = Path(__file__).resolve().parents[2] / "shopware/custom/plugins/HollywoolPerf/src"
CONCRETE = re.compile(r"^use Shopware\\Core\\[\w\\]+\\SalesChannel\\[\w\\]*\\(?!Abstract)(\w+Route);", re.M)


def test_no_concrete_store_api_route_is_imported_for_injection():
    hits = [f"{p.relative_to(SRC)}: {m}" for p in SRC.rglob("*.php") for m in CONCRETE.findall(p.read_text(encoding="utf-8"))]
    assert not hits, "внедряй Abstract*Route (сервис декорирован): " + "; ".join(hits)
