<?php declare(strict_types=1);

/**
 * Behavioural harness for the cart shipping-step hint ("add N EUR and delivery
 * becomes cheaper", owner 21.10): runs the REAL ShippingStepHint matcher over
 * fixture matrices shaped exactly like the rows ShippingStepHintService builds
 * from the live shipping_method_price matrix (calculation=3 rows whose rule
 * carries the cartGoodsPrice step bounds and the zone country).
 *
 * Usage: php shipping_step_hint_contract.php -  < cases.json
 * Output: JSON {"cases": {"<id>": {"missing": float, "price": float, "free": bool} | null}}
 * (a case with "mode": "ladder" returns ShippingStepHint::ladder() instead, the cart scale;
 * "fn": "productLadder" returns ShippingStepHint::productLadder(), the product card scale)
 *
 * No kernel, no DB: the matcher is pure, so the contract pins the decision
 * logic only. Template wiring is pinned by shipping_hint_render.php.
 */

namespace HwShippingStepHintContract;

require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Service/ShippingQuoteMatrix.php';
require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Service/ShippingStepHint.php';

use Hollywool\Perf\Service\ShippingStepHint;

$raw = ($argv[1] ?? '-') === '-' ? file_get_contents('php://stdin') : file_get_contents($argv[1]);
$payload = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);

$out = [];
foreach ($payload['cases'] as $case) {
    // "fn": "productLadder" runs the PDP delivery scale (V109) over the same rows.
    // "fn": "productBands" lists every weight band with its ladder (card scale by quantity, M5).
    if (($case['fn'] ?? 'nextStep') === 'productBands') {
        $out[$case['id']] = ShippingStepHint::productBands($case['rows'], $case['country']);
        continue;
    }
    if (($case['fn'] ?? 'nextStep') === 'productLadder') {
        $out[$case['id']] = ShippingStepHint::productLadder($case['rows'], $case['country'], $case['weight']);
        continue;
    }
    // mode "ladder": the whole ladder for the V109 cart scale; default: the next step.
    $method = ($case['mode'] ?? 'next') === 'ladder' ? 'ladder' : 'nextStep';
    $out[$case['id']] = ShippingStepHint::$method(
        $case['rows'],
        $case['country'],
        $case['goodsTotal'],
        $case['weight'],
    );
}

echo json_encode(['cases' => $out], JSON_THROW_ON_ERROR), "\n";
