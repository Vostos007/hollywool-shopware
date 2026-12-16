from __future__ import annotations

import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
BASE_SCSS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/scss/base.scss"


def test_checkout_submit_button_hidden_when_paypal_marks_it_d_none() -> None:
    source = BASE_SCSS.read_text(encoding="utf-8")

    required = (
        "body.is-ctl-checkout",
        ".checkout-aside-action",
        ".d-none",
        'button[type="submit"]',
    )
    # Список селекторов режется по запятым: одна ветка обязана нести все фрагменты
    # сразу. Проверка по списку целиком принимала правило, у которого `.d-none`
    # стоит в одной ветке, а `button[type="submit"]` — в другой (замечание P2 к #864).
    matching = [
        (branch.strip(), body)
        for selector, body in re.findall(r"([^{}]+)\{([^{}]*)\}", source)
        for branch in selector.split(",")
        if all(fragment in branch for fragment in required)
    ]

    assert matching, "no rule hides button[type=submit].btn-primary.d-none in .checkout-aside-action"
    assert any("display: none" in body for _, body in matching)
