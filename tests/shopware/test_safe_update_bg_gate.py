"""Шаг 1 BG_CONTINUATION: гейт совместимости и бэкап до первой записи в общую БД.

prepare-blue-green до `database:migrate` обязан: проверить версии (тот же major
6.7, target > current), флаг BLUE_GREEN_DEPLOYMENT=1 в BG-контейнере и живом web,
право TRIGGER пользователя приложения на его схему (и SUPER при binlog без
log_bin_trust_function_creators); сохранить список ожидающих миграций; снять
полный дамп с sha256 и пробной загрузкой в одноразовый контейнер без сети.
`system:update:finish` идёт с явным `--version-selection-mode safe`.
Любой отказ гейта — ноль вызовов composer/migrate. Всё на docker-заглушке в tmp:
ни docker, ни сети, ни прода."""

import hashlib
import importlib.util
import json
import os
import subprocess
import tempfile
from pathlib import Path

import pytest

PROJECT_ROOT = Path(__file__).resolve().parents[2]
_spec = importlib.util.spec_from_file_location(
    "sw1010_barrier_behavior", Path(__file__).with_name("test_safe_update_barrier_behavior.py")
)
_barrier = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(_barrier)
SCRIPT = Path(
    os.environ.get(
        "SW1010_BARRIER_SCRIPT",
        # ревью #1715 P2: исполняется развёртываемый установщик; байт-в-байт
        # равенство с артефактом proposed держит test_installer_is_exact_proposed_mirror
        str(PROJECT_ROOT / "scripts/server/hollywool_safe_update_v2.sh"),
    )
)
PRE_MUTATION = ("composer require", "database:migrate", "system:update:finish")


def _run(env_extra: dict[str, str] | None = None, target: str = "6.7.15.1"):
    tmp = Path(tempfile.mkdtemp(prefix="sw1010-bggate-"))
    for d in ("live", "next", "receipts"):
        (tmp / d).mkdir()
    _barrier._bg_fixture_vendor(tmp / "next")
    log = tmp / "docker-calls.log"
    log.touch()
    (tmp / "bin").mkdir()
    (tmp / "bin" / "docker").write_text(_barrier.BG_DOCKER_STUB, encoding="utf-8")
    (tmp / "bin" / "docker").chmod(0o755)
    (tmp / "bin" / "df").write_text(_barrier.DF_STUB, encoding="utf-8")
    (tmp / "bin" / "df").chmod(0o755)
    env = {
        "PATH": f"{tmp / 'bin'}:/usr/bin:/bin",
        "SAFE_UPDATE_STAND": "1",
        "SAFE_UPDATE_ROOT": str(tmp / "live"),
        "SAFE_UPDATE_BG_DIR": str(tmp / "next"),
        "SAFE_UPDATE_BG_CONTAINER": "bg-c",
        "SAFE_UPDATE_WEB": "web-live",
        "SAFE_UPDATE_DB": "db-c",
        "SAFE_UPDATE_RECEIPT_ROOT": str(tmp / "receipts"),
        "SAFE_UPDATE_BACKUP_ROOT": str(tmp / "backups"),
        "SW1010_STUB_MOUNT": str(tmp / "next"),
        "SW1010_DOCKER_LOG": str(log),
        **(env_extra or {}),
    }
    proc = subprocess.run(
        ["bash", str(SCRIPT), "prepare-blue-green", target],
        capture_output=True, text=True, env=env, timeout=120,
    )
    return proc, log.read_text(), tmp


def _receipt(tmp: Path) -> dict:
    receipts = sorted((tmp / "receipts").glob("*bg-prepare.json"))
    assert receipts, "квитанция не записана"
    return json.loads(receipts[-1].read_text(encoding="utf-8"))


def _assert_refused_before_mutation(proc, calls: str, tmp: Path, rc: int | None = 64) -> None:
    if rc is None:
        assert proc.returncode != 0, f"гейт пропустил: {proc.stdout} {proc.stderr}"
    else:
        assert proc.returncode == rc, f"{proc.returncode}: {proc.stdout} {proc.stderr}"
    for step in PRE_MUTATION:
        assert step not in calls, f"{step} исполнен после отказа гейта:\n{calls}"
    data = _receipt(tmp)
    assert data["status"] == "BG-FAILED"
    if data.get("backup"):
        assert Path(data["backup"]).is_dir(), f"квитанция называет несуществующий бэкап: {data['backup']}"


def _index(calls: str, needle: str) -> int:
    pos = calls.find(needle)
    assert pos >= 0, f"нет вызова {needle!r}:\n{calls}"
    return pos


def test_bg_dump_sha_trial_and_pending_before_migrate() -> None:
    proc, calls, tmp = _run()
    assert proc.returncode == 0, f"{proc.returncode}: {proc.stdout} {proc.stderr}"
    dump = _index(calls, "mariadb-dump")
    trial_run = _index(calls, "docker run ")
    trial_load = _index(calls, "exec -i bg-trial-")
    migrate = _index(calls, "database:migrate")
    assert dump < trial_run < trial_load < migrate, "порядок dump → trial → migrate нарушен"
    # готовность trial — по TCP: init-сервер образа отвечает на ping по сокету и
    # перезапускается, загрузка в него падает (ERROR 2002, репетиция на mariadb:11.8)
    assert trial_run < _index(calls, "mariadb-admin --protocol=tcp") < trial_load, "trial без TCP-готовности"
    run_line = next(l for l in calls.splitlines() if l.startswith("docker run "))
    for must in ("--rm", "--network none", "--tmpfs", "purpose=bg-backup-trial", "mariadb:stub"):
        assert must in run_line, f"trial-контейнер без {must}: {run_line}"
    assert "rm -f bg-trial-" in calls[trial_load:migrate], "trial-контейнер не удалён до миграций"
    backups = list((tmp / "backups").glob("bg-prepare-*"))
    assert len(backups) == 1
    gz = backups[0] / "database.sql.gz"
    sha = (backups[0] / "database.sql.gz.sha256").read_text().split()[0]
    assert sha == hashlib.sha256(gz.read_bytes()).hexdigest()
    pending = (backups[0] / "pending-migrations.txt").read_text()
    assert "Shopware\\Core\\Migration\\V6_7\\Migration1700000000BgStub" in pending


def test_bg_pending_excludes_executed_migrations() -> None:
    proc, _, tmp = _run({"SW1010_STUB_EXECUTED": "Shopware\\Core\\Migration\\V6_7\\Migration1700000000BgStub"})
    assert proc.returncode == 0, proc.stderr
    pending = next((tmp / "backups").glob("bg-prepare-*/pending-migrations.txt")).read_text()
    assert "Migration1700000000BgStub" not in pending


def test_bg_update_finish_uses_explicit_safe_mode() -> None:
    proc, calls, _ = _run()
    assert proc.returncode == 0, proc.stderr
    finish = [l for l in calls.splitlines() if "system:update:finish" in l]
    assert finish and all("--version-selection-mode safe" in l for l in finish), finish
    src = SCRIPT.read_text(encoding="utf-8")
    bg_block = src[src.index("if [[ ${1:-} == prepare-blue-green ]]"):src.index("if [[ $check_only -eq 1 ]]; then")]
    for line in bg_block.splitlines():
        if "system:update:finish" in line and "bg_web" in line:
            assert "--version-selection-mode safe" in line, line


def test_bg_receipt_backup_is_real_path() -> None:
    proc, _, tmp = _run()
    assert proc.returncode == 0, proc.stderr
    data = _receipt(tmp)
    assert data["status"] == "BG-PREPARED" and data["switch_ready"] is False
    backup = Path(data["backup"])
    assert backup.is_dir() and (backup / "database.sql.gz").is_file()
    assert data["backup_sha256"] == hashlib.sha256((backup / "database.sql.gz").read_bytes()).hexdigest()
    assert data["version_selection_mode"] == "safe"
    assert data["blue_green_deployment"] == "1"
    assert data["orders_before_snapshot"] == 1
    assert data["pending_migrations"] == 1
    assert (backup / "mutation-baseline.txt").read_text().strip() == "order\t42"


@pytest.mark.parametrize(
    "env",
    [
        {"SW1010_STUB_BG_FLAG": "0"},
        {"SW1010_STUB_BG_FLAG": ""},
        {"SW1010_STUB_BG_FLAG_LIVE": "0"},
        {"SW1010_STUB_BG_FLAG_LIVE": ""},
        {"SW1010_STUB_BG_FLAG_RC": "1"},
    ],
    ids=["bg-0", "bg-empty", "live-0", "live-empty", "unreadable"],
)
def test_bg_refuses_without_blue_green_flag(env) -> None:
    proc, calls, tmp = _run(env)
    _assert_refused_before_mutation(proc, calls, tmp)
    assert "BLUE_GREEN_DEPLOYMENT" in proc.stderr


GR = "GRANT\tGRANT {} ON {} TO `shopware`@`%`"


@pytest.mark.parametrize(
    "grants",
    [
        "DB\tshopware\n" + GR.format("SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER", "`shopware`.*") + "\nLOGBIN\t0\t0",
        "DB\tshopware\n" + GR.format("TRIGGER", "`other`.*") + "\nLOGBIN\t0\t0",
        "DB\tshopware\n" + GR.format("ALL PRIVILEGES", "`shopware`.*") + "\nLOGBIN\t1\t0",
        "DB\tshopware\nLOGBIN\t0\t0",
        "",
    ],
    ids=["no-trigger", "trigger-other-schema", "binlog-without-super", "no-grant-rows", "empty"],
)
def test_bg_refuses_without_trigger_privilege(grants) -> None:
    proc, calls, tmp = _run({"SW1010_STUB_GRANTS": grants})
    _assert_refused_before_mutation(proc, calls, tmp)
    assert "TRIGGER" in proc.stderr


def test_bg_refuses_when_grants_unreadable() -> None:
    proc, calls, tmp = _run({"SW1010_STUB_GRANTS_RC": "1"})
    _assert_refused_before_mutation(proc, calls, tmp)


@pytest.mark.parametrize(
    "grants",
    [
        "DB\tshopware\n" + GR.format("SELECT, TRIGGER", "`shopware`.*") + "\nLOGBIN\t0\t0",
        "DB\tshopware\n" + GR.format("ALL PRIVILEGES", "`shopware`.*") + "\nLOGBIN\t1\t1",
        "DB\tshopware\n" + GR.format("ALL PRIVILEGES", "*.*") + "\nLOGBIN\t1\t0",
    ],
    ids=["trigger-own-schema", "binlog-trusted", "binlog-global-all"],
)
def test_bg_accepts_sufficient_privilege(grants) -> None:
    proc, calls, _ = _run({"SW1010_STUB_GRANTS": grants})
    assert proc.returncode == 0, f"{proc.returncode}: {proc.stderr}"
    assert "database:migrate" in calls


@pytest.mark.parametrize(
    "env,target",
    [
        ({}, "6.7.12.1"),
        ({}, "6.7.11.0"),
        ({"SW1010_STUB_CURRENT": "6.6.10.4"}, "6.7.15.1"),
        ({"SW1010_STUB_CURRENT": "garbage"}, "6.7.15.1"),
    ],
    ids=["same", "downgrade", "other-major", "unreadable-current"],
)
def test_bg_rejects_version_mismatch(env, target) -> None:
    proc, calls, tmp = _run(env, target)
    _assert_refused_before_mutation(proc, calls, tmp)


@pytest.mark.parametrize(
    "env",
    [
        {"SW1010_STUB_DUMP": "CREATE TABLE `order` (id int);"},
        {"SW1010_STUB_DUMP_RC": "1"},
        {"SW1010_STUB_TRIAL_TABLES": "0"},
        {"SW1010_STUB_TRIAL_TABLES": ""},
        {"SAFE_UPDATE_TRIAL_TMPFS_MB": "0"},
        {"SW1010_STUB_TRIAL_PING_RC": "1", "SAFE_UPDATE_TRIAL_WAIT_S": "1"},
    ],
    ids=["truncated-dump", "dump-rc", "trial-table-mismatch", "trial-unreadable", "trial-over-limit", "trial-never-ready"],
)
def test_bg_bad_backup_blocks_migrations(env) -> None:
    proc, calls, tmp = _run(env)
    assert proc.returncode != 0, f"плохой бэкап пропущен: {proc.stderr}"
    assert "database:migrate" not in calls and "system:update:finish" not in calls
    assert _receipt(tmp)["status"] == "BG-FAILED"


@pytest.mark.parametrize(
    "env",
    [
        {"SW1010_STUB_DF_AVAIL_KB": "1000"},
        {"SW1010_STUB_DF_AVAIL_KB": "6000000", "SW1010_STUB_DB_BYTES": str(10 * 1024**3)},
        {"SW1010_STUB_DF_RC": "1"},
        {"SW1010_STUB_DB_BYTES": "garbage"},
        {"SW1010_STUB_DB_BYTES": "-99999999999", "SW1010_STUB_DF_AVAIL_KB": "6000000"},
    ],
    ids=["no-reserve", "reserve-but-not-db-size", "df-unreadable", "db-size-unreadable", "db-size-negative"],
)
def test_bg_refuses_dump_without_disk_capacity(env) -> None:
    # ревью #1715 P1: полный дамп общей БД не должен заполнить /srv — проверка
    # места на ФС бэкапа до любой записи дампа, как 5 ГБ основного пути
    proc, calls, tmp = _run(env)
    assert proc.returncode != 0, f"дамп без места пропущен: {proc.stderr}"
    assert "mariadb-dump" not in calls, f"дамп начат без проверки места:\n{calls}"
    assert "database:migrate" not in calls and "system:update:finish" not in calls
    assert not list((tmp / "backups").glob("bg-prepare-*/database.sql.gz"))
    assert _receipt(tmp)["status"] == "BG-FAILED"


@pytest.mark.parametrize(
    "env", [{"SW1010_STUB_CHECKSUM_RC": "1"}, {"SW1010_STUB_CHECKSUM_EMPTY": "1"}], ids=["checksum-rc", "checksum-empty"]
)
def test_bg_refuses_without_mutation_baseline(env) -> None:
    # ревью #1715 P2: нечитаемый baseline — отказ до миграций (fail-closed, как
    # основной путь), а не BG-PREPARED с пустым baseline
    proc, calls, tmp = _run(env)
    assert proc.returncode != 0, f"пустой baseline пропущен: {proc.stderr}"
    assert "database:migrate" not in calls and "system:update:finish" not in calls
    assert _receipt(tmp)["status"] == "BG-FAILED"


def test_bg_removes_stale_trial_containers_before_dump() -> None:
    # ревью #1715 P2: SIGKILL/OOM не даёт bg_exit убрать trial (--rm не срабатывает
    # при гибели запустившего shell); под общим локом все помеченные trial — брошенные
    proc, calls, _ = _run({"SW1010_STUB_STALE_TRIALS": "bg-trial-111 bg-trial-222"})
    assert proc.returncode == 0, proc.stderr
    listing = _index(calls, "ps -aq --filter label=purpose=bg-backup-trial")
    composer = _index(calls, "composer require")
    # ревью #1715 P2 (раунд 4): брошенный trial с восстановленной БД держит RAM —
    # убрать до composer require, а не только до дампа
    assert listing < composer, "список брошенных trial снят после composer require"
    for stale in ("bg-trial-111", "bg-trial-222"):
        assert listing < _index(calls, f"rm -f {stale}") < composer, f"{stale} не удалён до composer require"


def test_bg_refuses_when_stale_trials_unlistable() -> None:
    proc, calls, tmp = _run({"SW1010_STUB_STALE_RC": "1"})
    assert proc.returncode != 0, proc.stderr
    assert "mariadb-dump" not in calls and "database:migrate" not in calls
    assert _receipt(tmp)["status"] == "BG-FAILED"
