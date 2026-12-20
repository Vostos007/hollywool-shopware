"""Guard: писательский барьер в патче safe-update-v2 (полоса shopware-update-1010).

Три слоя барьера, каждый обязан быть и стоять в правильном месте:
- F05  фоновые писатели сервера: worker/scheduler контейнеры и sync-таймеры
       останавливаются ДО бэкапа; Shopware maintenance ON.
- F05b самобарьер: flock от параллельного запуска скрипта; --check-only
       барьер не берёт (preflight не создаёт файлов).
- F05c входящие писатели на мутационной фазе: HTTP-приём (витрина, /api,
       /store-api, /webhook) замораживается SIGSTOP'ом caddy до composer
       require и снимается при рестарте/откате — вебхуки платежей,
       интеграции Admin API и внешние агенты не пишут во время миграций.

Скрипт — поставляемый установщик scripts/server/hollywool_safe_update_v2.sh
(ревью-5 P1, PR-тред ...191: барьер обязан проверяться на развёртываемом файле,
а не только на артефакте; зеркальность артефакта охраняет roundtrip-тест);
путь можно переопределить SW1010_BARRIER_SCRIPT для красного прогона.
"""

import subprocess
from pathlib import Path

import pytest

PROJECT_ROOT = Path(__file__).resolve().parents[2]
SCRIPT = Path(
    __import__("os").environ.get(
        "SW1010_BARRIER_SCRIPT",
        str(PROJECT_ROOT / "scripts/server/hollywool_safe_update_v2.sh"),
    )
)


@pytest.fixture(scope="module")
def source() -> str:
    if not SCRIPT.exists():
        pytest.fail(f"barrier script missing: {SCRIPT}")
    return SCRIPT.read_text(encoding="utf-8")


def call_index(source: str, needle: str) -> int:
    """Позиция первого вызова needle вне определений (return -1 если нет)."""
    return source.find(needle)


def test_script_parses() -> None:
    rc = subprocess.run(
        ["bash", "-n", str(SCRIPT)], capture_output=True, text=True
    )
    assert rc.returncode == 0, rc.stderr


def test_f05_stops_background_writers_before_backup(source: str) -> None:
    assert "dc stop worker scheduler" in source
    stopped_sync_units = source.count("hollywool-sync-") + source.count(
        "hollywool-discount-percent-sync"
    )
    assert stopped_sync_units >= 3, "F05: sync-таймеры не перечислены"
    stop_call = source.find("\nstop_writers\n")
    backup_call = source.find('tar -czf "$backup/files.tar.gz"')
    assert stop_call != -1, "stop_writers не вызывается в основном потоке"
    assert backup_call != -1
    assert stop_call < backup_call, "F05: стоп писателей должен идти ДО бэкапа"
    assert "maintenance_set 1" in source


def test_f05b_flock_barrier_is_after_check_only_gate(source: str) -> None:
    # flock встречается дважды: общий лок BG-подкоманды (до диспетчеризации) и
    # основной поток — F05b требует, чтобы ОСНОВНОЙ поток брал лок ПОСЛЕ гейта
    # check-only (preflight без файлов); BG-лок проверяется в layout-тесте BG.
    check_only_gate = source.find("if [[ $check_only -eq 1 ]]; then")
    assert check_only_gate != -1
    flock_pos = source.find("flock -n 9", check_only_gate)
    assert flock_pos != -1, "F05b: flock-барьер основного потока отсутствует"
    assert flock_pos > check_only_gate, "F05b: --check-only не должен брать барьер"
    assert "exit 75" in source, "F05b: занятый барьер обязан давать rc=75"


def test_f05c_freeze_defined_and_uses_sigstop(source: str) -> None:
    assert "freeze_incoming() {" in source, "F05c: freeze_incoming не определён"
    assert "unfreeze_incoming() {" in source, "F05c: unfreeze_incoming не определён"
    # точные команды: подстрока «kill -STOP» матчится и с «kill -STOPX»,
    # что показала контрольная мутация — проверяем дословно с аргументом
    assert 'kill -STOP "$pid"' in source, "F05c: заморозка обязана быть SIGSTOP"
    assert 'kill -CONT "$frozen_pid"' in source, "F05c: снятие обязано быть SIGCONT"
    assert "pgrep -o caddy" in source, "F05c: ищется процесс caddy web-контейнера"


def test_f05c_resume_after_sql_consistency_before_smoke(source: str) -> None:
    unfreeze_final = source.rfind("unfreeze_incoming\nverify_bypass_on")
    assert unfreeze_final != -1, "F05c: HTTP возвращается после SQL-гейтов, до смоука"
    smoke = source.find('for path in / /search?search=')
    assert smoke > unfreeze_final


def test_f05c_freeze_before_mutation_composer(source: str) -> None:
    freeze_call = source.find("\nfreeze_incoming\n")
    assert freeze_call != -1, "F05c: freeze_incoming не вызывается в основном потоке"
    composer = source.find("composer require --no-scripts", freeze_call)
    assert composer != -1
    assert freeze_call < composer, (
        "F05c: заморозка входящих писателей обязана быть ДО composer require"
    )


def test_f05c_unfreeze_after_consistency_in_rollback(source: str) -> None:
    restore_fn = source.find("restore() {")
    assert restore_fn != -1
    unfreeze_step = source.find("rollback_step incoming_unfreeze unfreeze_incoming")
    consistency = source.find("rollback_step consistency_verify")
    assert unfreeze_step != -1 and consistency != -1, (
        "F05c: в откате должны быть consistency_verify и unfreeze"
    )
    assert consistency < unfreeze_step, (
        "F05c: HTTP возвращается только ПОСЛЕ проверок консистентности"
    )
    assert "orders_recheck" in source or source.count("ORDERS PRESENT at pre-DB-recheck") == 1, (
        "F05c: повторный гейт заказов перед рестором БД обязателен"
    )
    # RECOVERY_REQUIRED не поднимает писателей и разряжает watchdog
    rc99 = source.find('write_fail_receipt RECOVERY_REQUIRED "$code" 99')
    assert rc99 != -1
    restore_call = source.find("restore || rollback_rc=$?")
    branch = source[restore_call:rc99]  # ровно RECOVERY-ветка fail()
    assert "start_writers" not in branch, (
        "F05c/F06: RECOVERY_REQUIRED обязан держать писателей остановленными"
    )
    assert "barrier_keep=1" in branch, "F05c: RECOVERY_REQUIRED держит барьер писателей"
    assert "watchdog-disarm" not in branch, (
        "B10: противоречие снято — disarm при RECOVERY не пишется, watchdog остаётся"
        " armed и снимет freeze (витрина 503, заказы блокированы maintenance'ом)"
    )


def test_sw1010b10_three_states_and_orphan_composer(source: str) -> None:
    # три состояния разделяются: freeze_removed / data_consistent / service_ready
    assert "data_consistent" in source and "service_ready" in source, (
        "B10: в логах watchdog/exit явные три состояния"
    )
    assert '"scope":"freeze_only"' in source, (
        "B10: watchdog заявляет только снятие freeze"
    )
    on_signal = source[source.index("on_signal() {"):source.index("on_exit() {")]
    assert "pkill -9 -f 'composer'" in on_signal, (
        "B10: осиротевший composer убивается по сигналу"
    )
    wd = source[source.index("start_watchdog() {"):source.index("cleanup_watchdog() {")]
    assert "pkill -9 -f 'composer'" in wd, (
        "B10: осиротевший composer убивается watchdog'ом ДО снятия заморозки"
    )


def test_receipt_records_freeze_state(source: str) -> None:
    assert "incoming_frozen_at_failure" in source
    assert "incoming_frozen_used" in source


def test_f05_freeze_is_fail_closed(source: str) -> None:
    freeze_fn = source[source.index("freeze_incoming() {"):source.index("unfreeze_incoming() {")]
    assert 'pgrep -o caddy\' )' not in freeze_fn  # нет маскировки ошибки поиска
    assert '|| true' not in freeze_fn, "F05c: freeze fail-closed, маскировок быть не должно"
    assert '/proc/$pid/stat' in freeze_fn, "F05c: верификация state T обязательна"
    assert "php_drained" in freeze_fn, "F05c: дренаж начатых PHP-запросов обязателен"


def test_f05_stop_writers_is_fail_closed_and_stops_services(source: str) -> None:
    fn = source[source.index("stop_writers() {"):source.index("start_writers() {")]
    assert "dc stop worker scheduler >/dev/null\n" in fn.replace("\\n", "\n") or "dc stop worker scheduler >/dev/null" in fn
    assert fn.count('systemctl stop "$unit"') == 1 and "systemctl stop \"$svc\"" in fn, (
        "F05: останавливаются и таймер, и его .service"
    )
    assert 'systemctl stop "$unit" 2>/dev/null || true' not in fn, "F05: без маскировки отказа"
    assert "still running" in fn and "still active" in fn, (
        "F05: обязательна проверка фактической остановки"
    )


def test_sw1010b2_traps_and_watchdog(source: str) -> None:
    assert "trap on_exit EXIT" in source
    assert "trap on_signal INT TERM HUP" in source
    assert "unfreeze_incoming" in source[source.index("on_signal() {"):source.index("on_exit() {")], (
        "B2: по сигналу гарантированное снятие заморозки (SIGCONT внутри unfreeze)"
    )
    assert "start_watchdog() {" in source and "watchdog-heartbeat" in source
    assert "watchdog-disarm" in source, "B2: осознанный барьер разряжает watchdog"
    assert "cleanup_watchdog" in source


def test_r5_freeze_and_watchdog_before_db_snapshot(source: str) -> None:
    """Ревью-5 P1 (PR-тред ...193): заморозка входящих ДО снапшота — вебхуки
    и Admin API не мутируют существующие заказы между дампом и заморозкой
    (сторож F06 видит только НОВЫЕ заказы, in-place обновления стираются
    откатом молча). Watchdog стартует вместе с freeze.
    Поиск — в секции основного пути (после BG-блока): у prepare-blue-green свой
    дамп-evidence без freeze (живой магазин работает, импорт БД из него запрещён)."""
    source = source[source.index("if [[ $check_only -eq 1 ]]; then"):]
    freeze_call = source.find("\nfreeze_incoming\n")
    watchdog_call = source.find("\nstart_watchdog\n", freeze_call)
    orders_call = source.find("orders_before=$(orders_count)")
    dump = source.find('mariadb-dump')
    assert -1 not in (freeze_call, orders_call, dump)
    assert freeze_call < orders_call < dump, (
        "F05c: freeze обязан стоять ДО orders_before и ДО дампа БД"
    )
    assert watchdog_call != -1 and watchdog_call < orders_call, (
        "watchdog стартует вместе с freeze (смерть на дампе снимает freeze сиротой)"
    )


def test_r5_stop_writers_proves_dc_ps_success(source: str) -> None:
    """Ревью-5 P1 (PR-тред ...197): сбой dc ps (rc!=0) — отказ, а не
    «вывод пуст = писателей нет»: stop_writers вызывается в if-условии."""
    fn = source[source.index("stop_writers() {"):source.index("start_writers() {")]
    assert "dc ps --status running 2>/dev/null | grep" not in fn, (
        "пайплайн сливает сбой dc ps с пустым выводом — fail-open"
    )
    assert 'ps_rc=$?' in fn and "dc ps failed rc=" in fn, (
        "stop_writers обязан проверить rc самого dc ps"
    )


def test_r5_start_writers_proves_running(source: str) -> None:
    """Ревью-5 P1 (PR-тред ...205): старт обязан доказать поднятых писателей —
    юнит is-active после systemctl start, контейнеры grep'ом по dc ps; DONE
    не пишется при неудаче рестарта (квитанция WRITERS_RESTART_FAILED)."""
    fn = source[source.index("start_writers() {"):source.index("\nfrozen_pid=")]
    assert "not active after start" in fn, "юнит обязан проверяться is-active после старта"
    assert "not running after start" in fn, "контейнеры обязаны проверяться после старта"
    assert "if ! start_writers; then" in source, "успешный путь обязан реагировать на сбой start_writers"
    assert "WRITERS_RESTART_FAILED" in source, "квитанция DONE при лежащих писателях запрещена"


def test_r5_fail_branch_cleanup_not_gated_on_orders_before(source: str) -> None:
    """Ревью-5 P1 (PR-тред ...200): в ветке отказа до мутаций возврат
    писателей/обслуживания не может быть спрятан под orders_before != -1:
    частичный сбой stop_writers/maintenance_set оставлял прод без писателей.
    В --check-only (F09) записи быть не должно, watchdog разряжается явно."""
    fail_fn = source[source.index("fail() {"):source.index("trap fail ERR")]
    branch = fail_fn[fail_fn.index("FAILED_BEFORE_MUTATION"):fail_fn.index("unfreeze_incoming")]
    assert "!= -1" not in branch, "гейт orders_before != -1 возвращает частичный сбой барьера"
    assert "maintenance_set 0" in branch and "start_writers" in branch
    assert "check_only -ne 1" in branch, "F09: в check-only записи в БД нет"
    assert "cleanup_watchdog" in branch, "watchdog (стартует с backup) разряжается при отказе до мутаций"


def test_r5_refreeze_after_rebuild_restart(source: str) -> None:
    """Ревью-5 P1 (PR-тред ...195): dc restart подменяет остановленный caddy
    свежим принимающим — сразу после рестарта HTTP замораживается снова;
    снимается перед смоук-гейтами (существующий unfreeze)."""
    pos = source.index("stage=rebuild")
    # круг 11: рестартуем только web — worker/scheduler остаются остановленными
    # с stop_writers до финала (start_writers на DONE/откате поднимает их).
    restart_line = "dc restart web\n"
    restart = source.index(restart_line, pos)
    assert source.count(restart_line) == 1, "rebuild-рестарт обязан быть ровно один"
    after = source[restart + len(restart_line):]
    next_code = next(
        (i, line.strip()) for i, line in enumerate(after.splitlines()) if line.strip() and not line.strip().startswith("#")
    )
    assert next_code[1] == "freeze_incoming", (
        "сразу после dc restart обязан идти повторный freeze_incoming"
    )


def test_r5_whitelist_saved_and_restored_per_channel(source: str) -> None:
    """Ревью-5 P1 (PR-тред ...208): белый список обслуживания читается ПОКАНАЛЬНО
    (id+значение), а не LIMIT 1, и возвращается каждому каналу его собственное
    значение с SQL-экранированием; NULL восстанавливается как NULL."""
    on_fn = source[source.index("verify_bypass_on() {"):source.index("verify_bypass_off() {")]
    off_fn = source[source.index("verify_bypass_off() {"):source.index("stop_writers() {")]
    select = [l for l in on_fn.splitlines() if "SELECT" in l]
    assert select and "LIMIT 1" not in select[0], "SELECT одного канала теряет остальные"
    assert "HEX(id)" in select[0] and "CHAR(9)" in select[0], "сохраняются пары id+значение"
    assert "WHERE LOWER(HEX(id))=" in off_fn, "восстановление — по-канально, не один UPDATE"
    # круг 13: литерал исходного (NULL или строка) строит bypass_orig_sql; возврат условный
    assert "printf 'NULL'" in off_fn, "NULL восстанавливается как NULL"
    assert "maintenance_ip_whitelist <=>" in off_fn and "ROW_COUNT()" in off_fn


def test_r5_bg_signal_handler_targets_bg_container(source: str) -> None:
    """Ревью-5 P1 (PR-тред ...212): в BG-preparation по сигналу убивается
    composer в bg_container (не в живом web), EXIT-trap не снимается —
    bg_exit пишет квитанцию BG-FAILED."""
    bg_block = source[source.index("if [[ ${1:-} == prepare-blue-green ]]"):source.index("if [[ $check_only -eq 1 ]]; then")]
    assert "trap bg_on_signal INT TERM HUP PIPE" in bg_block
    assert "trap on_signal INT TERM HUP PIPE" not in bg_block.replace("bg_on_signal", "XXX"), (
        "общий on_signal в BG убивает composer живого контейнера и снимает EXIT-trap"
    )
    handler = bg_block[bg_block.index("bg_on_signal() {"):]
    handler = handler[:handler.index("}")] + "}"
    assert 'docker exec "$bg_container" pkill' in handler
    assert "exit 130" in handler
