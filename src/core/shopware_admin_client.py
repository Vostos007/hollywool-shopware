"""Структурный тип синхронного Admin API клиента Shopware.

Тело клиента живёт в точке входа shopctl: по ADR-030 (принцип A) этот путь
есть интерфейс, его знают 54 вызывающих, и он не переезжает. Но метаданные сборки
пакуют в колесо только `["src"]`, поэтому модуль `src/`, импортирующий скриптовый слой,
ломается в установленном пакете — это и стережёт гейт
`tests/architecture/test_src_never_imports_scripts.py`.

Протокол разрывает узел: `src/` объявляет, ЧТО ему нужно от клиента, а КТО его
строит — забота вызывающего из `scripts/`, где конструирование разрешено и где
живёт защита `ensure_live_api_base`.

Второй, асинхронный клиент проекта (middleware plus H)
этому типу намеренно НЕ соответствует: у него `httpx.AsyncClient` и корутины.
Несовместимость здесь — свойство, а не недостаток: подмена одного клиента другим
обязана быть видимой ошибкой, а не тихой.

Объявлены ровно пять имён — те, что действительно зовут библиотеки `src/`.
Замер 05.09: `base`, `post`, `patch`, `delete`, `search`. `get` не зовёт никто.
"""

from __future__ import annotations

from typing import Any, Protocol

import requests


class AdminClient(Protocol):
    """Синхронный клиент Admin API. Сигнатуры дословны по shopctl client."""

    @property
    def base(self) -> str: ...

    def post(
        self,
        path: str,
        json: Any = None,
        data: bytes | None = None,
        headers: dict[str, str] | None = None,
        params: dict[str, str] | None = None,
    ) -> requests.Response: ...

    def patch(self, path: str, json: Any = None) -> requests.Response: ...

    def delete(self, path: str) -> requests.Response: ...

    def search(
        self,
        entity: str,
        body: dict[str, Any],
        headers: dict[str, str] | None = None,
    ) -> list[dict[str, Any]]: ...
