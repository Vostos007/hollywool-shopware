<?php declare(strict_types=1);

/**
 * Match three trace tool (order S8-A): replays one party on the engine and
 * prints the whole trace as one JSON line, the twin tool
 * tests/scripts/engage_match3_trace.js prints for the JavaScript engine. The
 * two answers must agree letter by letter, that is the twin test.
 *
 * Usage: php EngageMatch3Trace.php <seed> "a,b;a,b;..."
 * The moves string is optional, an empty string means a party without moves.
 * The trace carries the board after generate and after every move with the
 * generator state, the units and the cascades; a move without a run is null.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageMatch3Trace.php 1 "27,28"
 */

use Hollywool\Engage\Service\Game\Match3Engine;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "cli only\n");
    exit(2);
}

$plugin = dirname(__DIR__, 2);
require $plugin . '/src/Service/Game/Match3Engine.php';

if ($argc < 2 || preg_match('/^[0-9]+$/', $argv[1]) !== 1) {
    fwrite(STDERR, "usage: php EngageMatch3Trace.php <seed> \"a,b;a,b;...\"\n");
    exit(2);
}
$seed = (int) $argv[1];
$moves = [];
if (($argv[2] ?? '') !== '') {
    foreach (explode(';', $argv[2]) as $pair) {
        $cells = explode(',', $pair);
        if (\count($cells) !== 2
            || preg_match('/^[0-9]+$/', $cells[0]) !== 1
            || preg_match('/^[0-9]+$/', $cells[1]) !== 1) {
            fwrite(STDERR, "bad move: $pair\n");
            exit(2);
        }
        $moves[] = [(int) $cells[0], (int) $cells[1]];
    }
}

$generated = Match3Engine::generate($seed);
$board = $generated['board'];
$state = $generated['state'];
$trace = [
    'seed' => $seed,
    'generate' => ['board' => $board, 'state' => $state],
    'moves' => [],
];
foreach ($moves as [$a, $b]) {
    $played = Match3Engine::play($board, $state, $a, $b);
    if ($played === null) {
        $trace['moves'][] = null;
        continue;
    }
    $trace['moves'][] = [
        'board' => $played['board'],
        'state' => $played['state'],
        'units' => $played['units'],
        'cascades' => $played['cascades'],
    ];
    $board = $played['board'];
    $state = $played['state'];
}

echo json_encode($trace), "\n";
