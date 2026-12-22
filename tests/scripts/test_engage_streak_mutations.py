from __future__ import annotations

import re
import shutil
import subprocess
import tempfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_REL = "shopware/custom/plugins/HollywoolEngage"
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageStreakSelfTest.php"
CORE_SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageSelfTest.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    ("M1 streak does not grow", "src/Service/StreakService.php", "+ 1;", "+ 0;"),
    ("M2 repeat changes a streak", "src/Service/StreakService.php", "if ($this->connection->fetchOne(", "if (false && $this->connection->fetchOne("),
    ("M3 bonus happens every day", "src/Award/DayStreakLedger.php", "$streak % $every === 0", "true"),
    ("M4 bonus ignores issuing switch", "src/Award/DayStreakLedger.php", "$this->config->awarding($salesChannelId)", "true"),
    ("M5 bonus ignores divisibility", "src/Award/DayStreakLedger.php", "$streak % $every === 0", "$streak % 1 === 0"),
    ("M6 best reads current", "src/Service/StreakService.php", "COALESCE(MAX(`streak`), 0)", "COALESCE(MIN(`streak`), 0)"),
    ("M7 next bonus ignores remainder", "src/Service/StreakService.php", "$every - $current % $every", "$every"),
    ("M8 done check removed", "src/Service/ChallengeService.php", "if (!$this->done($customer, $channel, $day, $this->dayRange($local), $key)) {", "if (false) {"),
    ("M9 repeat award allowed", "src/Service/ChallengeService.php", "if ($inserted !== 1) {", "if (false) {"),
    ("M10 refused award does not roll back", "src/Service/ChallengeService.php", "throw new ChallengeRefused('challenge award refused');", "return ['ok' => true, 'points' => $points, 'repeat' => false];"),
    ("M11 challenges flag skipped", "src/Service/ChallengeService.php", "    public function state(string $customerId, string $salesChannelId, \\DateTimeImmutable $now): array\n    {\n        if (!$this->config->challenges($salesChannelId)) {", "    public function state(string $customerId, string $salesChannelId, \\DateTimeImmutable $now): array\n    {\n        if (false) {"),
    ("M12 pool validation removed", "src/Service/ChallengeService.php", "if (!\\in_array($key, self::KEYS, true)) {", "if (false) {"),
    ("M13 origin check removed", "src/Storefront/Controller/ChallengesController.php", "if (!$this->origins->allows($request)) {", "if (false) {"),
    (
        "M14 decorator loses explicit inner",
        "src/Resources/config/services.xml",
        '<service id="Hollywool\\Engage\\Award\\DayStreakLedger">\n            <argument key="$inner" type="service"',
        '<service id="Hollywool\\Engage\\Award\\DayStreakLedger">\n            <argument key="$removed" type="service"',
    ),
    ("M15 record drops UTC conversion", "src/Service/TaskService.php", "'r' => $reference,\n                'n' => $this->utc($now),", "'r' => $reference,\n                'n' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT),"),
    ("M16 play_game ignores sales channel", "src/Service/ChallengeService.php", "AND `sales_channel_id` = :s ", ""),
    ("M17 origin reason removed from api script", "src/Resources/public/hollywool-engage-api.js", "        'origin',\n", ""),
    (
        "M18 twig.extension tag removed",
        "src/Resources/config/services.xml",
        '        <service id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension">\n'
        '            <tag name="twig.extension"/>\n',
        '        <service id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension">\n',
    ),
    (
        "M19 POST route drops XmlHttpRequest default",
        "src/Storefront/Controller/ChallengesController.php",
        "methods: ['POST'], defaults: ['XmlHttpRequest' => true]",
        "methods: ['POST']",
    ),
    (
        "M20 TaskCatalog regains wrong explicit ManualTaskPlan argument",
        "src/Resources/config/services.xml",
        '        <service id="Hollywool\\Engage\\Service\\TaskCatalog" />',
        '        <service id="Hollywool\\Engage\\Service\\TaskCatalog">\n'
        '            <argument type="service" id="Hollywool\\Engage\\Service\\ManualTaskPlan" />\n'
        "        </service>",
    ),
    (
        "M21 migration helper renamed back to columnExists",
        "src/Migration/Migration1793002000EngageTaskCompletion.php",
        "private function engageColumnExists(",
        "private function columnExists(",
    ),
    (
        "M22 nextBonusIn returns number when awarding is off",
        "src/Service/StreakService.php",
        "$this->config->awarding($salesChannelId) && $every > 0 && $points > 0",
        "$every > 0 && $points > 0",
    ),
    (
        "M23 streakFor drops int cast",
        "src/Service/StreakService.php",
        "return $value === false ? false : (int) $value;",
        "return $value;",
    ),
    (
        "M24 challenge claim button is shown when awarding is off",
        "src/Resources/views/storefront/page/account/club/index.html.twig",
        "challenge.done and not challenge.claimed and challenges.awarding and challenges.points > 0",
        "challenge.done and not challenge.claimed and challenges.points > 0",
    ),
    (
        "M25 challenge script re-enables button after awardingOff",
        "src/Resources/public/hollywool-engage-challenges.js",
        "            if (answer.reason !== 'awardingOff') {\n                button.disabled = false;\n            }",
        "            button.disabled = false;",
    ),
    (
        "M26 streakBonusEvery floor drops back to zero",
        "src/Service/EngageConfig.php",
        "return min(100, max(1, $this->config->getInt(self::PREFIX . 'streakBonusEvery', $salesChannelId)));",
        "return min(100, max(0, $this->config->getInt(self::PREFIX . 'streakBonusEvery', $salesChannelId)));",
    ),
    (
        "M27 streak bonus runs outside nested transaction",
        "src/Award/DayStreakLedger.php",
        "fn (): bool => (bool) $this->connection->transactional(\n"
        "                    function () use ($customerId, $customerBytes, $day, $stamp, $bonus, $salesChannelId, $context, $moment): bool {",
        "fn (): bool => (bool) \\call_user_func(\n"
        "                    function () use ($customerId, $customerBytes, $day, $stamp, $bonus, $salesChannelId, $context, $moment): bool {",
    ),
    (
        "M28 challengePoints default reverts to 5",
        "src/Resources/config/config.xml",
        "<name>challengePoints</name>\n            <label>Points for one daily challenge</label>\n            <label lang=\"de-DE\">Punkte für eine tägliche Herausforderung</label>\n            <defaultValue>0</defaultValue>",
        "<name>challengePoints</name>\n            <label>Points for one daily challenge</label>\n            <label lang=\"de-DE\">Punkte für eine tägliche Herausforderung</label>\n            <defaultValue>5</defaultValue>",
    ),
    (
        "M29 challenge claim button is shown when challengePoints is zero",
        "src/Resources/views/storefront/page/account/club/index.html.twig",
        "challenge.done and not challenge.claimed and challenges.awarding and challenges.points > 0",
        "challenge.done and not challenge.claimed and challenges.awarding",
    ),
]

CORE_SELFTEST_MUTATIONS = {"M19", "M20", "M21"}

assert len(MUTATIONS) >= 12


@pytest.fixture(scope="module")
def copy_root() -> Path:
    if shutil.which("php") is None:
        pytest.fail("php is required for the streak mutation proof")
    root = Path(tempfile.mkdtemp(prefix="engage-streak-mutations-"))
    shutil.copytree(ROOT / "shopware/custom/plugins/HollywoolEngage", root / PLUGIN_REL)
    yield root
    shutil.rmtree(root, ignore_errors=True)


def run_selftest(root: Path, selftest: str = SELFTEST_REL) -> tuple[int, str]:
    done = subprocess.run(["php", selftest], cwd=root, capture_output=True, text=True, timeout=180, check=False)
    return done.returncode, done.stdout + done.stderr


def test_intact_copy_is_green_before_mutations(copy_root: Path) -> None:
    for selftest in (SELFTEST_REL, CORE_SELFTEST_REL):
        code, out = run_selftest(copy_root, selftest)
        assert code == 0 and out.strip().startswith("OK"), out


@pytest.mark.parametrize("mutation", MUTATIONS, ids=lambda mutation: mutation[0].split()[0])
def test_mutation_turns_selftest_red(copy_root: Path, mutation: tuple[str, str, str, str]) -> None:
    name, relative, old, new = mutation
    mutation_id = name.split()[0]
    selftest = CORE_SELFTEST_REL if mutation_id in CORE_SELFTEST_MUTATIONS else SELFTEST_REL
    path = copy_root / PLUGIN_REL / relative
    original = path.read_text(encoding="utf-8")
    assert original.count(old) == 1, f"{name}: mutation needle is not unique"
    path.write_text(original.replace(old, new), encoding="utf-8")
    try:
        code, out = run_selftest(copy_root, selftest)
    finally:
        path.write_text(original, encoding="utf-8")
    assert code != 0 and ("ПРОВАЛ" in out or PHP_ERROR.search(out)), f"{name} survived\n{out[-2000:]}"


def test_intact_copy_is_green_after_mutations(copy_root: Path) -> None:
    for selftest in (SELFTEST_REL, CORE_SELFTEST_REL):
        code, out = run_selftest(copy_root, selftest)
        assert code == 0 and out.strip().startswith("OK"), out
