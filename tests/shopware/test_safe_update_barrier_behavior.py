"""Поведенческие тесты барьера safe-update-v2 (возват ревьюера 10.10, findings 1–3,
SW-1010-B2 kill -9). В отличие от структурного теста, здесь функции скрипта
ИСПОЛНЯЮТСЯ с заглушками docker/systemctl — отказ заглушки обязан краснить барьер
(fail-closed), а не проходить молча. Заглушки пишут вызовы в calls.log — порядок
разморозки проверяется по журналу. Никакого docker/сети/прода: всё в tmp."""

import subprocess
from pathlib import Path

import pytest

PROJECT_ROOT = Path(__file__).resolve().parents[2]
SCRIPT = Path(
    __import__("os").environ.get(
        "SW1010_BARRIER_SCRIPT",
        str(PROJECT_ROOT / ".agent/artifacts/task_73e77b70a2a3/safe-update-v2.proposed"),
    )
)
# красные прогоны против старой версии: git show 8eed792cd:<path>
OLD_REF = "8eed792cd"


def _extract(source_text: str, start_anchor: str, end_anchor: str) -> str:
    # осознанный отказ вместо ValueError: отсутствие якоря — красный факт,
    # а не трейсбек (ревью 10.10: красная база не должна маскироваться)
    try:
        a = source_text.index(start_anchor)
    except ValueError:
        raise AssertionError(
            f"anchor {start_anchor!r} not found — barrier section cannot be extracted"
        )
    try:
        b = source_text.index(end_anchor, a + 1)
    except ValueError:
        raise AssertionError(
            f"anchor {end_anchor!r} not found — barrier section cannot be extracted"
        )
    return source_text[a:b]


def _run(tmp: Path, section: str, driver: str, env: dict[str, str] | None = None) -> tuple[int, str, str, Path]:
    import tempfile

    tmp = Path(tempfile.mkdtemp(prefix="sw1010-behavior-")) if str(tmp) == "/tmp" else tmp
    harness = _harness(tmp, section, driver)
    script = tmp / "harness.sh"
    script.write_text(harness, encoding="utf-8")
    proc = subprocess.run(
        ["bash", str(script)],
        capture_output=True,
        text=True,
        env={"PATH": "/usr/bin:/bin", **(env or {})},
        timeout=120,
    )
    calls = tmp / "calls.log"
    return proc.returncode, proc.stdout, proc.stderr, calls


def _barrier_section(source_text: str) -> str:
    # dc..BG-комментарий: только определения функций барьера. Дальше в скрипте
    # идут BG-подкоманда и топ-левель инициализация главного потока (валидация
    # аргументов exit 64, F08 exit 66, flock) — в harness она не должна
    # исполняться, иначе драйвер не получает управление.
    return _extract(source_text, 'dc() {', '# SW-1010-a (B12/B13)')


def _prelude(tmp: Path) -> str:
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
mutation_before=5  # дайджест-заглушка db() отвечает $ORDERS (5) — мир без внешних мутаций
rolled_back=0
backup_ready=1
maintenance_on=1
old_whitelist=
stopped_units=()
rollback_steps=()
frozen_pid=
watchdog_pid=
barrier_keep=0
stage=composer
CADDY_PID=999
CADDY_STATE=T
ORDERS=5
CALLS={tmp}/calls.log
SAFE_UPDATE_FREEZE_ATTEMPTS=1  # ретрай заморозки не тестируется здесь (медленный сон)
: > "$CALLS"
"""


STUBS = """
docker() {
  local all="$*"
  case "$all" in
    *"pgrep -o caddy"*) echo "$CADDY_PID"; return 0;;
    *"kill -STOP"*) echo "STOP $all" >>"$CALLS"; return ${DOCKER_KILL_RC:-0};;
    *"kill -CONT"*) echo "CONT" >>"$CALLS"; return 0;;
    *"/proc/"*) echo "$CADDY_STATE"; return 0;;
    # дренаж: сэмплер занятости fpm — последовательность занятости из FPM_SEQ_FILE
    # (по строке на вызов), иначе константа FPM_BUSY (умолчание 0 = свободен)
    *"sh -s"*)
      if [[ -n ${FPM_SEQ_FILE:-} && -s $FPM_SEQ_FILE ]]; then
        head -1 "$FPM_SEQ_FILE"
        sed -i 1d "$FPM_SEQ_FILE"
      else
        echo "${FPM_BUSY:-0}"
      fi
      return 0;;
    *mariadb-dump*) return 0;;
    *mariadb*) echo "$ORDERS"; return 0;;
    *) return 0;;
  esac
}
dc() {
  case "$*" in
    *"ps --status running"*) return 0;;  # worker/scheduler не запущены
    *stop*) echo "dc-stop $*" >>"$CALLS"; return ${DC_RC:-0};;
    *) echo "dc $*" >>"$CALLS"; return 0;;
  esac
}
web() { echo "web $*" >>"$CALLS"; if [[ "$*" == *composer* ]]; then echo '{"versions":["v6.7.12.1"]}'; fi; return 0; }
# дренаж: сэмплер занятости fpm (sh -s + heredoc через stdin — тело не в аргументах)
sh_s_calls=0
FPM_SEQ_FILE=${FPM_SEQ_FILE:-}
db() { echo "$ORDERS"; return 0; }
# круг 12: verify_bypass_on читает сохранённые значения через raw-клиент dbr
dbr() { db "$@"; }
SYSTEMCTL_FLAG={tmp}/systemctl-stopped
: > "$SYSTEMCTL_FLAG"
systemctl() {
  local verb=$1; shift
  [[ ${1:-} == --quiet ]] && shift
  local unit=${1:-}
  case "$verb" in
    is-active) grep -qxF "$unit" "$SYSTEMCTL_FLAG" 2>/dev/null && return 1 || return 0;;
    is-enabled) return 0;;
    list-unit-files) echo "$unit"; return 0;;
    stop) echo "systemctl-stop $unit" >>"$CALLS"; [[ -n ${SYSTEMCTL_STOP_RC:-} && $SYSTEMCTL_STOP_RC != 0 ]] && return "$SYSTEMCTL_STOP_RC"; echo "$unit" >>"$SYSTEMCTL_FLAG"; return 0;;
    start) grep -vxF "$unit" "$SYSTEMCTL_FLAG" 2>/dev/null | head -1 >/dev/null; sed -i "\\|^$unit$|d" "$SYSTEMCTL_FLAG" 2>/dev/null; return 0;;
  esac
  return 0
}
"""


def _harness(tmp: Path, section: str, driver: str) -> str:
    # секция идёт ДО заглушек: заглушки перекрывают оригинальные dc/web/db;
    # export — bash -c внутри скрипта тоже видит заглушки
    return (_prelude(tmp) + "\n" + section + "\n" + STUBS.replace("{tmp}", str(tmp))
            + "\nexport -f docker dc web db systemctl 2>/dev/null || true\n" + driver)


def test_freeze_is_fail_closed_when_stop_fails() -> None:
    """Finding 1: отказ kill -STOP обязан краснить freeze_incoming, frozen_pid пуст."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
DOCKER_KILL_RC=42
PHP_CPU=5
SAFE_UPDATE_POLL=0
rc=0; freeze_incoming || rc=$?
printf 'FREEZE_RC=%s frozen=%s\\n' "$rc" "${frozen_pid:-NONE}"
"""
    rc, out, err, _ = _run(Path("/tmp"), section, driver)
    assert "FREEZE_RC=0" not in out, f"freeze обязан быть fail-closed: {out} {err}"
    assert "frozen=NONE" in out, f"при отказе заморозки frozen_pid не заполняется: {out}"


def test_freeze_verifies_state_and_drains() -> None:
    """Finding 1: успех = SIGSTOP + state T + дренаж, вызовы в журнале."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
PHP_CPU=5
SAFE_UPDATE_POLL=0
freeze_incoming; rc=$?
printf 'FREEZE_RC=%s frozen=%s\\n' "$rc" "${frozen_pid:-NONE}"
"""
    rc, out, err, calls = _run(Path("/tmp"), section, driver)
    assert "FREEZE_RC=0" in out, f"{out} {err}"
    assert "frozen=999" in out
    # дословная команда: подстрока «STOP» матчится и с «kill -STOPX»
    assert "kill -STOP " in calls.read_text()
    assert "php drained" in out


def test_freeze_drain_not_proven_while_fpm_busy() -> None:
    """P1-4: занятые воркеры fpm (принятые соединения) — дрейн НЕ доказан,
    freeze обязан краснеть по таймауту, а не проходить по «стабильному CPU»."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
FPM_BUSY=5
SAFE_UPDATE_DRAIN_WAIT=1
SAFE_UPDATE_POLL=0
freeze_incoming; rc=$?
printf 'FREEZE_RC=%s frozen=%s\\n' "$rc" "${frozen_pid:-NONE}"
"""
    rc, out, err, _ = _run(Path("/tmp"), section, driver)
    assert "FREEZE_RC=0" not in out, f"дренаж при занятых воркерах обязан краснить: {out} {err}"
    assert "drain not proven within timeout" in err, f"{out} {err}"
    assert "busy fpm sessions: 5" in err


def test_freeze_drain_counts_fpm_sampler_failure_as_red() -> None:
    """P1-4: сэмплер вернул мусор/-1 (сокет не найден) — fail-closed, а не ноль."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    for stub_value in ("-1", "garbage"):
        driver = f"""
FPM_BUSY={stub_value}
SAFE_UPDATE_DRAIN_WAIT=1
SAFE_UPDATE_POLL=0
freeze_incoming; rc=$?
printf 'FREEZE_RC=%s frozen=%s\\n' "$rc" "${{frozen_pid:-NONE}}"
"""
        rc, out, err, _ = _run(Path("/tmp"), section, driver)
        assert "FREEZE_RC=0" not in out, f"сэмплер '{stub_value}' обязан краснить: {out} {err}"
        assert "drain NOT proven" in err, f"{out} {err}"


def test_freeze_drain_completes_when_busy_requests_finish() -> None:
    """P1-4: занятость→покой: два замера с занятыми воркерами, затем три нуля —
    дрейн признаётся только после фактического опустошения."""
    import tempfile
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    tmp = Path(tempfile.mkdtemp(prefix="sw1010-drain-"))
    seq = tmp / "fpm-seq.txt"
    seq.write_text("5\n5\n0\n0\n0\n", encoding="utf-8")
    driver = f"""
FPM_SEQ_FILE={seq}
SAFE_UPDATE_POLL=0
freeze_incoming; rc=$?
printf 'FREEZE_RC=%s frozen=%s\\n' "$rc" "${{frozen_pid:-NONE}}"
"""
    rc, out, err, calls = _run(Path("/tmp"), section, driver)
    assert "FREEZE_RC=0" in out, f"{out} {err}"
    assert "frozen=999" in out
    assert "php drained" in out


def test_restore_holds_barrier_when_consistency_fails() -> None:
    """P1-5: провал консистентности после отката — писатели НЕ открываются:
    нет CONT, нет рестарта сервисов, воркеры стопорятся заново, заморозка держится."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
frozen_pid=999
# переопределение ПОВЕРХ заглушек: composer show вернул чужую версию —
# консистентность проваливается
web() {
  if [[ "$*" == *composer* ]]; then echo '{"versions":["v42.0.0"]}'; return 0; fi
  echo "web $*" >>"$CALLS"; return 0
}
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s frozen=%s cont_calls=%s\\n' "$rc" "${frozen_pid:-NONE}" "$(grep -c CONT "$CALLS")"
"""
    rc, out, err, calls = _run(Path("/tmp"), section, driver)
    assert "RESTORE_RC=1" in out, f"{out} {err}"
    assert "frozen=999" in out, f"заморозка обязана держаться: {out}"
    assert "cont_calls=0" in out, f"HTTP не должен открываться при провале консистентности: {out}"
    calls_text = calls.read_text()
    assert "dc restart" not in calls_text, "сервисы не должны рестартовать при провале консистентности"
    assert "dc-stop stop worker scheduler" in calls_text, "воркеры обязаны быть остановлены заново"
    assert "restore: rollback steps FAILED" in err, f"{out} {err}"


def test_stop_writers_is_fail_closed_when_systemctl_fails() -> None:
    """Finding 1: отказ systemctl stop обязан краснить stop_writers."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
SYSTEMCTL_STOP_RC=42
rc=0; stop_writers || rc=$?
printf 'STOP_WRITERS_RC=%s units=%s\\n' "$rc" "${#stopped_units[@]}"
"""
    rc, out, err, _ = _run(Path("/tmp"), section, driver)
    assert "STOP_WRITERS_RC=0" not in out, f"stop_writers обязан быть fail-closed: {out} {err}"


def test_stop_writers_stops_timer_and_service() -> None:
    """Finding 1: останавливается и таймер, и его .service."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
stop_writers; rc=$?
printf 'STOP_WRITERS_RC=%s units=%s\\n' "$rc" "${#stopped_units[@]}"
"""
    rc, out, err, calls = _run(Path("/tmp"), section, driver)
    assert "STOP_WRITERS_RC=0" in out, f"{out} {err}"
    calls_text = calls.read_text()
    assert "systemctl-stop hollywool-sync-daily.timer" in calls_text
    assert "systemctl-stop hollywool-sync-daily.service" in calls_text
    assert "dc-stop stop worker scheduler" in calls_text


def test_stop_writers_fails_closed_when_dc_ps_errors() -> None:
    """Ревью-5 P1 (PR-тред ...197): сбой самого dc ps (rc=42) — отказ
    («писатели НЕ доказанно остановлены»), а не тихий успех с пустым выводом.
    Контрольная мутация: старый пайплайн `dc ps | grep` — тест краснеет."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
dc() {
  case "$*" in
    *"ps --status running"*) return 42;;
    *"stop"*) echo "dc-stop $*" >>"$CALLS"; return 0;;
    *) return 0;;
  esac
}
rc=0; stop_writers || rc=$?
printf 'STOP_WRITERS_RC=%s\\n' "$rc"
"""
    rc, out, err, _ = _run(Path("/tmp"), section, driver)
    assert "STOP_WRITERS_RC=0" not in out, f"сбой dc ps обязан краснить stop_writers: {out} {err}"
    assert "dc ps failed rc=42" in err, f"{out} {err}"


def test_start_writers_fails_closed_when_containers_not_running() -> None:
    """Ревью-5 P1 (PR-тред ...205): после dc start контейнеры обязаны быть
    доказанно running — пустой dc ps = отказ, а не успех с квитанцией DONE.
    Контрольная мутация: старое `|| true` — тест краснеет."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
stopped_units=()
rc=0; start_writers || rc=$?
printf 'START_RC=%s\\n' "$rc"
"""
    rc, out, err, _ = _run(Path("/tmp"), section, driver)
    assert "START_RC=0" not in out, f"пустой dc ps после старта обязан краснить: {out} {err}"
    assert "not running after start" in err, f"{out} {err}"


def test_start_writers_proves_running_containers_and_units() -> None:
    """Ревью-5 P1 (PR-тред ...205): зелёный контроль — поднятый юнит и
    видимые в dc ps worker/scheduler дают rc=0."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
stopped_units=(hollywool-sync-daily.timer)
dc() {
  case "$*" in
    *"ps --status running"*) echo 'web worker scheduler'; return 0;;
    *) echo "dc $*" >>"$CALLS"; return 0;;
  esac
}
rc=0; start_writers || rc=$?
printf 'START_RC=%s\\n' "$rc"
"""
    rc, out, err, _ = _run(Path("/tmp"), section, driver)
    assert "START_RC=0" in out, f"поднятые писатели обязаны давать rc=0: {out} {err}"


def test_start_writers_fails_closed_when_unit_not_active() -> None:
    """Ревью-5 P1 (PR-тред ...205): юнит, не поднявшийся после systemctl start,
    краснит start_writers (fail-closed), а не глотается."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
stopped_units=(hollywool-sync-daily.timer)
systemctl() {
  case "$1" in
    is-active) return 1;;
    start) return 0;;
    *) return 0;;
  esac
}
rc=0; start_writers || rc=$?
printf 'START_RC=%s\\n' "$rc"
"""
    rc, out, err, _ = _run(Path("/tmp"), section, driver)
    assert "START_RC=0" not in out, f"не поднятый юнит обязан краснить: {out} {err}"
    assert "not active after start" in err, f"{out} {err}"


def test_verify_bypass_on_saves_whitelist_per_channel() -> None:
    """Ревью-5 P1 (PR-тред ...208): белый список читается ПОКАНАЛЬНО (пары
    id+значение), а не LIMIT 1 одного канала. Круг 13: SQL NULL хранится
    отдельным флагом, запись — условная (`<=>` исходному) с ROW_COUNT()."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
db() {
  if [[ "$1" == SELECT* ]]; then printf 'SQL: %s\\n' "$1" >>"$CALLS"; printf '%s\\t0\\t["1.2.3.4"]\\n%s\\t1\\t\\n' aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb; return 0; fi
  printf 'SQL: %s\\n' "${1//$'\\n'/ }" >>"$CALLS"; echo 1; return 0
}
docker() { case "$*" in *"ip route"*) echo '10.0.0.1'; return 0;; *) return 0;; esac; }
verify_bypass_on; rc=$?
printf 'ON_RC=%s rows=%s\\n' "$rc" "$(printf '%s' "$old_whitelist" | grep -c '')"
"""
    rc, out, err, calls = _run(Path("/tmp"), section, driver)
    calls_text = calls.read_text()
    assert "ON_RC=0 rows=2" in out, f"байпасс обязан сохранить 2 канала: {out} {err}"
    select = [l for l in calls_text.splitlines() if l.startswith("SQL: SELECT")]
    assert select and "LIMIT 1" not in select[0], (
        f"SELECT обязан быть поканальным (без LIMIT 1): {select}"
    )
    assert "CHAR(9)" in select[0] and "HEX(id)" in select[0], select
    assert "maintenance_ip_whitelist IS NULL" in select[0], "SQL NULL отдельно от значения"
    updates = [l for l in calls_text.splitlines() if l.startswith("SQL: UPDATE")]
    assert len(updates) == 2, updates
    assert all("<=>" in u and "ROW_COUNT()" in u for u in updates), updates
    assert "maintenance_ip_whitelist <=> NULL" in calls_text, "NULL-канал сравнивается с NULL"


def test_verify_bypass_off_restores_each_channel_value() -> None:
    """Ревью-5 P1 (PR-тред ...208): каждому каналу — его собственное значение
    (SQL-кавычки с экранированием), NULL-каналу — NULL; все строки пробуются.
    Круг 13: возврат условный — только поверх собственного значения."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
db() { printf 'SQL: %s\\n' "${1//$'\\n'/ }" >>"$CALLS"; printf '1\\t1\\n'; return 0; }
bypass_own='["gw", "127.0.0.1"]'
old_whitelist=$'aaaa\\t0\\t["10.1.2.3","gw"]\\ncccc\\t1\\t'
old_whitelist=${old_whitelist//aaaa/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa}
old_whitelist=${old_whitelist//cccc/cccccccccccccccccccccccccccccccc}
rc=0; verify_bypass_off || rc=$?
printf 'OFF_RC=%s empty=%s\\n' "$rc" "$([[ -z $old_whitelist ]] && echo yes)"
"""
    rc, out, err, calls = _run(Path("/tmp"), section, driver)
    calls_text = calls.read_text()
    assert "OFF_RC=0 empty=yes" in out, f"{out} {err}"
    assert calls_text.count("UPDATE sales_channel SET maintenance_ip_whitelist='[\"10.1.2.3\",\"gw\"]' WHERE LOWER(HEX(id))='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'") == 1, calls_text
    assert calls_text.count("UPDATE sales_channel SET maintenance_ip_whitelist=NULL WHERE LOWER(HEX(id))='cccccccccccccccccccccccccccccccc'") == 1, "NULL-каналу возвращается NULL"
    assert calls_text.count("AND maintenance_ip_whitelist <=> '[\"gw\", \"127.0.0.1\"]'") == 2, "возврат только поверх своего значения"


def _start_writers_driver() -> str:
    # Возврат 7: драйвер отвечает и по-сервисным вызовам (новый код), и общему
    # ps (старый код 051a09004) — негативы обязаны краснеть на обеих версиях.
    return """
dc() {
  case "$*" in
    'start worker scheduler') return "${START_RC:-0}";;
    'ps --status running worker') printf 'NAME IMAGE COMMAND SERVICE CREATED STATUS PORTS\\n%s\\n' "${WORKER:-}";;
    'ps --status running -q worker') printf '%s\\n' "${WORKER:-}";;
    'ps --status running scheduler') printf 'NAME IMAGE COMMAND SERVICE CREATED STATUS PORTS\\n%s\\n' "${SCHEDULER:-}";;
    'ps --status running -q scheduler') printf '%s\\n' "${SCHEDULER:-}";;
    'ps --status running') printf '%s\\n' "${WORKER:-}${SCHEDULER:+ }${SCHEDULER}";;
    *) return 0;;
  esac
  return 0
}
"""


def _run_start_writers(tmp: Path, env_extra: dict[str, str]) -> tuple[int, str, str]:
    import tempfile
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = _start_writers_driver() + """
rc=0; start_writers || rc=$?
printf 'START_RC=%s\\n' "$rc"
"""
    rc, out, err, _ = _run(Path("/tmp") if str(tmp) == "/tmp" else tmp, section, driver, env_extra)
    return rc, out, err


def test_start_writers_fails_closed_when_only_worker_running() -> None:
    """Возврат 7 (круг DOT-SW1010-TARGET-20261010-2340): живой только worker,
    scheduler лежит — отказ с именем молчащего сервиса, а не rc=0."""
    import tempfile
    _, out, err = _run_start_writers(Path(tempfile.mkdtemp(prefix="sw1010-sw-")), {"WORKER": "worker", "SCHEDULER": ""})
    assert "START_RC=0" not in out, f"частичный запуск обязан краснить: {out} {err}"
    assert "F05: scheduler not running after start" in err, err


def test_start_writers_fails_closed_when_only_scheduler_running() -> None:
    """Возврат 7: живой только scheduler, worker лежит — отказ."""
    import tempfile
    _, out, err = _run_start_writers(Path(tempfile.mkdtemp(prefix="sw1010-sw-")), {"WORKER": "", "SCHEDULER": "scheduler"})
    assert "START_RC=0" not in out, f"частичный запуск обязан краснить: {out} {err}"
    assert "F05: worker not running after start" in err, err


def test_start_writers_proves_each_service_running() -> None:
    """Возврат 7: зелёный контроль — оба сервиса running по отдельным запросам."""
    import tempfile
    rc, out, err = _run_start_writers(Path(tempfile.mkdtemp(prefix="sw1010-sw-")), {"WORKER": "proj-worker-1", "SCHEDULER": "proj-scheduler-1"})
    assert "START_RC=0" in out, f"оба живых сервиса обязаны давать rc=0: {out} {err}"

@pytest.mark.parametrize("worker,scheduler,expected", [
    ("", "", 1), ("worker-id", "", 1), ("", "scheduler-id", 1),
    ("worker-id", "scheduler-id", 0), (" \t", "scheduler-id", 1),
    ("worker-id", " \t", 1),
])
def test_start_writers_rejects_header_only(tmp_path, worker, scheduler, expected):
    """Table headers cannot prove that both writer containers are running."""
    rc, out, err = _run_start_writers(tmp_path, {"WORKER": worker, "SCHEDULER": scheduler})
    assert rc == 0 and f"START_RC={expected}" in out, (out, err)


def test_start_writers_propagates_dc_start_failure() -> None:
    """Возврат 7: отказ dc start пробрасывается (не глотается || true)."""
    import tempfile
    _, out, err = _run_start_writers(Path(tempfile.mkdtemp(prefix="sw1010-sw-")), {"START_RC": "42", "WORKER": "worker", "SCHEDULER": "scheduler"})
    assert "START_RC=0" not in out, f"отказ dc start обязан краснить: {out} {err}"
    assert "dc start failed rc=42" in err, err


def test_rollback_step_records_retry_outcome() -> None:
    """Finding 3: успешный retry записывает 0, повторный сбой — не-ноль."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
n=0
flaky() { n=$((n+1)); (( n > 1 )) && return 0; return 1; }
always_fails() { return 1; }
rollback_step flaky_step flaky
rollback_step failing_step always_fails
printf 'steps=%s\\n' "${rollback_steps[*]}"
"""
    rc, out, err, _ = _run(Path("/tmp"), section, driver)
    assert "flaky_step=0" in out, f"успешный retry обязан записать 0: {out} {err}"
    assert "failing_step=1" in out, f"повторный сбой обязан записать не-ноль: {out} {err}"


def test_restore_keeps_barrier_on_recovery_required() -> None:
    """Finding 2: новый заказ → rc=99, HTTP НЕ размораживается (CONT отсутствует)."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
ORDERS=6
frozen_pid=999
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s frozen=%s cont_calls=%s\\n' "$rc" "${frozen_pid:-NONE}" "$(grep -c CONT "$CALLS")"
"""
    rc, out, err, calls = _run(Path("/tmp"), section, driver)
    assert "RESTORE_RC=99" in out, f"{out} {err}"
    assert "frozen=999" in out, f"RECOVERY_REQUIRED обязан держать заморозку: {out} {err}"
    assert "cont_calls=0" in out, f"HTTP не должен открываться при RECOVERY_REQUIRED: {out}"


def test_restore_opens_http_only_after_consistency() -> None:
    """Finding 2: успешный откат — unfreeze ПОСЛЕДНИМ шагом, после consistency_verify."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
frozen_pid=999
rc=0; restore || rc=$?
order=$(grep -n 'CONT' "$CALLS" | head -1 | cut -d: -f1)
cons=$(awk '/consistency|composer show/{print NR}' "$CALLS" | head -1)
printf 'RESTORE_RC=%s steps=%s cont_line=%s\\n' "$rc" "${rollback_steps[*]}" "${order:-none}"
"""
    rc, out, err, calls = _run(Path("/tmp"), section, driver)
    assert "RESTORE_RC=0" in out, f"{out} {err}"
    steps = out.split("steps=")[1].split("cont_line=")[0].strip()
    assert steps.endswith("incoming_unfreeze=0"), (
        f"unfreeze обязан быть последним шагом отката: {steps}"
    )


def test_watchdog_resumes_after_kill9() -> None:
    """SW-1010-B2: kill -9 родителя → сирота-watchdog делает SIGCONT (в actions.log)."""
    import tempfile, time, os, signal
    tmp = Path(tempfile.mkdtemp(prefix="sw1010-kill9-"))
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
SAFE_UPDATE_WATCHDOG_TIMEOUT=3
SAFE_UPDATE_POLL=0
PHP_CPU=5
start_watchdog
sleep 300
"""
    harness = _harness(tmp, section, driver)
    script = tmp / "victim.sh"
    script.write_text(harness, encoding="utf-8")
    with (tmp / "victim.out").open("w") as vout:
        proc = subprocess.Popen(
            ["bash", str(script)],
            stdout=vout,
            stderr=vout,
            env={"PATH": "/usr/bin:/bin"},
            start_new_session=True,
        )
    time.sleep(2)
    os.kill(proc.pid, signal.SIGKILL)  # kill -9 родителя: trap не сработает
    proc.poll()  # реап как делает init/systemd: иначе PID остаётся зомби и kill -0 «жив»
    deadline = time.time() + 30
    actions = tmp / "watchdog-actions.log"
    content = ""
    while time.time() < deadline:
        if actions.exists():
            content = actions.read_text()
            if "SIGCONT" in content:
                break
        time.sleep(1)
    assert "SIGCONT" in content, (
        "watchdog обязан сделать SIGCONT после kill -9 родителя (лог пуст)"
    )
    assert '"scope":"freeze_only"' in content, "B10: scope — только снятие freeze"
    assert '"orphan_composer_killed":true' in content, "B10: осиротевший composer убит"
    assert '"data_consistent":false' in content and '"service_ready":false' in content, (
        "B10: watchdog НЕ заявляет целостность данных и готовность сервиса"
    )


def test_bg_bluegreen_guard_and_layout() -> None:
    """SW-1010-a: BG-подготовка мутирует ТОЛЬКО отдельный каталог/контейнер;
    живой root защищён fail-closed гейтами: BG_DIR!=live, BG_CONTAINER!=web,
    маунт /var/www/html == bg_dir; общий flock с основным потоком; честная
    частичная квитанция BG-PREPARED (switch_ready=false, pending непуст).
    Контрольная мутация: удаление гейта → тест обязан покраснеть."""
    script = Path(
        __import__("os").environ.get(
            "SW1010_BARRIER_SCRIPT",
            str(Path(PROJECT_ROOT / ".agent/artifacts/task_73e77b70a2a3/safe-update-v2.proposed")),
        )
    )
    src = script.read_text(encoding="utf-8")
    assert "prepare-blue-green" in src, "BG-режим отсутствует"
    assert "BG_DIR must differ from live root" in src, (
        "fail-closed гейт BG_DIR!=live отсутствует — фикс сломан"
    )
    bg_block = src[src.index("if [[ ${1:-} == prepare-blue-green ]]"):src.index("if [[ $check_only -eq 1 ]]; then")]
    assert "must differ" in bg_block
    # P1-1: изоляция контейнера — имя + фактический маунт /var/www/html
    assert "BG_CONTAINER must differ from live web container" in bg_block, (
        "гейт BG_CONTAINER!=web отсутствует"
    )
    assert "must bind exactly bg_dir" in bg_block, "гейт маунта /var/www/html==bg_dir отсутствует"
    assert 'docker inspect' in bg_block, "маунт не проверяется через docker inspect"
    # P1-2: общий лок с основным потоком ДО мутаций
    assert "flock -n 9" in bg_block and "safe-update.lock" in bg_block, (
        "BG-режим не берёт общий flock — параллельные мутации возможны"
    )
    # P1-3: честная частичная квитанция без права переключения
    assert "BG-PREPARED" in bg_block and "BG-READY" not in bg_block.replace("BG-PREPARED", ""), (
        "квитанция обязана быть BG-PREPARED (частичная), не BG-READY"
    )
    assert '"switch_ready":False' in bg_block or '"switch_ready": false' in bg_block
    assert "es:index" in bg_block and "F11" in bg_block, "pending-список неполный"
    # согласованность с основным потоком: те же шаги обновления
    for step in ("system:update:finish", "build-storefront", "theme:compile"):
        assert step in bg_block, f"BG-последовательность без {step} (P1-3)"
    # мутации BG идут против bg_container, не живого web-контейнера
    composer_line = [l for l in bg_block.splitlines() if "composer require --no-scripts" in l]
    assert composer_line and 'bg_web' in composer_line[0], (
        "composer в BG-режиме обязан идти через bg_web (bg_container)"
    )
    assert 'docker exec "$web_container"' not in bg_block, (
        "BG-режим не должен трогать живой web-контейнер (только bg_container)"
    )


# Исполняемая docker-заглушка BG-прогонов (общая для _bg_run и сигнального теста).
# Отвечает как живой стек: версия, маунт и образ через inspect, флаг
# BLUE_GREEN_DEPLOYMENT и права пользователя приложения (ручки SW1010_STUB_*,
# по умолчанию проходные), дамп с хвостом «Dump completed», одноразовый
# trial-контейнер; SQL через stdin (-i) разбирается по тексту запроса.
BG_DOCKER_STUB = r"""#!/usr/bin/env bash
log() { printf 'docker %s\n' "$*" >> "${SW1010_DOCKER_LOG:?}"; }
default_grants=$'DB\tshopware\nGRANT\tGRANT ALL PRIVILEGES ON `shopware`.* TO `shopware`@`%`\nLOGBIN\t0\t0'
default_dump=$'CREATE TABLE `order` (id int);\n-- Dump completed on 2026-10-14 18:00:00'
case "$*" in
  *"composer show"*) printf '{"versions":["v%s"]}' "${SW1010_STUB_CURRENT:-6.7.12.1}"; exit 0;;
  *inspect*Config.Image*) printf '%s' 'mariadb:stub'; exit 0;;
  *inspect*) printf '%s' "${SW1010_STUB_MOUNT:-}"; exit 0;;
  *"bin/console --version"*) printf 'Shopware 6.7.15.1 (env: prod, debug: false)'; exit 0;;
  "exec web-live "*BLUE_GREEN_DEPLOYMENT*) log "$@"; printf '%s' "${SW1010_STUB_BG_FLAG_LIVE-1}"; exit "${SW1010_STUB_BG_FLAG_RC:-0}";;
  *BLUE_GREEN_DEPLOYMENT*) log "$@"; printf '%s' "${SW1010_STUB_BG_FLAG-1}"; exit "${SW1010_STUB_BG_FLAG_RC:-0}";;
  *"SHOW GRANTS"*) log "$@"; printf '%s\n' "${SW1010_STUB_GRANTS-$default_grants}"; exit "${SW1010_STUB_GRANTS_RC:-0}";;
  *mariadb-dump*) log "$@"; printf '%s\n' "${SW1010_STUB_DUMP-$default_dump}"; exit "${SW1010_STUB_DUMP_RC:-0}";;
  "ps -aq --filter label=purpose=bg-backup-trial"*) log "$@"; printf '%s\n' ${SW1010_STUB_STALE_TRIALS-}; exit "${SW1010_STUB_STALE_RC:-0}";;
  "run "*) log "$@"; echo trial-cid; exit 0;;
  *"mariadb-admin --protocol=tcp"*) log "$@"; exit "${SW1010_STUB_TRIAL_PING_RC:-0}";;
  *"mariadb-admin ping"*) exit 0;;
  "exec -i bg-trial-"*) log "$@"; cat > "${SW1010_DOCKER_LOG}.trial-load"; exit 0;;
  "exec bg-trial-"*information_schema*) printf '%s\n' "${SW1010_STUB_TRIAL_TABLES-1}"; exit 0;;
  "exec bg-trial-"*) log "$@"; exit 0;;
  *mariadb*)
    sql=""; [[ " $* " == *" -i "* ]] && sql=$(cat)
    case "$sql" in
      *"FROM migration"*) printf '%s\n' "${SW1010_STUB_EXECUTED-}";;
      *data_length*) printf '%s\n' "${SW1010_STUB_DB_BYTES-1048576}";;
      *information_schema.TABLES*) echo order;;
      *CHECKSUM*) [[ -n ${SW1010_STUB_CHECKSUM_RC:-} ]] && exit "$SW1010_STUB_CHECKSUM_RC"; [[ -n ${SW1010_STUB_CHECKSUM_EMPTY:-} ]] || printf 'order\t42\n';;
      *) echo 1;;
    esac
    exit 0;;
  *"composer require"*) log "$@"; sleep "${SW1010_COMPOSER_SLEEP:-0}"; exit 0;;
  *) log "$@"; exit 0;;
esac
"""


# df на PATH рядом с docker-заглушкой: проверка места под BG-дамп не зависит
# от диска машины, где идут тесты
DF_STUB = r"""#!/usr/bin/env bash
[[ -n ${SW1010_STUB_DF_RC:-} ]] && exit "$SW1010_STUB_DF_RC"
printf 'Avail\n%s\n' "${SW1010_STUB_DF_AVAIL_KB:-999999999}"
"""


def _bg_fixture_vendor(bg_dir: Path) -> None:
    """Классы миграций BG-кода для списка pending (файлы, как в vendor)."""
    mig = bg_dir / "vendor/shopware/core/Migration/V6_7"
    mig.mkdir(parents=True, exist_ok=True)
    (mig / "Migration1700000000BgStub.php").write_text("<?php\n", encoding="utf-8")


def _bg_run(tmp: Path, env_extra: dict[str, str]) -> tuple[subprocess.CompletedProcess, Path]:
    """Интеграционный прогон реального скрипта prepare-blue-green с исполняемым
    docker-стабом на PATH (как у проверяющего): docker exec пишется в журнал,
    inspect отвечает SW1010_STUB_MOUNT, composer show/--version/mariadb — валидные данные."""
    import os, subprocess, tempfile
    tmp = Path(tempfile.mkdtemp(prefix="sw1010-bg-")) if str(tmp) == "/tmp" else tmp
    (tmp / "live").mkdir(exist_ok=True)
    (tmp / "next").mkdir(exist_ok=True)
    (tmp / "receipts").mkdir(exist_ok=True)
    _bg_fixture_vendor(tmp / "next")
    docker_log = tmp / "docker-calls.log"
    docker_log.touch()
    stub_dir = tmp / "bin"
    stub_dir.mkdir(exist_ok=True)
    (stub_dir / "docker").write_text(
        BG_DOCKER_STUB,
        encoding="utf-8",
    )
    (stub_dir / "docker").chmod(0o755)
    (stub_dir / "df").write_text(DF_STUB, encoding="utf-8")
    (stub_dir / "df").chmod(0o755)
    script = Path(
        os.environ.get(
            "SW1010_BARRIER_SCRIPT",
            str(PROJECT_ROOT / "scripts/server/hollywool_safe_update_v2.sh"),
        )
    )
    env = {
        "PATH": f"{stub_dir}:/usr/bin:/bin",
        "SAFE_UPDATE_STAND": "1",
        "SAFE_UPDATE_ROOT": str(tmp / "live"),
        "SAFE_UPDATE_BG_DIR": str(tmp / "next"),
        "SAFE_UPDATE_BG_CONTAINER": "bg-c",
        "SAFE_UPDATE_WEB": "web-live",
        "SAFE_UPDATE_DB": "db-c",
        "SAFE_UPDATE_RECEIPT_ROOT": str(tmp / "receipts"),
        "SAFE_UPDATE_BACKUP_ROOT": str(tmp / "backups"),
        "SW1010_STUB_MOUNT": str(tmp / "next"),
        "SW1010_DOCKER_LOG": str(docker_log),
        **env_extra,
    }
    proc = subprocess.run(
        ["bash", str(script), "prepare-blue-green", "6.7.15.1"],
        capture_output=True,
        text=True,
        env=env,
        timeout=120,
    )
    return proc, docker_log


def test_bg_signal_kills_bg_composer_and_writes_receipt() -> None:
    """Ревью-5 P1 (PR-тред ...212): TERM во время BG-composer — осиротевший
    composer убивается в bg_container (НЕ в живом web-live), EXIT-trap не
    снят — bg_exit пишет квитанцию BG-FAILED. Контрольная мутация: старый
    trap on_signal — тест краснеет (pkill уходит в web-live, квитанции нет)."""
    import signal, subprocess, tempfile, time
    tmp = Path(tempfile.mkdtemp(prefix="sw1010-bg-sig-"))
    (tmp / "live").mkdir(exist_ok=True)
    (tmp / "next").mkdir(exist_ok=True)
    (tmp / "receipts").mkdir(exist_ok=True)
    _bg_fixture_vendor(tmp / "next")
    docker_log = tmp / "docker-calls.log"
    docker_log.touch()
    stub_dir = tmp / "bin"
    stub_dir.mkdir(exist_ok=True)
    (stub_dir / "docker").write_text(
        BG_DOCKER_STUB,
        encoding="utf-8",
    )
    (stub_dir / "docker").chmod(0o755)
    env = {
        "PATH": f"{stub_dir}:/usr/bin:/bin",
        "SAFE_UPDATE_STAND": "1",
        "SAFE_UPDATE_ROOT": str(tmp / "live"),
        "SAFE_UPDATE_BG_DIR": str(tmp / "next"),
        "SAFE_UPDATE_BG_CONTAINER": "bg-c",
        "SAFE_UPDATE_WEB": "web-live",
        "SAFE_UPDATE_DB": "db-c",
        "SAFE_UPDATE_RECEIPT_ROOT": str(tmp / "receipts"),
        "SAFE_UPDATE_BACKUP_ROOT": str(tmp / "backups"),
        "SW1010_STUB_MOUNT": str(tmp / "next"),
        "SW1010_DOCKER_LOG": str(docker_log),
        "SW1010_COMPOSER_SLEEP": "5",
    }
    proc = subprocess.Popen(
        ["bash", str(SCRIPT), "prepare-blue-green", "6.7.15.1"],
        stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, env=env,
    )
    deadline = time.time() + 30
    while time.time() < deadline and proc.poll() is None:
        if "composer require" in docker_log.read_text():
            break
        time.sleep(0.05)
    proc.send_signal(signal.SIGTERM)
    proc.wait(timeout=60)
    log = docker_log.read_text()
    assert "composer require" in log, f"BG-composer не начался, тест не состоялся: {log}"
    pkill_lines = [l for l in log.splitlines() if "pkill" in l]
    assert pkill_lines, f"осиротевший composer не убит: {log}"
    assert all("bg-c" in l and "web-live" not in l for l in pkill_lines), (
        f"pkill обязан идти в bg_container, не в живой web: {pkill_lines}"
    )
    receipts = list((tmp / "receipts").glob("*-bg-prepare.json"))
    assert receipts and any("BG-FAILED" in p.read_text() for p in receipts), (
        "квитанция BG-FAILED по сигналу обязана быть (EXIT-trap не снят)"
    )
    assert proc.returncode in (130, 143), f"rc={proc.returncode}"


def test_bg_rejects_same_container_as_live() -> None:
    """P1-1 негатив: BG_CONTAINER == живой web → rc=64 ДО любых мутаций."""
    import tempfile
    proc, log = _bg_run(Path(tempfile.mkdtemp()), {"SAFE_UPDATE_BG_CONTAINER": "web-live"})
    assert proc.returncode == 64, f"{proc.returncode}: {proc.stdout} {proc.stderr}"
    assert "BG_CONTAINER must differ from live web container" in proc.stderr
    assert "composer" not in log.read_text(), "мутация началась до гейта изоляции"


def test_bg_rejects_mount_mismatch() -> None:
    """P1-1 негатив: маунт /var/www/html BG-контейнера указывает на живой root,
    а не на bg_dir → rc=64 до мутаций (алиас маунта не проходит)."""
    import tempfile
    tmp = Path(tempfile.mkdtemp())
    proc, log = _bg_run(tmp, {"SW1010_STUB_MOUNT": str(tmp / "live")})
    assert proc.returncode == 64, f"{proc.returncode}: {proc.stdout} {proc.stderr}"
    assert "must bind exactly bg_dir" in proc.stderr
    assert "composer" not in log.read_text(), "мутация началась до гейта маунта"


def test_bg_requires_free_lock_and_proves_contention() -> None:
    """P1-2: BG берёт общий flock: при удержании квитанционного лока — rc=75;
    после освобождения — штатный прогон (rc=0)."""
    import os, subprocess, tempfile, time
    tmp = Path(tempfile.mkdtemp())
    (tmp / "live").mkdir(exist_ok=True)
    (tmp / "next").mkdir(exist_ok=True)
    (tmp / "receipts").mkdir(exist_ok=True)
    lock = tmp / "receipts" / "safe-update.lock"
    holder = subprocess.Popen(
        ["flock", "-n", str(lock), "-c", "sleep 20"],
        env={"PATH": "/usr/bin:/bin"},
        start_new_session=True,
    )
    try:
        time.sleep(0.5)
        proc, _ = _bg_run(tmp, {})
        assert proc.returncode == 75, f"ожидание 75 при удержании лока: {proc.returncode}: {proc.stderr}"
        assert "another instance is running" in proc.stderr
    finally:
        # лок наследуется дочерним процессом flock — убиваем всю группу,
        # иначе «освобождение» оставляет лок у sleep
        os.killpg(os.getpgid(holder.pid), 15)
        holder.wait(timeout=10)
    proc2, _ = _bg_run(tmp, {})
    assert proc2.returncode == 0, f"свободный лок обязан дать rc=0: {proc2.returncode}: {proc2.stderr}"


def test_bg_prepared_receipt_is_partial_no_switch() -> None:
    """P1-3: успешный прогон выдаёт BG-PREPARED с switch_ready=false и непустым
    pending — квитанция НЕ заявляет готовность к переключению."""
    import json, tempfile
    tmp = Path(tempfile.mkdtemp())
    proc, log = _bg_run(tmp, {})
    assert proc.returncode == 0, f"{proc.returncode}: {proc.stderr}"
    assert "BG-PREPARED" in proc.stdout and "switch_ready=false" in proc.stdout
    receipts = sorted((tmp / "receipts").glob("*bg-prepare.json"))
    assert receipts, "квитанция BG-PREPARED не записана"
    data = json.loads(receipts[-1].read_text(encoding="utf-8"))
    assert data["status"] == "BG-PREPARED"
    assert data["switch_ready"] is False
    assert data["pending"] and all(isinstance(p, str) and p for p in data["pending"])
    assert data["from"] == "6.7.12.1" and data["to"] == "6.7.15.1"
    # полная последовательность подготовки реально исполнена против bg-контейнера
    calls = log.read_text()
    for step in ("composer require", "database:migrate", "system:update:finish", "build-storefront", "theme:compile"):
        assert step in calls, f"шаг {step} не исполнен в BG"


def test_bg_failed_receipt_on_migrations_injection() -> None:
    """P1-3: отказ на bg-migrations → квитанция BG-FAILED с failed_stage и
    предупреждением про общую живую БД; композер исполнен, миграции нет."""
    import json, tempfile
    tmp = Path(tempfile.mkdtemp())
    proc, log = _bg_run(tmp, {"SAFE_UPDATE_TEST_FAIL_AT": "bg-migrations"})
    assert proc.returncode != 0
    assert "TEST FAIL injected at stage=bg-migrations" in proc.stdout
    assert "SHARED live DB" in proc.stderr, "нет честного предупреждения про общую БД"
    receipts = sorted((tmp / "receipts").glob("*bg-prepare.json"))
    assert receipts, "квитанция BG-FAILED не записана"
    data = json.loads(receipts[-1].read_text(encoding="utf-8"))
    assert data["status"] == "BG-FAILED"
    assert data["failed_stage"] == "bg-migrations"
    calls = log.read_text()
    assert "composer require" in calls
    assert "database:migrate" not in calls, "мутация БД началась после инъекции отказа"


def test_bg_dir_equal_live_rejected_by_script() -> None:
    """Интеграционный негатив: BG_DIR==live → rc=64 до любых мутаций."""
    import os, tempfile
    script = Path(
        os.environ.get(
            "SW1010_BARRIER_SCRIPT",
            str(Path(PROJECT_ROOT / ".agent/artifacts/task_73e77b70a2a3/safe-update-v2.proposed")),
        )
    )
    tmp = Path(tempfile.mkdtemp(prefix="sw1010-bg-"))
    proc = subprocess.run(
        ["bash", str(script), "prepare-blue-green", "6.7.15.1"],
        capture_output=True,
        text=True,
        env={
            "PATH": "/usr/bin:/bin",
            "SAFE_UPDATE_STAND": "1",
            "SAFE_UPDATE_ROOT": str(tmp / "live"),
            "SAFE_UPDATE_BG_DIR": str(tmp / "live"),
            "SAFE_UPDATE_BG_CONTAINER": "bg-c",
        },
        timeout=60,
    )
    assert proc.returncode == 64, f"ожидание rc=64, получено {proc.returncode}: {proc.stdout} {proc.stderr}"
    assert "BG_DIR must differ" in proc.stderr


def test_restore_holds_barrier_when_early_step_fails_despite_consistency_ok() -> None:
    """Ревью-3 P1: провал РАННЕГО шага (tar 42 дважды) при успешной финальной
    консистентности — рестарта сервисов и CONT нет, заморозка держится,
    barrier_keep включён (агрегат всех шагов, не только последний)."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
STAND=0
frozen_pid=999
tar() { return 42; }
sleep() { :; }
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s frozen=%s keep=%s cont=%s steps=%s\\n' "$rc" "${frozen_pid:-NONE}" "$barrier_keep" "$(grep -c CONT "$CALLS")" "${rollback_steps[*]}"
"""
    rc, out, err, calls = _run(Path("/tmp"), section, driver)
    assert "RESTORE_RC=1" in out, f"{out} {err}"
    assert "files_restore=42" in out
    assert "frozen=999" in out, f"заморозка обязана держаться: {out}"
    assert "keep=1" in out, f"барьер обязан быть включён: {out}"
    assert "cont=0" in out, f"HTTP не должен открываться: {out}"
    calls_text = calls.read_text()
    assert "dc restart" not in calls_text, "рестарт при провале раннего шага запрещён"
    assert "dc-stop stop worker scheduler" in calls_text
    assert "restore: rollback steps FAILED" in err, f"{out} {err}"


def test_restore_holds_barrier_when_services_restart_fails() -> None:
    """Ревью-3: провал самого рестарта (rc=33 дважды) — HTTP не открывается,
    писатели стопорятся заново, барьер держится."""
    section = _barrier_section(SCRIPT.read_text(encoding="utf-8"))
    driver = """
frozen_pid=999
sleep() { :; }
dc() {
  case "$*" in
    *restart*) return 33;;
    *stop*) echo "dc-stop $*" >>"$CALLS"; return 0;;
    *) echo "dc $*" >>"$CALLS"; return 0;;
  esac
}
rc=0; restore || rc=$?
printf 'RESTORE_RC=%s frozen=%s keep=%s cont=%s\\n' "$rc" "${frozen_pid:-NONE}" "$barrier_keep" "$(grep -c CONT "$CALLS")"
"""
    rc, out, err, calls = _run(Path("/tmp"), section, driver)
    assert "RESTORE_RC=1" in out, f"{out} {err}"
    assert "frozen=999" in out, f"заморозка обязана держаться: {out}"
    assert "keep=1" in out
    assert "cont=0" in out
    assert "services restart FAILED" in err, f"{out} {err}"
    assert "dc-stop stop worker scheduler" in calls.read_text()


def _sampler_body() -> str:
    """Точное тело сэмпла занятости fpm из proposed (между <<'EOS' и EOS) —
    негативы исполняют ЕГО, а не подменяют числовой вывод."""
    src = SCRIPT.read_text(encoding="utf-8")
    a = src.index("sh -s <<'EOS'")
    a = src.index("\n", a) + 1
    b = src.index("\nEOS\n", a)
    return src[a:b]


def _run_sampler_body(prefix: str = "", fpm_sock: str | None = None, hold_connection: bool = False) -> tuple[int, str]:
    import os
    import socket
    import subprocess
    import tempfile
    sock_path = fpm_sock
    srv = None
    client = accepted = None
    if sock_path is None:
        sock_path = os.path.join(tempfile.mkdtemp(prefix="sw1010-fpm-"), "fpm.sock")
        srv = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        srv.bind(sock_path)
        srv.listen(1)
        if hold_connection:
            # реальное принятое соединение: у держащего процесса появляется
            # занятая сокет-сессия, которую сэмплер обязан насчитать
            client = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
            client.connect(sock_path)
            accepted, _ = srv.accept()
    try:
        proc = subprocess.run(
            ["sh", "-s"],
            input=prefix + _sampler_body(),
            capture_output=True,
            text=True,
            timeout=30,
            env={"PATH": "/usr/bin:/bin", "FPM_SOCK": sock_path},
        )
        return proc.returncode, proc.stdout.strip()
    finally:
        for s in (accepted, client, srv):
            if s is not None:
                s.close()
        if srv is not None:
            __import__("os").unlink(sock_path)


def test_sampler_fails_closed_when_pgrep_broken() -> None:
    """Ревью-3 P1: pgrep rc=127 — сэмплер недоступен (-1), а не «0 занятых»."""
    import os
    rc, out = _run_sampler_body("pgrep() { return 127; }\n")
    assert rc == 0 and out == "-1", f"fail-open воспроизвёлся: rc={rc} out={out!r}"


def test_sampler_fails_closed_when_listed_worker_has_no_proc() -> None:
    """Перечисленный воркер без /proc/<pid>/fd (исчез/недоступен) — отказ, не ноль."""
    import os
    pid = 4194303  # верхняя граница типового pid_max
    while os.path.exists(f"/proc/{pid}"):
        pid -= 1
    rc, out = _run_sampler_body(f"pgrep() {{ echo {pid}; return 0; }}\n")
    assert rc == 0 and out == "-1", f"fail-open: rc={rc} out={out!r}"


def test_sampler_verified_idle_with_real_fd_enumeration() -> None:
    """Живое перечисление: воркер = сам sh (fd читаются, пайпы — не сокеты) →
    проверенный покой «0», отличимый от недоступного сэмплера (-1)."""
    rc, out = _run_sampler_body("pgrep() { echo $$; return 0; }\n")
    assert rc == 0 and out == "0", f"rc={rc} out={out!r}"


def test_sampler_fails_closed_on_host_without_fpm_pool() -> None:
    """Хост без php-fpm: pgrep завершается с ненулевым rc (пустая энумерация) →
    отказ (-1), а не «пул пуст»."""
    # pgrep подменён заглушкой rc=1 («нет совпадений»): реальный pgrep видит
    # php-fpm хоста (runner живёт на хосте с пулом www) и тест краснел 17.10
    rc, out = _run_sampler_body("pgrep() { return 1; }\n")
    assert rc == 0 and out == "-1", f"ожидался fail-closed: rc={rc} out={out!r}"


def test_sampler_body_has_enumeration_guards() -> None:
    """Структурно: guard'ы pgrep/каталога fd/readlink обязаны уводить в -1,
    а rc grep'а — различаться (0 = занято, 1 = не сокет, >=2 = отказ наблюдения)."""
    body = _sampler_body()
    assert "workers=$(pgrep -f 'php-fpm: pool') || { echo -1; exit 0; }" in body
    assert '[ -d "/proc/$p/fd" ] || { echo -1; exit 0; }' in body
    assert '[ -e "$1" ] || { echo -1; exit 0; }' in body
    assert 't=$(readlink "$fd") || { echo -1; exit 0; }' in body
    # ревью-4 P1: rc grep'а НЕ сливается через || continue
    assert 'grep -q " ${i} " /proc/net/unix || continue' not in body, (
        "rc=1 (не сокет) и rc>=2 (ошибка чтения) снова слиты — fail-open вернулся"
    )
    assert "g=$?" in body and '[ "$g" -eq 1 ] || { echo -1; exit 0; }' in body


def test_sampler_busy_control_counts_accepted_connection() -> None:
    """Ревью-4 контроль: при живом принятом соединении сэмплер обязан насчитать
    занятые сессии (>0) — положительный контроль на реальном сокете."""
    import os
    rc, out = _run_sampler_body(
        f"pgrep() {{ echo {os.getpid()}; return 0; }}\n", hold_connection=True
    )
    assert rc == 0, f"rc={rc}"
    assert out not in ("-1", "0"), f"ожидался_busy>0, получено: {out!r}"
    assert int(out) >= 1


def test_sampler_fails_closed_when_grep_read_errors() -> None:
    """Ревью-4 P1: ошибка чтения /proc/net/unix (grep rc=2) при живом соединении —
    отказ наблюдения (-1), а не 0: rc>=2 закрывает дренаж."""
    import os
    rc, out = _run_sampler_body(
        f"pgrep() {{ echo {os.getpid()}; return 0; }}\ngrep() {{ return 2; }}\n",
        hold_connection=True,
    )
    assert rc == 0 and out == "-1", f"fail-open воспроизвёлся: rc={rc} out={out!r}"
