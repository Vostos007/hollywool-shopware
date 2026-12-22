"""Mutation proof for the engage game sessions (orders S6-A and S6-A2).

Every deliberate break in MUTATIONS must turn the game session PHP self-test red
inside an isolated copy of the plugin tree, so a silent regression of the session
mechanism cannot pass CI. The intact copy must stay green before the first and after
the last mutation. Missing php is a FAIL, not a skip: a self-test that cannot run is
a red CI. M1 to M21 follow section 6 of order S6-A; M22 to M31 follow section 6 of
order S6-A2; each names the behaviour it kills. Since order S6-C the needles of
M13, M18, M21, M25 and M31 point at the new homes of the same behaviour: the pairs
judge lives in Game/PairsGame.php, the routes are the shared {game} routes, the
raise of the life moved from EngageConfig into the engine, and the journal length
limit rose to 60000.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageGameSessionSelfTest.php"
SERVICE_REL = PLUGIN_REL + "/src/Service/GameSessionService.php"
PAIRS_REL = PLUGIN_REL + "/src/Service/PairsRules.php"
PAIRS_GAME_REL = PLUGIN_REL + "/src/Service/Game/PairsGame.php"
CONTROLLER_REL = PLUGIN_REL + "/src/Storefront/Controller/GameController.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 токен хранится в таблице открытым текстом",
        SERVICE_REL,
        [("$tokenHash = hash('sha256', $token);", "$tokenHash = $token;")],
    ),
    (
        "M2 токен предсказуем",
        SERVICE_REL,
        [("$token = bin2hex(random_bytes(32));", "$token = str_repeat('a', 64);")],
    ),
    (
        "M3 раскладка не перемешана",
        PAIRS_REL,
        [("for ($i = \\count($deck) - 1; $i >= 1; $i--) {", "for ($i = 0; $i >= 1; $i--) {")],
    ),
    (
        "M4 лимит сессий в час не проверяется",
        SERVICE_REL,
        [("if ($recent >= $limit) {", "if (false) {")],
    ),
    (
        "M5 лимит считает сессии всех типов игр",
        SERVICE_REL,
        [
            (
                "             WHERE `customer_id` = :c AND `game_type` = :g AND `started_at` >= :since',\n"
                "            ['c' => $bytes, 'g' => $gameType, 'since' => $since],\n"
                "        );\n"
                "        if ($recent >= $limit) {",
                "             WHERE `customer_id` = :c AND `started_at` >= :since',\n"
                "            ['c' => $bytes, 'g' => $gameType, 'since' => $since],\n"
                "        );\n"
                "        if ($recent >= $limit) {",
            )
        ],
    ),
    (
        "M6 лимит считает сессии за всё время, а не за час",
        SERVICE_REL,
        [("$since = self::stored($now->modify('-1 hour'));", "$since = '1970-01-01 00:00:00.000';")],
    ),
    (
        "M7 приём читает сессию без FOR UPDATE",
        SERVICE_REL,
        [("AND `customer_id` = :c FOR UPDATE'", "AND `customer_id` = :c'")],
    ),
    (
        "M8 повторная приёмка проходит",
        SERVICE_REL,
        [(
            "if ($row['accepted_at'] !== null) {\n            return self::acceptedAnswer",
            "if (false) {\n            return self::acceptedAnswer",
        )],
    ),
    (
        "M9 срок жизни не проверяется",
        SERVICE_REL,
        [
            (
                "if ($nowMs > self::msOf(self::momentOf((string) $row['expires_at']))) {",
                "if (false) {",
            )
        ],
    ),
    (
        "M10 минимальное время не проверяется",
        SERVICE_REL,
        [("if ($elapsedMs < $minSeconds * 1000) {", "if (false) {")],
    ),
    (
        "M11 журнал не проверяется",
        SERVICE_REL,
        [("if ($result === null) {", "if (false) {")],
    ),
    (
        "M12 ход с разными номерами пар считается найденной парой",
        PAIRS_REL,
        [
            (
                "if ($inPlay[$a] && $inPlay[$b] && $deck[$a] === $deck[$b]) {",
                "if ($inPlay[$a] && $inPlay[$b]) {",
            )
        ],
    ),
    (
        "M13 неполная партия даёт полные очки",
        PAIRS_GAME_REL,
        [("$points = $matched === $pairs", "$points = true")],
    ),
    (
        "M14 очки выше потолка",
        PAIRS_REL,
        [
            (
                "return max($worst, min($best, $points));",
                "return max($worst, min($best, $points)) + 1;",
            )
        ],
    ),
    (
        "M15 флаг выдачи awarding игнорируется",
        SERVICE_REL,
        [("if (!$this->config->awarding($salesChannelId)) {", "if (false) {")],
    ),
    (
        "M16 отказ порта помечает сессию принятой",
        SERVICE_REL,
        [
            (
                "throw new GameSessionRefused('the award port refused the game session');",
                "$issued = true;",
            )
        ],
    ),
    (
        "M17 Origin не проверяется",
        CONTROLLER_REL,
        [
            (
                "if (!$this->origins->allows($request)) {\n"
                "            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);\n"
                "        }\n"
                "\n"
                "        return new JsonResponse($this->games->start(",
                "if (false) {\n"
                "            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);\n"
                "        }\n"
                "\n"
                "        return new JsonResponse($this->games->start(",
            )
        ],
    ),
    (
        "M18 маршрут приёма принимает GET",
        CONTROLLER_REL,
        [("finish', methods: ['POST']", "finish', methods: ['GET']")],
    ),
    (
        "M19 маршрут выдачи без требования входа",
        CONTROLLER_REL,
        [("'_loginRequired' => true", "'_loginRequired' => false")],
    ),
    (
        "M20 ссылка награды одна для всех сессий",
        SERVICE_REL,
        [("'game:' . bin2hex((string) $row['id'])", "'game:pairs'")],
    ),
    (
        "M21 контроллер передаёт фиксированное время вместо живых часов",
        CONTROLLER_REL,
        [
            (
                "$game,\n            new \\DateTimeImmutable('now'),",
                "$game,\n            new \\DateTimeImmutable('2026-12-24 12:00:00'),",
            )
        ],
    ),
    (
        "M22 awarding снова требует флаг заданий",
        PLUGIN_REL + "/src/Service/EngageConfig.php",
        [
            (
                "return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'awarding', $salesChannelId);",
                "return $this->tasks($salesChannelId) && $this->config->getBool(self::PREFIX . 'awarding', $salesChannelId);",
            )
        ],
    ),
    (
        "M23 суточный предел не проверяется",
        SERVICE_REL,
        [("if ($perDay > 0) {", "if (false) {")],
    ),
    (
        "M24 суточный предел считается по скользящим 24 часам, а не по суткам",
        SERVICE_REL,
        [
            (
                "$dayStart = $now->setTimezone($zone)->setTime(0, 0)->setTimezone(new \\DateTimeZone('UTC'));",
                "$dayStart = $now->modify('-1 day');",
            )
        ],
    ),
    (
        "M25 срок сессии не поднимается до минимума",
        SERVICE_REL,
        [("$ttl = max($ttl, $numbers['minSeconds'] + 1);", "$ttl = $ttl;")],
    ),
    (
        "M26 канал сессии не сверяется",
        SERVICE_REL,
        [
            (
                "            || (string) $row['sales_channel_id'] !== Uuid::fromHexToBytes($salesChannelId)) {",
                "            || false) {",
            )
        ],
    ),
    (
        "M27 из ответа alreadyAccepted убраны числа результата",
        SERVICE_REL,
        [
            (
                "        return [\n"
                "            'ok' => false,\n"
                "            'reason' => 'alreadyAccepted',\n"
                "            'points' => (int) $row['result_points'],\n"
                "            'moves' => (int) $row['result_moves'],\n"
                "            'seconds' => $seconds,\n"
                "        ];",
                "        return ['ok' => false, 'reason' => 'alreadyAccepted'];",
            )
        ],
    ),
    (
        "M28 уборка не делается",
        SERVICE_REL,
        [
            (
                "            ['c' => $bytes, 'stale' => self::stored($now->modify('-7 days'))],",
                "            ['c' => $bytes, 'stale' => '9999-12-31 00:00:00.000'],",
            )
        ],
    ),
    (
        "M29 из запроса finish() убрано условие customer_id",
        SERVICE_REL,
        [
            (
                " FROM `' . self::TABLE . '` WHERE `token_hash` = :h AND `customer_id` = :c FOR UPDATE',",
                " FROM `' . self::TABLE . '` WHERE `token_hash` = :h FOR UPDATE',",
            )
        ],
    ),
    (
        "M30 из обновления убрано accepted_at IS NULL",
        SERVICE_REL,
        [
            (
                " `coins` = :coins, `updated_at` = :n\n             WHERE `id` = :id AND `accepted_at` IS NULL',",
                " `coins` = :coins, `updated_at` = :n\n             WHERE `id` = :id',",
            )
        ],
    ),
    (
        "M31 контроллер снова читает параметр через get() (массив даёт исключение)",
        CONTROLLER_REL,
        [
            (
                "        $body = $request->request->all();\n"
                "        $token = \\is_string($body['token'] ?? null) ? $body['token'] : null;\n"
                "        $moves = \\is_string($body['moves'] ?? null) ? $body['moves'] : null;\n"
                "        if ($token === null || $moves === null || preg_match('/^[0-9a-f]{64}$/', $token) !== 1 || \\strlen($moves) > 60000) {",
                "        $token = $request->request->get('token');\n"
                "        $moves = $request->request->get('moves');\n"
                "        if (!\\is_string($token) || \\strlen($token) > 64 || !\\is_string($moves) || \\strlen($moves) > 20000) {",
            )
        ],
    ),
    (
        "M32 проверка awarding только при баллах больше нуля",
        SERVICE_REL,
        [
            (
                "if (!$this->config->awarding($salesChannelId)) {",
                "if ($points > 0 && !$this->config->awarding($salesChannelId)) {",
            )
        ],
    ),
    (
        "M33 коины на финише читают текущую настройку вместо сохранённой раскладки",
        SERVICE_REL,
        [
            (
                "$coinsBest = isset($numbers['coinsBest'])\n"
                "            ? max(0, (int) $numbers['coinsBest'])\n"
                "            : $this->config->gamesCoinsBest($salesChannelId);",
                "$coinsBest = $this->config->gamesCoinsBest($salesChannelId);",
            )
        ],
    ),
]

assert len(MUTATIONS) == 33, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the game session mutation proof (php missing is a FAIL, not a skip)")
    root = Path(tempfile.mkdtemp(prefix="engage-game-mutations-"))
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
    name, rel, pairs = mutation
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


def test_intact_copy_is_green_after_mutations(copy_root) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"the copy must be green again: {out}"
