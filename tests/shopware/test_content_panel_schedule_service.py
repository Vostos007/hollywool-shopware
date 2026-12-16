# ruff: noqa: E501
import json
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
CONTRACT = Path(__file__).with_name("content_panel_schedule_service_contract.php")


@pytest.mark.parametrize(
    ("scenario", "visible", "fallback", "june_season"),
    [
        ("primary", True, False, "summer"),
        ("before", False, False, "summer"),
        ("after", False, False, "summer"),
        ("wrong-season", False, False, "summer"),
        ("wrong-channel", False, False, "summer"),
        ("fallback", True, True, "summer"),
        ("hidden", False, False, "summer"),
        ("invalid-date", False, False, "summer"),
        ("editor-hidden", False, False, "summer"),
        ("fallback-stream-only", True, True, "summer"),
        ("paris-before-valid-from", False, False, "summer"),
        ("paris-after-valid-from", True, False, "summer"),
    ],
)
def test_content_panel_schedule_behavior(scenario, visible, fallback, june_season):
    result = subprocess.run(
        ["php", str(CONTRACT), scenario],
        capture_output=True,
        text=True,
        check=True,
        timeout=30,
    )
    payload = json.loads(result.stdout)
    assert payload["visible"] is visible
    assert payload["fallback"] is fallback
    assert payload["juneSeason"] == june_season


def test_content_panel_editor_hidden_without_guard_fails(tmp_path: Path) -> None:
    """Отрицательный прогон: при возврате booleanValue через stringValue visible=false снова true."""
    source = Path(
        "shopware/custom/plugins/HollywoolPerf/src/Storefront/ContentPanel/ContentPanelScheduleService.php"
    ).read_text(encoding="utf-8")
    broken = source.replace(
        "if (is_bool($value)) {\n            return $value;\n        }",
        "/* guard removed for negative test */",
        1,
    )
    broken_path = tmp_path / "ContentPanelScheduleService.php"
    broken_path.write_text(broken, encoding="utf-8")

    harness = tmp_path / "harness.php"
    decision_file = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/ContentPanel/ContentPanelScheduleDecision.php"
    harness.write_text(
        """<?php declare(strict_types=1);
namespace Psr\\Clock { interface ClockInterface { public function now(): \\DateTimeImmutable; } }
namespace Shopware\\Core\\System\\SalesChannel { class SalesChannelContext {
    public function __construct(private readonly string $salesChannelId, private readonly string $languageId, private readonly ?string $locale) {}
    public function getSalesChannelId(): string { return $this->salesChannelId; }
    public function getLanguageId(): string { return $this->languageId; }
    public function getLanguageInfo(): ?object { return $this->locale === null ? null : new class($this->locale) {
        public function __construct(public readonly string $localeCode) {}
    }; }
}}
namespace {
    require '__DECISION__';
    require '__BROKEN__';
    $channel = new \\Shopware\\Core\\System\\SalesChannel\\SalesChannelContext('channel-a', 'lang-en', 'en-GB');
    $service = new \\Hollywool\\Perf\\Storefront\\ContentPanel\\ContentPanelScheduleService(new class implements \\Psr\\Clock\\ClockInterface { public function now(): \\DateTimeImmutable { return new \\DateTimeImmutable('2026-06-15 12:00:00'); } });
    $decision = $service->resolve(['visible' => false, 'heading' => 'X'], $channel);
    echo json_encode(['visible' => $decision->isVisible()]);
}
""".replace("__DECISION__", str(decision_file)).replace("__BROKEN__", str(broken_path)),
        encoding="utf-8",
    )

    guarded = subprocess.run(
        ["php", str(CONTRACT), "editor-hidden"],
        capture_output=True,
        text=True,
        check=True,
        timeout=30,
    )
    assert json.loads(guarded.stdout)["visible"] is False

    result = subprocess.run(["php", str(harness)], capture_output=True, text=True, check=True, timeout=30)
    assert json.loads(result.stdout)["visible"] is True


def test_content_panel_schedule_after_window_without_guard_fails(tmp_path: Path) -> None:
    """Отрицательный прогон: без проверки validUntil сценарий after остаётся primary."""
    source = Path(
        "shopware/custom/plugins/HollywoolPerf/src/Storefront/ContentPanel/ContentPanelScheduleService.php"
    ).read_text(encoding="utf-8")
    broken = source.replace(
        "return $until !== null && $now < $until;",
        "return true; // guard disabled for negative test",
        1,
    )
    broken_path = tmp_path / "ContentPanelScheduleService.php"
    broken_path.write_text(broken, encoding="utf-8")

    harness = tmp_path / "harness.php"
    decision_file = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/ContentPanel/ContentPanelScheduleDecision.php"
    harness.write_text(
        """<?php declare(strict_types=1);
namespace Psr\\Clock { interface ClockInterface { public function now(): \\DateTimeImmutable; } }
namespace Shopware\\Core\\System\\SalesChannel { class SalesChannelContext {
    public function __construct(private readonly string $salesChannelId, private readonly string $languageId, private readonly ?string $locale) {}
    public function getSalesChannelId(): string { return $this->salesChannelId; }
    public function getLanguageId(): string { return $this->languageId; }
    public function getLanguageInfo(): ?object { return $this->locale === null ? null : new class($this->locale) {
        public function __construct(public readonly string $localeCode) {}
    }; }
}}
namespace {
    require '__DECISION__';
    require '__BROKEN__';
    $channel = new \\Shopware\\Core\\System\\SalesChannel\\SalesChannelContext('channel-a', 'lang-en', 'en-GB');
    $service = new \\Hollywool\\Perf\\Storefront\\ContentPanel\\ContentPanelScheduleService(new class implements \\Psr\\Clock\\ClockInterface { public function now(): \\DateTimeImmutable { return new \\DateTimeImmutable('2026-06-15 12:00:00'); } });
    $config = ['visible' => true, 'validUntil' => '2000-01-01', 'heading' => 'X'];
    $decision = $service->resolve($config, $channel, new \\DateTimeImmutable('2026-06-15'));
    echo json_encode(['visible' => $decision->isVisible(), 'fallback' => $decision->useFallbackContent()]);
}
""".replace("__DECISION__", str(decision_file)).replace("__BROKEN__", str(broken_path)),
        encoding="utf-8",
    )

    guarded = subprocess.run(
        ["php", str(CONTRACT), "after"],
        capture_output=True,
        text=True,
        check=True,
        timeout=30,
    )
    assert json.loads(guarded.stdout)["visible"] is False

    result = subprocess.run(["php", str(harness)], capture_output=True, text=True, check=True, timeout=30)
    assert json.loads(result.stdout) == {"visible": True, "fallback": False}


def test_content_panel_fallback_valid_fields_do_not_move_cache_boundary() -> None:
    """fallbackValidFrom/Until are not editor fields; the next boundary is the season end (01.09 Paris)."""
    result = subprocess.run(
        ["php", str(CONTRACT), "fallback-valid-ignored"],
        capture_output=True,
        text=True,
        check=True,
        timeout=30,
    )
    payload = json.loads(result.stdout)
    assert payload["visible"] is True
    assert payload["cacheBoundary"] == "2026-08-31T22:00:00+00:00"
