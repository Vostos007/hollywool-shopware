"""Mutation proof for the engage wheel (orders S5, S5-A2, S5-A3 and S5-A4).

Every deliberate break in MUTATIONS must turn the wheel PHP self-test red inside an
isolated copy of the plugin tree, so a silent regression of the once per day wheel
(the deterministic pick, the issuing, the staff mail, the server side decision)
cannot pass CI. The intact copy must stay green before the first and after the last
mutation. Missing php is a FAIL, not a skip: a self-test that cannot run is a red CI.
The mutations follow section 8 of order S5 and section 7 of order S5-A2: each names
the behaviour it kills.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageWheelSelfTest.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 выбор не детерминированный (random_int вместо HMAC)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [
            (
                "hash_hmac('sha256', $customerId . ':' . $date, $pickKey)",
                "(string) random_int(0, PHP_INT_MAX)",
            )
        ],
        "",
    ),
    (
        "M2 день не входит в подпись (каждый день один сектор)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [("$customerId . ':' . $date", "$customerId")],
        "",
    ),
    (
        "M3 покупатель не входит в подпись (общий сектор для всех)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [("$customerId . ':' . $date", "'anyone:' . $date")],
        "",
    ),
    (
        "M4 веса игнорируются (равные доли)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [
            (
                "$target = $value / 2 ** 32 * array_sum(array_column($sectors, 'weight'));",
                "$target = $value / 2 ** 32 * \\count($sectors);",
            ),
            ("$accumulated += $sector['weight'];", "$accumulated += 1;"),
        ],
        "",
    ),
    (
        "M5 флаг wheelPrizes игнорируется",
        "shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php",
        [
            (
                "return $this->wheel($salesChannelId) "
                "&& $this->config->getBool(self::PREFIX . 'wheelPrizes', $salesChannelId);",
                "return $this->wheel($salesChannelId);",
            )
        ],
        "",
    ),
    (
        "M6 вызов порта заменён на успех без вызова",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [
            (
                "$issued = AwardCall::call(\n"
                "                fn (): bool => $this->awards->award("
                "$customerId, 'wheel_spin', $reference, "
                "$sector['prize']['value'], $salesChannelId, $context),\n"
                "                'wheel_spin',\n"
                "                $this->logger,\n"
                "            );",
                "$issued = true;",
            )
        ],
        "",
    ),
    (
        "M7 повторный спин выдаёт приз снова",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [("if ($affected === 0) {", "if (false) {")],
        "",
    ),
    (
        "M8 отказ выдачи не бросает исключение (строка pending остаётся)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [("throw new WheelPrizeRefused('wheel points prize refused');", "$issued = true;")],
        "",
    ),
    (
        "M9 сектор none требует флаг призов",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [
            (
                "if ($type === 'none') {\n"
                "            // A sector without a prize opens whenever the wheel is on.\n"
                "        } elseif ($type === 'points') {",
                "if ($type === 'none' && !$this->config->wheelPrizes($salesChannelId)) {\n"
                "            throw new WheelPrizeRefused('wheel none prize issuing is off');\n"
                "        }\n"
                "        if ($type === 'none') {\n"
                "            // A sector without a prize opens whenever the wheel is on.\n"
                "        } elseif ($type === 'points') {",
            )
        ],
        "",
    ),
    (
        "M10 ссылка выдачи не wheel:<дата>",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [("$reference = 'wheel:' . $date;", "$reference = 'wheel:changed';")],
        "",
    ),
    (
        "M11 код генерируется без чёрного списка",
        "shopware/custom/plugins/HollywoolEngage/src/Award/CodePrizeIssuer.php",
        [
            (
                "$generated = array_values($this->codeFactory->generateIndividualCodes("
                "$pattern, 1, $blacklist));",
                "$generated = array_values($this->codeFactory->generateIndividualCodes("
                "$pattern, 1, []));",
            )
        ],
        "",
    ),
    (
        "M12 payload неиспользованного кода заполняется метаданными",
        "shopware/custom/plugins/HollywoolEngage/src/Award/CodePrizeIssuer.php",
        [
            (
                "'code' => $code,",
                "'code' => $code, 'payload' => ['engage' => ['reference' => $reference]],",
            )
        ],
        "",
    ),
    (
        "M13 акция кода не проверяется на useIndividualCodes",
        "shopware/custom/plugins/HollywoolEngage/src/Award/CodePrizeIssuer.php",
        [
            (
                "if (!$promotion->isUseIndividualCodes()) {",
                "if (false) {",
            )
        ],
        "",
    ),
    (
        "M14 письмо персоналу отправляется при пустом адресе",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [("if ($notifyAddress === '') {", "if (false) {")],
        "",
    ),
    (
        "M15 ошибка письма отменяет приз",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [
            (
                "try {\n"
                "            $this->notifier->notify($customerId, $sector['prize']['label'], "
                "$date, $notifyAddress, $salesChannelId);\n"
                "        } catch (\\Throwable $mailError) {\n"
                "            $this->logger->error('wheel physical prize mail failed', ['exception' => $mailError::class]);\n"
                "        }",
                "$this->notifier->notify($customerId, $sector['prize']['label'], $date, "
                "$notifyAddress, $salesChannelId);",
            )
        ],
        "",
    ),
    (
        "M16 Origin не проверяется",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/WheelController.php",
        [("if (!$this->origins->allows($request)) {", "if (false) {")],
        "",
    ),
    (
        "M17 ключ выбора попадает в ответ",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [
            (
                "'sector' => $sector['key'],\n            'title' => $sector['titles']['en'],",
                "'sector' => $sector['key'],\n            'pickKey' => 'leaked',\n"
                "            'title' => $sector['titles']['en'],",
            )
        ],
        "",
    ),
    (
        "M18 сектор из запроса читается",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/WheelController.php",
        [
            (
                "return new JsonResponse($this->wheels->spin(\n"
                "            $customer->getId(),\n"
                "            $context->getSalesChannelId(),\n"
                "            $context->getContext(),\n"
                "            new \\DateTimeImmutable('now'),\n"
                "        ));",
                "$spun = $this->wheels->spin(\n"
                "            $customer->getId(),\n"
                "            $context->getSalesChannelId(),\n"
                "            $context->getContext(),\n"
                "            new \\DateTimeImmutable('now'),\n"
                "        );\n"
                "        $spun['sector'] = $request->request->get('sector');\n"
                "        return new JsonResponse($spun);",
            )
        ],
        "",
    ),
    (
        "M19 неверная строка секторов пропускается",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelPlan.php",
        [
            (
                "$sector = self::parseLine($line);\n"
                "            if ($sector === null) {\n"
                "                return null;\n"
                "            }",
                "$sector = self::parseLine($line);\n"
                "            if ($sector === null) {\n"
                "                continue;\n"
                "            }",
            )
        ],
        "",
    ),
    (
        "M20 гость проходит до спина",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/WheelController.php",
        [
            (
                "if ($customer === null || $customer->getGuest()) {",
                "if ($customer === null) {",
            )
        ],
        "",
    ),
    (
        "M21 сектор physical не проверяет wheelPrizes",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [
            (
                "if (!$this->allowsSector($salesChannelId, $type)) {\n"
                "                throw new WheelPrizeRefused('wheel physical prize issuing is off');",
                "if (!$this->config->awarding($salesChannelId)) {\n"
                "                throw new WheelPrizeRefused('wheel physical prize issuing is off');",
            )
        ],
        "",
    ),
    (
        "M22 сектор points не проверяет awarding()",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [
            (
                "        if (!$this->config->awarding($salesChannelId)) {\n"
                "            return ['ok' => false, 'reason' => 'awardingOff'];\n"
                "        }",
                "",
            ),
            (
                "if (!$this->allowsSector($salesChannelId, $type)) {\n"
                "                throw new WheelPrizeRefused('wheel points prize issuing is off');",
                "if (!$this->config->wheelPrizes($salesChannelId)) {\n"
                "                throw new WheelPrizeRefused('wheel points prize issuing is off');",
            ),
        ],
        "",
    ),
    (
        "M23 awarding() снова требует флаг заданий",
        "shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php",
        [
            (
                "return $this->club($salesChannelId) && $this->config->getBool("
                "self::PREFIX . 'awarding', $salesChannelId);",
                "return $this->tasks($salesChannelId) && $this->config->getBool("
                "self::PREFIX . 'awarding', $salesChannelId);",
            )
        ],
        "",
    ),
    (
        "M24 письмо зовёт Context::createCLI(",
        "shopware/custom/plugins/HollywoolEngage/src/Service/PhysicalPrizeNotifier.php",
        [("Context::createCLIContext()", "Context::createCLI()")],
        "",
    ),
    (
        "M25 пустой адрес отправителя не останавливает письмо",
        "shopware/custom/plugins/HollywoolEngage/src/Service/PhysicalPrizeNotifier.php",
        [("if ($senderAddress === '') {", "if (false) {")],
        "",
    ),
    (
        "M26 PhysicalPrizeNotifier без явного аргумента customer.repository",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/config/services.xml",
        [
            (
                '<service id="Hollywool\\Engage\\Service\\PhysicalPrizeNotifier">\n'
                '            <argument type="service" id="customer.repository"/>\n'
                '        </service>',
                '<service id="Hollywool\\Engage\\Service\\PhysicalPrizeNotifier" />',
            )
        ],
        "",
    ),
    (
        "M27 prize_key сектора code снова без идентификатора строки кода",
        "shopware/custom/plugins/HollywoolEngage/src/Service/WheelService.php",
        [
            (
                "$prizeKey = 'code:' . $sector['prize']['promotionId'] . ':' . $issuedCode['id'];",
                "$prizeKey = 'code:' . $sector['prize']['promotionId'];",
            )
        ],
        "",
    ),
    (
        "M28 codeOf() не сверяет покупателя",
        "shopware/custom/plugins/HollywoolEngage/src/Award/CodePrizeIssuer.php",
        [
            (
                "WHERE `customer_id` = :c AND `prize_key` = :prizeKey LIMIT 1",
                "WHERE `prize_key` = :prizeKey LIMIT 1",
            )
        ],
        "",
    ),
    (
        "M29 старый геттер active",
        PLUGIN_REL + "/src/Award/CodePrizeIssuer.php",
        [("$promotion->isActive()", "$promotion->getActive()")],
        "W31:",
    ),
    (
        "M30 разреженный список кодов читается из ключа ноль",
        PLUGIN_REL + "/src/Award/CodePrizeIssuer.php",
        [
            (
                "array_values($this->codeFactory->generateIndividualCodes("
                "$pattern, 1, $blacklist))",
                "$this->codeFactory->generateIndividualCodes($pattern, 1, $blacklist)",
            )
        ],
        "W32:",
    ),
    (
        "M31 payload снова содержит владельца",
        PLUGIN_REL + "/src/Award/CodePrizeIssuer.php",
        [("'code' => $code,", "'code' => $code, 'payload' => ['customerId' => $customerId],")],
        "W33:",
    ),
    (
        "M32 codeOf игнорирует отсутствие собственного спина",
        PLUGIN_REL + "/src/Award/CodePrizeIssuer.php",
        [("if (!$owned) {", "if (false) {")],
        "W33:",
    ),
    (
        "M33 нет проверки всего плана перед вставкой",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [
            (
                "if (!WheelPlan::isConfigured($pickKey, $sectors, $prizes)) {",
                "if ($pickKey === '' || $sectors === null "
                "|| \\count($sectors) < WheelPlan::MIN_SECTORS) {",
            )
        ],
        "W34:",
    ),
    (
        "M34 снимок не записывается",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [("`prize_payload` = :prizePayload", "`prize_payload` = NULL")],
        "W35:",
    ),
    (
        "M35 показ снова строится из текущего набора",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [
            (
                "$snapshot = json_decode((string) ($stored['prize_payload'] ?? ''), true);",
                "$snapshot = null;",
            )
        ],
        "W35:",
    ),
    (
        "M36 шаблон прячет результат при пустом плане",
        PLUGIN_REL + "/src/Resources/views/storefront/page/account/club/index.html.twig",
        [("{% if wheel.enabled %}", "{% if wheel.enabled and wheel.configured %}")],
        "W37:",
    ),
    (
        "M37 отправитель снова берётся из неверной настройки",
        PLUGIN_REL + "/src/Service/PhysicalPrizeNotifier.php",
        [("'core.basicInformation.email'", "'core.mail.senderAddress'")],
        "W36:",
    ),
    (
        "M38 неизвестный сектор крутит колесо к первому",
        PLUGIN_REL + "/src/Resources/public/hollywool-engage.js",
        [("if (keys.indexOf(String(data.sector)) < 0) {", "if (false) {")],
        "W38:",
    ),
    (
        "M39 старый геттер индивидуальных кодов",
        PLUGIN_REL + "/src/Award/CodePrizeIssuer.php",
        [("$promotion->isUseIndividualCodes()", "$promotion->getUseIndividualCodes()")],
        "W31:",
    ),
    (
        "M40 снимок не читается из базы",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [("`prize_key`, `prize_payload`, `issued_at`", "`prize_key`, `issued_at`")],
        "W35:",
    ),
    (
        "M41 сектор code не проверяет awarding()",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [
            (
                "        if (!$this->config->awarding($salesChannelId)) {\n"
                "            return ['ok' => false, 'reason' => 'awardingOff'];\n"
                "        }",
                "",
            ),
            (
                "if (!$this->allowsSector($salesChannelId, $type)) {\n"
                "                throw new WheelPrizeRefused('wheel code prize issuing is off');",
                "if (!$this->config->wheelPrizes($salesChannelId)) {\n"
                "                throw new WheelPrizeRefused('wheel code prize issuing is off');",
            ),
        ],
        "W39:",
    ),
    (
        "M42 акция кода не проверяется на useCodes",
        PLUGIN_REL + "/src/Award/CodePrizeIssuer.php",
        [("if (!$promotion->isUseCodes()) {", "if (false) {")],
        "W40:",
    ),
    (
        "M43 отправитель снова читается без канала",
        PLUGIN_REL + "/src/Service/PhysicalPrizeNotifier.php",
        [
            (
                "'core.basicInformation.email', $salesChannelId",
                "'core.basicInformation.email', null",
            ),
            (
                "'core.mailerSettings.senderAddress', $salesChannelId",
                "'core.mailerSettings.senderAddress', null",
            ),
        ],
        "W43:",
    ),
    (
        "M44 done подтверждает обновление нуля строк",
        PLUGIN_REL + "/src/Command/EngagePrizesListCommand.php",
        [("if ($affected !== 1) {", "if (false) {")],
        "W44:",
    ),
    (
        "M45 снимок заголовка снова только английский",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [
            (
                "$snapshot = ['title' => $sector['titles']['en'], 'titles' => $sector['titles']];",
                "$snapshot = ['title' => $sector['titles']['en']];",
            )
        ],
        "W42:",
    ),
    (
        "M46 старый геттер useCodes",
        PLUGIN_REL + "/src/Award/CodePrizeIssuer.php",
        [("$promotion->isUseCodes()", "$promotion->getUseCodes()")],
        "W41:",
    ),
    (
        "M47 проверка awarding() убрана перед выбором сектора (сектор none проходит при выключенной выдаче)",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [
            (
                "        if (!$this->config->awarding($salesChannelId)) {\n"
                "            return ['ok' => false, 'reason' => 'awardingOff'];\n"
                "        }\n",
                "",
            )
        ],
        "W6:",
    ),
    (
        "R6-1 wheel awarding",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [("return $this->config->awarding($salesChannelId)\n            && ($type === 'none' || $this->config->wheelPrizes($salesChannelId));", "return $type === 'none' || $this->config->wheelPrizes($salesChannelId);")],
        "R6 wheel awarding",
    ),
    (
        "R6-2 wheelPrizes",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [("&& ($type === 'none' || $this->config->wheelPrizes($salesChannelId))", '')],
        "R6 wheel wheelPrizes",
    ),
    (
        "R6-3 unspun day",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [("$configured && !$spunToday && $remaining !== false", "$configured && $remaining !== false")],
        "R6 wheel after normal",
    ),
    (
        "R6-4 claimable spin",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [("$canClaim = $this->allowsSector", "$canClaim = false && $this->allowsSector")],
        "R6 wheel normal",
    ),
    (
        "R6-5 selected prize allowance",
        PLUGIN_REL + "/src/Service/WheelService.php",
        [("$points <= $remaining", "true")],
        "club wheel selected prize fits: points:20",
    ),
]

assert len(MUTATIONS) == 52, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail(
            "php is required for the wheel mutation proof"
            " (php missing is a FAIL, not a skip)"
        )
    root = Path(tempfile.mkdtemp(prefix="engage-wheel-mutations-"))
    try:
        shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
        twig_rel = "tests/shopware/pdp_v2_render"
        (root / twig_rel).mkdir(parents=True)
        shutil.copy2(ROOT / twig_rel / "autoload_twig.php", root / twig_rel)
        shutil.copytree(ROOT / twig_rel / "vendor/twig", root / twig_rel / "vendor/twig")
        yield root
    finally:
        shutil.rmtree(root)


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
        assert path.read_text(encoding="utf-8") == broken and broken != original
        code, out = run_selftest(copy_root)
    finally:
        path.write_text(original, encoding="utf-8")
        assert path.read_text(encoding="utf-8") == original
    red = code != 0 and ("ПРОВАЛ" in out or "провал" in out or PHP_ERROR.search(out) is not None)
    assert red, f"{name}: mutation survived the self-test (exit {code})\n{out[-2000:]}"
    if expected_failure:
        assert expected_failure in out, f"{name}: intended check did not fail\n{out[-2000:]}"


def test_intact_copy_is_green_after_mutations(copy_root) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"the copy must be green again: {out}"
