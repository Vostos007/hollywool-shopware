"""Гейт отката по СОДЕРЖИМУ существующих записей (PR-тред ...195) + круг 11.

Круг 11 (решение 13.10.2026) закрывает два подтверждённых P1 attempt 10:
  P1-1 — restore() шёл при ОТКРЫТОМ HTTP (unfreeze на verify): запись после
         последнего digest-SELECT невидима дайджесту и стирается импортом БД.
         Фикс: restore() первым шагом восстанавливает freeze (SIGSTOP caddy +
         дренаж php); отказ freeze — ROLLBACK_FAILED. Порядок STOP → digest →
         import закреплён исполняемым тестом. Внешний писатель в тесте
         подчиняется каналу: запись возможна только при открытом канале
         (нет STOP в журнале) — как реальный HTTP-писатель против замороженного
         caddy.
  P1-2 — дайджест из 5 таблиц имел слепые зоны (customer_address,
         order_address, order_line_item, product_price, product_translation…).
         Фикс: полный пер-table контроль — CHECKSUM TABLE … EXTENDED по всем
         BASE TABLE из information_schema минус документированный whitelist
         собственных записей обновления; неполное покрытие — fail-closed.

Здесь функции РЕАЛЬНОГО установщика исполняются с заглушками docker/db (та же
методика, что test_safe_update_barrier_behavior.py). Никакого docker/сети/прода:
всё в tmp. Красная база — b67231cbe (attempt 9): сцены на ней обязаны
демонстрировать тихую потерю (rc=0 + рестор БД).
"""

import re
import shlex
import subprocess
from pathlib import Path

import pytest

PROJECT_ROOT = Path(__file__).resolve().parents[2]
INSTALLER = PROJECT_ROOT / "scripts/server/hollywool_safe_update_v2.sh"
# красная база: HEAD попытки 9 — ни сторожа содержимого, ни freeze в restore
OLD_REF = "b67231cbe"

# наблюдаемые таблицы заглушки information_schema: бывшие слепые зоны КРУГА 11
# + таблицы, исключённые whitelist'ом круга 11 (круг 12: исключений нет)
TABLES = (
    "order\norder_address\norder_transaction\norder_line_item\nproduct\n"
    "product_price\nproduct_translation\ncustomer\ncustomer_address\n"
    "sales_channel\ncart\npersisted_cart"
)


def _sums(changed: str | None = None) -> str:
    """Строки дайджеста в формате MariaDB: db<TAB>table<TAB>checksum.
    Порядок — LC_ALL=C (mutation_digest сортирует вывод чексумм)."""
    tables = sorted(TABLES.splitlines())
    return "\n".join(
        f"shopware.{t}\t{990_000 + i if t == changed else 100 + i}"
        for i, t in enumerate(tables)
    )


CHECKSUMS_OK = _sums()
CHECKSUMS_MUTATED = _sums("customer_address")
# старый формат дайджеста (CONCAT_WS) — только для красной базы b67231cbe
OLD_DIGEST = "5/11/5/13/5/17/3/23/8/29"
OLD_DIGEST_MUTATED = "5/999/5/999/5/999/3/999/8/999"


def _section(source_text: str) -> str:
    try:
        a = source_text.index("dc() {")
    except ValueError:
        raise AssertionError("anchor 'dc() {' not found — section cannot be extracted")
    try:
        b = source_text.index("# SW-1010-a (B12/B13)", a + 1)
    except ValueError:
        raise AssertionError("anchor '# SW-1010-a (B12/B13)' not found")
    return source_text[a:b]


def _old_source() -> str:
    proc = subprocess.run(
        ["git", "show", f"{OLD_REF}:scripts/server/hollywool_safe_update_v2.sh"],
        cwd=PROJECT_ROOT, capture_output=True, text=True,
    )
    assert proc.returncode == 0, f"нет красной базы {OLD_REF}: {proc.stderr}"
    return proc.stdout


def _prelude(tmp: Path, mutation_before: str) -> str:
    bk = tmp / "bk"
    bk.mkdir(parents=True, exist_ok=True)
    (bk / "files.tar.gz").write_bytes(b"")
    subprocess.run(["bash", "-c", f": | gzip > '{bk}/database.sql.gz'"], check=True)
    return f"""set -Eeuo pipefail
STAND=1
compose_dir={tmp}
web_container=web-1
db_container=db-1
os_container=os-1
base_url=http://localhost:8308
backup={bk}
root={tmp}/root
receipt_root={tmp}
target=6.7.15.1
current=6.7.12.1
before_products=42
before_alias=x
orders_before=5
mutation_before={shlex.quote(mutation_before)}
mutation_baseline_taken=1   # драйверы испытывают окно verify: гейт активен
rolled_back=0
backup_ready=1
maintenance_on=1
old_whitelist=
stopped_units=()
rollback_steps=()
frozen_pid=
watchdog_pid=
barrier_keep=0
stage=verify
CADDY_PID=999
CADDY_STATE=T
ORDERS=5
TABLES={shlex.quote(TABLES)}
CHECKSUMS={shlex.quote(CHECKSUMS_OK)}
CHECKSUMS_MUTATED={shlex.quote(CHECKSUMS_MUTATED)}
DIGEST={OLD_DIGEST}
DIGEST_MUTATED={OLD_DIGEST_MUTATED}
CALLS={tmp}/calls.log
COUNTFILE={tmp}/orderscalls       # чтения счётчика заказов (красная база)
COUNTCK={tmp}/checksumcalls       # чтения чексумм (новый дайджест)
STOCKFILE={tmp}/stock
SAFE_UPDATE_POLL=0          # дрейн без сна: семантика (3 подряд нуля) не меняется
SAFE_UPDATE_FREEZE_ATTEMPTS=1  # ретрай заморозки не тестируется здесь (медленный сон)
: >"$CALLS"; echo 0 >"$COUNTFILE"; echo 0 >"$COUNTCK"; echo 50 >"$STOCKFILE"
export CALLS COUNTFILE COUNTCK STOCKFILE  # STAND-ветка зовёт docker в дочернем bash -c
"""


STUBS = """
docker() {
  local all="$*"
  case "$all" in
    *"pgrep -o caddy"*) echo "$CADDY_PID"; return 0;;
    *"kill -STOP"*) echo "STOP $all" >>"$CALLS"; return ${DOCKER_KILL_RC:-0};;
    *"kill -CONT"*) echo "CONT" >>"$CALLS"; return 0;;
    *"/proc/999/stat"*) echo "$CADDY_STATE"; return 0;;
    # дренаж: сэмплер занятости fpm — константа FPM_BUSY (0 = пул пуст)
    *"sh -s"*) echo "${FPM_BUSY:-0}"; return 0;;
    *mariadb*) printf '%s\\n' "mariadb $all" >>"$CALLS"; echo 50 >"$STOCKFILE"; printf '%s\\n' 'database import overwrites stock' >>"$CALLS"; return 0;;
    *) return 0;;
  esac
}
dc() {
  case "$*" in
    *"ps --status running"*) return 0;;
    *) printf '%s\\n' "dc $*" >>"$CALLS"; return 0;;
  esac
}
web() { printf '%s\\n' "web $*" >>"$CALLS"; if [[ "$*" == *composer* ]]; then echo '{"versions":["v6.7.12.1"]}'; fi; return 0; }
# _writer_step: внешний писатель в момент N-го чтения дайджеста (P1-1):
# запись возможна ТОЛЬКО при открытом канале — после STOP в журнале приём
# закрыт, содержимое не меняется (как реальный HTTP-писатель против STOP caddy)
_writer_step() {
  local n=$1
  if grep -q '^STOP ' "$CALLS" 2>/dev/null; then
    printf '%s\\n' 'external write REFUSED by barrier' >>"$CALLS"
  else
    echo 51 >"$STOCKFILE"
    printf '%s\\n' 'external write AFTER last digest read' >>"$CALLS"
    EXTERNAL_WRITE=1
  fi
  return 0
}
db() {
  local all="$*" n data
  case "$all" in
    *information_schema.TABLES*)
      [[ ${TABLES_FAIL:-0} == 1 ]] && { echo "db down" >&2; return 1; }
      [[ ${TABLES_EMPTY:-0} == 1 ]] && { printf ''; return 0; }
      printf '%s\\n' "$TABLES"; return 0;;
    *"CHECKSUM TABLE"*)
      [[ ${CHECKSUM_FAIL:-0} == 1 ]] && { echo "db down" >&2; return 1; }
      printf '%s\\n' "checksum $all" >>"$CALLS"
      n=$(cat "$COUNTCK"); n=$((n+1)); echo "$n" >"$COUNTCK"
      data=$CHECKSUMS
      # мутация ДО restore (смоук-окно): контент уже отличается при первом чтении
      if [[ -n ${PRE_MUTATED:-} && $n == 1 ]]; then data=$CHECKSUMS_MUTATED; fi
      # гонка во время restore: писатель пытается на N-м чтении — канал решает
      if [[ -n ${MUTATE_AT:-} && $n == "${MUTATE_AT}" ]]; then
        _writer_step "$n"
        if [[ -n ${EXTERNAL_WRITE:-} ]]; then data=$CHECKSUMS_MUTATED; fi
      fi
      printf '%s\\n' "$data"; return 0;;
    *CONCAT_WS*)
      # старый формат дайджеста (красная база b67231cbe)
      [[ ${DIGEST_FAIL:-0} == 1 ]] && { echo "db down" >&2; return 1; }
      n=$(cat "$COUNTFILE"); n=$((n+1)); echo "$n" >"$COUNTFILE"
      data=$DIGEST
      if [[ -n ${MUTATE_AT:-} && $n == "${MUTATE_AT}" ]]; then _writer_step "$n"; fi
      printf '%s\\n' "$data"; return 0;;
    *)
      echo "$ORDERS"
      n=$(cat "$COUNTFILE"); n=$((n+1)); echo "$n" >"$COUNTFILE"
      if [[ -n ${MUTATE_AT_ORDERS:-} && $n == "${MUTATE_AT_ORDERS}" ]]; then _writer_step "$n"; fi
      return 0;;
  esac
}
systemctl() { return 0; }
"""


def _run(source: str, driver: str, *, mutation_before: str = CHECKSUMS_OK) -> tuple[int, str, str, Path]:
    import tempfile

    tmp = Path(tempfile.mkdtemp(prefix="sw1010-mutation-"))
    # export: STAND-ветка files_restore зовёт docker внутри дочернего bash -c
    harness = (_prelude(tmp, mutation_before) + "\n" + _section(source) + "\n" + STUBS
               + "\nexport -f docker dc web db systemctl 2>/dev/null || true\n" + driver)
    script = tmp / "harness.sh"
    script.write_text(harness, encoding="utf-8")
    proc = subprocess.run(
        ["bash", str(script)], capture_output=True, text=True,
        env={"PATH": "/usr/bin:/bin"}, timeout=300,
    )
    return proc.returncode, proc.stdout, proc.stderr, tmp / "calls.log"


# ---------------------------------------------------------------------------
# P1-2: покрытие дайджеста (полный контроль вместо 5 таблиц)
# ---------------------------------------------------------------------------

def test_digest_covers_every_information_schema_table() -> None:
    """P1-2: дайджест обязан чексуммировать РОВНО те таблицы, что вернул
    information_schema (полный список, без хардкода): каждый стол из списка —
    в CHECKSUM TABLE, whitelist-таблицы — вне. Ловит пропуски таблиц,
    которые константные заглушки не видели."""
    driver = """
frozen_pid=999
digest=$(mutation_digest) || { printf 'DIGEST_RC=%s\\n' "$?"; exit 1; }
printf 'DIGEST_LINES=%s\\n' "$(printf '%s\\n' "$digest" | wc -l)"
"""
    rc, out, err, calls = _run(INSTALLER.read_text(encoding="utf-8"), driver)
    assert "DIGEST_LINES=12" in out, f"{out} {err}"
    stmts = [ln for ln in calls.read_text().splitlines() if "CHECKSUM TABLE" in ln]
    assert stmts, f"CHECKSUM TABLE не вызывался: {calls.read_text()}"
    listed = set(re.findall(r"`([a-z_0-9]+)`", " ".join(stmts)))
    assert listed == set(TABLES.splitlines()), f"покрытие != information_schema: {sorted(listed)}"
    # круг 12: запрос таблиц не несёт исключений (контролируются все)
    assert "NOT IN" not in " ".join(stmts), "исключения таблиц недопустимы"


def test_digest_fail_closed_on_partial_checksum_result() -> None:
    """P1-2: чексуммы вернулись не по всем таблицам (8 из 9) — отказ наблюдения
    (fail-closed), рестор не выполняется."""
    driver = """
CHECKSUMS=$(printf '%s\\n' "$CHECKSUMS" | sed '$d')  # 11 из 12 строк
frozen_pid=999
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s steps=%s\\n' "$rc" "${rollback_steps[*]}"
"""
    rc, out, err, calls = _run(INSTALLER.read_text(encoding="utf-8"), driver)
    assert "RESTORE_RC=99" in out, f"{out} {err}"
    assert "database_restore" not in out, f"рестор БД при неполном покрытии: {out}"
    assert "covered 11 of 12" in err, f"{out} {err}"


@pytest.mark.parametrize("mode", ["tables_fail", "tables_empty", "checksum_fail", "checksum_empty"])
def test_restore_fail_closed_when_observations_unreadable(mode: str) -> None:
    """Нечитаемый список таблиц/чексумм — отказ наблюдения, а не «изменений нет»."""
    setup = {
        "tables_fail": "TABLES_FAIL=1",
        "tables_empty": "TABLES_EMPTY=1",
        "checksum_fail": "CHECKSUM_FAIL=1",
        "checksum_empty": 'CHECKSUMS=""',
    }[mode]
    driver = f"""
{setup}
frozen_pid=999
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s steps=%s\\n' "$rc" "${{rollback_steps[*]}}"
"""
    rc, out, err, calls = _run(INSTALLER.read_text(encoding="utf-8"), driver)
    assert "RESTORE_RC=99" in out, f"mode={mode}: {out} {err}"
    assert "database_restore" not in out, f"mode={mode}: {out}"
    assert "MUTATION GUARD" in err, f"mode={mode}: {out} {err}"


@pytest.mark.parametrize("table", ["customer_address", "order_address", "order_line_item", "product_price", "product_translation", "sales_channel", "cart", "persisted_cart"])
def test_restore_forbidden_when_blind_spot_table_mutated(table: str) -> None:
    """P1-2: дельта в бывшей слепой зоне (UPDATE существующей строки) → rc=99,
    никакого рестора (ни файлов, ни БД), HTTP не открывается, оператору названа
    таблица."""
    driver = f"""
CHECKSUMS_MUTATED={shlex.quote(_sums(table))}
PRE_MUTATED=1
frozen_pid=999
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s cont=%s steps=%s\\n' "$rc" "$(grep -c CONT "$CALLS")" "${{rollback_steps[*]}}"
"""
    rc, out, err, calls = _run(INSTALLER.read_text(encoding="utf-8"), driver)
    assert "RESTORE_RC=99" in out, f"table={table}: {out} {err}"
    assert "cont=0" in out, f"HTTP не должен открываться при RECOVERY_REQUIRED: {out}"
    assert "database_restore" not in out, f"БД не должна восстанавливаться: {out}"
    assert "files_restore" not in out, f"файлы не должны восстанавливаться: {out}"
    assert "MUTATION GUARD: content changed" in err, f"{out} {err}"
    assert table in err, f"оператору обязана быть названа таблица {table}: {err}"


def test_no_whole_table_exclusions_and_bypass_normalized_before_gates() -> None:
    """Круг 12 (attempt 11): whole-table исключений нет; собственные записи окна
    (байпасс) возвращаются к базовой точке ДО гейтов содержимого — полный
    чексумм sales_channel на гейте отличается от базового только внешней записью.
    Круг 13 (attempt 12): возврат — внутри restore ПОСЛЕ freeze/drain и остановки
    писателей; ни один путь не гасит его отказ `|| true`."""
    src = INSTALLER.read_text(encoding="utf-8")
    assert "MUTATION_TABLE_WHITELIST" not in src, "whole-table исключения запрещены"
    tables_body = src[src.index("mutation_baseline_tables() {"):]
    tables_body = tables_body[: tables_body.index("\n}")]
    assert "NOT IN" not in tables_body, "запрос таблиц не должен исключать таблицы"
    assert "TABLE_TYPE='BASE TABLE'" in tables_body and "information_schema.TABLES" in tables_body
    assert "verify_bypass_off || true" not in src, "отказ снятия байпасса не гасится"
    body = src[src.index("restore() {"):]
    body = body[: body.index("\n}\n")]
    freeze = body.index("if ! freeze_incoming; then")
    stop = body.index("dc stop worker scheduler", body.index("fi", freeze))
    bypass_off = body.index("verify_bypass_off || bp_rc=$?")
    orders = body.index("if orders_created_since_snapshot; then")
    mutations = body.index("mutations_since_snapshot")
    assert freeze < stop < bypass_off < orders < mutations, (
        "байпасс возвращается после freeze/stop и до гейтов содержимого"
    )


def _source_at(ref: str) -> str:
    proc = subprocess.run(
        ["git", "show", f"{ref}:scripts/server/hollywool_safe_update_v2.sh"],
        cwd=PROJECT_ROOT, capture_output=True, text=True,
    )
    assert proc.returncode == 0, f"нет источника {ref}: {proc.stderr}"
    return proc.stdout


def test_circle11_defects_are_fixed_positionally() -> None:
    """Красный якорь f6e8213f0 (attempt 11): точка окна была ПОСЛЕ рестарта
    (зазор поглощался) и whitelist целых таблиц существовал. На новом коде —
    наоборот; сами дефекты остаются воспроизводимыми на f6e8213f0."""
    old = _source_at("f6e8213f041622add9ec61f7dafe108302de4fc9")
    old_restart = old.index("dc restart web\n")
    old_digest = old.index("mutation_before=$(mutation_digest)", old_restart)
    assert old_restart < old_digest, "на attempt 11 точка окна была после рестарта"
    assert "MUTATION_TABLE_WHITELIST" in old, "на attempt 11 был whitelist целых таблиц"
    src = INSTALLER.read_text(encoding="utf-8")
    writes_at = src.index("cache:clear:all && APP_ENV=prod bin/console cache:clear:http")
    digest_at = src.index("mutation_before=$(mutation_digest)", writes_at)
    restart_at = src.index("dc restart web\n", digest_at)
    assert writes_at < digest_at < restart_at, "точка окна обязана быть ДО рестарта"
    assert "MUTATION_TABLE_WHITELIST" not in src


def test_baseline_files_written_at_snapshots() -> None:
    """P1-2: два свидетельства оператору: пред-обновлённое состояние (backup) и
    точка окна (verify, до открытия HTTP); при дельте diff печатается в лог."""
    src = INSTALLER.read_text(encoding="utf-8")
    i_backup = src.index("mutation_baseline_backup=$(mutation_digest)")
    i_file = src.index('>"$backup/mutation-baseline.txt"')
    i_dump = src.index("mariadb-dump", i_backup)
    assert i_backup < i_file < i_dump, "baseline-файл не на месте снапшота"
    i_verify = src.index("mutation-baseline-verify.txt")
    i_restart = src.index("dc restart web\n", i_dump)
    i_open = src.index("unfreeze_incoming\nverify_bypass_on")
    assert i_verify < i_restart < i_open, \
        "точка окна обязана быть ДО рестарта (зазор рестарта — окно записи, attempt 11)"
    assert "mutation_changed_tables" in src, "diff списков в лог не реализован"


# ---------------------------------------------------------------------------
# P1-1: restore() при открытом HTTP — freeze первым шагом, порядок STOP→digest→import
# ---------------------------------------------------------------------------

def test_external_write_after_last_digest_refused_by_reestablished_barrier() -> None:
    """P1-1 GREEN: восстановление reproduce ревьюера — писатель пытается
    записать после последнего digest-SELECT, но restore() уже восстановил
    freeze: запись отклонена, содержимое не потеряно, чистый откат rc=0."""
    driver = """
MUTATE_AT=2
frozen_pid=999
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s STOCK_AFTER=%s steps=%s\\n' "$rc" "$(cat "$STOCKFILE")" "${rollback_steps[*]}"
"""
    rc, out, err, calls = _run(INSTALLER.read_text(encoding="utf-8"), driver)
    assert "RESTORE_RC=0" in out, f"{out} {err}"
    assert "STOCK_AFTER=50" in out, f"содержимое потеряно: {out}"
    text = calls.read_text()
    assert "external write AFTER last digest read" not in text, text
    assert "external write REFUSED by barrier" in text, text
    lines = text.splitlines()
    stop = next(i for i, ln in enumerate(lines) if ln.startswith("STOP "))
    first_ck = next(i for i, ln in enumerate(lines) if "CHECKSUM TABLE" in ln)
    last_ck = max(i for i, ln in enumerate(lines) if "CHECKSUM TABLE" in ln)
    imp = next(i for i, ln in enumerate(lines) if "database import overwrites stock" in ln)
    workers_stop = next(i for i, ln in enumerate(lines) if ln == "dc stop worker scheduler")
    # порядок STOP → (закрытие фоновых писателей) → digest → import
    assert stop < workers_stop < first_ck, f"freeze не первым шагом: {lines}"
    assert last_ck < imp, f"чтение дайджеста после импорта: {lines}"


def test_restore_fail_closed_when_freeze_fails() -> None:
    """P1-1: отказ заморозки в restore() — ROLLBACK_FAILED: барьер держится,
    рестора нет, HTTP не открывается."""
    driver = """
DOCKER_KILL_RC=42
frozen_pid=999
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s keep=%s steps=%s\\n' "$rc" "$barrier_keep" "${rollback_steps[*]}"
"""
    rc, out, err, calls = _run(INSTALLER.read_text(encoding="utf-8"), driver)
    assert "RESTORE_RC=1" in out, f"{out} {err}"
    assert "keep=1" in out, f"барьер обязан держаться: {out}"
    assert "ROLLBACK_FAILED" in err, f"{out} {err}"
    assert "database_restore" not in out, f"рестор при отказавшей заморозке: {out}"
    assert "incoming_unfreeze" not in out, f"HTTP не должен открываться: {out}"


def test_gap_write_between_restart_and_freeze_is_visible_to_gate() -> None:
    """Круг 12 (attempt 11, 5j7e2bkk): запись в зазоре [dc restart web → refreeze]
    происходит ПОСЛЕ точки окна (точка теперь до рестарта) — гейт обязан увидеть
    дельту: RECOVERY_REQUIRED, restaura нет, правка цела. Методика ревьюера:
    мейнлайн-сегмент точка→рестарт→запись→restore на реальных функциях."""
    driver = f"""
frozen_pid=999
mutation_before=$(mutation_digest)   # точка окна: до рестарта
mutation_baseline_taken=1
# зазор: свежий caddy принимает, внешний писатель успел (customer_address 100→990000)
CHECKSUMS_MUTATED={shlex.quote(_sums("customer_address"))}
CHECKSUMS=$CHECKSUMS_MUTATED
echo 51 >"$STOCKFILE"
printf '%s\\n' 'external write during freshly restarted HTTP BEFORE restore' >>"$CALLS"
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s STOCK_AFTER=%s steps=%s\\n' "$rc" "$(cat "$STOCKFILE")" "${{rollback_steps[*]}}"
"""
    rc, out, err, calls = _run(INSTALLER.read_text(encoding="utf-8"), driver)
    assert "RESTORE_RC=99" in out, f"запись зазора обязана быть видима гейту: {out} {err}"
    assert "STOCK_AFTER=51" in out, f"правка зазора обязана уцелеть: {out}"
    assert "database_restore" not in out, f"импорт стёр бы запись зазора: {out}"
    assert "MUTATION GUARD: content changed" in err, f"{err}"
    assert "shopware.customer_address" in err, f"оператору названа таблица: {err}"


def test_null_checksum_rows_fail_closed() -> None:
    """Круг 12 (pachy24i): корректное число строк с NULL-чексуммами — отказ
    наблюдения (DIGEST_RC=1), а не «изменений нет»; рестора нет."""
    driver = """
CHECKSUMS=$(printf '%s\\n' "$CHECKSUMS" | sed 's/\t[0-9]*$/\tNULL/')
frozen_pid=999
rc=0; mutation_digest >/dev/null || rc=$?
printf 'DIGEST_RC=%s\\n' "$rc"
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s steps=%s\\n' "$rc" "${rollback_steps[*]}"
"""
    rc, out, err, calls = _run(INSTALLER.read_text(encoding="utf-8"), driver)
    assert "DIGEST_RC=1" in out, f"NULL-чексуммы обязаны ронять дайджест: {out} {err}"
    assert "RESTORE_RC=99" in out, f"{out} {err}"
    assert "database_restore" not in out, f"{out}"
    assert "NULL/invalid checksum row" in err, f"{err}"


def test_restore_proceeds_when_content_unchanged() -> None:
    """Контроль: без внешних мутаций обычный откат работает как раньше."""
    driver = """
frozen_pid=999
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s steps=%s\\n' "$rc" "${rollback_steps[*]}"
"""
    rc, out, err, calls = _run(INSTALLER.read_text(encoding="utf-8"), driver)
    assert "RESTORE_RC=0" in out, f"{out} {err}"
    steps = out.split("steps=")[1].strip()
    assert "database_restore=0" in steps, f"рестор БД обязан быть: {steps}"
    assert steps.endswith("incoming_unfreeze=0"), f"unfreeze обязан быть последним: {steps}"


# ---------------------------------------------------------------------------
# Красная база b67231cbe: обе сцены обязаны проходить молча (тихая потеря)
# ---------------------------------------------------------------------------

def test_old_code_loses_write_after_last_digest_silently() -> None:
    """P1-1 RED: на b67231cbe restore не замораживает HTTP — писатель после
    последнего digest-SELECT успевает, импорт стирает запись, rc=0."""
    driver = """
MUTATE_AT_ORDERS=2
frozen_pid=999
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s STOCK_AFTER=%s steps=%s\\n' "$rc" "$(cat "$STOCKFILE")" "${rollback_steps[*]}"
"""
    rc, out, err, calls = _run(_old_source(), driver, mutation_before=OLD_DIGEST)
    assert "RESTORE_RC=0" in out, f"красная база обязана пройти молча: {out} {err}"
    assert "STOCK_AFTER=50" in out, f"тихая потеря (51→50) обязана воспроизвестись: {out}"
    text = calls.read_text()
    assert "external write AFTER last digest read" in text, text
    assert "database import overwrites stock" in text, text
    assert not any(ln.startswith("STOP ") for ln in text.splitlines()), "старый код не замораживает"


def test_old_code_loses_in_place_mutation_silently() -> None:
    """P1-2 RED: на b67231cbe сторожа содержимого нет — in-place UPDATE
    существующей записи проходит молча (rc=0, БД восстанавливается поверх)."""
    driver = """
frozen_pid=999
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s steps=%s\\n' "$rc" "${rollback_steps[*]}"
"""
    rc, out, err, calls = _run(_old_source(), driver, mutation_before=OLD_DIGEST_MUTATED)
    assert "RESTORE_RC=0" in out, f"красная база обязана молча пройти: {out} {err}"
    steps = out.split("steps=")[1].strip()
    assert "database_restore=0" in steps, f"рестор БД поверх мутации обязан быть: {steps}"


# ---------------------------------------------------------------------------
# Структурные якоря (позиции гейтов в реальном файле)
# ---------------------------------------------------------------------------

def test_digest_baseline_taken_under_barrier_and_two_guard_points() -> None:
    """Точка окна — после rebuild-рестарта (только web), под заморозкой, до
    открытия HTTP; в restore() гейт стоит ДВАЖДЫ (до files_restore и до
    database_restore), оба под флагом снятой точки окна."""
    source = INSTALLER.read_text(encoding="utf-8")
    rebuild_writes = source.index("cache:clear:all && APP_ENV=prod bin/console cache:clear:http")
    digest_at = source.index("mutation_before=$(mutation_digest)", rebuild_writes)
    restart_at = source.index("dc restart web\n", digest_at)
    refreeze = source.index("freeze_incoming\n", restart_at)
    unfreeze_at = source.index("unfreeze_incoming", refreeze)
    assert rebuild_writes < digest_at < restart_at < refreeze < unfreeze_at, \
        "точка окна обязана стоять ДО рестарта web (attempt 11: зазор рестарта — окно записи)"
    # в rebuild-окно воркеры не рестартуются; полный рестарт — только в restore
    assert source.count("dc restart web worker scheduler") == 1, "рестарт воркеров не на месте"
    assert source.index("dc restart web worker scheduler") > source.index("restore() {"), \
        "полный рестарт воркеров обязан быть только на пути отката"
    restore_at = source.index("restore() {")
    body = source[restore_at:]
    gate = "if [[ ${mutation_baseline_taken:-0} == 1 ]] && mutations_since_snapshot; then"
    first = body.index(gate)
    files_at = body.index("rollback_step files_restore")
    second = body.index(gate, first + 1)
    db_at = body.index("rollback_step database_restore")
    assert first < files_at < second < db_at, "гейты содержимого не на своих местах"
    assert body.count(gate) == 2, "ровно две точки гейта"
    assert "return 99" in body[first:files_at] and "return 99" in body[second:db_at]


def test_early_failure_rolls_back_without_content_gate() -> None:
    """До базовой точки окна (verify) внешних писателей нет (freeze) — ранний
    отказ откатывается без гейта содержимого: собственные записи пути обновления
    не должны давать ложный RECOVERY_REQUIRED на раннем отказе."""
    driver = """
PRE_MUTATED=1
mutation_baseline_taken=0
frozen_pid=999
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s steps=%s\\n' "$rc" "${rollback_steps[*]}"
"""
    rc, out, err, calls = _run(INSTALLER.read_text(encoding="utf-8"), driver)
    assert "RESTORE_RC=0" in out, f"{out} {err}"
    assert "database_restore=0" in out, f"{out}"
    assert "MUTATION GUARD" not in err, f"гейт обязан быть пропущен: {err}"
