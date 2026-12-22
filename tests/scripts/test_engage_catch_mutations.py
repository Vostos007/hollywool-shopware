"""Catch mutations run the real PHP and node checks in an isolated plugin copy."""

from __future__ import annotations

import shutil
import subprocess
import tempfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_REL = "shopware/custom/plugins/HollywoolEngage"
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageCatchSelfTest.php"
RULES_REL = PLUGIN_REL + "/src/Service/Game/CatchRules.php"
JS_REL = PLUGIN_REL + "/src/Resources/public/hollywool-engage-catch.js"
API_REL = PLUGIN_REL + "/src/Resources/public/hollywool-engage-api.js"
SERVICE_REL = PLUGIN_REL + "/src/Service/GameSessionService.php"
CONTROLLER_REL = PLUGIN_REL + "/src/Storefront/Controller/GameController.php"
SERVICES_REL = PLUGIN_REL + "/src/Resources/config/services.xml"

MUTATIONS = [
    ("M1", RULES_REL, "self::FIRST_ITEM_MS + $random(0, $gap)", "0", "C2"),
    (
        "M2", RULES_REL,
        "(int) round($gap * (100 + $random(-self::SPREAD_PERCENT, self::SPREAD_PERCENT)) / 100)",
        "$gap", "C2",
    ),
    (
        "M3", RULES_REL,
        "$this->kindOf((int) $numbers['goldenShare'], (int) $numbers['knotShare'], $random)",
        "self::BALL", "C3",
    ),
    ("M4", RULES_REL, "if (\\abs($move[0] - $previous[0]) > $allowed)", "if (false)", "C7"),
    (
        "M5", RULES_REL, "if (\\abs($x - $basketX) > $halfWidth)",
        "if (\\abs($x - $basketX) >= $halfWidth)", "C5",
    ),
    ("M6", RULES_REL, "private const UNITS_KNOT = -2;", "private const UNITS_KNOT = 0;", "C6"),
    (
        "M7", RULES_REL,
        "$units += self::UNITS_KNOT;\n                $combo = 0;",
        "$units += self::UNITS_KNOT;", "C6",
    ),
    ("M8", RULES_REL, "$units += 1;", "$units += 0;", "C6"),
    ("M9", RULES_REL, "if ($units < $minUnits) {", "if (false) {", "C9"),
    (
        "M10", RULES_REL,
        "$points = intdiv($pointsBest, $targetUnits) * $units\n"
        "                + intdiv((2 * ($pointsBest % $targetUnits) * $units + $targetUnits), 2 * $targetUnits);",
        "$points = (int) ($pointsBest * $units / $targetUnits);", "C9",
    ),
    ("M11", RULES_REL, "'minSeconds' => (int) ceil($duration)", "'minSeconds' => 0", "C1"),
    (
        "M12", RULES_REL, "foreach ($journal as $move) {",
        "foreach ($journal as $move) {\n"
        "            if (is_array($move) && count($move) === 1) { $move[] = 0; }", "C8",
    ),
    (
        "M13", RULES_REL, "public function page(): ?string\n    {\n        return 'catch';",
        "public function page(): ?string\n    {\n        return null;", "C11",
    ),
    ("M14", JS_REL, "journal = [[500, 0]];", "journal = [[0, 500]];", "C13"),
    ("M15", JS_REL, "var allowed = Math.max(1, Math.round(deal.maxSpeedPerSec * sinceLast / 1000));", "var allowed = 1000;", "C13"),
    ("M16", JS_REL, "var moveInterval = Math.max(MIN_MOVE_MS, Math.ceil(deal.durationMs / (MAX_MOVES - 1 - 2 * items.length)));", "var moveInterval = 0;", "C13"),
    ("M17", RULES_REL, "if ($move[1] - $previous[1] < 16) {", "if (false) {", "C15"),
    ("M18", RULES_REL, "if ($move !== [500, 0]) {", "if (false) {", "C15"),
    ("M19", JS_REL, "var stats = answer.stats;", "var stats = answer.stats || {caught: 0, golden: 0, bestCombo: 0, units: 0};", "C13"),
    (
        "M20", JS_REL,
        "            } else {\n                showScreen('result', 'title');\n                result.textContent = text('error');\n            }\n        }).catch(function () {",
        "            } else {\n                token = null;\n                showScreen('result', 'title');\n                result.textContent = text('error');\n            }\n        }).catch(function () {", "C13",
    ),
    ("M21", JS_REL, "].indexOf(answer.reason) !== -1;", "].indexOf(answer.reason) >= -1;", "C13"),
    ("M22", JS_REL, "parts.push(format(text('result'), [stats.caught + stats.golden, stats.golden, stats.units]));", "parts.push(format(text('result'), [stats.caught, stats.golden, stats.units]));", "C13"),
    (
        "M23", SERVICES_REL,
        r'<service id="Hollywool\Engage\Storefront\Twig\EngageTwigExtension">' '\n            <tag name="twig.extension"/>\n',
        r'<service id="Hollywool\Engage\Storefront\Twig\EngageTwigExtension">' '\n',
        "C20",
    ),
    ("M24", SERVICE_REL, "if ($playMs > 0) {", "if (false) {", "C20"),
    ("M25", API_REL, "['origin-denied', 'origin']", "['origin']", "C20"),
    (
        "M26", CONTROLLER_REL,
        "    public function start(Request $request, SalesChannelContext $context, string $game): JsonResponse\n"
        "    {\n"
        "        if (!$this->config->games($context->getSalesChannelId())) {\n"
        "            throw new NotFoundHttpException();\n"
        "        }\n"
        "        $customer = $context->getCustomer();\n"
        "        if ($customer === null || $customer->getGuest()) {\n"
        "            throw new NotFoundHttpException();\n"
        "        }\n"
        "        $this->assertKnownGame($game);\n"
        "        if (!$this->origins->allows($request)) {",
        "    public function start(Request $request, SalesChannelContext $context, string $game): JsonResponse\n"
        "    {\n"
        "        if (!$this->config->games($context->getSalesChannelId())) {\n"
        "            throw new NotFoundHttpException();\n"
        "        }\n"
        "        $customer = $context->getCustomer();\n"
        "        if ($customer === null || $customer->getGuest()) {\n"
        "            throw new NotFoundHttpException();\n"
        "        }\n"
        "        $this->assertKnownGame('pairs');\n"
        "        if (!$this->origins->allows($request)) {", "C20",
    ),
]
assert len(MUTATIONS) == 26


@pytest.fixture(scope="module")
def copy_root():
    assert shutil.which("php"), "php is required"
    assert shutil.which("node"), "node is required"
    with tempfile.TemporaryDirectory(prefix="engage-catch-mutations-") as temp:
        root = Path(temp)
        shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
        yield root


def run_selftest(root: Path) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        ["php", SELFTEST_REL], cwd=root, capture_output=True, text=True, timeout=180, check=False,
    )


def test_intact_copy_is_green_before_mutations(copy_root) -> None:
    done = run_selftest(copy_root)
    assert done.returncode == 0, done.stdout + done.stderr
    assert done.stdout.strip() == "OK (20 checks)"


@pytest.mark.parametrize("mutation", MUTATIONS, ids=lambda m: m[0])
def test_mutation_turns_selftest_red(copy_root, mutation) -> None:
    name, rel, old, new, check = mutation
    path = copy_root / rel
    original = path.read_text(encoding="utf-8")
    assert original.count(old) == 1, f"{name}: expected exactly one mutation site"
    broken = original.replace(old, new)
    path.write_text(broken, encoding="utf-8")
    try:
        assert path.read_text(encoding="utf-8") == broken and broken != original
        done = run_selftest(copy_root)
    finally:
        path.write_text(original, encoding="utf-8")
        assert path.read_text(encoding="utf-8") == original
    assert done.returncode != 0 and f"ПРОВАЛ: {check}:" in done.stderr, (
        f"{name}: required {check} did not reject the mutation\n{done.stdout}\n{done.stderr}"
    )


def test_intact_copy_is_green_after_mutations(copy_root) -> None:
    done = run_selftest(copy_root)
    assert done.returncode == 0, done.stdout + done.stderr
    assert done.stdout.strip() == "OK (20 checks)"
