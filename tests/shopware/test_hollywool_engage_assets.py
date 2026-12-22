from __future__ import annotations

import hashlib
import json
import re
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolEngage"
SRC = PLUGIN / "src"
SNIPPETS = SRC / "Resources/snippet"
VIEWS = SRC / "Resources/views"
ENGAGE_KEYS = {
    "hollywool.engage.account.title",
    "hollywool.engage.club.title",
    "hollywool.engage.club.cardTitle",
    "hollywool.engage.club.balanceLabel",
    "hollywool.engage.club.tasksEmpty",
    "hollywool.engage.calendar.bonusClaim",
    "hollywool.engage.club.intro",
    "hollywool.engage.club.tasks",
    "hollywool.engage.club.calendar",
    "hollywool.engage.club.games",
    "hollywool.engage.club.catalog",
    "hollywool.engage.club.monthlyAllowance",
    "hollywool.engage.club.loading",
    "hollywool.engage.calendar.today",
    "hollywool.engage.calendar.open",
    "hollywool.engage.calendar.opened",
    "hollywool.engage.calendar.missed",
    "hollywool.engage.calendar.locked",
    "hollywool.engage.calendar.doorless",
    "hollywool.engage.calendar.streak",
    "hollywool.engage.calendar.doorLabel",
    "hollywool.engage.calendar.resultLabel",
    "hollywool.engage.calendar.prizeNone",
    "hollywool.engage.calendar.prizePoints",
    "hollywool.engage.calendar.prizePromotionPercent",
    "hollywool.engage.calendar.prizePromotionAmount",
    "hollywool.engage.calendar.prizePromotionHint",
    "hollywool.engage.calendar.bonusPoints",
    "hollywool.engage.calendar.awardingOff",
    "hollywool.engage.calendar.notConfigured",
    "hollywool.engage.calendar.noDoor",
    "hollywool.engage.calendar.originDenied",
    "hollywool.engage.calendar.error",
    "hollywool.engage.streak.title",
    "hollywool.engage.streak.days",
    "hollywool.engage.streak.best",
    "hollywool.engage.streak.nextBonus",
    "hollywool.engage.streak.none",
    "hollywool.engage.challenges.title",
    "hollywool.engage.challenges.play_game",
    "hollywool.engage.challenges.open_door",
    "hollywool.engage.challenges.spin_wheel",
    "hollywool.engage.challenges.complete_task",
    "hollywool.engage.challenges.done",
    "hollywool.engage.challenges.todo",
    "hollywool.engage.challenges.claim",
    "hollywool.engage.challenges.claimed",
    "hollywool.engage.challenges.got",
    "hollywool.engage.challenges.notConfigured",
    "hollywool.engage.challenges.notDone",
    "hollywool.engage.challenges.alreadyClaimed",
    "hollywool.engage.challenges.awardingOff",
    "hollywool.engage.challenges.originDenied",
    "hollywool.engage.challenges.badRequest",
    "hollywool.engage.challenges.error",
    "hollywool.engage.tasks.order_paid.title",
    "hollywool.engage.tasks.order_paid.text",
    "hollywool.engage.tasks.review.title",
    "hollywool.engage.tasks.review.text",
    "hollywool.engage.tasks.newsletter.title",
    "hollywool.engage.tasks.newsletter.text",
    "hollywool.engage.tasks.birthday.title",
    "hollywool.engage.tasks.birthday.text",
    "hollywool.engage.tasks.daily_visit.title",
    "hollywool.engage.tasks.daily_visit.text",
    "hollywool.engage.tasks.codeword.title",
    "hollywool.engage.tasks.codeword.text",
    "hollywool.engage.tasks.manual.copyFailed",
    "hollywool.engage.tasks.manual.copyHint",
    "hollywool.engage.tasks.manual.doneAlready",
    "hollywool.engage.tasks.manual.openWindow",
    "hollywool.engage.tasks.manual.copyCode",
    "hollywool.engage.tasks.manual.followLink",
    "hollywool.engage.tasks.points",
    "hollywool.engage.tasks.claim",
    "hollywool.engage.tasks.claimable",
    "hollywool.engage.tasks.todo",
    "hollywool.engage.tasks.done",
    "hollywool.engage.tasks.codePlaceholder",
    "hollywool.engage.tasks.codeButton",
    "hollywool.engage.tasks.codeDone",
    "hollywool.engage.tasks.wrongWord",
    "hollywool.engage.tasks.attemptsOver",
    "hollywool.engage.tasks.attemptsLeft",
    "hollywool.engage.tasks.awardingOff",
    "hollywool.engage.tasks.nothing",
    "hollywool.engage.tasks.originDenied",
    "hollywool.engage.tasks.error",
    "hollywool.engage.tasks.resultLabel",
    "hollywool.engage.wheel.title",
    "hollywool.engage.wheel.spin",
    "hollywool.engage.wheel.spunToday",
    "hollywool.engage.wheel.lastResult",
    "hollywool.engage.wheel.prizeNone",
    "hollywool.engage.wheel.prizePoints",
    "hollywool.engage.wheel.prizePromotion",
    "hollywool.engage.wheel.prizeCode",
    "hollywool.engage.wheel.prizePhysical",
    "hollywool.engage.wheel.prizeValidUntil",
    "hollywool.engage.wheel.notConfigured",
    "hollywool.engage.wheel.awardingOff",
    "hollywool.engage.wheel.originDenied",
    "hollywool.engage.wheel.error",
    "hollywool.engage.games.title",
    "hollywool.engage.games.intro",
    "hollywool.engage.games.playAgain",
    "hollywool.engage.games.boardLabel",
    "hollywool.engage.games.cardsLabel",
    "hollywool.engage.games.cardClosed",
    "hollywool.engage.games.cardOpen",
    "hollywool.engage.games.cardFound",
    "hollywool.engage.games.announce",
    "hollywool.engage.games.resultPoints",
    "hollywool.engage.games.resultZero",
    "hollywool.engage.games.wait",
    "hollywool.engage.games.engineMissing",
    "hollywool.engage.games.limit",
    "hollywool.engage.games.tooFast",
    "hollywool.engage.games.expired",
    "hollywool.engage.games.unknownSession",
    "hollywool.engage.games.alreadyAccepted",
    "hollywool.engage.games.badJournal",
    "hollywool.engage.games.badRequest",
    "hollywool.engage.games.awardingOff",
    "hollywool.engage.games.notConfigured",
    "hollywool.engage.games.originDenied",
    "hollywool.engage.games.error",
    "hollywool.engage.game.pairs.title",
    "hollywool.engage.game.pairs.noEnergy",
    "hollywool.engage.game.pairs.intro",
    "hollywool.engage.game.pairs.play",
    "hollywool.engage.game.pairs.playAgain",
    "hollywool.engage.game.pairs.level",
    "hollywool.engage.game.pairs.hudPairs",
    "hollywool.engage.game.pairs.hudErrors",
    "hollywool.engage.game.pairs.hudErrorsLimit",
    "hollywool.engage.game.pairs.cellStatus",
    "hollywool.engage.game.pairs.cellMove",
    "hollywool.engage.game.pairs.pairFound",
    "hollywool.engage.game.pairs.pairMissed",
    "hollywool.engage.game.pairs.previewDone",
    "hollywool.engage.game.pairs.result",
    "hollywool.engage.game.pairs.resultPoints",
    "hollywool.engage.game.pairs.resultZero",
    "hollywool.engage.game.pairs.lost",
    "hollywool.engage.game.pairs.capped",
    "hollywool.engage.game.pairs.wait",
    "hollywool.engage.game.pairs.mute",
    "hollywool.engage.game.pairs.unmute",
    "hollywool.engage.game.pairs.boardLabel",
    "hollywool.engage.game.pairs.notConfigured",
    "hollywool.engage.game.pairs.limit",
    "hollywool.engage.game.pairs.tooFast",
    "hollywool.engage.game.pairs.expired",
    "hollywool.engage.game.pairs.unknownSession",
    "hollywool.engage.game.pairs.alreadyAccepted",
    "hollywool.engage.game.pairs.badJournal",
    "hollywool.engage.game.pairs.badRequest",
    "hollywool.engage.game.pairs.awardingOff",
    "hollywool.engage.game.pairs.originDenied",
    "hollywool.engage.game.pairs.error",
    "hollywool.engage.game.pairs.motifPlySkein",
    "hollywool.engage.game.pairs.motifNeedles",
    "hollywool.engage.game.pairs.motifHook",
    "hollywool.engage.game.pairs.motifMarkers",
    "hollywool.engage.game.pairs.motifScissors",
    "hollywool.engage.game.pairs.motifTapeMeasure",
    "hollywool.engage.game.pairs.motifButton",
    "hollywool.engage.game.pairs.motifSock",
    "hollywool.engage.game.pairs.motifMitten",
    "hollywool.engage.game.pairs.motifSweater",
    "hollywool.engage.game.pairs.motifHat",
    "hollywool.engage.game.pairs.motifYarnBall",
    "hollywool.engage.game.pairs.defeat",
    "hollywool.engage.game.pairs.victory",
    "hollywool.engage.game.pairs.retry",
    "hollywool.engage.game.pairs.resultCoins",
    "hollywool.engage.game.pairs.motifHeart",
    "hollywool.engage.game.pairs.motifStar",
    "hollywool.engage.game.pairs.motifMagnet",
    "hollywool.engage.game.pairs.motifSpool",
    "hollywool.engage.game.pairs.motifCircularNeedles",
    "hollywool.engage.game.pairs.motifBasket",
    "hollywool.engage.game.pairs.motifWinder",
    "hollywool.engage.game.pairs.motifThimble",
    "hollywool.engage.game.jumps.title",
    "hollywool.engage.game.jumps.intro",
    "hollywool.engage.game.jumps.play",
    "hollywool.engage.game.jumps.playAgain",
    "hollywool.engage.game.jumps.hudCleared",
    "hollywool.engage.game.jumps.hudStars",
    "hollywool.engage.game.jumps.hudTime",
    "hollywool.engage.game.jumps.result",
    "hollywool.engage.game.jumps.resultPoints",
    "hollywool.engage.game.jumps.resultZero",
    "hollywool.engage.game.jumps.resultCoins",
    "hollywool.engage.game.jumps.capped",
    "hollywool.engage.game.jumps.hit",
    "hollywool.engage.game.jumps.notConfigured",
    "hollywool.engage.game.jumps.noEnergy",
    "hollywool.engage.game.jumps.limit",
    "hollywool.engage.game.jumps.tooFast",
    "hollywool.engage.game.jumps.expired",
    "hollywool.engage.game.jumps.unknownSession",
    "hollywool.engage.game.jumps.alreadyAccepted",
    "hollywool.engage.game.jumps.badJournal",
    "hollywool.engage.game.jumps.badRequest",
    "hollywool.engage.game.jumps.awardingOff",
    "hollywool.engage.game.jumps.originDenied",
    "hollywool.engage.game.jumps.error",
    "hollywool.engage.game.jumps.boardLabel",
    "hollywool.engage.game.match3.loading",
    "hollywool.engage.game.match3.progress",
    "hollywool.engage.game.match3.score",
    "hollywool.engage.game.jumps.controls",
    "hollywool.engage.game.jumps.won",
    "hollywool.engage.game.jumps.lost",
    "hollywool.engage.game.jumps.checking",
    "hollywool.engage.game.jumps.retry",
    "hollywool.engage.game.match3.title",
    "hollywool.engage.game.match3.won",
    "hollywool.engage.game.match3.lost",
    "hollywool.engage.game.match3.checking",
    "hollywool.engage.game.match3.retry",
    "hollywool.engage.game.match3.pause",
    "hollywool.engage.game.match3.resume",
    "hollywool.engage.game.match3.goal",
    "hollywool.engage.game.match3.matched",
    "hollywool.engage.game.match3.intro",
    "hollywool.engage.game.match3.play",
    "hollywool.engage.game.match3.playAgain",
    "hollywool.engage.game.match3.hudTime",
    "hollywool.engage.game.match3.result",
    "hollywool.engage.game.match3.resultStars",
    "hollywool.engage.game.match3.resultPoints",
    "hollywool.engage.game.match3.resultZero",
    "hollywool.engage.game.match3.resultCoins",
    "hollywool.engage.game.match3.notConfigured",
    "hollywool.engage.game.match3.noEnergy",
    "hollywool.engage.game.match3.limit",
    "hollywool.engage.game.match3.tooFast",
    "hollywool.engage.game.match3.expired",
    "hollywool.engage.game.match3.unknownSession",
    "hollywool.engage.game.match3.alreadyAccepted",
    "hollywool.engage.game.match3.badJournal",
    "hollywool.engage.game.match3.badRequest",
    "hollywool.engage.game.match3.awardingOff",
    "hollywool.engage.game.match3.originDenied",
    "hollywool.engage.game.match3.error",
    "hollywool.engage.game.match3.boardLabel",
    "hollywool.engage.game.match3.cellStatus",
    "hollywool.engage.game.match3.cellSelected",
    "hollywool.engage.game.match3.capped",
    "hollywool.engage.game.match3.level",
    "hollywool.engage.game.match3.movesLeft",
    "hollywool.engage.game.match3.boosterHammer",
    "hollywool.engage.game.match3.boosterShuffle",
    "hollywool.engage.game.match3.boosterExtraMoves",
    "hollywool.engage.game.match3.soundMute",
    "hollywool.engage.game.match3.soundUnmute",
    "hollywool.engage.game.match3.tile1",
    "hollywool.engage.game.match3.tile2",
    "hollywool.engage.game.match3.tile3",
    "hollywool.engage.game.match3.tile4",
    "hollywool.engage.game.match3.tile5",
    "hollywool.engage.game.match3.tile6",
    "hollywool.engage.game.catch.loading",
    "hollywool.engage.game.catch.progress",
    "hollywool.engage.game.catch.score",
    "hollywool.engage.game.catch.title",
    "hollywool.engage.game.catch.won",
    "hollywool.engage.game.catch.lost",
    "hollywool.engage.game.catch.checking",
    "hollywool.engage.game.catch.retry",
    "hollywool.engage.game.catch.intro",
    "hollywool.engage.game.catch.play",
    "hollywool.engage.game.catch.playAgain",
    "hollywool.engage.game.catch.hudCombo",
    "hollywool.engage.game.catch.result",
    "hollywool.engage.game.catch.resultPoints",
    "hollywool.engage.game.catch.resultZero",
    "hollywool.engage.game.catch.resultCoins",
    "hollywool.engage.game.catch.capped",
    "hollywool.engage.game.catch.notConfigured",
    "hollywool.engage.game.catch.noEnergy",
    "hollywool.engage.game.catch.limit",
    "hollywool.engage.game.catch.tooFast",
    "hollywool.engage.game.catch.expired",
    "hollywool.engage.game.catch.unknownSession",
    "hollywool.engage.game.catch.alreadyAccepted",
    "hollywool.engage.game.catch.badJournal",
    "hollywool.engage.game.catch.badRequest",
    "hollywool.engage.game.catch.awardingOff",
    "hollywool.engage.game.catch.originDenied",
    "hollywool.engage.game.catch.error",
    "hollywool.engage.game.catch.boardLabel",
    "hollywool.engage.game.catch.hudWave",
    "hollywool.engage.game.catch.touchHint",
    "hollywool.engage.game.catch.pause",
    "hollywool.engage.game.catch.resume",
    "hollywool.engage.game.catch.mute",
    "hollywool.engage.game.catch.unmute",
    "hollywool.engage.game.quiz.title",
    "hollywool.engage.game.quiz.intro",
    "hollywool.engage.game.quiz.play",
    "hollywool.engage.game.quiz.playAgain",
    "hollywool.engage.game.quiz.questionOf",
    "hollywool.engage.game.quiz.secondsLeft",
    "hollywool.engage.game.quiz.result",
    "hollywool.engage.game.quiz.resultPoints",
    "hollywool.engage.game.quiz.resultZero",
    "hollywool.engage.game.quiz.capped",
    "hollywool.engage.game.quiz.resultTitle",
    "hollywool.engage.game.quiz.resultStreak",
    "hollywool.engage.game.quiz.resultCoins",
    "hollywool.engage.game.quiz.difficulty",
    "hollywool.engage.game.quiz.difficulty1",
    "hollywool.engage.game.quiz.difficulty2",
    "hollywool.engage.game.quiz.difficulty3",
    "hollywool.engage.game.quiz.fastAnswers",
    "hollywool.engage.game.quiz.questionsOnly",
    "hollywool.engage.game.quiz.levelTime",
    "hollywool.engage.game.quiz.levelPoints",
    "hollywool.engage.game.quiz.levelCoins",
    "hollywool.engage.game.quiz.levelNoReward",
    "hollywool.engage.game.quiz.streak",
    "hollywool.engage.game.quiz.hint",
    "hollywool.engage.game.quiz.revealCorrect",
    "hollywool.engage.game.quiz.revealTooFast",
    "hollywool.engage.game.quiz.revealLate",
    "hollywool.engage.game.quiz.timeUp",
    "hollywool.engage.game.quiz.answerUnsent",
    "hollywool.engage.game.quiz.openError",
    "hollywool.engage.game.quiz.retryQuestion",
    "hollywool.engage.game.quiz.minAnswerTime",
    "hollywool.engage.game.quiz.revealWrong",
    "hollywool.engage.game.quiz.optionCorrect",
    "hollywool.engage.game.quiz.optionWrong",
    "hollywool.engage.game.quiz.optionRemoved",
    "hollywool.engage.game.quiz.optionUnpicked",
    "hollywool.engage.game.quiz.notEnoughCoins",
    "hollywool.engage.game.quiz.topicFibers",
    "hollywool.engage.game.quiz.topicNeedles",
    "hollywool.engage.game.quiz.topicSocks",
    "hollywool.engage.game.quiz.topicCare",
    "hollywool.engage.game.quiz.topicBrands",
    "hollywool.engage.game.quiz.kbdHint",
    "hollywool.engage.game.quiz.productsTitle",
    "hollywool.engage.game.quiz.notConfigured",
    "hollywool.engage.game.quiz.noEnergy",
    "hollywool.engage.game.quiz.limit",
    "hollywool.engage.game.quiz.tooFast",
    "hollywool.engage.game.quiz.expired",
    "hollywool.engage.game.quiz.unknownSession",
    "hollywool.engage.game.quiz.alreadyAccepted",
    "hollywool.engage.game.quiz.badJournal",
    "hollywool.engage.game.quiz.badRequest",
    "hollywool.engage.game.quiz.awardingOff",
    "hollywool.engage.game.quiz.originDenied",
    "hollywool.engage.game.quiz.error",
    "hollywool.engage.rating.title",
    "hollywool.engage.rating.intro",
    "hollywool.engage.rating.week",
    "hollywool.engage.rating.points",
    "hollywool.engage.rating.me",
    "hollywool.engage.rating.noPoints",
    "hollywool.engage.rating.empty",
    "hollywool.engage.rating.you",
    "hollywool.engage.rating.pageTitle",
    "hollywool.engage.rating.back",
    "hollywool.engage.wallet.title",
    "hollywool.engage.wallet.coins",
    "hollywool.engage.wallet.energy",
    "hollywool.engage.wallet.minutesToNext",
    "hollywool.engage.wallet.full",
    "hollywool.engage.wallet.buy",
    "hollywool.engage.wallet.bought",
    "hollywool.engage.wallet.notConfigured",
    "hollywool.engage.wallet.notEnoughCoins",
    "hollywool.engage.wallet.energyFull",
    "hollywool.engage.wallet.originDenied",
    "hollywool.engage.wallet.unknownResult",
    "hollywool.engage.wallet.error",
}
ENGAGE_LOCALES = ("de-DE", "en-GB", "fr-FR", "ru-RU")


def flatten(value: object, prefix: str = "") -> dict[str, str]:
    if not isinstance(value, dict):
        return {prefix: str(value)}
    result: dict[str, str] = {}
    for key, nested in value.items():
        result.update(flatten(nested, f"{prefix}.{key}" if prefix else key))
    return result


def locale_values(locale: str) -> dict[str, str]:
    return flatten(json.loads((SNIPPETS / f"storefront.{locale}.json").read_text(encoding="utf-8")))


def test_engage_snippets_cover_all_live_locales() -> None:
    for locale in ENGAGE_LOCALES:
        assert (SNIPPETS / f"storefront.{locale}.json").is_file()


def test_pairs_atlas_covers_every_fallback_motif() -> None:
    from PIL import Image

    public = SRC / "Resources/public"
    motifs = (public / "hollywool-engage-pairs-art.js").read_text()
    expected = set(re.findall(r"key: '([a-z_]+)'", motifs))
    entries = json.loads((public / "pairs-skin.json").read_text())["assets"]
    atlas = public / "pairs-atlas.webp"
    assert len(expected) == 20
    assert len(entries) == 21
    assert {entry["key"] for entry in entries} == expected | {"card_back"}
    assert atlas.stat().st_size <= 350_000
    with Image.open(atlas) as image:
        seen = set()
        for entry in entries:
            assert entry["url"] == "/bundles/hollywoolengage/pairs-atlas.webp"
            x, y, width, height = entry["frame"]
            assert min(width, height) >= 128
            assert 0 <= x < x + width <= image.width
            assert 0 <= y < y + height <= image.height
            sprite = image.crop((x, y, x + width, y + height))
            assert sprite.getchannel("A").getbbox(), entry["key"]
            pixels = sprite.tobytes()
            assert pixels not in seen, entry["key"]
            seen.add(pixels)


def test_engage_snippet_keys_match_across_locales() -> None:
    key_sets = {locale: set(locale_values(locale)) for locale in ENGAGE_LOCALES}
    assert len({frozenset(keys) for keys in key_sets.values()}) == 1
    assert next(iter(key_sets.values())) == ENGAGE_KEYS


def test_engage_snippets_have_no_empty_values() -> None:
    for locale in ENGAGE_LOCALES:
        for key, value in locale_values(locale).items():
            assert value.strip(), f"empty value in {locale}: {key}"


def test_engage_translations_differ_from_english_master() -> None:
    # The snippet gate flags values equal to en-GB once a locale is past render_ok;
    # all four live locales are index_ok, so de/fr/ru must carry real translations.
    english = locale_values("en-GB")
    for locale in ("de-DE", "fr-FR", "ru-RU"):
        values = locale_values(locale)
        equal = [key for key, value in values.items() if value == english[key]]
        assert not equal, f"{locale} reuses the English text: {equal}"


@pytest.mark.parametrize("locale", ("de-DE", "fr-FR", "en-GB"))
def test_engage_snippets_have_no_language_leakage(locale: str) -> None:
    # Cyrillic range written as escapes: the literals themselves would trip RUF001.
    cyrillic = re.compile(r"[\u0410-\u042f\u0430-\u044f\u0401\u0451]")
    values = locale_values(locale).values()
    assert not any(cyrillic.search(value) for value in values)


def test_config_bool_flags_default_off() -> None:
    config = (SRC / "Resources/config/config.xml").read_text(encoding="utf-8")
    for flag in (
        "club",
        "tasks",
        "awarding",
        "calendar",
        "streak",
        "challenges",
        "wheel",
        "games",
        "calendarPrizes",
        "calendarPromotionPrizes",
        "rating",
        "wheelPrizes",
        "energy",
    ):
        block = re.search(
            rf'<input-field type="bool">\s*<name>{flag}</name>.*?</input-field>',
            config,
            re.DOTALL,
        )
        assert block, f"flag {flag} missing from config.xml"
        assert "<defaultValue>false</defaultValue>" in block.group(0)
        assert '<label lang="de-DE">' in block.group(0)

    rating_top = re.search(
        r'<input-field type="int">\s*<name>ratingTop</name>.*?</input-field>',
        config,
        re.DOTALL,
    )
    assert rating_top, "field ratingTop missing from config.xml"
    assert "<defaultValue>10</defaultValue>" in rating_top.group(0)
    assert '<label lang="de-DE">' in rating_top.group(0)


def test_composer_declares_plugin_identity() -> None:
    composer = json.loads((PLUGIN / "composer.json").read_text(encoding="utf-8"))
    assert composer["name"] == "hollywool/engage"
    assert composer["type"] == "shopware-platform-plugin"
    assert composer["autoload"]["psr-4"] == {"Hollywool\\Engage\\": "src/"}
    assert composer["extra"]["shopware-plugin-class"] == "Hollywool\\Engage\\HollywoolEngage"


def test_club_controller_route_is_account_club_get() -> None:
    controller = (SRC / "Storefront/Controller/ClubController.php").read_text(encoding="utf-8")
    assert "path: '/account/club'" in controller
    assert "name: 'frontend.hollywool.engage.club'" in controller
    assert "methods: ['GET']" in controller
    assert "_loginRequired" in controller
    assert "NotFoundHttpException" in controller
    assert "'noindex,nofollow'" in controller


def test_sidebar_override_keeps_parent_and_script_only_in_club_template() -> None:
    sidebar = (VIEWS / "storefront/page/account/sidebar.html.twig").read_text(encoding="utf-8")
    assert "{{ parent() }}" in sidebar
    script = "bundles/hollywoolengage/hollywool-engage.js"
    templates_with_script = [
        path.relative_to(VIEWS).as_posix()
        for path in sorted(VIEWS.rglob("*.twig"))
        if script in path.read_text(encoding="utf-8")
    ]
    assert templates_with_script == ["storefront/page/account/club/index.html.twig"]


def test_twig_extension_exposes_the_club_function() -> None:
    extension = (SRC / "Storefront/Twig/EngageTwigExtension.php").read_text(encoding="utf-8")
    assert "'hw_engage_club'" in extension
    assert "extends AbstractExtension implements \\Twig\\Extension\\ExtensionInterface" in extension
    services = (SRC / "Resources/config/services.xml").read_text(encoding="utf-8")
    assert services.count('<tag name="twig.extension"/>') == 2
    assert 'Hollywool\\Engage\\Storefront\\Twig\\ClubCardExtension' in services


def test_public_js_is_small_and_safe() -> None:
    stub = (SRC / "Resources/public/hollywool-engage.js").read_text(encoding="utf-8")
    # Measured 21612 chars (calendar, wheel and tasks combined); 15000 limit raised to nearest 22000.
    assert len(stub) < 22000
    # Cyrillic range written as escapes: the literals themselves would trip RUF001.
    cyrillic = re.compile(r"[\u0410-\u042f\u0430-\u044f\u0401\u0451]")
    assert not cyrillic.search(stub), "the public bundle script must not carry Cyrillic"
    assert "innerHTML" not in stub, "the public bundle script must build text via textContent"


def test_shared_game_api_js_is_small_and_safe() -> None:
    # The shared request helper of order S6-C: same safety rules as the stub bundle,
    # and no foreign hosts because every request goes through a page route URL.
    helper = (SRC / "Resources/public/hollywool-engage-api.js").read_text(encoding="utf-8")
    assert len(helper) < 15000
    cyrillic = re.compile(r"[\u0410-\u042f\u0430-\u044f\u0401\u0451]")
    assert not cyrillic.search(helper), "the shared game api script must not carry Cyrillic"
    assert "innerHTML" not in helper, "the shared game api script must build text only"
    assert "http://" not in helper and "https://" not in helper, "the shared game api script requests no foreign hosts"
    assert "window.HwEngageApi" in helper, "the shared game api script exposes window.HwEngageApi"


def test_jumps_assets_and_template_exist_and_are_safe() -> None:
    jumps_js = (SRC / "Resources/public/hollywool-engage-jumps.js").read_text(encoding="utf-8")
    jumps_css = (SRC / "Resources/public/hollywool-engage-jumps.css").read_text(encoding="utf-8")
    jumps_twig = (VIEWS / "storefront/page/account/club/games/jumps.html.twig").read_text(encoding="utf-8")
    assert len(jumps_js) < 30000
    assert jumps_css.strip()
    cyrillic = re.compile(r"[\u0410-\u042f\u0430-\u044f\u0401\u0451]")
    assert not cyrillic.search(jumps_js), "the jumps script must not carry Cyrillic"
    assert "innerHTML" not in jumps_js, "the jumps script must build text only through textContent"
    assert "localStorage" not in jumps_js, "the jumps script must not touch localStorage"
    assert "http://" not in jumps_js and "https://" not in jumps_js, "the jumps script requests no foreign hosts"
    assert "window.HwEngageApi" in jumps_js, "the jumps script uses the shared game api"
    assert 'data-hw-engage-game="jumps"' in jumps_twig
    assert "hollywool-engage-jumps.css" in jumps_twig
    assert "hollywool-engage-api.js" in jumps_twig
    assert "hollywool-engage-jumps.js" in jumps_twig


def test_match3_engine_js_is_small_and_safe() -> None:
    engine_path = SRC / "Resources/public/hollywool-engage-match3-engine.js"
    engine = engine_path.read_text(encoding="utf-8")
    # Measured 31431 chars (v1 engine plus the v2 level table, generateV2,
    # playV2, boosters and specials); raised to nearest 36000.
    assert len(engine) < 36000
    cyrillic = re.compile(r"[\u0410-\u042f\u0430-\u044f\u0401\u0451]")
    assert not cyrillic.search(engine), "the match3 engine script must not carry Cyrillic"
    assert "innerHTML" not in engine, "the match3 engine script must never touch innerHTML"
    assert "http://" not in engine and "https://" not in engine, (
        "the match3 engine script requests no foreign hosts"
    )
    assert "localStorage" not in engine, "the match3 engine script must not touch localStorage"
    assert "window.HwMatch3" in engine, "the match3 engine script exposes window.HwMatch3"


def test_shell_platform_assets_are_safe_and_pinned() -> None:
    js_path = SRC / "Resources/public/hollywool-engage-shell.js"
    css_path = SRC / "Resources/public/hollywool-engage-shell.css"
    assert js_path.is_file()
    assert css_path.is_file()

    js = js_path.read_text(encoding="utf-8")
    # 38000 approved: review fixes added about 1 KB to the shell.
    assert len(js) < 38000
    cyrillic = re.compile(r"[\u0410-\u042f\u0430-\u044f\u0401\u0451]")
    assert not cyrillic.search(js), "the shell script must not carry Cyrillic"
    assert "innerHTML" not in js, "the shell script must build text only through textContent"
    assert "localStorage" not in js, "the shell script must not touch localStorage"
    assert "http://" not in js and "https://" not in js, "the shell script requests no foreign hosts"
    assert "window.HwGameShell" in js, "the shell script exposes window.HwGameShell"
    assert "module.exports" in js, "the shell script is requireable in node"
    for factory in (
        "createInputManager",
        "createAssetSkinLoader",
        "createAudioManager",
        "createJuiceFX",
        "createSessionBridge",
        "createStageHost",
    ):
        assert factory in js, f"the shell script exposes {factory}"

    css = css_path.read_text(encoding="utf-8")
    assert len(css) < 12000
    assert "touch-action: none" in css, "the game surface must block browser gestures"
    assert "prefers-reduced-motion" in css, "the shell stylesheet honours reduced motion"
    assert "!important" not in css
    assert "http://" not in css and "https://" not in css, "the shell stylesheet carries no external urls"
    for token in (
        "--hw-linen: #F8F8F6",
        "--hw-sand: #E5E4D9",
        "--hw-olive: #4E5340",
        "--hw-terracotta: #904125",
        "--hw-espresso: #4A322B",
    ):
        assert token in css, f"the shell stylesheet carries the design token {token}"

    # The three platform libraries and their licences keep their exact bytes:
    # the sums pin them the same way the Phaser pair is pinned in H7.
    vendor = SRC / "Resources/public/vendor"
    pinned_sums = {
        "pixi.min.js": "f049bd1ae2a586a7eb5c66ade02636149e02215f8c524d7863cdbbc5a17efbe1",
        "pixi-LICENSE.md": "5ce7447bc57f7349ffc48338782fbcabe613696e00712b20d66bc58e780f9473",
        "gsap.min.js": "3d1bea374ab1b703cc5c4105358eec63c4465efdc573931dc116e34a0a190c1b",
        "gsap-LICENSE.md": "932911f6655bc8dfb980f161a4053bba32bdee308747f12409c11d9066a650f6",
        "howler.core.min.js": "e7b836445d8c44bddc99b7678fa336a9d5c5ede27cc709c5fae8b1748ba7431b",
        "howler-LICENSE.md": "0ad5aef7beeb552832fe01db1c46933f948dfe5da35017bd0efa0006ffd2ced9",
    }
    for name, expected in pinned_sums.items():
        path = vendor / name
        assert path.is_file(), f"missing vendored file {path}"
        digest = hashlib.sha256(path.read_bytes()).hexdigest()
        assert digest == expected, f"{name} carries {digest}, expected the pinned {expected}"


def test_match3_page_assets_are_safe_and_complete() -> None:
    twig_path = VIEWS / "storefront/page/account/club/games/match3.html.twig"
    js_path = SRC / "Resources/public/hollywool-engage-match3.js"
    css_path = SRC / "Resources/public/hollywool-engage-match3.css"
    assert twig_path.is_file()
    assert js_path.is_file()
    assert css_path.is_file()

    twig = twig_path.read_text(encoding="utf-8")
    assert 'data-hw-engage-game="match3"' in twig
    assert "data-duration=" in twig
    scripts = [
        "vendor/pixi.min.js",
        "vendor/gsap.min.js",
        "vendor/howler.core.min.js",
        "hollywool-engage-shell.js",
        "hollywool-engage-match3-engine.js",
        "hollywool-engage-api.js",
        "hollywool-engage-match3.js",
    ]
    positions = [twig.index(name) for name in scripts]
    assert positions == sorted(positions)
    for line in twig.splitlines():
        if any(name in line for name in scripts):
            assert "defer" in line
    assert "phaser.min.js" not in twig, "the match3 page left Phaser behind"
    assert "hollywool-engage-shell.css" in twig
    assert "hollywool-engage-match3.css" in twig

    js = js_path.read_text(encoding="utf-8")
    # Includes the workshop screens and board animation.
    assert len(js) < 42000
    cyrillic = re.compile(r"[\u0410-\u042f\u0430-\u044f\u0401\u0451]")
    assert not cyrillic.search(js)
    assert "innerHTML" not in js
    assert "http://" not in js and "https://" not in js
    assert "localStorage" not in js
    assert not re.search(r"\b(?:fill|fillStyle|lineStyle)\s*\(\s*['\"]", js)
    assert "getBoundingClientRect" in js


def test_quiz_assets_and_wiring_are_present_and_safe() -> None:
    assert (SRC / "Service/Game/DealFilter.php").is_file()
    assert (SRC / "Service/Game/DealHints.php").is_file()
    assert (SRC / "Service/Game/DealReveal.php").is_file()
    assert (SRC / "Service/Game/QuizRules.php").is_file()
    assert (SRC / "Service/QuizProductSuggester.php").is_file()
    assert (SRC / "Storefront/Controller/QuizController.php").is_file()
    assert (SRC / "Resources/public/hollywool-engage-quiz.css").is_file()

    quiz_twig_path = VIEWS / "storefront/page/account/club/games/quiz.html.twig"
    assert quiz_twig_path.is_file()
    quiz_twig = quiz_twig_path.read_text(encoding="utf-8")
    assert "hollywool-engage-api.js" in quiz_twig
    assert "hollywool-engage-quiz.js" in quiz_twig
    assert "phaser" not in quiz_twig.lower()

    quiz_js = (SRC / "Resources/public/hollywool-engage-quiz.js").read_text(encoding="utf-8")
    assert len(quiz_js) < 26000
    cyrillic = re.compile(r"[\u0410-\u042f\u0430-\u044f\u0401\u0451]")
    assert not cyrillic.search(quiz_js), "the quiz script must not carry Cyrillic"
    assert "innerHTML" not in quiz_js, "the quiz script must build text only via textContent"
    assert "http://" not in quiz_js and "https://" not in quiz_js, (
        "the quiz script requests no foreign hosts"
    )
    assert "HwEngageApi" in quiz_js

    config = (SRC / "Resources/config/config.xml").read_text(encoding="utf-8")
    quiz_defaults = {
        "gamesQuizQuestionCount": "8",
        "gamesQuizQuestionMs": "15000",
        "gamesQuizMinAnswerMs": "2000",
        "gamesQuizFastMs": "5000",
        "gamesQuizTargetUnits": "16",
        "gamesQuizMinUnits": "4",
        "gamesQuizPointsBest": "0",
        "gamesQuizHintCoins": "5",
    }
    for field, default in quiz_defaults.items():
        block = re.search(
            rf'<input-field type="int">\s*<name>{field}</name>.*?</input-field>',
            config,
            re.DOTALL,
        )
        assert block, f"field {field} missing from config.xml"
        assert f"<defaultValue>{default}</defaultValue>" in block.group(0)
        assert '<label lang="de-DE">' in block.group(0)

    services = (SRC / "Resources/config/services.xml").read_text(encoding="utf-8")
    assert 'id="Hollywool\\Engage\\Service\\Game\\QuizRules"' in services
    assert 'id="Hollywool\\Engage\\Service\\QuizProductSuggester"' in services
    assert 'id="Hollywool\\Engage\\Storefront\\Controller\\QuizController"' in services

    # v2 wiring: difficulty choice, hint, reveal and products flow over their
    # own routes; option cards keep 48px.
    assert "data-hint=" in quiz_twig
    assert "data-reveal=" in quiz_twig
    assert "data-products=" in quiz_twig
    assert "data-hw-engage-quiz-level" in quiz_twig
    assert "data-hw-engage-quiz-hint" in quiz_twig
    assert "data-hw-engage-quiz-feedback" in quiz_twig
    assert "data-hw-engage-quiz-products" in quiz_twig
    rendered = subprocess.check_output(
        ["php", str(PLUGIN / "tests/Unit/RenderEngageQuiz.php"), "en-GB"], text=True
    )
    assert re.findall(r'<input[^>]*value="([123])"[^>]*data-hw-engage-quiz-level', rendered) == [
        "1", "2", "3"
    ]
    quiz_css = (SRC / "Resources/public/hollywool-engage-quiz.css").read_text(encoding="utf-8")
    assert "min-height: 48px" in quiz_css
    assert "hw-quiz__option--correct" in quiz_css
    assert "hw-quiz__option--wrong" in quiz_css
    assert "hw-quiz__option--removed" in quiz_css


@pytest.mark.parametrize(("locale", "message"), [
    ("ru-RU", "Ответы быстрее {seconds} с"),
    ("de-DE", "Antworten in weniger als {seconds} Sek."),
    ("en-GB", "Answers in less than {seconds} s"),
    ("fr-FR", "Une réponse donnée en moins de {seconds} s"),
])
@pytest.mark.parametrize("min_ms", [2500, 2000])
def test_quiz_minimum_answer_time_uses_locale(locale: str, message: str, min_ms: int) -> None:
    html = subprocess.check_output(
        ["php", str(PLUGIN / "tests/Unit/RenderEngageQuiz.php"), locale, str(min_ms)], text=True,
    )
    seconds = "2" if min_ms == 2000 else "2.5" if locale == "en-GB" else "2,5"
    assert message.format(seconds=seconds) in html


def test_club_styles_live_in_their_own_file() -> None:
    # Order S6-B2: the games list of the club page is styled by the club stylesheet,
    # which the club template links exactly once. The calendar stylesheet stays linked
    # exactly once too. The pairs stylesheet keeps the game board only.
    club_css = (SRC / "Resources/public/hollywool-engage-club.css").read_text(encoding="utf-8")
    assert ".hw-club__games-list" in club_css
    assert ".hw-club__games-card" in club_css
    pairs_css = (SRC / "Resources/public/hollywool-engage-pairs.css").read_text(encoding="utf-8")
    assert ".hw-club__games-card" not in pairs_css
    assert "color: var(--hw-scene-ink);" in pairs_css
    for selector, css in (
        (".hw-pairs__tiles span", pairs_css),
        (".hw-pairs__stage .hw-game-scene__action", pairs_css),
        (".hw-game-scene__icon", (SRC / "Resources/public/hollywool-engage-shell.css").read_text()),
    ):
        rule = css.split(f"{selector} {{", 1)[1].split("}", 1)[0]
        assert int(re.search(r"min-height: (\d+)px;", rule)[1]) >= 44
    assert "overflow: hidden;" in pairs_css
    template = (VIEWS / "storefront/page/account/club/index.html.twig").read_text(encoding="utf-8")
    assert template.count("hollywool-engage-club.css") == 1
    assert template.count("hollywool-engage-calendar.css") == 1
    assert '<ul class="hw-club__games-list">' in template
    pairs_page = (VIEWS / "storefront/page/account/club/games/"
                  "pairs.html.twig").read_text(encoding="utf-8")
    assert "hollywool-engage-club.css" not in pairs_page


def test_match3_and_catch_skin_budgets_and_urls() -> None:
    base = SRC / "Resources/public"
    for game in ("match3", "catch"):
        folder = base / "skins" / game
        files = {path.name: path for path in folder.glob("*.webp")}
        shared = {path.name: path for path in (folder.parent / "shared").glob("sheep_*.webp")}
        assert files.keys().isdisjoint(shared)
        files.update(shared)
        manifest = json.loads((folder / "manifest.json").read_text(encoding="utf-8"))
        entries = manifest["assets"]
        assert sum(path.stat().st_size for path in files.values()) <= 350 * 1024
        assert {entry["key"] + ".webp" for entry in entries} == files.keys()
        assert len(entries) == len(files)
        assert all(re.fullmatch(r"[a-z]+(?:_[a-z]+)*", entry["key"]) for entry in entries)
        assert all(
            entry["url"] == f"/bundles/hollywoolengage/{files[entry['key'] + '.webp'].relative_to(base)}"
            for entry in entries
        )


def test_catch_page_assets_and_translated_texts() -> None:
    # Catch v2 runs on the shared HwGameShell platform: PixiJS v8 draws the
    # field, GSAP carries the juice, Howler the cues, and the shell plus the
    # shared api helper own input and requests. Six deferred scripts in a fixed
    # order, no phaser on the catch page.
    page_rel = "storefront/page/account/club/games/catch.html.twig"
    page = (VIEWS / page_rel).read_text(encoding="utf-8")
    scripts = re.findall(r"<script\b[^>]*>", page)
    assert len(scripts) == 6
    names = (
        "vendor/pixi.min.js",
        "vendor/gsap.min.js",
        "vendor/howler.core.min.js",
        "hollywool-engage-shell.js",
        "hollywool-engage-api.js",
        "hollywool-engage-catch.js",
    )
    for tag, name in zip(scripts, names, strict=True):
        assert name in tag and "defer" in tag
    assert "phaser.min.js" not in page
    # The shell is shared by all five games; catch assets stay local.
    match3_page_rel = "storefront/page/account/club/games/match3.html.twig"
    jumps_page_rel = "storefront/page/account/club/games/jumps.html.twig"
    pairs_page_rel = "storefront/page/account/club/games/pairs.html.twig"
    quiz_page_rel = "storefront/page/account/club/games/quiz.html.twig"
    for asset, expected in (
        ("hollywool-engage-shell.js", sorted([page_rel, match3_page_rel, jumps_page_rel, pairs_page_rel, quiz_page_rel])),
        ("hollywool-engage-catch.js", [page_rel]),
        ("hollywool-engage-catch.css", [page_rel]),
    ):
        assert (SRC / "Resources/public" / asset).is_file()
        holders = sorted(
            p.relative_to(VIEWS).as_posix()
            for p in VIEWS.rglob("*.twig") if asset in p.read_text(encoding="utf-8")
        )
        assert holders == expected
    assert 'data-hw-engage-game="catch"' in page
    assert 'data-catch-wave' in page and 'data-catch-touchbar' in page
    assert 'aria-live="polite"' in page and 'tabindex="0"' in page
    for key in ENGAGE_KEYS:
        if key.startswith("hollywool.engage.game.catch."):
            name = key.rsplit(".", 1)[1]
            if name in {"title", "intro", "play", "playAgain", "boardLabel"}:
                assert f"'{key}'|trans" in page
            else:
                kebab = re.sub(r"[A-Z]", lambda match: "-" + match[0].lower(), name)
                assert f'data-text-{kebab}="{{{{ \'{key}\'|trans }}}}"' in page
    for locale in ENGAGE_LOCALES:
        values = locale_values(locale)
        assert values["hollywool.engage.game.catch.result"].count("%d") == 3
        assert values["hollywool.engage.game.catch.resultPoints"].count("%d") == 1


def test_catch_client_uses_only_the_shared_game_api() -> None:
    script = (SRC / "Resources/public/hollywool-engage-catch.js").read_text(encoding="utf-8")
    assert "window.HwEngageApi" in script
    assert "window.HwGameShell" in script, "the catch client runs on the shared shell"
    assert "api.start(root)" in script and "api.finish(root, token, journal)" in script
    for name in ("fetch(", "XMLHttpRequest", "innerHTML", "localStorage", "http://", "https://"):
        assert name not in script
    assert "textContent" in script


def test_award_port_wiring_and_closed_boundary() -> None:
    award_dir = SRC / "Award"
    assert (award_dir / "AwardPort.php").is_file()
    assert (award_dir / "TimedAwardPort.php").is_file()
    assert (award_dir / "RefusingAwardPort.php").is_file()
    assert (award_dir / "PointsLedger.php").is_file()
    assert (award_dir / "BudgetCapAwardPort.php").is_file()
    services = (SRC / "Resources/config/services.xml").read_text(encoding="utf-8")
    assert '<service id="Hollywool\\Engage\\Award\\RefusingAwardPort" />' in services
    assert (
        '<service id="Hollywool\\Engage\\Award\\PointsLedger">\n'
        '            <argument key="$inner" type="service" '
        'id="Hollywool\\Engage\\Award\\RefusingAwardPort" />\n'
        '        </service>'
    ) in services
    assert (
        '<service id="Hollywool\\Engage\\Award\\BudgetCapAwardPort">\n'
        '            <argument key="$inner" type="service" '
        'id="Hollywool\\Engage\\Award\\PointsLedger" />\n'
        '        </service>'
    ) in services
    assert (
        '<service id="Hollywool\\Engage\\Award\\DayStreakLedger">\n'
        '            <argument key="$inner" type="service" '
        'id="Hollywool\\Engage\\Award\\BudgetCapAwardPort" />\n'
        '        </service>'
    ) in services
    assert (
        '<service id="Hollywool\\Engage\\Award\\AwardPort"\n'
        '                 alias="Hollywool\\Engage\\Award\\DayStreakLedger"/>'
    ) in services
    closed_path = SRC / "Resources/config/services_award.xml"
    if closed_path.is_file():
        closed = closed_path.read_text(encoding="utf-8")
        assert 'alias="Hollywool\\Engage\\Award\\AwardPort"' not in closed
        assert 'Hollywool\\Engage\\Award\\DayStreakLedger' not in closed
        assert '<service id="Hollywool\\Engage\\Award\\PointsLedger">' in closed
        assert (
            'key="$inner" type="service" id="Hollywool\\Engage\\Award\\LoyaltyAwardAdapter"'
            in closed
        )
    port = (award_dir / "AwardPort.php").read_text(encoding="utf-8")
    assert "public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool" in port
    refusing = (award_dir / "RefusingAwardPort.php").read_text(encoding="utf-8")
    assert "final class RefusingAwardPort implements AwardPort" in refusing
    # Closed/open boundary: the skeleton must not know the loyalty plugin by name.
    closed_name = "Hollywool" + "Loyalty"
    for path in PLUGIN.rglob("*"):
        if path.is_file() and path.suffix in {".php", ".xml", ".json", ".twig", ".js"}:
            assert closed_name not in path.read_text(encoding="utf-8"), path


def test_rating_assets_and_wiring_are_present_and_safe() -> None:
    assert (SRC / "Migration/Migration1793006000EngageRating.php").is_file()
    assert (SRC / "Service/RatingService.php").is_file()
    assert (SRC / "Storefront/Controller/RatingController.php").is_file()
    assert (SRC / "Resources/public/hollywool-engage-rating.css").is_file()

    rating_twig_path = VIEWS / "storefront/page/account/club/rating.html.twig"
    assert rating_twig_path.is_file()
    rating_twig = rating_twig_path.read_text(encoding="utf-8")
    assert "hollywool-engage-rating.css" in rating_twig
    assert "<table" in rating_twig
    assert "hollywool-engage.js" not in rating_twig

    club_twig = (VIEWS / "storefront/page/account/club/index.html.twig").read_text(encoding="utf-8")
    assert "{% block engage_club_rating %}" in club_twig
    assert club_twig.count("hollywool-engage-rating.css") == 1
    assert "frontend.hollywool.engage.rating" in club_twig

    controller = (SRC / "Storefront/Controller/RatingController.php").read_text(encoding="utf-8")
    assert "path: '/account/club/rating'" in controller
    assert "name: 'frontend.hollywool.engage.rating'" in controller
    assert "methods: ['GET']" in controller
    assert "_loginRequired" in controller
    assert "NotFoundHttpException" in controller
    assert "'noindex,nofollow'" in controller

    extension = (SRC / "Storefront/Twig/EngageTwigExtension.php").read_text(encoding="utf-8")
    assert "'hw_engage_rating'" in extension

    services = (SRC / "Resources/config/services.xml").read_text(encoding="utf-8")
    assert 'id="Hollywool\\Engage\\Service\\RatingService"' in services
    assert 'id="customer.repository"' in services
    assert 'id="Hollywool\\Engage\\Storefront\\Controller\\RatingController"' in services


def test_migrations_rise_inside_the_plugin_and_cascade() -> None:
    # Order matters inside the plugin only: Shopware runs a plugin's migrations by
    # their numbers, so a new migration in another plugin must not turn this red.
    own = sorted((SRC / "Migration").glob("*.php"))
    assert own, "the plugin carries at least one migration"
    profile = [p for p in own if p.name == "Migration1793000000EngageProfile.php"]
    assert len(profile) == 1
    sql = profile[0].read_text(encoding="utf-8")
    assert "CREATE TABLE IF NOT EXISTS `engage_profile`" in sql
    assert "REFERENCES `customer` (`id`) ON DELETE CASCADE" in sql

    numbers = [int(re.search(r"Migration(\d+)", p.name).group(1)) for p in own]
    assert numbers == sorted(set(numbers)), "engage migrations must have unique, rising numbers"
    for path, number in zip(own, numbers):
        found = re.search(r"return (\d+);", path.read_text(encoding="utf-8"))
        assert found and int(found.group(1)) == number, path


def test_plugin_tree_carries_no_competitor_or_internal_names() -> None:
    # Needles are joined at run time so this file stays clean for the public export.
    # The plugin directory is published as it is, self-tests included.
    needles = [
        "gold" + "apple",
        "gold" + " apple",
        "/s" + "rv/",
        "/var" + "/lib/",
        "pass" + "word",
        "se" + "cret",
        "api" + "_key",
    ]
    ipv4 = re.compile(r"\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b")
    # These third-party files are pinned by the game-session self-test.
    pinned = {
        "pixi.min.js",
        "pixi-LICENSE.md",
        "gsap.min.js",
        "gsap-LICENSE.md",
        "howler.core.min.js",
        "howler-LICENSE.md",
    }
    vendor_dir = SRC / "Resources/public/vendor"
    for path in sorted(PLUGIN.rglob("*")):
        if not path.is_file():
            continue
        text = path.read_text(encoding="utf-8", errors="replace").lower()
        assert not ipv4.search(text), f"{path.relative_to(PLUGIN)} carries an IPv4 address"
        if vendor_dir in path.parents and path.name in pinned:
            continue
        for needle in needles:
            assert needle not in text, f"{path.relative_to(PLUGIN)} carries a forbidden name"


_PHP_MASK_RE = re.compile(
    r"//[^\n]*|#[^\n]*|/\*.*?\*/|'([^'\\]|\\.)*'|\"([^\"\\]|\\.)*\"",
    re.DOTALL,
)
_WRITE_CALL_RE = re.compile(
    r"(?<![A-Za-z0-9_>])\\?(file_put_contents|fopen|mkdir|touch|unlink|rename|rmdir|copy)\s*\("
)
_VAR_RE = re.compile(r"\$([A-Za-z_][A-Za-z0-9_]*)")
_ASSIGN_RE = re.compile(r"\$([A-Za-z_][A-Za-z0-9_]*)\s*=\s*([^;{]+);")
_FOREACH_RE = re.compile(
    r"\bforeach\s*\((.+?)\s+as\s+(?:\$[A-Za-z_][A-Za-z0-9_]*\s*=>\s*)?\$([A-Za-z_][A-Za-z0-9_]*)\s*\)",
    re.DOTALL,
)
_READ_ONLY_MODE_RE = re.compile(r"""^['"]r[bt]?['"]$""")


def _mask_php_comments_and_strings(source: str) -> str:
    """Replace PHP comments and string bodies with spaces, preserving length and newlines."""
    def _blank(match: re.Match[str]) -> str:
        token = match.group(0)
        if token[0] in ("'", '"'):
            return token[0] + re.sub(r"[^\n]", " ", token[1:-1]) + token[-1]
        return re.sub(r"[^\n]", " ", token)

    return _PHP_MASK_RE.sub(_blank, source)


def _split_call_args(masked: str, raw: str, open_paren: int) -> list[tuple[str, str]]:
    """Split a balanced parenthesised call at top-level commas."""
    depth = 1
    i = open_paren + 1
    n = len(masked)
    start = i
    args: list[tuple[str, str]] = []
    while i < n and depth > 0:
        ch = masked[i]
        if ch in "([":
            depth += 1
        elif ch in ")]":
            depth -= 1
            if depth == 0:
                args.append((masked[start:i], raw[start:i]))
                break
        elif ch == "," and depth == 1:
            args.append((masked[start:i], raw[start:i]))
            start = i + 1
        i += 1
    return args


def _classify_path_vars(masked: str) -> tuple[set[str], set[str]]:
    """Classify PHP variables into plugin-tree-derived and temp-dir-derived sets."""
    assignments: dict[str, list[str]] = {}
    for match in _ASSIGN_RE.finditer(masked):
        assignments.setdefault(match.group(1), []).append(match.group(2))
    for match in _FOREACH_RE.finditer(masked):
        assignments.setdefault(match.group(2), []).append(match.group(1))

    plugin_vars: set[str] = set()
    changed = True
    while changed:
        changed = False
        for var, rhss in assignments.items():
            if var in plugin_vars:
                continue
            if any(
                "__DIR__" in rhs
                or "__FILE__" in rhs
                or bool(set(_VAR_RE.findall(rhs)) & plugin_vars)
                for rhs in rhss
            ):
                plugin_vars.add(var)
                changed = True

    temp_vars: set[str] = set()
    changed = True
    while changed:
        changed = False
        for var, rhss in assignments.items():
            if var in plugin_vars or var in temp_vars:
                continue
            if all(
                "sys_get_temp_dir" in rhs or bool(set(_VAR_RE.findall(rhs)) & temp_vars)
                for rhs in rhss
            ):
                temp_vars.add(var)
                changed = True

    return plugin_vars, temp_vars


def _target_arg_indices(fn: str, args: list[tuple[str, str]]) -> list[int]:
    if fn == "fopen":
        if len(args) >= 2 and _READ_ONLY_MODE_RE.match(args[1][1].strip()):
            return []
        return [0]
    if fn == "rename":
        return [0, 1]
    if fn == "copy":
        return [1]
    return [0]


def _find_file_plugin_writes(path: Path) -> list[str]:
    raw = path.read_text(encoding="utf-8")
    masked = _mask_php_comments_and_strings(raw)
    plugin_vars, temp_vars = _classify_path_vars(masked)
    violations: list[str] = []
    for call in _WRITE_CALL_RE.finditer(masked):
        fn = call.group(1)
        args = _split_call_args(masked, raw, call.end() - 1)
        if not args:
            continue
        line_no = raw.count("\n", 0, call.start()) + 1
        for idx in _target_arg_indices(fn, args):
            if idx >= len(args):
                continue
            arg_masked, arg_raw = args[idx]
            arg_vars = set(_VAR_RE.findall(arg_masked))
            allowed = (
                "__DIR__" not in arg_masked
                and "__FILE__" not in arg_masked
                and not (arg_vars & plugin_vars)
                and ("sys_get_temp_dir" in arg_masked or bool(arg_vars & temp_vars))
            )
            if not allowed:
                violations.append(f"{path.name}:{line_no}: {fn}({arg_raw.strip()})")
    return violations


def find_selftest_plugin_writes(unit_dir: Path) -> list[str]:
    """Return violations for any filesystem write in *SelfTest.php outside sys_get_temp_dir()."""
    selftests = sorted(unit_dir.glob("*SelfTest.php"))
    assert selftests, f"no *SelfTest.php files in {unit_dir}"
    violations: list[str] = []
    for path in selftests:
        violations.extend(_find_file_plugin_writes(path))
    return violations


def test_selftests_do_not_write_into_plugin_tree() -> None:
    violations = find_selftest_plugin_writes(PLUGIN / "tests/Unit")
    assert violations == [], f"self-tests must write only under sys_get_temp_dir(): {violations}"


def test_match3_page_selftest_comment_avoids_generic_api_key_pattern() -> None:
    text = (PLUGIN / "tests/Unit/EngageMatch3PageSelfTest.php").read_text(encoding="utf-8")
    header_match = re.match(r"<\?php.*?\*/", text, re.S)
    assert header_match is not None
    header = header_match.group(0)
    assert "-api" not in header.lower()
    assert not re.search(
        r"(?i)(?:api|key|token|secret)[\w-]*[\s,:=]+['\"]?[A-Za-z0-9_.-]{16,}",
        header,
    ), f"comment triggers generic-api-key rule:\n{header}"
