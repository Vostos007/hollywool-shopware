"""Keep the test suite from writing into the repository it is running inside.

Tests build throwaway repositories and drive them with ``subprocess.run(["git", ...],
cwd=<tmp repo>)``. ``cwd`` loses to inherited git environment variables: run the suite
from inside a git hook — pre-commit does exactly that — and ``GIT_INDEX_FILE`` or
``GIT_DIR`` still point at the real checkout, so a fixture's ``git add .`` replaces this
repository's index with ``tracked.txt`` and friends. It happened twice on 2026-08-21:
9161 tracked files became 3, every tool that asks git "what is tracked" answered
confidently and wrongly, and nothing in the logs said why.

Detaching once here covers every test, including the ones written tomorrow.

Second concern: a shared virtualenv can be refreshed while the suite is running.
Subprocess tests then fail for environmental reasons unrelated to the diff under
review. The suite snapshots the installed distribution set at session start, prints
a fingerprint in the header so two runs can be compared without re-running them, and
reports the package delta at session finish.
"""

from __future__ import annotations

import argparse
import contextlib
import hashlib
import importlib.metadata
import json
import os
import re
import sys
from pathlib import Path
from typing import Any

import pytest


def reset_tf_one_store():
    module = sys.modules.get("scripts.tf_one")
    if module is not None:
        store = getattr(module._STORE, "db", None)
        if store is not None:
            store.db.close()
        module._STORE.__dict__.clear()


@pytest.fixture(autouse=True)
def isolate_tf_one_store():
    reset_tf_one_store()
    yield
    reset_tf_one_store()


GIT_ENVIRONMENT = (
    "GIT_DIR",
    "GIT_INDEX_FILE",
    "GIT_WORK_TREE",
    "GIT_COMMON_DIR",
    "GIT_OBJECT_DIRECTORY",
    "GIT_ALTERNATE_OBJECT_DIRECTORIES",
    "GIT_CEILING_DIRECTORIES",
    "GIT_PREFIX",
)


_VENV_STATE_START: dict[str, str] = {}


def installed_distributions() -> dict[str, str]:
    """Mapping of every installed distribution name (lowercased) to its version."""
    state: dict[str, str] = {}
    for distribution in importlib.metadata.distributions():
        name = distribution.metadata.get("Name")
        version = distribution.version
        if name and version:
            state[name.lower()] = version
    return state


def venv_fingerprint(state: dict[str, str]) -> str:
    payload = "\n".join(f"{name}=={state[name]}" for name in sorted(state))
    return hashlib.sha256(payload.encode("utf-8")).hexdigest()[:16]


def describe_venv_change(before: dict[str, str], after: dict[str, str]) -> list[str]:
    added = sorted(name for name in after if name not in before)
    removed = sorted(name for name in before if name not in after)
    changed = sorted(
        name for name, version in after.items() if name in before and before[name] != version
    )
    lines: list[str] = []
    for label, names, source in (
        ("added", added, after),
        ("removed", removed, before),
        ("changed", changed, after),
    ):
        if not names:
            continue
        shown = ", ".join(f"{name}=={source[name]}" for name in names[:10])
        suffix = f" (+{len(names) - 10} more)" if len(names) > 10 else ""
        lines.append(f"{label}: {shown}{suffix}")
    return lines


def pytest_configure(config: pytest.Config) -> None:
    _VENV_STATE_START.clear()
    _VENV_STATE_START.update(installed_distributions())
    getoption = getattr(config, "getoption", None)
    if callable(getoption):
        if not hasattr(config, "workerinput"):
            if not config.pluginmanager.has_plugin("hw_immediate_failure_printer"):
                printer = _ImmediateFailurePrinter()
                config._hw_failure_printer = printer  # type: ignore[attr-defined]
                config.pluginmanager.register(printer, name="hw_immediate_failure_printer")
            rec_file = getoption("nightly_record_passed_file", default=None)
            if rec_file:
                recorder = _NightlyPassedRecorder(Path(rec_file))
                config._hw_nightly_recorder = recorder  # type: ignore[attr-defined]
                config.pluginmanager.register(recorder, name="hw_nightly_passed_recorder")
        if getoption("nightly_skip_passed_file", default=None) or getoption("nightly_record_passed_file", default=None):
            helper = _NightlyCheckpointHelper(config)
            config._hw_nightly_helper = helper  # type: ignore[attr-defined]
            config.pluginmanager.register(helper, name="hw_nightly_checkpoint_helper")


def pytest_unconfigure(config: pytest.Config) -> None:
    helper = getattr(config, "_hw_nightly_helper", None)
    if helper is not None:
        config.pluginmanager.unregister(helper)
        config._hw_nightly_helper = None  # type: ignore[attr-defined]
    recorder = getattr(config, "_hw_nightly_recorder", None)
    if recorder is not None:
        config.pluginmanager.unregister(recorder)
        recorder.close()
        config._hw_nightly_recorder = None  # type: ignore[attr-defined]
    printer = getattr(config, "_hw_failure_printer", None)
    if printer is not None:
        config.pluginmanager.unregister(printer)
        config._hw_failure_printer = None  # type: ignore[attr-defined]


def pytest_report_header(config: pytest.Config) -> str:
    state = _VENV_STATE_START or installed_distributions()
    return f"venv fingerprint: {venv_fingerprint(state)} ({sys.executable})"


def pytest_sessionfinish(session: pytest.Session, exitstatus: int) -> None:
    if hasattr(session.config, "workerinput"):
        return  # under xdist the controller run reports for the whole suite
    if not _VENV_STATE_START:
        return
    change = describe_venv_change(_VENV_STATE_START, installed_distributions())
    if not change:
        return
    lines = [
        *change,
        "site-packages changed while the suite ran: someone's `uv sync` hit the shared venv.",
        "Treat failures as environmental: stabilize the venv and re-run before blaming the diff.",
    ]
    reporter: Any = session.config.pluginmanager.get_plugin("terminalreporter")
    if reporter is None:
        for line in lines:
            print(f"VENV MUTATED DURING RUN: {line}")
        return
    reporter.ensure_newline()
    reporter.section("VENV MUTATED DURING RUN", red=True, sep="=")
    for line in lines:
        reporter.line(line)


@pytest.fixture(autouse=True, scope="session")
def detach_from_the_surrounding_git_repository() -> None:
    for name in GIT_ENVIRONMENT:
        os.environ.pop(name, None)


def _parse_shard(value: str) -> tuple[int, int]:
    """``i/N`` с 1 <= i <= N; всё прочее ошибка аргумента, а не пустой набор."""
    match = re.fullmatch(r"([0-9]+)/([0-9]+)", value)
    if match is None:
        raise argparse.ArgumentTypeError(f"ожидается i/N (например 2/3), получено {value!r}")
    index, total = int(match.group(1)), int(match.group(2))
    if total < 1 or not 1 <= index <= total:
        raise argparse.ArgumentTypeError(f"нужно 1 <= i <= N, получено {value!r}")
    return index, total


def shard_of(nodeid: str, total: int) -> int:
    """Номер шарда (1..total) файла теста: sha256 пути файла, не встроенный hash."""
    path = nodeid.split("::", 1)[0].replace("\\", "/")
    digest = hashlib.sha256(path.encode("utf-8")).digest()
    return int.from_bytes(digest[:8], "big") % total + 1


def pytest_addoption(parser: pytest.Parser) -> None:
    parser.addoption(
        "--shard",
        action="store",
        type=_parse_shard,
        default=None,
        metavar="i/N",
        help="прогнать только файлы, чей sha256 пути попадает в часть i из N (1-based)",
    )
    parser.addoption(
        "--collect-ids-out",
        action="store",
        default=None,
        metavar="PATH",
        help="записать id собранных тестов (по одному в строке, в конце маркер полноты) в PATH",
    )
    parser.addoption(
        "--nightly-skip-passed-file",
        action="store",
        default=None,
        metavar="PATH",
        help="файл со списком подтверждённых nodeid (по одному на строку), которые уже прошли teardown в этом ключе nightly",
    )
    parser.addoption(
        "--nightly-record-passed-file",
        action="store",
        default=None,
        metavar="PATH",
        help="JSONL-файл для записи nodeid строго после успешного setup+call+teardown (только в контроллере)",
    )


COLLECT_IDS_DONE = "# collect-ids-complete"


def _collect_ids_target(config: pytest.Config) -> str | None:
    """Путь ``--collect-ids-out`` или None: опции нет либо это воркер xdist."""
    out = config.getoption("collect_ids_out", default=None)
    if out is None or hasattr(config, "workerinput"):
        return None
    return os.path.abspath(out)


@pytest.hookimpl(wrapper=True, tryfirst=True)
def pytest_collection(session: pytest.Session):  # noqa: ANN201
    """``--collect-ids-out``: файл с маркером появляется только после чистой сборки.

    Сначала прежний файл убирается: любой отказ ниже (xdist, ошибка сборки,
    устаревший ``--deselect``, плохой id) не оставит устаревший список с
    маркером. Запись идёт после успешного возврата сборки, а не из
    ``pytest_collection_finish``, который pytest вызывает и из ``finally``.
    Запись атомарная: временный файл и ``os.replace``.

    Контроллер xdist сам ничего не собирает (собирают воркеры), файла не было бы:
    отказ. ``--collect-only`` xdist сводит в один процесс, там опция работает.
    """
    config = session.config
    target = _collect_ids_target(config)
    if target is not None:
        with contextlib.suppress(FileNotFoundError):
            os.unlink(target)
        if config.getoption("dist", default="no") != "no" and not config.getoption("collectonly", default=False):
            raise pytest.UsageError("--collect-ids-out несовместима с распределением xdist (-n): запускайте с --collect-only")
    result = yield
    if target is None or session.testsfailed or session.shouldfail or session.shouldstop:
        return result
    ids = [item.nodeid for item in session.items]
    for nodeid in ids:
        if "\n" in nodeid or "\r" in nodeid or nodeid == COLLECT_IDS_DONE:
            raise pytest.UsageError(f"--collect-ids-out: нельзя записать id {nodeid!r}")
    text = "".join(f"{nodeid}\n" for nodeid in ids) + COLLECT_IDS_DONE + "\n"
    tmp = f"{target}.{os.getpid()}.tmp"
    try:
        with open(tmp, "w", encoding="utf-8", newline="") as handle:
            handle.write(text)
        os.replace(tmp, target)
    except (OSError, UnicodeEncodeError) as exc:
        with contextlib.suppress(OSError):
            os.unlink(tmp)
        raise pytest.UsageError(f"--collect-ids-out: не записать {target}: {exc}") from exc
    return result


def _unwrap_fixture_fn(obj):
    if obj is None:
        return None
    getter = getattr(obj, "_get_wrapped_function", None)
    if callable(getter):
        return getter()
    for attr in ("__wrapped__", "func"):
        inner = getattr(obj, attr, None)
        if callable(inner):
            return inner
    return obj


_DETACH_GIT_FIXTURE_OBJ = globals().get("detach_from_the_surrounding_git_repository")
_DETACH_GIT_FIXTURE_FN = _unwrap_fixture_fn(_DETACH_GIT_FIXTURE_OBJ)


def _is_function_scope(scope_obj) -> bool:
    val = getattr(scope_obj, "value", scope_obj)
    return val == "function"


def _is_safe_fixture_def(fdef) -> bool:
    func = getattr(fdef, "func", None)
    if _DETACH_GIT_FIXTURE_FN is not None and func is _DETACH_GIT_FIXTURE_FN:
        return True
    if (
        getattr(fdef, "argname", None) == "detach_from_the_surrounding_git_repository"
        and getattr(func, "__name__", None) == "detach_from_the_surrounding_git_repository"
        and getattr(func, "__module__", None) == __name__
    ):
        return True
    mod = str(getattr(func, "__module__", "") or "")
    if mod.startswith(("_pytest.", "pytest_asyncio.")):
        return True
    return _is_function_scope(getattr(fdef, "scope", "function"))


def _uses_only_function_fixtures(item: pytest.Item) -> bool:
    finfo = getattr(item, "_fixtureinfo", None)
    if finfo is None:
        return False
    name2defs = getattr(finfo, "name2fixturedefs", None) or {}
    for defs in name2defs.values():
        for fdef in defs:
            if not _is_safe_fixture_def(fdef):
                return False
    callspec = getattr(item, "callspec", None)
    if callspec is not None:
        arg2scope = getattr(callspec, "_arg2scope", None) or {}
        for scope_obj in arg2scope.values():
            if not _is_function_scope(scope_obj):
                return False
        arg2scopenum = getattr(callspec, "_arg2scopenum", None) or {}
        for scope_val in arg2scopenum.values():
            # Legacy pytest scope numbers: session=0, package=1, module=2, class=3, function=4.
            if scope_val != 4 and not _is_function_scope(scope_val):
                return False
    req = getattr(item, "_request", None)
    active_defs = getattr(req, "_fixture_defs", None) or {}
    fm = getattr(getattr(item, "session", None), "_fixturemanager", None)
    for name, fdef in active_defs.items():
        if not _is_safe_fixture_def(fdef):
            return False
        if fm is not None:
            for layered_def in (fm.getfixturedefs(name, item) or ()):
                if not _is_safe_fixture_def(layered_def):
                    return False
    return True


class _NightlyCheckpointHelper:
    """Runs trylast (after -m marker filtering) for --nightly-skip-passed-file and runtime fixture-scope checks."""

    def __init__(self, config: pytest.Config) -> None:
        self._config = config

    @pytest.hookimpl(trylast=True)
    def pytest_collection_modifyitems(self, items: list[pytest.Item], config: pytest.Config) -> None:
        skip_file = config.getoption("nightly_skip_passed_file", default=None)
        if skip_file and os.path.isfile(skip_file):
            all_skipped_marker = skip_file + ".all_skipped"
            with open(skip_file, encoding="utf-8") as handle:
                skip_ids = {line.strip() for line in handle if line.strip()}
            if skip_ids:
                pre_count = len(items)
                kept = [item for item in items if item.nodeid not in skip_ids]
                skipped = [item for item in items if item.nodeid in skip_ids]
                if skipped:
                    config.hook.pytest_deselected(items=skipped)
                    items[:] = kept
                if pre_count > 0 and len(items) == 0 and len(skipped) == pre_count:
                    tmp_marker = f"{all_skipped_marker}.{os.getpid()}.tmp"
                    with open(tmp_marker, "w", encoding="utf-8") as mf:
                        mf.write(f"{pre_count}\n")
                    os.replace(tmp_marker, all_skipped_marker)

    @pytest.hookimpl(hookwrapper=True)
    def pytest_runtest_makereport(self, item: pytest.Item, call):
        outcome = yield
        if call.when == "call" and self._config.getoption("nightly_record_passed_file", default=None):
            if _uses_only_function_fixtures(item):
                report = outcome.get_result()
                report.user_properties = list(getattr(report, "user_properties", ()) or ()) + [
                    ("hw_checkpoint_safe", "1")
                ]


def pytest_collection_modifyitems(items: list[pytest.Item], config: pytest.Config) -> None:
    _check_deselect_selectors(items, config)
    shard = config.getoption("shard", default=None)
    if shard is not None:
        index, total = shard
        kept = [item for item in items if shard_of(item.nodeid, total) == index]
        dropped = [item for item in items if shard_of(item.nodeid, total) != index]
        if dropped:
            config.hook.pytest_deselected(items=dropped)
            items[:] = kept


class _ImmediateFailurePrinter:
    """Контроллер-плагин: сразу печатает имя упавшего теста, чтобы падения были видны при обрыве по времени."""

    def pytest_runtest_logreport(self, report: pytest.TestReport) -> None:
        if report.failed:
            stream = sys.__stderr__ or sys.stderr
            print(f"\nFAILED [{report.when}] {report.nodeid}", file=stream, flush=True)


class _NightlyPassedRecorder:
    """Контроллер-плагин nightly: пишет nodeid строго после успешного setup+call+teardown."""

    def __init__(self, target) -> None:
        parent = os.path.dirname(os.path.abspath(os.fspath(target)))
        if parent:
            os.makedirs(parent, exist_ok=True)
        self._fh = open(target, "a", encoding="utf-8", buffering=1)
        self._phases: dict[str, dict[str, Any]] = {}

    def pytest_runtest_logreport(self, report: pytest.TestReport) -> None:
        rec = self._phases.setdefault(report.nodeid, {})
        rec[report.when] = report.outcome
        if getattr(report, "wasxfail", None):
            rec["xfail"] = True
        if ("hw_checkpoint_safe", "1") in (getattr(report, "user_properties", None) or ()):
            rec["safe"] = True
        if report.when == "teardown":
            done = self._phases.pop(report.nodeid, {})
            if (
                done.get("safe") is True
                and done.get("setup") == "passed"
                and done.get("call") == "passed"
                and done.get("teardown") == "passed"
                and not done.get("xfail")
            ):
                self._fh.write(json.dumps({"nodeid": report.nodeid}, ensure_ascii=False) + "\n")
                self._fh.flush()
                os.fsync(self._fh.fileno())

    def close(self) -> None:
        with contextlib.suppress(OSError):
            self._fh.close()


def _check_deselect_selectors(items: list[pytest.Item], config: pytest.Config) -> None:
    """Every ``--deselect`` must name exactly one test.

    Pytest treats ``--deselect`` as a node-id *prefix* and exits 0 when the
    selector matches nothing, so the CI exclusion ledger rots silently: a
    renamed or deleted test leaves a stale selector, and a bare function
    prefix can swallow parameterized or similarly named siblings. Both
    directions fail the run here (PR #443 review): a selector is valid only
    when it matches exactly one collected test — itself.

    The check runs on the full collected set, before ``--shard`` thins it:
    a selector living in another shard is still valid.
    """
    selectors = config.getoption("deselect") or []
    if not selectors:
        return
    nodeids = {item.nodeid for item in items}
    problems = []
    for selector in selectors:
        matched = sorted(nid for nid in nodeids if nid.startswith(selector))
        if len(matched) == 1 and matched[0] == selector:
            continue
        if not matched:
            problems.append(f"--deselect '{selector}' matches no collected test (stale selector?)")
        else:
            problems.append(
                f"--deselect '{selector}' matches {len(matched)} tests — more than its one "
                f"intended test: {matched}"
            )
    if problems:
        raise pytest.UsageError("; ".join(problems))
