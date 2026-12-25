"""Import-order isolation for tests/scripts (the scripts/integrations mine).

Test modules in this directory load helper scripts by inserting ``scripts/``
into ``sys.path``. That entry is session-global and shadows the ROOT
``integrations`` package: once ``scripts/`` reaches the front of the path,
``import integrations.ravelry`` resolves to ``scripts/integrations`` (which has
no ``ravelry`` submodule) and every ``tests/integrations`` module collected
later in the same pytest session dies with ModuleNotFoundError.

This conftest is imported before any tests/scripts module, so pinning the root
``integrations`` package here wins the race: a top-level package already in
``sys.modules`` is never re-resolved through ``sys.path``, no matter which
tests/scripts module inserts ``scripts/`` afterwards.
"""
import importlib

import integrations  # noqa: F401  pins the ROOT package before scripts/ can shadow it

# Фикстуры склада и i18n живут в закрытом conftest_private.py рядом. В открытой копии его
# нет, и тесты идут без них; в закрытом репозитории они действуют на тот же каталог, что и
# раньше. Только его отсутствие молча пропускается: любая другая ошибка импорта — настоящая.
# Имя берётся строкой, чтобы открытый файл не ссылался на закрытый модуль статически.
try:
    _private = importlib.import_module("conftest_private")
except ModuleNotFoundError as exc:
    if exc.name != "conftest_private":
        raise
else:
    _isolate_tracking_lock = _private._isolate_tracking_lock
    _isolate_i18n_daily_budget = _private._isolate_i18n_daily_budget
