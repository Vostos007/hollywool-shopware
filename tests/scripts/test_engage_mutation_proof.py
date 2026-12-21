"""Mutation proof for the Engage skeleton (order S2, edit 2).

Every deliberate break in MUTATIONS must turn the PHP self-test red inside an isolated
copy of the plugin tree, so a silent regression of the skeleton cannot pass CI. The
intact copy must stay green before the first and after the last mutation. Missing php
is a FAIL, not a skip: a self-test that cannot run is a red CI.

Four breaks are out of the self-test's reach by design: they are caught by the Python
layer (services.xml wiring, snippet audit registration, self-test wrapper) and live in
files outside the plugin copy. NOT_BY_SELFTEST documents them; they are not counted.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageSelfTest.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

# (name, path from the repo root, [(old, new), ...], extra runner). Names and pairs
# come from the coordinator's control run; only the name of M23 was reworded in
# edit 3, when the self-test stopped comparing other plugins' migrations.
MUTATIONS = [
    (
        'M1 флаг клуба игнорируется',
        'shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php',
        [
            ("return $this->config->getBool(self::PREFIX . 'club', $salesChannelId);",
             'return true;'),
        ],
        '',
    ),
    (
        'M2 задания включены без клуба',
        'shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php',
        [
            ("return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'tasks', $salesChannelId);",
             "return $this->config->getBool(self::PREFIX . 'tasks', $salesChannelId);"),
        ],
        '',
    ),
    (
        'M3 календарь включён без клуба',
        'shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php',
        [
            ("return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'calendar', $salesChannelId);",
             "return $this->config->getBool(self::PREFIX . 'calendar', $salesChannelId);"),
        ],
        '',
    ),
    (
        'M4 колесо включено без клуба',
        'shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php',
        [
            ("return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'wheel', $salesChannelId);",
             "return $this->config->getBool(self::PREFIX . 'wheel', $salesChannelId);"),
        ],
        '',
    ),
    (
        'M5 игры включены без клуба',
        'shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php',
        [
            ("return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'games', $salesChannelId);",
             "return $this->config->getBool(self::PREFIX . 'games', $salesChannelId);"),
        ],
        '',
    ),
    (
        'M6 выключенный флаг не скрывает страницу',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/ClubController.php',
        [
            ('if (!$this->config->club($context->getSalesChannelId())) {',
             'if (false) {'),
        ],
        '',
    ),
    (
        'M7 гость получает страницу',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/ClubController.php',
        [
            ('if ($customer === null || $customer->getGuest()) {',
             'if ($customer === null) {'),
        ],
        '',
    ),
    (
        'M8 покупатель без входа получает страницу',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/ClubController.php',
        [
            ('if ($customer === null || $customer->getGuest()) {',
             'if ($customer->getGuest()) {'),
        ],
        '',
    ),
    (
        'M9 профиль не создаётся',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/ClubController.php',
        [
            ('$this->profiles->ensureProfile($customer->getId(), $context->getSalesChannelId());',
             ''),
        ],
        '',
    ),
    (
        'M10 аргументы профиля переставлены',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/ClubController.php',
        [
            ('ensureProfile($customer->getId(), $context->getSalesChannelId())',
             'ensureProfile($context->getSalesChannelId(), $customer->getId())'),
        ],
        '',
    ),
    (
        'M11 индексация не запрещена',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/ClubController.php',
        [
            ("$page->getMetaInformation()?->setRobots('noindex,nofollow');",
             ''),
        ],
        '',
    ),
    (
        'M12 вход не требуется',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/ClubController.php',
        [
            ("'_loginRequired' => true",
             "'_loginRequired' => false"),
        ],
        '',
    ),
    (
        'M13 кэширование разрешено',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/ClubController.php',
        [
            ('PlatformRequest::ATTRIBUTE_NO_STORE => true',
             'PlatformRequest::ATTRIBUTE_NO_STORE => false'),
        ],
        '',
    ),
    (
        'M14 маршрут принимает POST',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/ClubController.php',
        [
            ("methods: ['GET']",
             "methods: ['GET', 'POST']"),
        ],
        '',
    ),
    (
        'M15 другой путь страницы',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/ClubController.php',
        [
            ("path: '/account/club'",
             "path: '/account/clubpage'"),
        ],
        '',
    ),
    (
        'M16 повторная вставка не молчит',
        'shopware/custom/plugins/HollywoolEngage/src/Service/ProfileStore.php',
        [
            ('INSERT IGNORE INTO `engage_profile`',
             'INSERT INTO `engage_profile`'),
        ],
        '',
    ),
    (
        'M17 покупатель пишется не байтами',
        'shopware/custom/plugins/HollywoolEngage/src/Service/ProfileStore.php',
        [
            ("'c' => Uuid::fromHexToBytes($customerId),",
             "'c' => $customerId,"),
        ],
        '',
    ),
    (
        'M18 канал пишется не байтами',
        'shopware/custom/plugins/HollywoolEngage/src/Service/ProfileStore.php',
        [
            ("'s' => Uuid::fromHexToBytes($salesChannelId),",
             "'s' => $salesChannelId,"),
        ],
        '',
    ),
    (
        'M19 вставка без колонки joined_at',
        'shopware/custom/plugins/HollywoolEngage/src/Service/ProfileStore.php',
        [
            ('(`customer_id`, `sales_channel_id`, `joined_at`, `created_at`)\n             VALUES (:c, :s, :n, :n)',
             '(`customer_id`, `sales_channel_id`, `created_at`)\n             VALUES (:c, :s, :n)'),
        ],
        '',
    ),
    (
        'M20 профиль не удаляется с покупателем',
        'shopware/custom/plugins/HollywoolEngage/src/Migration/Migration1793000000EngageProfile.php',
        [
            ('ON DELETE CASCADE',
             'ON DELETE RESTRICT'),
        ],
        '',
    ),
    (
        'M21 таблица создаётся без защиты',
        'shopware/custom/plugins/HollywoolEngage/src/Migration/Migration1793000000EngageProfile.php',
        [
            ('CREATE TABLE IF NOT EXISTS',
             'CREATE TABLE'),
        ],
        '',
    ),
    (
        'M22 без первичного ключа',
        'shopware/custom/plugins/HollywoolEngage/src/Migration/Migration1793000000EngageProfile.php',
        [
            ('                PRIMARY KEY (`customer_id`),\n',
             ''),
        ],
        '',
    ),
    (
        'M23 число миграции в классе не равно числу в имени файла',
        'shopware/custom/plugins/HollywoolEngage/src/Migration/Migration1793000000EngageProfile.php',
        [
            ('return 1793000000;',
             'return 1783000000;'),
        ],
        '',
    ),
    (
        'M24 канал может быть пустым',
        'shopware/custom/plugins/HollywoolEngage/src/Migration/Migration1793000000EngageProfile.php',
        [
            ('`sales_channel_id` BINARY(16) NOT NULL',
             '`sales_channel_id` BINARY(16) NULL'),
        ],
        '',
    ),
    (
        'M25 клуб включён по умолчанию',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/config/config.xml',
        [
            ('            <name>club</name>\n            <label>Club page and account menu entry (flag, per sales channel)</label>\n            <label lang="de-DE">Klubseite und Konto-Menüeintrag (Schalter, pro Verkaufskanal)</label>\n            <defaultValue>false</defaultValue>',
             '            <name>club</name>\n            <label>Club page and account menu entry (flag, per sales channel)</label>\n            <label lang="de-DE">Klubseite und Konto-Menüeintrag (Schalter, pro Verkaufskanal)</label>\n            <defaultValue>true</defaultValue>'),
        ],
        '',
    ),
    (
        'M26 пропал флаг игр',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/config/config.xml',
        [
            ('<name>games</name>',
             '<name>gamesExtra</name>'),
        ],
        '',
    ),
    (
        'M27 флаг колеса не логический',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/config/config.xml',
        [
            ('<input-field type="bool">\n            <name>wheel</name>',
             '<input-field type="text">\n            <name>wheel</name>'),
        ],
        '',
    ),
    (
        'M28 во французском нет ключа заданий',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/snippet/storefront.fr-FR.json',
        [
            # Needle names the club heading line: since S3-A the file also carries
            # the "tasks" object of the club task snippets, so the bare key is not unique.
            ('"tasks": "Défis"',
             '"taskz": "Défis"'),
        ],
        '',
    ),
    (
        'M29 пустой перевод',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/snippet/storefront.en-GB.json',
        [
            ('"tasks": "Tasks"',
             '"tasks": "  "'),
        ],
        '',
    ),
    (
        'M30 лишний ключ в немецком',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/snippet/storefront.de-DE.json',
        [
            ('"account": {',
             '"account": {\n        "extra": "x",'),
        ],
        '',
    ),
    (
        'M31 меню без родителя',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/sidebar.html.twig',
        [
            ('    {{ parent() }}\n',
             ''),
        ],
        '',
    ),
    (
        'M32 скрипт подключён и в меню',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/sidebar.html.twig',
        [
            ('{% block page_account_sidebar_link_orders %}\n    {{ parent() }}\n',
             '{% block page_account_sidebar_link_orders %}\n    {{ parent() }}\n    <script src="{{ asset(\'bundles/hollywoolengage/hollywool-engage.js\') }}" defer></script>\n'),
        ],
        '',
    ),
    (
        'M33 ссылка в меню видна без флага',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/sidebar.html.twig',
        [
            ('hw_engage_club(context) and context.customer and not context.customer.guest',
             'context.customer and not context.customer.guest'),
        ],
        '',
    ),
    (
        'M34 ссылка в меню видна гостю',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/sidebar.html.twig',
        [
            ('hw_engage_club(context) and context.customer and not context.customer.guest',
             'hw_engage_club(context) and context.customer'),
        ],
        '',
    ),
    (
        'M35 ссылка ведёт не на клуб',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/sidebar.html.twig',
        [
            ("path('frontend.hollywool.engage.club')",
             "path('frontend.account.homepage')"),
        ],
        '',
    ),
    (
        'M36 пропал блок календаря',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/index.html.twig',
        [
            ('{% block engage_club_calendar %}',
             '{% block engage_club_calendar_x %}'),
        ],
        '',
    ),
    (
        'M37 скрипт не подключён',
        'shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/index.html.twig',
        [
            ('    <script src="{{ asset(\'bundles/hollywoolengage/hollywool-engage.js\') }}" defer></script>\n',
             ''),
        ],
        '',
    ),
    (
        'M40 отказывающий порт выдаёт',
        'shopware/custom/plugins/HollywoolEngage/src/Award/RefusingAwardPort.php',
        [
            ('        return false;',
             '        return true;'),
        ],
        '',
    ),
    (
        'M41 у порта нет параметра нагрузки',
        'shopware/custom/plugins/HollywoolEngage/src/Award/AwardPort.php',
        [
            ('Context $context, array $payload = []): bool;',
             'Context $context): bool;'),
        ],
        '',
    ),
    (
        'M42 порт возвращает не логическое значение',
        'shopware/custom/plugins/HollywoolEngage/src/Award/AwardPort.php',
        [
            ('array $payload = []): bool;',
             'array $payload = []): int;'),
        ],
        '',
    ),
    (
        'M43 функция меню всегда говорит да',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Twig/EngageTwigExtension.php',
        [
            ('=> $this->config->club($c->getSalesChannelId())',
             '=> true'),
        ],
        '',
    ),
    (
        'M44 функция меню читает другой флаг',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Twig/EngageTwigExtension.php',
        [
            ('=> $this->config->club($c->getSalesChannelId())',
             '=> $this->config->games($c->getSalesChannelId())'),
        ],
        '',
    ),
    (
        'M45 в плагине внутренний путь',
        'shopware/custom/plugins/HollywoolEngage/src/Service/ProfileStore.php',
        [
            ('/** One participation row per customer; the club page creates it on the first visit. */',
             '/** One participation row per customer; the club page creates it on the first visit. /var/lib/x */'),
        ],
        '',
    ),
    (
        'M46 другое имя пакета',
        'shopware/custom/plugins/HollywoolEngage/composer.json',
        [
            ('"name": "hollywool/engage",',
             '"name": "hollywool/engagex",'),
        ],
        '',
    ),
    (
        'M47 другой класс плагина',
        'shopware/custom/plugins/HollywoolEngage/composer.json',
        [
            ('"shopware-plugin-class": "Hollywool\\\\Engage\\\\HollywoolEngage",',
             '"shopware-plugin-class": "Hollywool\\\\Engage\\\\HollywoolEngageX",'),
        ],
        '',
    ),
    (
        'M50 родитель расширения снят',
        'shopware/custom/plugins/HollywoolEngage/src/Storefront/Twig/EngageTwigExtension.php',
        [
            ('class EngageTwigExtension extends AbstractExtension implements \\Twig\\Extension\\ExtensionInterface',
             'class EngageTwigExtension implements \\Twig\\Extension\\ExtensionInterface'),
        ],
        '',
    ),
]

# Breaks the self-test cannot see; kept here uncounted, with the catcher named:
NOT_BY_SELFTEST = frozenset({
    # M38 интерфейс выдачи не связан — services.xml: the AwardPort alias is asserted by
    # tests/shopware/test_hollywool_engage_assets.py (test_award_port_wiring_and_closed_boundary);
    # the bare-php self-test does not read services.xml
    "M38",
    # M39 исходная реализация не описана — services.xml: the RefusingAwardPort service entry
    # is asserted by the same assets test; the bare-php self-test does not read services.xml
    "M39",
    # M48 набор сниппетов вне аудита — the audit registration lives in
    # scripts/i18n_gate_audit.py, outside the plugin copy;
    # tests/scripts/test_i18n_gate_audit.py catches it
    "M48",
    # M49 самотест не перечислен в обёртке — the wrapper listing lives in
    # tests/scripts/test_engage_php_selftests.py, outside the plugin copy;
    # test_every_engage_selftest_is_listed catches it
    "M49",
})

assert len(MUTATIONS) == 46, len(MUTATIONS)
assert len(MUTATIONS) + len(NOT_BY_SELFTEST) == 50, len(MUTATIONS) + len(NOT_BY_SELFTEST)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the mutation proof (php missing is a FAIL, not a skip)")
    root = Path(tempfile.mkdtemp(prefix="engage-mutation-proof-"))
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
    name, rel, pairs, _extra = mutation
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
