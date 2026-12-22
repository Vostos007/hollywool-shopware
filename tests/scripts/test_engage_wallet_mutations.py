"""Each isolated wallet mutation must fail its intended PHP contract, not just crash."""

from __future__ import annotations

import shutil
import subprocess
import tempfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_REL = Path("shopware/custom/plugins/HollywoolEngage")
ENERGY = "src/Service/EnergyService.php"
COIN = "src/Service/CoinService.php"
GAME = "src/Service/GameSessionService.php"
GAME_CONTROLLER = "src/Storefront/Controller/GameController.php"
CONTROLLER = "src/Storefront/Controller/WalletController.php"
WALLET_JS = "src/Resources/public/hollywool-engage-wallet.js"
API_JS = "src/Resources/public/hollywool-engage-api.js"
SERVICES_XML = "src/Resources/config/services.xml"

# File, unique literal replacement, required failing contract diagnostic.
MUTATIONS = [
    (
        ENERGY,
        "$updated = $updated->modify('+' . ($units * $interval) . ' minutes');",
        "$updated = $now;",
        "K2: spend preserves the time remainder",
    ),
    (
        ENERGY,
        "$energy = min($max, max(0, (int) $row['energy']) + $units);",
        "$energy = max(0, (int) $row['energy']) + $units;",
        "K1: regeneration capped",
    ),
    (
        ENERGY,
        "WHERE `customer_id` = :c FOR UPDATE'",
        "WHERE `customer_id` = :c'",
        "K2: spend locks profile inside transaction",
    ),
    (
        COIN,
        "INSERT IGNORE INTO `engage_coin`",
        "REPLACE INTO `engage_coin`",
        "K3: duplicate ignored",
    ),
    (
        COIN,
        "FROM `engage_coin` WHERE `customer_id` = :c'",
        "FROM `engage_coin` WHERE `customer_id` = :c AND `delta` > 0'",
        "K3: balance sums signed deltas",
    ),
    (
        ENERGY,
        "if (!$this->config->energy($salesChannelId) "
        "|| $this->config->coinsPerEnergy($salesChannelId) === 0) {",
        "if ($this->config->coinsPerEnergy($salesChannelId) === 0) {",
        "K4: refusal notConfigured",
    ),
    (ENERGY, "if ($balance < $price) {", "if (false) {", "K4: refusal notEnoughCoins"),
    (
        ENERGY,
        "if ($energy >= $max) {\n                return ['ok' => false, 'reason' => 'energyFull'];",
        "if (false) {\n                return ['ok' => false, 'reason' => 'energyFull'];",
        "K4: refusal energyFull",
    ),
    (
        GAME,
        "if (!$energy->spend($customerId, $cost, $salesChannelId, $now)) {",
        "if (false) {",
        "K5: energy gate case 0",
    ),
    (GAME, "if ($coins > 0) {", "if (false) {", "K6: session and journal agree"),
    (
        GAME,
        "if ($row['accepted_at'] !== null) {\n"
        "            return self::acceptedAnswer($row) + ['coins' => (int) $row['coins']];",
        "if ($row['accepted_at'] !== null) {\n"
        "            $this->coins?->earn($customerId, 1, 'game', "
        "'game:' . bin2hex(random_bytes(16)), $now);\n"
        "            return self::acceptedAnswer($row) + ['coins' => (int) $row['coins']];",
        "K6: replay carries saved coins without another entry",
    ),
    (
        CONTROLLER,
        "return new JsonResponse($this->wallet->buy(",
        "$price = $request->request->get('price');\n"
        "        return new JsonResponse($this->wallet->buy(",
        "K7: controller must not read price or any request body",
    ),
    (
        "src/Resources/snippet/storefront.fr-FR.json",
        '          "noEnergy": "Il vous faut plus d’énergie pour commencer une partie.",\n'
        '          "limit": "Vous avez beaucoup joué cette heure. Revenez un peu plus tard.",',
        '          "noEnergyRemoved": "Il vous faut plus d’énergie pour commencer une partie.",\n'
        '          "limit": "Vous avez beaucoup joué cette heure. Revenez un peu plus tard.",',
        "K9: translated noEnergy pairs fr-FR",
    ),
    (
        COIN,
        "class CoinService",
        "/** AwardPort */\nclass CoinService",
        "K10: coin service has no issuing port",
    ),
    (
        ENERGY,
        "$this->write($customerId, $energy + 1, $updated, $interval);",
        "$this->write($customerId, $energy + 2, $updated, $interval);",
        "K8: member sees wallet state",
    ),
    (
        ENERGY,
        "if ($cost === 0) {",
        "if ($cost === 0) {\n"
        "            $this->profiles->ensureProfile($customerId, $salesChannelId);",
        "K2: zero cost does no I/O",
    ),
    (
        GAME,
        "'coins' => (int) $row['coins']",
        "'coins' => 0",
        "K6: replay carries saved coins without another entry",
    ),
    (ENERGY, "if ($energy < $cost) {", "if (false) {", "K2: insufficient energy refuses"),
    (
        ENERGY,
        "if ($energy >= $max) {\n            $updated = $diff > 0 ? $now : $updated;",
        "if (false) {\n            $updated = $diff > 0 ? $now : $updated;",
        "K11: full energy writes now without remainder",
    ),
    (
        ENERGY,
        "} elseif ($diff > 0 && $interval === 0) {",
        "} elseif ($diff <= 0) {\n"
        "            $updated = $now;\n"
        "        } elseif ($diff > 0 && $interval === 0) {",
        "K21: spend at 12:00:00 keeps stored clock 12:00:01",
    ),
    (
        ENERGY,
        "} elseif ($diff > 0 && $interval === 0) {",
        "} elseif (false) {",
        "K13: regen off writes now",
    ),
    (
        API_JS,
        "var names = reason === 'origin' ? ['origin-denied', 'origin'] : [kebab(reason)];",
        "var names = reason === 'noEnergy' ? [] : reason === 'origin' ? ['origin-denied', 'origin'] : [kebab(reason)];",
        "K14: pairs noEnergy shows data-text-no-energy",
    ),
    (
        WALLET_JS,
        "            }).catch(function () {\n"
        "                showUnknown();\n"
        "            });",
        "            }).catch(function () {\n"
        "                showUnknown();\n"
        "                button.disabled = false;\n"
        "            });",
        "K15: wallet unknown outcome keeps button disabled",
    ),
    (
        GAME,
        "+ (\\is_int($showMs) && $showMs > 0 ? $showMs : 0);",
        "+ 0;",
        "K16: showMs 3250 and minSeconds 5 give ttl 10",
    ),
    (
        GAME_CONTROLLER,
        "        try {\n"
        "            $this->gameRules->get($game);\n"
        "        } catch (\\InvalidArgumentException) {\n"
        "            throw new NotFoundHttpException();\n"
        "        }",
        "        try {\n"
        "            $this->gameRules->get($game);\n"
        "        } catch (\\InvalidArgumentException) {\n"
        "            return;\n"
        "        }",
        "K17: unknown game start answers 404 for https://evil.example",
    ),
    (
        API_JS,
        "        'origin',\n",
        "",
        "K18: api reasonText resolves origin reason",
    ),
    (
        SERVICES_XML,
        '<service id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension">\n            <tag name="twig.extension"/>',
        '<service id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension">',
        "K18: services.xml carries both twig.extension tags",
    ),
    (
        CONTROLLER,
        "defaults: ['XmlHttpRequest' => true], ",
        "",
        "K23: exchange route allows XmlHttpRequest",
    ),
    (
        ENERGY,
        "'r' => $regenMinutes,",
        "'r' => 0,",
        "K2: first spend initializes full before debit",
    ),
    (
        ENERGY,
        "if ($storedInterval === 0 && $interval > 0) {",
        "if (false) {",
        "K19: state at 12:30 keeps energy 6 and minutesToNext 15",
    ),
    (
        ENERGY,
        "if ($row !== false && ($anchor || $needsMaxWrite)) {",
        "if (false) {",
        "K19: state at 12:30 anchors clock to 12:30 and interval 15",
    ),
    (
        ENERGY,
        "if ($row !== false && ($anchor || $needsMaxWrite)) {",
        "if ($row !== false && $anchor) {",
        "K28: state() reaching max 5 at 12:00 persists energy 5 and stamp 12:00",
    ),
    (
        ENERGY,
        "$updated = $diff > 0 ? $now : $updated;",
        "$updated = $now;",
        "K24: spend from full energy keeps stored clock 12:00:01",
    ),
    (
        ENERGY,
        "return [$energy, $diff > 0 ? $now : $updated, 0, true];",
        "return [$energy, $now, 0, true];",
        "K25: turning regen on at full energy keeps stored clock 12:00:01",
    ),
    (
        ENERGY,
        " AND `energy_updated_at` <=> :seen AND `energy_regen_minutes` <=> :seenInterval",
        "",
        "K26: anchor write does not overwrite concurrent mark 12:00:01 and interval 0",
    ),
    (
        CONTROLLER,
        "        if (!$this->config->energy($context->getSalesChannelId())) {\n"
        "            throw new NotFoundHttpException();\n"
        "        }\n",
        "",
        "K27: energy flag off answers 404 for https://shop.example",
    ),
    (
        ENERGY,
        " AND `energy` = :seenEnergy",
        "",
        "K30: conditional UPDATE preserves concurrent spend(2) with unchanged timestamp and interval",
    ),
    (
        "src/Migration/Migration1793005000EngageWallet.php",
        "        if (!$this->engageColumnExists($connection, 'engage_profile', 'energy')) {\n"
        "            $connection->executeStatement(\n"
        "                'ALTER TABLE `engage_profile` ADD COLUMN `energy` INT NOT NULL DEFAULT 0',\n"
        "            );\n"
        "        }",
        "        $connection->executeStatement(\n"
        "            'ALTER TABLE `engage_profile` ADD COLUMN `energy` INT NOT NULL DEFAULT 0',\n"
        "        );",
        "M8-mig: migrations skip ALTER TABLE when columns already exist",
    ),
]


@pytest.fixture(scope="module")
def wallet_copy():
    assert shutil.which("php"), "php is required"
    with tempfile.TemporaryDirectory(prefix="engage-wallet-mutations-") as temporary:
        root = Path(temporary)
        shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
        yield root


def run_selftest(root: Path) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        ["php", str(PLUGIN_REL / "tests/Unit/EngageWalletSelfTest.php")],
        cwd=root,
        capture_output=True,
        text=True,
        timeout=120,
        check=False,
    )


def test_wallet_intact_before_mutations(wallet_copy: Path) -> None:
    done = run_selftest(wallet_copy)
    assert done.returncode == 0 and done.stdout.strip().startswith("OK ("), (
        done.stdout + done.stderr
    )


@pytest.mark.parametrize("mutation", MUTATIONS, ids=[f"W{i}" for i in range(1, len(MUTATIONS) + 1)])
def test_wallet_mutation_is_killed(wallet_copy: Path, mutation: tuple[str, str, str, str]) -> None:
    relative, old, new, diagnostic = mutation
    path = wallet_copy / PLUGIN_REL / relative
    original = path.read_text(encoding="utf-8")
    # The repeat answer exists at both locked-return sites and must be mutated at both.
    expected = 2 if old == "'coins' => (int) $row['coins']" else 1
    assert original.count(old) == expected, f"mutation needle mismatch: {relative}: {old}"
    try:
        path.write_text(original.replace(old, new), encoding="utf-8")
        lint = (
            subprocess.run(["php", "-l", str(path)], capture_output=True, text=True, check=False)
            if path.suffix == ".php"
            else None
        )
        assert lint is None or lint.returncode == 0, "mutation must remain valid PHP"
        done = run_selftest(wallet_copy)
        output = done.stdout + done.stderr
        assert done.returncode == 1 and f"ПРОВАЛ: {diagnostic}" in output, output[-4000:]
        assert "Fatal error" not in output and "Warning:" not in output, output[-4000:]
    finally:
        path.write_text(original, encoding="utf-8")
    assert path.read_text(encoding="utf-8") == original


def test_wallet_intact_after_mutations(wallet_copy: Path) -> None:
    done = run_selftest(wallet_copy)
    assert done.returncode == 0 and done.stdout.strip().startswith("OK ("), (
        done.stdout + done.stderr
    )
