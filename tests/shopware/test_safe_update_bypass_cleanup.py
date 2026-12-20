"""P1 круг 13 (VERDICT attempt 12, task_245c0bbf45a7): снятие собственного
байпасса обслуживания (maintenance_ip_whitelist) не имеет права стирать
внешнюю правку того же поля.

Исполняются РЕАЛЬНЫЕ функции поставляемого скрипта (verify_bypass_on,
verify_bypass_off, restore, хвост успешного пути); SQL этих функций идёт в
SQLite (заглушка переводит `<=>` → IS и ROW_COUNT() → changes(), CONCAT —
пользовательская функция). Это синтетика, не живой MariaDB/DAL. Никакого
docker/сети/прода: всё в tmp.

SW1010_MARIADB_CONTAINER=<имя> гонит те же сценарии в настоящий MariaDB
(одноразовый контейнер без сети, синтетическая таблица) — доказательство
семантики `<=>`/ROW_COUNT()/affected rows, которого SQLite не даёт.

Красная база — 287af13e3 (attempt 12): там снятие байпасса безусловное
(UPDATE по одному id), внешнее значение молча перезаписывается.
"""

import os
import shlex
import sqlite3
import subprocess
import tempfile
from pathlib import Path

PROJECT_ROOT = Path(__file__).resolve().parents[2]
SCRIPT = Path(
    os.environ.get(
        "SW1010_BYPASS_SCRIPT",
        str(PROJECT_ROOT / ".agent/artifacts/task_73e77b70a2a3/safe-update-v2.proposed"),
    )
)

MDB = os.environ.get("SW1010_MARIADB_CONTAINER", "")
A, B, C = "aa" * 16, "bb" * 16, "cc" * 16
ORIG = {A: '["192.0.2.10"]', B: None, C: "[]"}
OWN = '["10.0.0.1", "127.0.0.1"]'
FOREIGN = '["203.0.113.19"]'

SQL_PY = r'''
import sqlite3, sys
con = sqlite3.connect(sys.argv[1])
con.create_function("CONCAT", -1, lambda *a: None if any(x is None for x in a) else "".join(str(x) for x in a))
sql = sys.stdin.read().replace("<=>", " IS ").replace("ROW_COUNT()", "changes()")
rows = []
for stmt in [s for s in sql.split(";\n") if s.strip()]:
    cur = con.execute(stmt.strip().rstrip(";"))
    if cur.description:
        rows = cur.fetchall()
con.commit()
for r in rows:
    print("\t".join("NULL" if v is None else str(v) for v in r))
'''

STUBS = r'''
CALLS=$TMP/calls.log
: >"$CALLS"
db() {
  local sql=$1 id
  printf 'SQL: %s\n' "${sql//$'\n'/ }" >>"$CALLS"
  if [[ $sql == SELECT* ]]; then
    [[ ${DB_FAIL_READ:-0} == 1 ]] && return 1
    [[ ${DB_MALFORMED:-0} == 1 ]] && { echo 'garbage-row'; return 0; }
  fi
  if [[ $sql == UPDATE* && -n ${DB_RACE_SQL:-} && ! -e $TMP/raced ]]; then
    : >"$TMP/raced"
    printf '%s\n' "$DB_RACE_SQL" | sqlrun >/dev/null
  fi
  for id in ${DB_FAIL_WRITE_ID:-}; do
    [[ $sql == UPDATE*"$id"* ]] && return 1
  done
  if [[ -n ${DB_LOST_ROWCOUNT_ID:-} && $sql == UPDATE*"$DB_LOST_ROWCOUNT_ID"* ]]; then
    printf '%s\n' "$sql" | sqlrun >/dev/null
    return 1
  fi
  if [[ -n ${DB_GARBLE_ID:-} && $sql == UPDATE*"$DB_GARBLE_ID"* ]]; then
    printf '%s\n' "$sql" | sqlrun >/dev/null
    echo 'garbled'
    return 0
  fi
  printf '%s\n' "$sql" | sqlrun
}
dbr() { SQL_RAW=1 db "$@"; }  # как в скрипте: dbr = mariadb -N -r
docker() { case "$*" in *"ip route"*) echo '10.0.0.1';; esac; return 0; }
web_container=web-1
backup=$TMP/bk
mkdir -p "$backup"
old_whitelist=""
foreign() { printf '%s\n' "$1" | sqlrun >/dev/null; }
if [[ -n ${MDB_C:-} ]]; then
  sqlrun() { command docker exec -i "$MDB_C" mariadb -uroot -N ${SQL_RAW:+-r} "$MDB_DB"; }
else
  sqlrun() { python3 "$TMP/sql.py" "$TMP/db.sqlite"; }
fi
'''


def _extract(src: str, start: str, end: str) -> str:
    try:
        a = src.index(start)
        b = src.index(end, a + 1)
    except ValueError:
        raise AssertionError(f"anchor {start!r}..{end!r} not found")
    return src[a:b]


def _bypass_functions(src: str) -> str:
    return _extract(src, "verify_bypass_on() {", "stop_writers() {")


def _mdb(sql: str, db: str = "") -> str:
    proc = subprocess.run(
        ["docker", "exec", "-i", MDB, "mariadb", "-uroot", "-N", "-B", *([db] if db else [])],
        input=sql, capture_output=True, text=True, timeout=60,
    )
    assert proc.returncode == 0, proc.stderr
    return proc.stdout


def _mdb_name(tmp: Path) -> str:
    return "t_" + "".join(ch if ch.isalnum() else "_" for ch in tmp.name)


def _db(tmp: Path, rows: dict[str, str | None]) -> Path:
    (tmp / "sql.py").write_text(SQL_PY, encoding="utf-8")
    if MDB:
        name = _mdb_name(tmp)
        values = ", ".join(
            f"(UNHEX('{i}'), {'NULL' if v is None else repr(v)}, 1)" for i, v in rows.items()
        )
        # колонки как в Shopware: id BINARY(16), maintenance_ip_whitelist JSON NULL
        _mdb(f"CREATE DATABASE {name}; USE {name}; CREATE TABLE sales_channel (id BINARY(16) PRIMARY KEY, "
             f"maintenance_ip_whitelist JSON NULL, maintenance TINYINT(1)); INSERT INTO sales_channel VALUES {values};")
        return tmp
    path = tmp / "db.sqlite"
    con = sqlite3.connect(path)
    con.execute("CREATE TABLE sales_channel (id BLOB PRIMARY KEY, maintenance_ip_whitelist TEXT, maintenance INT)")
    for sc_id, val in rows.items():
        con.execute("INSERT INTO sales_channel VALUES (?, ?, 1)", (bytes.fromhex(sc_id), val))
    con.commit()
    con.close()
    return path


def _state(tmp: Path) -> dict[str, str | None]:
    if MDB:
        out = _mdb("SELECT LOWER(HEX(id)), maintenance_ip_whitelist IS NULL, COALESCE(maintenance_ip_whitelist, '') "
                   "FROM sales_channel", _mdb_name(tmp))
        rows = [line.split("\t", 2) for line in out.splitlines()]
        return {i: (None if n == "1" else v) for i, n, v in rows}
    con = sqlite3.connect(tmp / "db.sqlite")
    rows = {bytes(i).hex(): v for i, v in con.execute("SELECT id, maintenance_ip_whitelist FROM sales_channel")}
    con.close()
    return rows


def _run(section: str, driver: str, env: dict[str, str] | None = None,
         rows: dict[str, str | None] | None = None) -> tuple[str, str, dict[str, str | None], Path]:
    tmp = Path(tempfile.mkdtemp(prefix="sw1010-bypass-"))
    _db(tmp, ORIG if rows is None else rows)
    script = tmp / "harness.sh"
    script.write_text(
        "set -Eeuo pipefail\nTMP=" + shlex.quote(str(tmp)) + "\n" + STUBS + "\n" + section + "\n" + driver,
        encoding="utf-8",
    )
    proc = subprocess.run(
        ["bash", str(script)], capture_output=True, text=True,
        env={"PATH": "/usr/bin:/bin", **({"MDB_C": MDB, "MDB_DB": _mdb_name(tmp)} if MDB else {}), **(env or {})},
        timeout=60,
    )
    return proc.stdout, proc.stderr, _state(tmp), tmp


def _upd(sc_id: str, val: str) -> str:
    return f"UPDATE sales_channel SET maintenance_ip_whitelist='{val}' WHERE LOWER(HEX(id))='{sc_id}'"


SRC = SCRIPT.read_text(encoding="utf-8")
FUNCS = _bypass_functions(SRC)
ON_OFF = """
rc_on=0; verify_bypass_on || rc_on=$?
{mid}
rc_off=0; verify_bypass_off || rc_off=$?
printf 'ON=%s OFF=%s\\n' "$rc_on" "$rc_off"
"""


def test_unchanged_control_restores_exact_originals() -> None:
    """Контроль: без внешних правок каждому каналу возвращается ТОЧНО его
    исходное значение — SQL NULL остаётся NULL, JSON [] остаётся []."""
    out, err, state, _ = _run(FUNCS, ON_OFF.format(mid=":"))
    assert "ON=0 OFF=0" in out, f"{out} {err}"
    assert state == ORIG, state


def test_bypass_on_installs_own_value_on_every_channel() -> None:
    """Минимум два канала: собственное временное значение стоит на каждом."""
    out, err, state, _ = _run(FUNCS, "verify_bypass_on; echo ON_OK")
    assert "ON_OK" in out, f"{out} {err}"
    assert set(state.values()) == {OWN}, state


def test_foreign_edit_survives_cleanup_and_is_reported() -> None:
    """P1 repro ревьюера: внешняя правка поля между on и off не стирается;
    off сообщает конфликт ненулевым кодом, остальные каналы восстановлены."""
    out, err, state, _ = _run(FUNCS, ON_OFF.format(mid=f"foreign {shlex.quote(_upd(A, FOREIGN))}"))
    assert "ON=0" in out and "OFF=0" not in out, f"конфликт обязан краснить off: {out} {err}"
    assert state[A] == FOREIGN, f"внешнее значение стёрто: {state}"
    assert state[B] is None and state[C] == "[]", state
    assert "CONFLICT" in err and A in err, f"оператору обязан быть назван канал: {err}"


def test_conflict_keeps_saved_state_and_evidence() -> None:
    """Конфликт не стирает сохранённое состояние канала; evidence — в бэкапе."""
    driver = ON_OFF.format(mid=f"foreign {shlex.quote(_upd(A, FOREIGN))}") + (
        'printf "LEFT=%s\\n" "$(printf %s "$old_whitelist" | grep -c "")"\n'
        'cat "$backup"/bypass-conflict.tsv\n'
    )
    out, err, state, _ = _run(FUNCS, driver)
    assert "LEFT=1" in out, f"в состоянии остаётся ровно конфликтный канал: {out} {err}"
    assert A in out.split("LEFT=1", 1)[1], f"evidence без канала: {out}"


def test_race_between_read_and_install_is_not_overwritten() -> None:
    """Гонка: внешняя запись после SELECT, до UPDATE установки. Безусловный
    UPDATE затёр бы её; условный — нет, и on краснеет."""
    out, err, state, _ = _run(
        FUNCS, "rc=0; verify_bypass_on || rc=$?; echo ON=$rc",
        env={"DB_RACE_SQL": _upd(A, FOREIGN)},
    )
    assert "ON=0" not in out, f"гонка обязана краснить установку: {out} {err}"
    assert state[A] == FOREIGN, f"внешняя запись затёрта установкой: {state}"


def test_race_between_check_and_cleanup_is_not_overwritten() -> None:
    """Гонка на снятии: внешняя запись прямо перед UPDATE снятия (SELECT→UPDATE
    окна нет — условие в самом UPDATE)."""
    driver = """
verify_bypass_on
: >"$TMP/raced"; rm -f "$TMP/raced"
export DB_RACE_SQL={race}
rc=0; verify_bypass_off || rc=$?; echo OFF=$rc
""".format(race=shlex.quote(_upd(A, FOREIGN)))
    out, err, state, _ = _run(FUNCS, driver)
    assert "OFF=0" not in out, f"{out} {err}"
    assert state[A] == FOREIGN, state


def test_read_error_and_malformed_rows_fail_closed_without_writes() -> None:
    """Ошибка чтения и неразборчивая строка — отказ до любой записи."""
    for env in ({"DB_FAIL_READ": "1"}, {"DB_MALFORMED": "1"}):
        out, err, state, tmp = _run(FUNCS, "rc=0; verify_bypass_on || rc=$?; echo ON=$rc", env=env)
        assert "ON=0" not in out, f"{env}: {out} {err}"
        assert state == ORIG, f"{env}: запись при отказе чтения: {state}"
        assert "UPDATE" not in (tmp / "calls.log").read_text(), env


def test_null_and_empty_json_are_distinct() -> None:
    """SQL NULL и JSON [] различаются при сохранении и при возврате."""
    out, err, state, _ = _run(FUNCS, ON_OFF.format(mid=":"), rows={A: None, B: "[]"})
    assert "ON=0 OFF=0" in out, f"{out} {err}"
    assert state == {A: None, B: "[]"}, state


def test_write_error_then_partial_retry_is_idempotent() -> None:
    """Ошибка записи одного канала: остальные восстановлены, состояние канала
    сохранено; повтор без сбоя доводит до исходных значений."""
    driver = """
verify_bypass_on
export DB_FAIL_WRITE_ID={a}
rc1=0; verify_bypass_off || rc1=$?
unset DB_FAIL_WRITE_ID
rc2=0; verify_bypass_off || rc2=$?
rc3=0; verify_bypass_off || rc3=$?
echo R1=$rc1 R2=$rc2 R3=$rc3
""".format(a=A)
    out, err, state, _ = _run(FUNCS, driver)
    assert "R1=0" not in out, f"ошибка записи обязана краснить: {out} {err}"
    assert "R2=0 R3=0" in out, f"повтор обязан довести и быть идемпотентным: {out} {err}"
    assert state == ORIG, state


def test_lost_rowcount_is_error_and_retry_converges() -> None:
    """Запись прошла, а rowcount не получен — ошибка (не успех); повтор видит
    исходное значение и закрывает канал без повторной записи поверх."""
    driver = """
verify_bypass_on
export DB_LOST_ROWCOUNT_ID={a}
rc1=0; verify_bypass_off || rc1=$?
unset DB_LOST_ROWCOUNT_ID
rc2=0; verify_bypass_off || rc2=$?
echo R1=$rc1 R2=$rc2
""".format(a=A)
    out, err, state, _ = _run(FUNCS, driver)
    assert "R1=0" not in out, f"{out} {err}"
    assert "R2=0" in out, f"{out} {err}"
    assert state == ORIG, state


def test_garbled_rowcount_and_missing_row_fail_closed() -> None:
    """Неразборчивый rowcount и пропавшая строка канала — отказ, состояние
    канала сохраняется."""
    garbled = """
verify_bypass_on
export DB_GARBLE_ID={a}
rc=0; verify_bypass_off || rc=$?
printf 'OFF=%s LEFT=%s\\n' "$rc" "$(printf %s "$old_whitelist" | grep -c "")"
""".format(a=A)
    out, err, _, _ = _run(FUNCS, garbled)
    assert "OFF=0" not in out and "LEFT=0" not in out, f"{out} {err}"
    missing = """
verify_bypass_on
foreign "DELETE FROM sales_channel WHERE LOWER(HEX(id))='{a}'"
rc=0; verify_bypass_off || rc=$?
printf 'OFF=%s LEFT=%s\\n' "$rc" "$(printf %s "$old_whitelist" | grep -c "")"
""".format(a=A)
    out, err, _, _ = _run(FUNCS, missing)
    assert "OFF=0" not in out and "LEFT=0" not in out, f"{out} {err}"


# ---------------------------------------------------------------------------
# пути вызова: fail() → restore() и хвост успешного пути
# ---------------------------------------------------------------------------

def test_fail_path_cleans_up_only_after_freeze_and_conflict_forbids_import() -> None:
    """Отказ после verify: снятие байпасса — только в restore() после доказанной
    заморозки и остановки писателей; конфликт → 99 (RECOVERY_REQUIRED), импорт
    БД и файлов запрещён, внешнее значение цело."""
    section = _extract(SRC, "dc() {", "# SW-1010-a (B12/B13)")
    fail_body = _extract(SRC, "fail() {", "trap fail ERR")
    assert "verify_bypass_off || true" not in fail_body, (
        "fail() не снимает байпасс до заморозки и не гасит конфликт"
    )
    driver = """
STAND=1
rolled_back=0; mutation_baseline_taken=0; orders_before=5; barrier_keep=0
freeze_incoming() { echo FREEZE >>"$CALLS"; frozen_pid=999; }
unfreeze_incoming() { echo UNFREEZE >>"$CALLS"; }
dc() { echo "dc $*" >>"$CALLS"; }
web() { echo "web $*" >>"$CALLS"; }
orders_count() { echo 5; }
restore_database() { echo IMPORT >>"$CALLS"; }
rollback_step() { echo "STEP $1" >>"$CALLS"; rollback_steps+=("$1=0"); }
verify_bypass_on
foreign {upd}
rc=0; restore || rc=$?
echo RESTORE=$rc
""".replace("{upd}", shlex.quote(_upd(A, FOREIGN)))
    # секция несёт настоящие db/dbr — заглушки SQLite кладутся поверх неё
    out, err, state, tmp = _run(section + "\n" + STUBS, driver)
    calls = (tmp / "calls.log").read_text().splitlines()
    assert "RESTORE=99" in out, f"{out} {err}"
    assert state[A] == FOREIGN, f"внешнее значение стёрто: {state}"
    assert "IMPORT" not in calls and not any(c.startswith("STEP") for c in calls), calls
    freeze = calls.index("FREEZE")
    cleanup = next(i for i, c in enumerate(calls) if c.startswith("SQL: UPDATE") and i > 4)
    assert freeze < cleanup, f"снятие байпасса до заморозки: {calls}"


SUCCESS_TAIL_DRIVER = """
maintenance_set() {{ echo "MAINT $1" >>"$CALLS"; }}
start_writers() {{ echo START_WRITERS >>"$CALLS"; }}
write_fail_receipt() {{ echo "RECEIPT $1" >>"$CALLS"; }}
cleanup_watchdog() {{ :; }}
barrier_keep=0
verify_bypass_on
{mid}
rc=0; ( {tail}
echo REACHED_DONE >>"$CALLS" ) || rc=$?
echo TAIL=$rc
"""


def _success_tail(src: str) -> str:
    start = src.rindex("trap - ERR\n")
    return _extract(src[start:], "trap - ERR\n", 'python3 - "$receipt_file" "$current"')


def test_success_path_propagates_conflict_not_done() -> None:
    """Успешный путь: конфликт снятия байпасса пробрасывается — нет DONE, нет
    снятия обслуживания и подъёма писателей поверх неизвестного состояния;
    квитанция RECOVERY_REQUIRED; внешнее значение цело."""
    driver = SUCCESS_TAIL_DRIVER.format(
        mid=f"foreign {shlex.quote(_upd(A, FOREIGN))}", tail=_success_tail(SRC))
    out, err, state, tmp = _run(FUNCS, driver)
    calls = (tmp / "calls.log").read_text()
    assert "TAIL=0" not in out and "REACHED_DONE" not in calls, f"{out} {err} {calls}"
    assert "RECEIPT RECOVERY_REQUIRED" in calls, calls
    assert "MAINT 0" not in calls and "START_WRITERS" not in calls, calls
    assert state[A] == FOREIGN, state


def test_success_path_control_reaches_done() -> None:
    """Контроль успешного пути: без внешней правки — исходные значения,
    обслуживание снято, писатели подняты, до DONE доходит."""
    driver = SUCCESS_TAIL_DRIVER.format(mid=":", tail=_success_tail(SRC))
    out, err, state, tmp = _run(FUNCS, driver)
    calls = (tmp / "calls.log").read_text()
    assert "TAIL=0" in out and "REACHED_DONE" in calls, f"{out} {err} {calls}"
    assert "MAINT 0" in calls and "START_WRITERS" in calls, calls
    assert state == ORIG, state
