"""Mutation proof for the engage calendar (orders S4-A through S4-A edit 6).

Every deliberate break in MUTATIONS must turn the calendar PHP self-test red inside an
isolated copy of the plugin tree, so a silent regression of the door and streak
mechanism cannot pass CI. The intact copy must stay green before the first and after
the last mutation. Missing php is a FAIL, not a skip: a self-test that cannot run is a
red CI. The mutations follow section 7 of the orders: each names the behaviour it kills.
"""

from __future__ import annotations

import re
import shutil
import subprocess
import tempfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_REL = "shopware/custom/plugins/HollywoolEngage"
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageCalendarSelfTest.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 дата снята: дверь открывается в любой день",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [("return (int) $local->format('j');", "return 1;")],
        "",
    ),
    (
        "M2 noDoor для 25 числа снят (охрана дня и поиск по плану)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            ("if ($day < 1 || $day > 24) {", "if (false) {"),
            (
                "        if ($door === null) {\n"
                "            // The day has no door in the plan: like a day past the 24th, no row.\n"
                "            return ['ok' => false, 'reason' => 'noDoor', 'date' => $date];\n"
                "        }",
                "        if ($door === null) {\n"
                "            return ['ok' => false, 'reason' => 'notConfigured'];\n"
                "        }",
            ),
        ],
        "",
    ),
    (
        "M3 серия не растёт",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [("return $previous === false ? 1 : (int) $previous['streak_after'] + 1;", "return 1;")],
        "",
    ),
    (
        "M4 каждый день считается дверным днём плана",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "if ((int) $day->format('j') <= 24 && isset($plan[(int) $day->format('j')])) {",
                "if (true) {",
            )
        ],
        "",
    ),
    (
        "M5 Origin не проверяется",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/CalendarController.php",
        [("if (!$this->origins->allows($request)) {", "if (false) {")],
        "",
    ),
    (
        "M6 флаг calendarPrizes игнорируется",
        "shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php",
        [
            (
                "return $this->calendar($salesChannelId) "
                "&& $this->config->getBool(self::PREFIX . 'calendarPrizes', $salesChannelId);",
                "return $this->calendar($salesChannelId);",
            )
        ],
        "",
    ),
    (
        "M7 вызов порта заменён на issued true без вызова",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "$issued = AwardCall::call(\n"
                "                fn (): bool => $this->awards->award("
                "$customerId, 'calendar_door', $prizeKey, $value, $salesChannelId, $context),\n"
                "                'calendar_door',\n"
                "                $this->logger,\n"
                "            );",
                "$issued = true;",
            )
        ],
        "",
    ),
    (
        "M8 повторный запрос выдаёт приз снова",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [("if ($affected === 0) {", "if (false) {")],
        "",
    ),
    (
        "M9 отказ выдачи не бросает исключение",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [("throw new CalendarOpeningRefused('calendar prize refused');", "$issued = true;")],
        "",
    ),
    (
        "M10 параметр door читается из запроса",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "$day = $this->doorNumber($local);",
                "$doorParam = filter_var($GLOBALS['hw_query_door'] ?? null, FILTER_VALIDATE_INT);\n"
                "$day = \\is_int($doorParam) ? $doorParam : $this->doorNumber($local);",
            )
        ],
        "",
    ),
    (
        "M11 пояс не применяется (всегда UTC)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php",
        [("return $name;", "return 'UTC';")],
        "",
    ),
    (
        "M12 надбавка начисляется при настройке 0",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "if ($this->config->awarding($salesChannelId) && $every > 0 && $configured > 0 && $streak % $every === 0) {",
                "if ($this->config->awarding($salesChannelId) && $configured > 0 && $streak % max($every, 1) === 0) {",
            )
        ],
        "",
    ),
    (
        "M13 гость проходит до открытия двери",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/CalendarController.php",
        [("if ($customer === null || $customer->getGuest()) {", "if ($customer === null) {")],
        "",
    ),
    (
        "M14 неверная запись плана не даёт не настроен",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarPlan.php",
        [
            (
                "if ($entry === null) {\n                return null;\n            }",
                "if (false) {\n                return null;\n            }",
            )
        ],
        "",
    ),
    (
        "M15 сервис не проверяет флаг календаря",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "if (!$this->config->calendar($salesChannelId)) {\n"
                "            return ['ok' => false, 'reason' => 'notConfigured'];",
                "if (false) {\n            return ['ok' => false, 'reason' => 'notConfigured'];",
            )
        ],
        "",
    ),
    (
        "M16 вставка отклонена внешним ключом: ответ повтора вместо отказа",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [("if ($stored === false) {", "if (false) {")],
        "",
    ),
    (
        "M17 строка pending считается открытой при повторе",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [("if ((string) $stored['prize_type'] === 'pending') {", "if (false) {")],
        "",
    ),
    (
        "M18 state показывает строку pending открытой",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "if ($row !== null && (string) $row['prize_type'] !== 'pending') {",
                "if ($row !== null) {",
            )
        ],
        "",
    ),
    (
        "M19 Origin не проверяет схему",
        "shopware/custom/plugins/HollywoolEngage/src/Service/OriginGuard.php",
        [("if ($scheme !== 'http' && $scheme !== 'https') {", "if (false) {")],
        "",
    ),
    (
        "M20 Origin пропускает userinfo",
        "shopware/custom/plugins/HollywoolEngage/src/Service/OriginGuard.php",
        [("if (isset($parts['user']) || isset($parts['pass'])) {", "if (false) {")],
        "",
    ),
    (
        "M21 контроллер шлёт фиксированное время вместо живых часов",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/CalendarController.php",
        [("new \\DateTimeImmutable('now')", "new \\DateTimeImmutable('2026-12-24')")],
        "",
    ),
    (
        "M22 маршрут принимает GET",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/CalendarController.php",
        [("methods: ['POST']", "methods: ['GET']")],
        "",
    ),
    (
        "M23 маршрут без требования входа",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/CalendarController.php",
        [("'_loginRequired' => true", "'_loginRequired' => false")],
        "",
    ),
    (
        "M24 маршрут без запрета кэширования",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/CalendarController.php",
        [("PlatformRequest::ATTRIBUTE_NO_STORE => true", "PlatformRequest::ATTRIBUTE_NO_STORE => false")],
        "",
    ),
    (
        "M25 список дверей пустой",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [("'doors' => $doors", "'doors' => []")],
        "",
    ),
    (
        "M26 пропущенный день показан будущим",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [("} elseif ($number < (int) $local->format('j')) {", "} elseif (false) {")],
        "",
    ),
    (
        "M27 после пропуска серия не начинается с единицы",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "return $previous === false ? 1 : (int) $previous['streak_after'] + 1;",
                "return $previous === false ? 2 : (int) $previous['streak_after'] + 1;",
            )
        ],
        "",
    ),
    (
        "M28 ответ повтора всегда отдаёт надбавку нулём",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "'bonus' => ['points' => (int) $stored['bonus_points'], "
                "'issued' => $stored['bonus_issued_at'] !== null],",
                "'bonus' => ['points' => 0, 'issued' => false],",
            )
        ],
        "",
    ),
    (
        "M29 открытие не пишет колонки надбавки",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "`prize_key` = :prizeKey, `prize_payload` = :prizePayload, `issued_at` = :n,\n"
                "                 `bonus_points` = :bonusPoints, "
                "`bonus_issued_at` = :bonusIssuedAt",
                "`prize_key` = :prizeKey, `prize_payload` = :prizePayload, `issued_at` = :n",
            ),
            (
                "'bonusPoints' => $bonus['points'],\n"
                "                'bonusIssuedAt' => $bonus['issued'] "
                "? $this->timestamp() : null,\n",
                "",
            ),
        ],
        "",
    ),
    (
        "M30 план проверяется раньше сохранённой строки (прежний порядок)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "if ($stored !== false && (string) $stored['prize_type'] !== 'pending') {",
                "if (false) {",
            )
        ],
        "",
    ),
    (
        "M31 с раннего пути повтора снят перехват CalendarOpeningRefused",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "            try {\n"
                "                $this->retryMissingBonus($customerId, $bytes, $date, $salesChannelId, $context, $stored);\n\n"
                "                return $this->repeatAnswer($bytes, $date, $day, $salesChannelId);\n"
                "            } catch (CalendarOpeningRefused) {\n"
                "                return ['ok' => false, 'reason' => 'awardingOff'];\n"
                "            }",
                "            return $this->repeatAnswer($bytes, $date, $day, $salesChannelId);",
            )
        ],
        "",
    ),
    (
        "M32 из ответа noDoor убрано поле date",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "return ['ok' => false, 'reason' => 'noDoor', 'date' => $local->format('Y-m-d')];",
                "return ['ok' => false, 'reason' => 'noDoor'];",
            )
        ],
        "",
    ),
    (
        "M33 поиск предыдущего дверного дня не смотрит в план",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "if ((int) $day->format('j') <= 24 && isset($plan[(int) $day->format('j')])) {",
                "if ((int) $day->format('j') <= 24) {",
            )
        ],
        "",
    ),
    (
        "M34 день без двери в плане отвечает не настроено",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "        if ($door === null) {\n"
                "            // The day has no door in the plan: like a day past the 24th, no row.\n"
                "            return ['ok' => false, 'reason' => 'noDoor', 'date' => $date];\n"
                "        }",
                "        if ($door === null) {\n"
                "            return ['ok' => false, 'reason' => 'notConfigured'];\n"
                "        }",
            )
        ],
        "",
    ),
    (
        "M35 state показывает дни без двери в плане как будущие",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "            if (!isset($plan[$number])) {\n"
                "                // A day without a door in the plan: a passive cell, never a door.\n"
                "                $doors[] = ['day' => $number, 'status' => 'none'];\n"
                "                continue;\n"
                "            }\n",
                "",
            )
        ],
        "",
    ),
    (
        "M36 клетка none рисуется кнопкой",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/index.html.twig",
        [("{% if door.status == 'none' %}", "{% if false %}")],
        "",
    ),
    (
        "M37 state при ненастроенном плане отвечает включённым календарём",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "        if ($plan === null) {\n"
                "            // The plan is not configured: the page hides the calendar section.\n"
                "            return $off;\n"
                "        }\n",
                "",
            )
        ],
        "",
    ),
    (
        "M38 awarding снова требует флаг заданий",
        "shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php",
        [
            (
                "return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'awarding', $salesChannelId);",
                "return $this->tasks($salesChannelId) && $this->config->getBool(self::PREFIX . 'awarding', $salesChannelId);",
            )
        ],
        "",
    ),
    (
        "M39 дверь с призом баллы не проверяет awarding",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "'points' => $this->config->calendarPrizes($salesChannelId) && $this->config->awarding($salesChannelId),",
                "'points' => $this->config->calendarPrizes($salesChannelId),",
            )
        ],
        "",
    ),
    (
        "M40 надбавка серии начисляется без awarding",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "if ($this->config->awarding($salesChannelId) && $every > 0 && $configured > 0 && $streak % $every === 0) {",
                "if ($every > 0 && $configured > 0 && $streak % $every === 0) {",
            )
        ],
        "",
    ),
    (
        "M41 awarding всегда истина",
        "shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php",
        [
            (
                "return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'awarding', $salesChannelId);",
                "return true;",
            )
        ],
        "",
    ),
    (
        "M42 currentStreak для незавершённой строки отвечает её streak_after",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "if (isset($rows[$todayDate]) && (string) $rows[$todayDate]['prize_type'] !== 'pending') {",
                "if (isset($rows[$todayDate])) {",
            )
        ],
        "",
    ),
    (
        "M43 поля awarding нет в config.xml",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/config/config.xml",
        [
            (
                "        <input-field type=\"bool\">\n"
                "            <name>awarding</name>\n"
                "            <label>Point issuing master switch for calendar, tasks, games and wheel (needs the club flag)</label>\n"
                "            <label lang=\"de-DE\">Hauptschalter der Punkteausgabe für Kalender, Aufgaben, Spiele und Glücksrad (braucht den Klub-Schalter)</label>\n"
                "            <defaultValue>false</defaultValue>\n"
                "        </input-field>\n",
                "",
            )
        ],
        "",
    ),
    (
        "M44 повтор открытия двери не пытается выдать пропущенную надбавку",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "$this->retryMissingBonus($customerId, $bytes, $date, $salesChannelId, $context, $stored);\n\n",
                "",
            )
        ],
        "",
    ),
    (
        "M45 календарная надбавка вынесена из вложенной транзакции",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "            $issued = AwardCall::call(\n"
                "                fn (): bool => (bool) $this->connection->transactional(\n"
                "                    fn (): bool => $this->awards->award($customerId, 'calendar_streak', 'calendar-streak:' . $date, $configured, $salesChannelId, $context),\n"
                "                ),\n"
                "                'calendar_streak',\n"
                "                $this->logger,\n"
                "            );",
                "            $issued = AwardCall::call(\n"
                "                fn (): bool => $this->awards->award($customerId, 'calendar_streak', 'calendar-streak:' . $date, $configured, $salesChannelId, $context),\n"
                "                'calendar_streak',\n"
                "                $this->logger,\n"
                "            );",
            )
        ],
        "",
    ),
    (
        "M46 шаблон отключает открытую дверь при невыданной надбаке",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/index.html.twig",
        [
            (
                "{% if door.status != 'today' and not doorRetryBonus %}disabled{% endif %}",
                "{% if door.status != 'today' %}disabled{% endif %}",
            )
        ],
        "",
    ),
    (
        "M47 state теряет bonusPending когда сегодняшняя дверь убрана из плана",
        "shopware/custom/plugins/HollywoolEngage/src/Service/CalendarService.php",
        [
            (
                "            if ($number === $todayNumber && $row !== null && (string) $row['prize_type'] !== 'pending' && $this->needsBonusRetry($row, $salesChannelId)) {\n"
                "                $canClaim = true;\n"
                "                $claimPoints = $this->config->calendarStreakBonusPoints($salesChannelId);\n"
                "                $doors[] = [\n"
                "                    'day' => $number,\n"
                "                    'status' => 'opened',\n"
                "                    'prizeType' => (string) $row['prize_type'],\n"
                "                    'prizeValue' => (int) $row['prize_value'],\n"
                "                    'bonusPending' => true,\n"
                "                ];\n"
                "                continue;\n"
                "            }\n",
                "",
            )
        ],
        "",
    ),
    (
        "R6-1 points awarding",
        PLUGIN_REL + "/src/Service/CalendarService.php",
        [("'points' => $this->config->calendarPrizes($salesChannelId) && $this->config->awarding($salesChannelId),", "'points' => $this->config->calendarPrizes($salesChannelId),")],
        "R6 calendar awarding",
    ),
    (
        "R6-2 calendarPrizes",
        PLUGIN_REL + "/src/Service/CalendarService.php",
        [("'points' => $this->config->calendarPrizes($salesChannelId) && $this->config->awarding($salesChannelId),", "'points' => $this->config->awarding($salesChannelId),")],
        "R6 calendar calendarPrizes",
    ),
    (
        "R6-3 calendarPromotionPrizes",
        PLUGIN_REL + "/src/Service/CalendarService.php",
        [("'promotion' => $this->config->calendarPromotionPrizes($salesChannelId) && $this->config->awarding($salesChannelId),", "'promotion' => $this->config->calendarPrizes($salesChannelId) && $this->config->awarding($salesChannelId),")],
        "R6 calendar calendarPromotionPrizes",
    ),
    (
        "R6-4 missing promotion",
        PLUGIN_REL + "/src/Service/CalendarService.php",
        [("&& ($plannedDoor['type'] !== 'promotion' || $this->promotionPrize($salesChannelId, $plannedDoor['promotionId']) !== null)", '')],
        "R6 calendar missingPrize",
    ),
    (
        "R6-5 claimable day",
        PLUGIN_REL + "/src/Service/CalendarService.php",
        [("'canClaim' => $canClaim,", "'canClaim' => false,")],
        "R6 calendar normal",
    ),
]

assert len(MUTATIONS) == 52, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the calendar mutation proof (php missing is a FAIL, not a skip)")
    root = Path(tempfile.mkdtemp(prefix="engage-calendar-mutations-"))
    shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
    yield root
    shutil.rmtree(root, ignore_errors=True)


def run_selftest(root: Path):
    done = subprocess.run(
        ["php", SELFTEST_REL],
        cwd=root,
        capture_output=True,
        text=True,
        timeout=180,
        check=False,
    )
    return done.returncode, done.stdout + done.stderr


def test_intact_copy_is_green_before_mutations(copy_root) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"the intact copy must be green: {out}"


@pytest.mark.parametrize("mutation", MUTATIONS, ids=lambda m: m[0].split()[0])
def test_mutation_turns_selftest_red(copy_root, mutation) -> None:
    name, rel, pairs, expected_failure = mutation
    path = copy_root / rel
    original = path.read_text(encoding="utf-8")
    broken = original
    for old, new in pairs:
        seen = broken.count(old)
        if seen != 1:
            pytest.fail(f"{name}: needle found {seen} times in {rel}: {old[:80]!r}")
        broken = broken.replace(old, new)
    path.write_text(broken, encoding="utf-8")
    try:
        code, out = run_selftest(copy_root)
    finally:
        path.write_text(original, encoding="utf-8")
    red = code != 0 and ("ПРОВАЛ" in out or "провал" in out or PHP_ERROR.search(out) is not None)
    assert red, f"{name}: mutation survived the self-test (exit {code})\n{out[-2000:]}"
    if expected_failure:
        assert expected_failure in out, f"{name}: intended check did not fail\n{out[-2000:]}"


def test_intact_copy_is_green_after_mutations(copy_root) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"the copy must be green again: {out}"
