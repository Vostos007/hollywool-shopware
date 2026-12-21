"""Mutation proof for the engage promotion prize (orders S4-B, S4-B2 and S4-B3).

Every deliberate break in MUTATIONS must turn the promotion prize PHP self-test red
inside an isolated copy of the plugin tree, so a silent regression of the money path
(personal promotion prizes for calendar doors) cannot pass CI. The intact copy must
stay green before the first and after the last mutation. Missing php is a FAIL, not a
skip: a self-test that cannot run is a red CI. Each mutation names the behaviour it
kills. M17 to M30 follow section 6 of the S4-B2 order; M17 to M20 and M28 to M30 pin
the corrected core payload and the calendar bounds, M21 to M27 pin the rollback
command rework. M31 to M38 follow section 7 of the S4-B3 order: the refusal log, the
full repeat answer and the moment based window; its personaCustomers association
mutation is M22. A mutation may touch several files; every edit is a
(file from the repo root, old, new) triple and each old needle must occur once.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngagePromotionPrizeSelfTest.php"
REGISTRY_REL = "docs/kb/PROMOTIONS_REGISTRY.md"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

ISSUER = PLUGIN_REL + "/src/Award/PromotionPrizeIssuer.php"
AWARD_CALL = PLUGIN_REL + "/src/Award/AwardCall.php"
COMMAND = PLUGIN_REL + "/src/Command/EngagePrizeRollbackCommand.php"
CALENDAR = PLUGIN_REL + "/src/Service/CalendarService.php"
PLAN = PLUGIN_REL + "/src/Service/PromotionPrizePlan.php"
CONFIG = PLUGIN_REL + "/src/Service/EngageConfig.php"
STUBS = PLUGIN_REL + "/tests/Unit/FrameworkStubs.php"

MUTATIONS = [
    (
        "M1 флаг calendarPromotionPrizes игнорируется",
        [
            (
                CONFIG,
                "return $this->calendarPrizes($salesChannelId) "
                "&& $this->config->getBool("
                "self::PREFIX . 'calendarPromotionPrizes', $salesChannelId"
                ");",
                "return $this->calendarPrizes($salesChannelId);",
            )
        ],
    ),
    (
        "M2 customerRestriction ложь (акция для всех)",
        [
            (ISSUER, "'customerRestriction' => true,", "'customerRestriction' => false,")
        ],
    ),
    (
        "M3 personaCustomers пуст (акция для всех)",
        [
            (
                ISSUER,
                "'personaCustomers' => [['id' => $customerId]],",
                "'personaCustomers' => [],",
            )
        ],
    ),
    (
        "M4 preventCombination ложь",
        [
            (ISSUER, "'preventCombination' => true,", "'preventCombination' => false,")
        ],
    ),
    (
        "M5 maxRedemptionsGlobal больше 1",
        [(ISSUER, "'maxRedemptionsGlobal' => 1,", "'maxRedemptionsGlobal' => 10,")],
    ),
    (
        "M6 maxRedemptionsPerCustomer больше 1",
        [(ISSUER, "'maxRedemptionsPerCustomer' => 1,", "'maxRedemptionsPerCustomer' => 10,")],
    ),
    (
        "M7 useCodes истина",
        [(ISSUER, "'useCodes' => false,", "'useCodes' => true,")],
    ),
    (
        "M8 скидка delivery вместо cart",
        [(ISSUER, "'scope' => 'cart',", "'scope' => 'delivery',")],
    ),
    (
        "M9 validUntil равно validFrom плюс год",
        [
            (
                ISSUER,
                "$validUntil = $now->modify('+' . $prize['days'] . ' days');",
                "$validUntil = $now->modify('+1 year');",
            )
        ],
    ),
    (
        "M10 ошибка выдачи не бросает CalendarOpeningRefused (строка открытия остаётся)",
        [
            (
                CALENDAR,
                "throw new CalendarOpeningRefused("
                "'promotion prize issuing failed: ' . $issueError->getMessage());",
                "$promotion = ['promotionId' => 'dddd0000000000000000000000000000', "
                "'type' => $prize['type'], 'value' => $prize['value'], "
                "'validUntil' => $local->format('Y-m-d')];",
            )
        ],
    ),
    (
        "M11 отбор команды только по имени (без покупателя)",
        [
            (COMMAND, "if (!$this->holdsCustomer($entity, $customerId)) {", "if (false) {")
        ],
    ),
    (
        "M12 отбор команды без префикса имени",
        [
            (
                COMMAND,
                "if (!str_starts_with((string) $entity->getName(), $prizePrefix)) {",
                "if (false) {",
            )
        ],
    ),
    (
        "M13 команда меняет active и без --apply",
        [
            (
                COMMAND,
                "if ($input->getOption('apply') && $selected !== []) {",
                "if (true) {",
            )
        ],
    ),
    (
        "M14 имя акции без префикса HW Engage prize",
        [(ISSUER, "'name' => self::NAME_PREFIX . $prizeId", "'name' => $prizeId")],
    ),
    (
        "M15 дверь promotion:<неизвестный id> проходит как настроенная",
        [
            (
                CALENDAR,
                "if ($prizes === null || !isset($prizes[$door['promotionId']])) {",
                "if ($prizes === null) {",
            )
        ],
    ),
    (
        "M16 отбор команды без окна создания",
        [
            (
                COMMAND,
                "if ($created->getTimestamp() < $from->getTimestamp() "
                "|| $created->getTimestamp() > $to->getTimestamp()) {",
                "if (false) {",
            )
        ],
    ),
    (
        "M17 ключ useSetgroups вместо useSetGroups",
        [(ISSUER, "'useSetGroups' => false,", "'useSetgroups' => false,")],
    ),
    (
        "M18 из записи salesChannels убрано priority",
        [
            (
                ISSUER,
                "'salesChannels' => [['salesChannelId' => $salesChannelId, 'priority' => 1]],",
                "'salesChannels' => [['salesChannelId' => $salesChannelId]],",
            )
        ],
    ),
    (
        "M19 в personaCustomers customerId вместо id",
        [
            (
                ISSUER,
                "'personaCustomers' => [['id' => $customerId]],",
                "'personaCustomers' => [['customerId' => $customerId]],",
            )
        ],
    ),
    (
        "M20 из записи discounts убрано considerAdvancedRules",
        [
            (
                ISSUER,
                "'value' => $prize['value'],\n                'considerAdvancedRules' => false,",
                "'value' => $prize['value'],",
            )
        ],
    ),
    (
        "M21 команда зовёт createCLI вместо createCLIContext",
        [
            (COMMAND, "$context = Context::createCLIContext();", "$context = Context::createCLI();"),
            (
                STUBS,
                "            public static function createCLIContext(?ContextSource $source = null): static\n"
                "            {\n"
                "                return new self();\n"
                "            }",
                "            public static function createCLIContext(?ContextSource $source = null): static\n"
                "            {\n"
                "                return new self();\n"
                "            }\n\n"
                "            public static function createCLI(?ContextSource $source = null): static\n"
                "            {\n"
                "                return new self();\n"
                "            }",
            ),
        ],
    ),
    (
        "M22 из команды убрана ассоциация personaCustomers",
        [
            (
                COMMAND,
                "        $criteria->addAssociation('personaCustomers');\n",
                "",
            )
        ],
    ),
    (
        "M23 из команды убран фильтр покупателя",
        [
            (
                COMMAND,
                "        $criteria->addFilter(new EqualsFilter('personaCustomers.id', $customerId));\n",
                "",
            )
        ],
    ),
    (
        "M24 из команды убран фильтр префикса имени",
        [
            (
                COMMAND,
                "        $criteria->addFilter(new PrefixFilter('name', PromotionPrizeIssuer::NAME_PREFIX));\n",
                "",
            )
        ],
    ),
    (
        "M25 окно считается без перевода в пояс команды",
        [
            (
                COMMAND,
                "$point = \\DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, $zone);",
                "$point = \\DateTimeImmutable::createFromFormat("
                "'Y-m-d H:i:s', $value, new \\DateTimeZone('UTC'));",
            )
        ],
    ),
    (
        "M26 опция channel не влияет на пояс",
        [
            (
                COMMAND,
                "$zone = new \\DateTimeZone($this->config->timeZone($channel === '' ? null : $channel));",
                "$zone = new \\DateTimeZone($this->config->timeZone(null));",
            )
        ],
    ),
    (
        "M27 опция prize не фильтрует",
        [
            (
                COMMAND,
                "$prizePrefix = $prizeId === ''\n"
                "            ? PromotionPrizeIssuer::NAME_PREFIX\n"
                "            : PromotionPrizeIssuer::NAME_PREFIX . $prizeId . ' ';",
                "$prizePrefix = PromotionPrizeIssuer::NAME_PREFIX;",
            )
        ],
    ),
    (
        "M28 в календаре исключение взаимной блокировки гасится",
        [
            (
                AWARD_CALL,
                "if ($error instanceof TransactionRolledBack "
                "|| $error instanceof DeadlockException\n"
                "            || $error instanceof LockWaitTimeoutException) {",
                "if ($error instanceof TransactionRolledBack\n"
                "            || $error instanceof LockWaitTimeoutException) {",
            )
        ],
    ),
    (
        "M29 из плана убран предел MAX_AMOUNT",
        [
            (
                PLAN,
                "if ($value < self::MIN_AMOUNT || $value > self::MAX_AMOUNT) {",
                "if ($value < self::MIN_AMOUNT) {",
            )
        ],
    ),
    (
        "M30 из плана убран предел MIN_PERCENT",
        [
            (
                PLAN,
                "if ($value < self::MIN_PERCENT || $value > self::MAX_PERCENT) {",
                "if ($value > self::MAX_PERCENT) {",
            )
        ],
    ),
    (
        "M31 любой DriverException идёт дальше на повтор (без сверки текста)",
        [
            (
                AWARD_CALL,
                "return $error instanceof DriverException\n"
                "            && preg_match(self::SAVEPOINT_DOES_NOT_EXIST, "
                "$error->getMessage()) === 1;",
                "return $error instanceof DriverException;",
            )
        ],
    ),
    (
        "M32 повторяемые классы гасятся в отказ",
        [
            (
                AWARD_CALL,
                "|| $error instanceof LockWaitTimeoutException) {\n"
                "            return true;\n"
                "        }",
                "|| $error instanceof LockWaitTimeoutException) {\n"
                "            return false;\n"
                "        }",
            )
        ],
    ),
    (
        "M33 при отказе нет записи в журнале",
        [
            (
                CALENDAR,
                "$this->logger->error('calendar promotion prize issuing failed', [\n"
                "                    'date' => $date,\n"
                "                    'door' => $day,\n"
                "                    'prize' => $door['promotionId'],\n"
                "                    'customer' => substr($customerId, 0, 8),\n"
                "                    'exception' => $issueError::class,\n"
                "                    'message' => $issueError->getMessage(),\n"
                "                ]);",
                "",
            )
        ],
    ),
    (
        "M34 повтор двери с акцией теряет поля приза",
        [
            (
                CALENDAR,
                "return [\n"
                "            'type' => 'promotion',\n"
                "            'id' => $prizeId,\n"
                "            'value' => $prize['value'],\n"
                "            'discountType' => $prize['type'],\n"
                "            'validUntil' => (new \\DateTimeImmutable($date))->modify("
                "'+' . $prize['days'] . ' days')->format('Y-m-d'),\n"
                "            'issued' => true,\n"
                "        ];",
                "return ['type' => 'promotion', 'id' => $prizeId, "
                "'value' => 0, 'discountType' => null, 'validUntil' => null, "
                "'issued' => true];",
            )
        ],
    ),
    (
        "M35 окно снова сравнивается строками местного времени",
        [
            (
                COMMAND,
                "if ($created->getTimestamp() < $from->getTimestamp() "
                "|| $created->getTimestamp() > $to->getTimestamp()) {",
                "if ($created->setTimezone($zone)->format('Y-m-d H:i:s') "
                "< $from->format('Y-m-d H:i:s') "
                "|| $created->setTimezone($zone)->format('Y-m-d H:i:s') "
                "> $to->format('Y-m-d H:i:s')) {",
            )
        ],
    ),
    (
        "M36 у --customer убран якорь D",
        [
            (
                COMMAND,
                "if (!preg_match('/^[0-9a-f]{32}$/D', $customerId)) {",
                "if (!preg_match('/^[0-9a-f]{32}$/', $customerId)) {",
            )
        ],
    ),
    (
        "M37 --channel не проверяется",
        [
            (
                COMMAND,
                "if ($channel !== '' && !preg_match('/^[0-9a-f]{32}$/D', $channel)) {",
                "if (false) {",
            )
        ],
    ),
    (
        "M38 у --prize убран якорь D",
        [
            (
                COMMAND,
                "if ($prizeId !== '' && !preg_match('/^[a-z0-9_]{1,16}$/D', $prizeId)) {",
                "if ($prizeId !== '' && !preg_match('/^[a-z0-9_]{1,16}$/', $prizeId)) {",
            )
        ],
    ),
    (
        "M39 повтор календарной двери берёт текущие настройки вместо снимка",
        [
            (
                CALENDAR,
                "$snapshot = $rawPayload !== null && $rawPayload !== '' ? json_decode($rawPayload, true) : null;",
                "$snapshot = null;",
            )
        ],
    ),
    (
        "M40 откат призов не проверяет источник календаря",
        [
            (
                COMMAND,
                "            if (!isset($calendarPromotionIds[strtolower((string) $entity->getId())])) {\n"
                "                continue;\n"
                "            }\n",
                "",
            )
        ],
    ),
]

assert len(MUTATIONS) == 40, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail(
            "php is required for the promotion prize mutation proof"
            " (php missing is a FAIL, not a skip)"
        )
    root = Path(tempfile.mkdtemp(prefix="engage-promotion-mutations-"))
    shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
    # The self-test reads the owner registry outside the plugin tree (P14):
    # carry it over when present.
    registry_src = ROOT / REGISTRY_REL
    if registry_src.is_file():
        (root / REGISTRY_REL).parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(registry_src, root / REGISTRY_REL)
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
    name, edits = mutation
    backups: dict[str, str] = {}
    try:
        for rel, old, new in edits:
            path = copy_root / rel
            original = path.read_text(encoding="utf-8")
            seen = original.count(old)
            if seen != 1:
                pytest.fail(f"{name}: needle found {seen} times in {rel}: {old[:80]!r}")
            backups[rel] = original
            path.write_text(original.replace(old, new), encoding="utf-8")
        code, out = run_selftest(copy_root)
    finally:
        for rel, original in backups.items():
            (copy_root / rel).write_text(original, encoding="utf-8")
    red = code != 0 and ("ПРОВАЛ" in out or "провал" in out or PHP_ERROR.search(out) is not None)
    assert red, f"{name}: mutation survived the self-test (exit {code})\n{out[-2000:]}"


def test_intact_copy_is_green_after_mutations(copy_root) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"the copy must be green again: {out}"
