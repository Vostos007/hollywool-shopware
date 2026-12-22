<?php declare(strict_types=1);

/**
 * Pairs trace tool: replays one opening journal over one deck on the static
 * pairs rules and prints the whole trace as one JSON line, the twin tool
 * tests/scripts/engage_pairs_trace.js prints for the JavaScript engine. The
 * two answers must agree letter by letter, that is the twin test.
 *
 * Usage: php EngagePairsTrace.php <levelId> "0,0,1,1,..." "0,100;2,200" [best] [worst]
 * The opens string is optional, an empty string means a party without openings.
 * The trace carries the level sheet, the deck, the replay after every opening
 * prefix (null on a broken prefix), the final replay and the score row over
 * the move count 0..2*pairs with the handed in best and worst points
 * (80 and 20 by default).
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngagePairsTrace.php 1 "0,0,1,1,2,2,3,3,4,4,5,5" "0,1000;1,1100"
 */

use Hollywool\Engage\Service\PairsRules;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "cli only\n");
    exit(2);
}

$plugin = dirname(__DIR__, 2);
require $plugin . '/src/Service/PairsRules.php';

$usage = "usage: php EngagePairsTrace.php <levelId> \"0,0,1,1,...\" \"0,100;2,200\" [best] [worst]\n";
if ($argc < 3
    || preg_match('/^[0-9]+$/', $argv[1]) !== 1) {
    fwrite(STDERR, $usage);
    exit(2);
}
$levelId = (int) $argv[1];
$deck = array_map('intval', explode(',', $argv[2]));
if (\count($deck) < 2) {
    fwrite(STDERR, "bad deck: {$argv[2]}\n");
    exit(2);
}
$opens = [];
if (($argv[3] ?? '') !== '') {
    foreach (explode(';', $argv[3]) as $pair) {
        $parts = explode(',', $pair);
        if (\count($parts) !== 2
            || preg_match('/^-?[0-9]+$/', $parts[0]) !== 1
            || preg_match('/^-?[0-9]+$/', $parts[1]) !== 1) {
            fwrite(STDERR, "bad opening: $pair\n");
            exit(2);
        }
        $opens[] = [(int) $parts[0], (int) $parts[1]];
    }
}
$best = ($argc > 4 && preg_match('/^[0-9]+$/', $argv[4]) === 1) ? (int) $argv[4] : 80;
$worst = ($argc > 5 && preg_match('/^[0-9]+$/', $argv[5]) === 1) ? (int) $argv[5] : 20;

$pairs = intdiv(\count($deck), 2);
$scoreRow = [];
for ($moves = 0; $moves <= 2 * $pairs; $moves++) {
    $scoreRow[] = PairsRules::score($moves, $pairs, $best, $worst);
}

$steps = [];
$final = null;
foreach ($opens as $index => $opening) {
    $prefix = \array_slice($opens, 0, $index + 1);
    $steps[] = PairsRules::simulateOpenings($deck, $prefix);
}
if ($opens !== []) {
    $final = PairsRules::simulateOpenings($deck, $opens);
}

$trace = [
    'level' => PairsRules::levelConfig($levelId),
    'deck' => $deck,
    'steps' => $steps,
    'final' => $final,
    'score' => $scoreRow,
];

echo json_encode($trace, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
