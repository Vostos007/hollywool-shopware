"""Mutation proof for the engage weekly rating (order S12).

Every deliberate break in MUTATIONS must turn the rating PHP self-test red inside an
isolated copy of the plugin tree, so a silent regression of the rating or ledger
cannot pass CI. The intact copy must stay green before the first and after the last
mutation. Missing php is a FAIL, not a skip: a self-test that cannot run is a red CI.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageRatingSelfTest.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 неделя стартует в воскресенье",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [("$dayOfWeek = (int) $noon->format('N');", "$dayOfWeek = (int) $noon->format('w') + 1;")],
        "",
    ),
    (
        "M2 пояс магазина игнорируется в RatingService",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "$local = $now->setTimezone("
                "new \\DateTimeZone($this->config->timeZone($salesChannelId)));",
                "$local = $now->setTimezone(new \\DateTimeZone('UTC'));",
            )
        ],
        "",
    ),
    (
        "M3 ранг при равенстве считается без прыжка",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [("$rank = $position;", "$rank++;")],
        "",
    ),
    (
        "M4 ratingTop игнорируется",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "$topLimit = $limit !== null "
                "? min(50, max(1, $limit)) : $this->config->ratingTop($salesChannelId);",
                "$topLimit = 50;",
            )
        ],
        "",
    ),
    (
        "M5 флаг rating не проверяется",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "if (!$this->config->rating($salesChannelId) "
                "|| $customerId === null || $customerId === '') {",
                "if ($customerId === null || $customerId === '') {",
            )
        ],
        "",
    ),
    (
        "M6 me считается только среди top",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [("foreach ($ranked as $row) {", "foreach ($topSlice as $row) {")],
        "",
    ),
    (
        "M7 декоратор пишет при отказе порта",
        "shopware/custom/plugins/HollywoolEngage/src/Award/PointsLedger.php",
        [("if (!$awarded || $points <= 0) {", "if ($points <= 0) {")],
        "",
    ),
    (
        "M8 декоратор пишет при нулевых баллах",
        "shopware/custom/plugins/HollywoolEngage/src/Award/PointsLedger.php",
        [("if (!$awarded || $points <= 0) {", "if (!$awarded) {")],
        "",
    ),
    (
        "M9 записи суммируются без дня",
        "shopware/custom/plugins/HollywoolEngage/src/Award/PointsLedger.php",
        [("'d' => $day,", "'d' => '1970-01-01',")],
        "",
    ),
    (
        "M10 name выводит имя целиком",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "return $this->anonymizePart($first) . $this->anonymizePart($last);",
                "return ($first === '' && $last === '') "
                "? '\u041a' : trim($first . ' ' . $last);",
            )
        ],
        "",
    ),
    (
        "M11 страница отвечает 200 при выключенном флаге",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/RatingController.php",
        [
            (
                "if (!$this->config->rating($context->getSalesChannelId())) {",
                "if (false) {",
            )
        ],
        "",
    ),
    (
        "M12 проверка гостя в контроллере убрана",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/RatingController.php",
        [
            (
                "if ($customer === null || $customer->getGuest()) {",
                "if ($customer === null) {",
            )
        ],
        "",
    ),
    (
        "M13 декоратор игнорирует пояс магазина",
        "shopware/custom/plugins/HollywoolEngage/src/Award/PointsLedger.php",
        [
            (
                "$day = $moment->setTimezone("
                "new \\DateTimeZone($this->config->timeZone($salesChannelId)))->format('Y-m-d');",
                "$day = $moment->setTimezone(new \\DateTimeZone('UTC'))->format('Y-m-d');",
            )
        ],
        "",
    ),
    (
        "M14 пустое имя не даёт заглушку",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "if ($customer === null) {\n            return '\u041a';\n        }",
                "if ($customer === null) {\n            return '';\n        }",
            )
        ],
        "",
    ),
    (
        "M15 тег twig.extension убран из services.xml",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/config/services.xml",
        [
            (
                '        <service id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension">\n'
                '            <tag name="twig.extension"/>\n',
                '        <service id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension">\n',
            )
        ],
        "R21: services.xml carries one twig.extension tag on EngageTwigExtension",
    ),
    (
        "M16 ExtensionInterface убран из EngageTwigExtension",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Twig/EngageTwigExtension.php",
        [
            (
                "class EngageTwigExtension extends AbstractExtension "
                "implements \\Twig\\Extension\\ExtensionInterface",
                "class EngageTwigExtension extends AbstractExtension",
            )
        ],
        "",
    ),
    (
        "M17 порог двух букв снижен до одной буквы",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [("if ($letters < 2) {", "if ($letters < 1) {")],
        "",
    ),
    (
        "M18 длина части считается по всем знакам вместо букв",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "$letters = (int) preg_match_all('/[\\p{Ll}\\p{Lu}\\p{Lt}\\p{Lo}]/u', $part, $matches);",
                "$letters = mb_strlen($part, 'UTF-8'); $matches = [[mb_substr($part, 0, 1, 'UTF-8')]];",
            )
        ],
        "",
    ),
    (
        "M19 однобуквенная часть даёт пустую строку вместо заглушки",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "if ($letters < 2) {\n            return '\u041a.';\n        }",
                "if ($letters < 2) {\n            return '';\n        }",
            )
        ],
        "",
    ),
    (
        "M20 буквы считаются любым знаком из \\p{L}",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "preg_match_all('/[\\p{Ll}\\p{Lu}\\p{Lt}\\p{Lo}]/u', $part, $matches)",
                "preg_match_all('/\\p{L}/u', $part, $matches)",
            )
        ],
        "",
    ),
    (
        "M21 инициал берётся от первого знака, а не от первой буквы",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "return mb_strtoupper($matches[0][0], 'UTF-8') . '.';",
                "return mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8') . '.';",
            )
        ],
        "",
    ),
    (
        "M22 категория Lo исключена из счёта",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "preg_match_all('/[\\p{Ll}\\p{Lu}\\p{Lt}\\p{Lo}]/u', $part, $matches)",
                "preg_match_all('/[\\p{Ll}\\p{Lu}\\p{Lt}]/u', $part, $matches)",
            )
        ],
        "",
    ),
    (
        "M23 категория Lt исключена из счёта",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "preg_match_all('/[\\p{Ll}\\p{Lu}\\p{Lt}\\p{Lo}]/u', $part, $matches)",
                "preg_match_all('/[\\p{Ll}\\p{Lu}\\p{Lo}]/u', $part, $matches)",
            )
        ],
        "R23:",
    ),
    (
        "M24 канал убран из ключа дневного журнала баллов",
        "shopware/custom/plugins/HollywoolEngage/src/Award/PointsLedger.php",
        [
            (
                "'INSERT INTO `engage_points_day` (`customer_id`, `sales_channel_id`, `day_date`, `points`, `created_at`, `updated_at`)\n"
                "             VALUES (:c, :s, :d, :p, :n, :n)\n"
                "             ON DUPLICATE KEY UPDATE `points` = `points` + VALUES(`points`), `updated_at` = VALUES(`updated_at`)',",
                "'INSERT INTO `engage_points_day` (`customer_id`, `day_date`, `points`, `created_at`, `updated_at`)\n"
                "             VALUES (:c, :d, :p, :n, :n)\n"
                "             ON DUPLICATE KEY UPDATE `points` = `points` + VALUES(`points`), `updated_at` = VALUES(`updated_at`)',",
            ),
            ("'s' => Uuid::fromHexToBytes($salesChannelId),\n                ", ""),
        ],
        "R24:",
    ),
    (
        "M25 канал убран из запроса позиций рейтинга",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "WHERE `sales_channel_id` = :channel AND `day_date` >= :from AND `day_date` <= :to",
                "WHERE `day_date` >= :from AND `day_date` <= :to",
            ),
            ("['channel' => Uuid::fromHexToBytes($salesChannelId), 'from' => $week['from'], 'to' => $week['to']]", "['from' => $week['from'], 'to' => $week['to']]"),
        ],
        "R24:",
    ),
    (
        "M26 пустые части имени снова пропускаются вместо К.",
        "shopware/custom/plugins/HollywoolEngage/src/Service/RatingService.php",
        [
            (
                "return $this->anonymizePart($first) . $this->anonymizePart($last);",
                "$parts = [];\n"
                "        if ($first !== '') { $parts[] = $this->anonymizePart($first); }\n"
                "        if ($last !== '') { $parts[] = $this->anonymizePart($last); }\n"
                "        return $parts === [] ? '\u041a' : implode('', $parts);",
            )
        ],
        "R22:",
    ),
]

assert len(MUTATIONS) == 26, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the rating mutation proof")
    root = Path(tempfile.mkdtemp(prefix="engage-rating-mutations-"))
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
    name, rel, pairs, expected_marker = mutation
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
    if expected_marker:
        assert expected_marker in out, (
            f"{name}: expected {expected_marker} in output\n{out[-2000:]}"
        )


def test_intact_copy_is_green_after_mutations(copy_root) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"the copy must be green again: {out}"
