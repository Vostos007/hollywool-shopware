<?php declare(strict_types=1);

/**
 * Match three trace tool (order S8-A): replays one party on the engine and
 * prints the whole trace as one JSON line, the twin tool
 * tests/scripts/engage_match3_trace.js prints for the JavaScript engine. The
 * two answers must agree letter by letter, that is the twin test.
 *
 * Usage: php EngageMatch3Trace.php <seed> "a,b;a,b;..."
 *    or: php EngageMatch3Trace.php --v2 <levelId> <seed> "a,b;-1,cell;-2,0"
 * The moves string is optional, an empty string means a party without moves.
 * The v1 trace carries the board after generate and after every move with the
 * generator state, the units and the cascades; a move without a run is null.
 * The v2 trace carries the board, the specials, the state, size and kinds after
 * generateV2 and after every move; a swap without a run is null, a hammer move
 * is "-1,cell", a shuffle move is "-2,0" and an extra moves move is "-3,0".
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageMatch3Trace.php 1 "27,28"
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageMatch3Trace.php --v2 1 424242 "1,2;-1,7;-2,0"
 */

use Hollywool\Engage\Service\Game\Match3Engine;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "cli only\n");
    exit(2);
}

$plugin = dirname(__DIR__, 2);
require $plugin . '/src/Service/Game/Match3Engine.php';

$usage = 'usage: php EngageMatch3Trace.php <seed> "a,b;a,b;..." | --v2 <levelId> <seed> "a,b;-1,cell;-2,0"' . "\n";
$ops = [];
if (($argv[1] ?? '') === '--v2') {
    if ($argc < 4
        || preg_match('/^[0-9]+$/', $argv[2]) !== 1
        || preg_match('/^[0-9]+$/', $argv[3]) !== 1) {
        fwrite(STDERR, $usage);
        exit(2);
    }
    $levelId = (int) $argv[2];
    $seed = (int) $argv[3];
    if (($argv[4] ?? '') !== '') {
        foreach (explode(';', $argv[4]) as $pair) {
            $cells = explode(',', $pair);
            if (\count($cells) !== 2
                || preg_match('/^-?[0-9]+$/', $cells[0]) !== 1
                || preg_match('/^-?[0-9]+$/', $cells[1]) !== 1) {
                fwrite(STDERR, "bad move: $pair\n");
                exit(2);
            }
            $ops[] = [(int) $cells[0], (int) $cells[1]];
        }
    }
    $generated = Match3Engine::generateV2($seed, $levelId);
    $board = $generated['board'];
    $specials = $generated['specials'];
    $state = $generated['state'];
    $size = $generated['size'];
    $kinds = $generated['kinds'];
    $trace = [
        'seed' => $seed,
        'levelId' => $levelId,
        'generateV2' => [
            'board' => $board,
            'specials' => $specials,
            'state' => $state,
            'size' => $size,
            'kinds' => $kinds,
        ],
        'moves' => [],
    ];
    foreach ($ops as [$op, $arg]) {
        if ($op >= 0) {
            $played = Match3Engine::playV2($board, $specials, $state, $size, $kinds, $op, $arg);
            if ($played === null) {
                $trace['moves'][] = null;
                continue;
            }
            $trace['moves'][] = [
                'board' => $played['board'],
                'specials' => $played['specials'],
                'state' => $played['state'],
                'units' => $played['units'],
                'cascades' => $played['cascades'],
                'spawned' => $played['spawned'],
            ];
            $board = $played['board'];
            $specials = $played['specials'];
            $state = $played['state'];
            continue;
        }
        if ($op === -3) {
            $trace['moves'][] = ['extraMoves' => 5];
            continue;
        }
        $booster = $op === -1 ? 'hammer' : 'shuffle';
        $applied = Match3Engine::applyBoosterV2($board, $specials, $state, $size, $kinds, $booster, $op === -1 ? $arg : -1);
        if ($applied === null) {
            $trace['moves'][] = null;
            continue;
        }
        $trace['moves'][] = [
            'board' => $applied['board'],
            'specials' => $applied['specials'],
            'state' => $applied['state'],
            'units' => $applied['units'],
            'cascades' => $applied['cascades'],
        ];
        $board = $applied['board'];
        $specials = $applied['specials'];
        $state = $applied['state'];
    }
    echo json_encode($trace), "\n";
    exit(0);
}

if ($argc < 2 || preg_match('/^[0-9]+$/', $argv[1]) !== 1) {
    fwrite(STDERR, $usage);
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
