<?php declare(strict_types=1);

/** Deterministic vertical jumps contract; run directly with PHP. */
$src = dirname(__DIR__, 2) . '/src';
require $src . '/Service/GameResult.php';
require $src . '/Service/GameRules.php';
require $src . '/Service/Game/JumpsRules.php';
$file = $src . '/Service/Game/VerticalJumps.php';
if (!is_file($file)) {
    fwrite(STDERR, "FAIL: vertical jumps model is missing\n");
    exit(1);
}
require $file;

use Hollywool\Engage\Service\Game\VerticalJumps;

function checkVertical(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

$rules = new \Hollywool\Engage\Service\Game\JumpsRules();
$deal = $rules->deal(['durationSeconds' => 40, 'levelId' => 1, 'minGapMs' => 900, 'maxGapMs' => 1600, 'overhangShare' => 30, 'starShare' => 40, 'jumpMs' => 700], static fn (int $min, int $max): int => $min);
checkVertical(($deal['rulesVersion'] ?? null) === 2, 'new deals select the vertical rules');
checkVertical($rules->judge($deal, [[500, 0]], 1000, []) !== null, 'rules dispatch vertical journals');
$deal = VerticalJumps::deal(123, 1, 40000);
checkVertical($deal === VerticalJumps::deal(123, 1, 40000), 'seed produces the same field');
checkVertical($deal !== VerticalJumps::deal(124, 1, 40000), 'different seeds produce different fields');
checkVertical(($deal['rulesVersion'] ?? null) === 2, 'new session records rules version');
checkVertical(($deal['levelId'] ?? null) === 1, 'new session records the level');
checkVertical(VerticalJumps::deal(123, 5, 40000)['bounceVelocity'] < $deal['bounceVelocity'], 'later levels increase the pace');
$buttonSeeds = 0;
foreach (range(1, 100) as $seed) {
    $buttons = array_column(array_slice(VerticalJumps::deal($seed, 1, 40000)['platforms'], 1), 'button');
    if (in_array(0, $buttons, true) && in_array(1, $buttons, true)) { ++$buttonSeeds; }
}
checkVertical($buttonSeeds >= 90, 'buttons vary within generated fields');
checkVertical(VerticalJumps::judge($deal, [[500, 0]], 1000, []) !== null, 'stationary input is accepted');
checkVertical(VerticalJumps::judge($deal, [[500, 0], [1001, 100]], 1000, []) === null, 'position outside field is rejected');
checkVertical(VerticalJumps::judge($deal, [[500, 0], [900, 20]], 1000, []) === null, 'impossible horizontal speed is rejected');
checkVertical(VerticalJumps::judge($deal, [[500, 0], [500, 1020]], 1000, []) === null, 'future move is rejected');
checkVertical(VerticalJumps::judge($deal, [[500, 0], [500, 20], [500, 20]], 1000, []) === null, 'duplicate move time is rejected');
checkVertical(VerticalJumps::judge($deal, [[500, 0], [true, 20]], 1000, []) === null, 'noninteger positions are rejected');
checkVertical(VerticalJumps::judge($deal, array_fill(0, 501, [500, 0]), 1000, []) === null, 'old 500-move limit is preserved');
$scoreDeal = $deal;
$scoreDeal['platforms'] = [
    ['x' => 500, 'y' => 0, 'kind' => 0, 'button' => 0, 'phase' => 0],
    ['x' => 500, 'y' => 300, 'kind' => 0, 'button' => 1, 'phase' => 0],
];
$score = VerticalJumps::judge($scoreDeal, [[500, 0]], 1000, ['pointsBest' => 45, 'targetUnits' => 10, 'minCleared' => 1]);
checkVertical($score !== null && $score->stats['units'] === 3 && $score->points === 14, 'button counts twice and points round as before');
$blocked = VerticalJumps::judge($scoreDeal, [[500, 0]], 1000, ['pointsBest' => 45, 'targetUnits' => 10, 'minCleared' => 2]);
checkVertical($blocked !== null && $blocked->points === 0, 'minimum shelves still gates points');
echo "OK: vertical jumps contract\n";
