<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

/**
 * Pure match three board math over the xorshift32 number stream: the field is
 * eight by eight tiles of six kinds, a move swaps two neighbours, runs of three
 * or more clear, every column falls with its order kept and refills from the
 * top, and every cascade step counts its tiles times its step number. The twin
 * of this engine lives in hollywool-engage-match3-engine.js: the same stream,
 * the same rules, the same answers, so the client may draw the party instantly
 * while the journal alone decides the units on the server.
 */
final class Match3Engine
{
    public const SIZE = 8;

    public const KINDS = 6;

    public const SPECIAL_NONE = 0;

    public const SPECIAL_ROW = 1;

    public const SPECIAL_COL = 2;

    public const SPECIAL_BOMB = 3;

    public const SPECIAL_COLOR = 4;

    public const LEVEL_COUNT = 25;

    private const CELLS = self::SIZE * self::SIZE;

    private const MAX_SEED = 2147483647;

    /** The 25 handcrafted levels: [size, kinds, moves, targetUnits], index 0 is level 1. */
    private const V2_LEVELS = [
        [6, 5, 20, 24], [6, 5, 20, 27], [6, 5, 19, 31], [6, 5, 19, 34],
        [6, 5, 18, 38], [6, 5, 18, 42],
        [7, 6, 20, 48], [7, 6, 20, 52], [7, 6, 20, 56], [7, 6, 19, 60],
        [7, 6, 19, 64], [7, 6, 19, 68], [7, 6, 18, 72], [7, 6, 18, 76], [7, 6, 18, 80],
        [8, 6, 22, 85], [8, 6, 22, 90], [8, 6, 22, 95], [8, 6, 21, 100], [8, 6, 21, 105],
        [8, 6, 21, 110], [8, 6, 21, 115], [8, 6, 20, 120], [8, 6, 20, 128], [8, 6, 20, 135],
    ];

    /**
     * One xorshift32 step over a 32 bit state, the exact twin of the JavaScript
     * step: shift 13 left, shift 17 right, shift 5 left, each with the 32 bit
     * mask, so both languages walk the same number stream.
     */
    public static function step(int $x): int
    {
        $x = ($x ^ (($x << 13) & 0xFFFFFFFF)) & 0xFFFFFFFF;
        $x = ($x ^ ($x >> 17)) & 0xFFFFFFFF;
        $x = ($x ^ (($x << 5) & 0xFFFFFFFF)) & 0xFFFFFFFF;

        return $x;
    }

    /**
     * The opening board: the cells 0 to 63 draw the number stream in order, the
     * kind of a cell is 1 plus the drawn number modulo six, and a cell keeps
     * drawing until its kind completes no run of three with the two cells to
     * its left or the two cells above, so the board starts with no ready runs.
     *
     * @return array{board: list<int>, state: int}
     */
    public static function generate(int $seed): array
    {
        if ($seed < 1 || $seed > self::MAX_SEED) {
            throw new \InvalidArgumentException('Invalid match three seed.');
        }
        $board = [];
        $state = $seed;
        for ($i = 0; $i < self::CELLS; $i++) {
            $row = intdiv($i, self::SIZE);
            $col = $i % self::SIZE;
            while (true) {
                $state = self::step($state);
                $kind = 1 + ($state % self::KINDS);
                $horizontal = $col >= 2 && $board[$i - 1] === $kind && $board[$i - 2] === $kind;
                $vertical = $row >= 2 && $board[$i - self::SIZE] === $kind && $board[$i - 2 * self::SIZE] === $kind;
                if (!$horizontal && !$vertical) {
                    break;
                }
            }
            $board[] = $kind;
        }

        return ['board' => $board, 'state' => $state];
    }

    /**
     * The cells of every run of three or more, horizontal or vertical, sorted
     * ascending without repeats, so an intersection of two runs counts once.
     *
     * @param list<int> $board
     *
     * @return list<int>
     */
    public static function findMatches(array $board): array
    {
        if (!self::isValidBoard($board)) {
            return [];
        }
        $matched = array_fill(0, self::CELLS, false);
        self::markLine($board, $matched, false);
        self::markLine($board, $matched, true);
        $cells = [];
        foreach ($matched as $index => $isMatched) {
            if ($isMatched) {
                $cells[] = $index;
            }
        }

        return $cells;
    }

    /**
     * One move: a and b must be neighbours, the two tiles swap, and without a
     * run the swap reverts and the answer is null. With a run the cascade loop
     * runs: the run tiles clear, each column falls with its order kept, the
     * empty tops refill from the number stream column by column from the left
     * and inside a column from the top, and every step counts its cleared
     * tiles times its step number, until no run remains.
     *
     * @param list<int> $board
     *
     * @return array{board: list<int>, state: int, units: int, cascades: int}|null
     */
    public static function play(array $board, int $state, int $a, int $b): ?array
    {
        if (!self::isValidBoard($board)) {
            return null;
        }
        if ($state < 1 || $state > 0xFFFFFFFF) {
            return null;
        }
        if ($a < 0 || $a >= self::CELLS || $b < 0 || $b >= self::CELLS) {
            return null;
        }
        $rowA = intdiv($a, self::SIZE);
        $colA = $a % self::SIZE;
        $rowB = intdiv($b, self::SIZE);
        $colB = $b % self::SIZE;
        if (\abs($rowA - $rowB) + \abs($colA - $colB) !== 1) {
            return null;
        }
        $next = $board;
        [$next[$a], $next[$b]] = [$next[$b], $next[$a]];
        if (self::findMatches($next) === []) {
            return null;
        }
        $units = 0;
        $cascades = 0;
        while (true) {
            $cells = self::findMatches($next);
            if ($cells === []) {
                break;
            }
            $cascades++;
            $units += \count($cells) * $cascades;
            $gone = array_fill(0, self::CELLS, false);
            foreach ($cells as $cell) {
                $gone[$cell] = true;
            }
            for ($col = 0; $col < self::SIZE; $col++) {
                $survivors = [];
                for ($row = 0; $row < self::SIZE; $row++) {
                    if (!$gone[$row * self::SIZE + $col]) {
                        $survivors[] = $next[$row * self::SIZE + $col];
                    }
                }
                $missing = self::SIZE - \count($survivors);
                for ($fill = 0; $fill < $missing; $fill++) {
                    $state = self::step($state);
                    $next[$fill * self::SIZE + $col] = 1 + ($state % self::KINDS);
                }
                for ($row = $missing; $row < self::SIZE; $row++) {
                    $next[$row * self::SIZE + $col] = $survivors[$row - $missing];
                }
            }
        }

        return ['board' => $next, 'state' => $state, 'units' => $units, 'cascades' => $cascades];
    }

    /**
     * The v2 level sheet for one of the 25 handcrafted progression levels:
     * board size, tile kinds, move budget, unit target, the three star
     * thresholds and the booster stock. The JavaScript twin builds the exact
     * same sheet, so both sides judge one party identically.
     *
     * @return array{id: int, size: int, kinds: int, moves: int, targetUnits: int, stars: list<int>, boosters: array<string, int>}
     */
    public static function levelConfig(int $levelId): array
    {
        if (!\is_int($levelId) || $levelId < 1 || $levelId > self::LEVEL_COUNT) {
            throw new \InvalidArgumentException('Invalid match three v2 level.');
        }
        [$size, $kinds, $moves, $targetUnits] = self::V2_LEVELS[$levelId - 1];

        return [
            'id' => $levelId,
            'size' => $size,
            'kinds' => $kinds,
            'moves' => $moves,
            'targetUnits' => $targetUnits,
            'stars' => [$targetUnits, (int) ceil($targetUnits * 1.35), (int) ceil($targetUnits * 1.75)],
            'boosters' => ['hammer' => 1, 'shuffle' => 1, 'extraMoves' => 1],
        ];
    }

    /**
     * The v2 opening board: the level sheet sizes the field, the cells draw the
     * number stream with no ready runs, the specials start empty, and a board
     * without any valid move is reshuffled deterministically.
     *
     * @return array{board: list<int>, specials: list<int>, state: int, size: int, kinds: int, levelId: int}
     */
    public static function generateV2(int $seed, int $levelId): array
    {
        if ($seed < 1 || $seed > self::MAX_SEED) {
            throw new \InvalidArgumentException('Invalid match three v2 seed.');
        }
        $cfg = self::levelConfig($levelId);
        $size = $cfg['size'];
        $kinds = $cfg['kinds'];
        $cells = $size * $size;
        $board = [];
        $state = $seed;
        for ($i = 0; $i < $cells; $i++) {
            $row = intdiv($i, $size);
            $col = $i % $size;
            while (true) {
                $state = self::step($state);
                $kindOf = 1 + ($state % $kinds);
                $badH = $col >= 2 && $board[$i - 1] === $kindOf && $board[$i - 2] === $kindOf;
                $badV = $row >= 2 && $board[$i - $size] === $kindOf && $board[$i - 2 * $size] === $kindOf;
                if (!$badH && !$badV) {
                    break;
                }
            }
            $board[] = $kindOf;
        }
        $specials = array_fill(0, $cells, 0);
        if (self::findHintV2($board, $specials, $size, $kinds) === null) {
            self::reshuffleV2($board, $specials, $state, $size, $kinds);
        }

        return [
            'board' => $board,
            'specials' => $specials,
            'state' => $state,
            'size' => $size,
            'kinds' => $kinds,
            'levelId' => $cfg['id'],
        ];
    }

    /**
     * The v2 match scan: every run of three or more, horizontal and vertical,
     * grouped into connected components of same-kind cells. A component spawns
     * a special tile when it deserves one: five or more in a line a color bomb,
     * a crossing of two lines a bomb, four in a line a row or column beam.
     *
     * @param list<int> $board
     *
     * @return array{matched: list<int>, groups: list<array{cells: list<int>, kind: int, special: int}>}
     */
    public static function findMatchesV2(array $board, int $size, int $kinds): array
    {
        $empty = ['matched' => [], 'groups' => []];
        if (!self::isValidV2Board($board, $size, $kinds)) {
            return $empty;
        }
        $cells = $size * $size;
        $runs = [];
        for ($r = 0; $r < $size; $r++) {
            $c = 0;
            while ($c < $size) {
                $c2 = $c;
                while ($c2 + 1 < $size && $board[$r * $size + $c2 + 1] === $board[$r * $size + $c]) {
                    $c2++;
                }
                if ($c2 - $c + 1 >= 3) {
                    $line = [];
                    for ($k = $c; $k <= $c2; $k++) {
                        $line[] = $r * $size + $k;
                    }
                    $runs[] = ['cells' => $line, 'len' => $c2 - $c + 1, 'horizontal' => true];
                }
                $c = $c2 + 1;
            }
        }
        for ($c = 0; $c < $size; $c++) {
            $r = 0;
            while ($r < $size) {
                $r2 = $r;
                while ($r2 + 1 < $size && $board[($r2 + 1) * $size + $c] === $board[$r * $size + $c]) {
                    $r2++;
                }
                if ($r2 - $r + 1 >= 3) {
                    $line = [];
                    for ($k = $r; $k <= $r2; $k++) {
                        $line[] = $k * $size + $c;
                    }
                    $runs[] = ['cells' => $line, 'len' => $r2 - $r + 1, 'horizontal' => false];
                }
                $r = $r2 + 1;
            }
        }
        if ($runs === []) {
            return $empty;
        }
        $parent = [];
        for ($i = 0; $i < $cells; $i++) {
            $parent[] = $i;
        }
        $find = static function (int $x) use (&$parent): int {
            while ($parent[$x] !== $x) {
                $parent[$x] = $parent[$parent[$x]];
                $x = $parent[$x];
            }

            return $x;
        };
        $inH = array_fill(0, $cells, false);
        $inV = array_fill(0, $cells, false);
        foreach ($runs as $run) {
            foreach ($run['cells'] as $cell) {
                if ($run['horizontal']) {
                    $inH[$cell] = true;
                } else {
                    $inV[$cell] = true;
                }
            }
            for ($k = 1; $k < \count($run['cells']); $k++) {
                $ra = $find($run['cells'][0]);
                $rb = $find($run['cells'][$k]);
                if ($ra !== $rb) {
                    $parent[$rb] = $ra;
                }
            }
        }
        $components = [];
        foreach ($runs as $run) {
            $root = $find($run['cells'][0]);
            $components[$root]['runs'][] = $run;
        }
        $groups = [];
        $matched = [];
        foreach ($components as $root => $payload) {
            $cellSet = [];
            $crossed = false;
            $maxLen = 0;
            $longestHorizontal = true;
            foreach ($payload['runs'] as $run) {
                foreach ($run['cells'] as $cell) {
                    $cellSet[$cell] = true;
                    if ($inH[$cell] && $inV[$cell]) {
                        $crossed = true;
                    }
                }
                if ($run['len'] > $maxLen) {
                    $maxLen = $run['len'];
                    $longestHorizontal = $run['horizontal'];
                }
            }
            $cellsOf = array_keys($cellSet);
            sort($cellsOf);
            foreach ($cellsOf as $cell) {
                $matched[] = $cell;
            }
            $special = self::SPECIAL_NONE;
            if ($maxLen >= 5) {
                $special = self::SPECIAL_COLOR;
            } elseif ($crossed) {
                $special = self::SPECIAL_BOMB;
            } elseif ($maxLen >= 4) {
                $special = $longestHorizontal ? self::SPECIAL_ROW : self::SPECIAL_COL;
            }
            $groups[] = ['cells' => $cellsOf, 'kind' => $board[$cellsOf[0]], 'special' => $special];
        }
        usort($groups, static fn (array $one, array $two): int => $one['cells'][0] <=> $two['cells'][0]);
        sort($matched);

        return ['matched' => $matched, 'groups' => $groups];
    }

    /**
     * One v2 move: the swap happens on board and specials, a special swap combo
     * always fires, and otherwise a swap without a run reverts to null. Every
     * wave clears its tiles, detonates cleared specials in a queue, counts its
     * tiles times its wave number, lets the columns fall and refills from the
     * stream until no run remains.
     *
     * @param list<int> $board
     * @param list<int> $specials
     *
     * @return array{board: list<int>, specials: list<int>, state: int, units: int, cascades: int, spawned: int}|null
     */
    public static function playV2(array $board, array $specials, int $state, int $size, int $kinds, int $a, int $b): ?array
    {
        $cells = $size * $size;
        if (!self::isValidV2Board($board, $size, $kinds)
            || !self::isValidV2Specials($specials, $size)
            || $state < 1 || $state > 0xFFFFFFFF
            || $a < 0 || $a >= $cells || $b < 0 || $b >= $cells) {
            return null;
        }
        $ra = intdiv($a, $size);
        $ca = $a % $size;
        $rb = intdiv($b, $size);
        $cb = $b % $size;
        if (\abs($ra - $rb) + \abs($ca - $cb) !== 1) {
            return null;
        }
        $next = $board;
        $marks = $specials;
        [$next[$a], $next[$b]] = [$next[$b], $next[$a]];
        [$marks[$a], $marks[$b]] = [$marks[$b], $marks[$a]];

        $units = 0;
        $waves = 0;
        $spawned = 0;
        $combo = self::comboV2($marks, $a, $b);
        if ($combo !== null) {
            $waves = 1;
            $gone = array_fill(0, $cells, false);
            foreach (self::comboCellsV2($combo, $next, $marks, $size) as $cell) {
                $gone[$cell] = true;
            }
            self::detonateV2($gone, $marks, $next, $size, [$a, $b], []);
            $units += self::countGone($gone);
            self::settleV2($next, $marks, $gone, $size, $kinds, $state);
        } else {
            $scan = self::findMatchesV2($next, $size, $kinds);
            if ($scan['groups'] === []) {
                return null;
            }
        }
        self::cascadeV2($next, $marks, $state, $size, $kinds, $a, $b, $units, $waves, $spawned);

        return [
            'board' => $next,
            'specials' => $marks,
            'state' => $state,
            'units' => $units,
            'cascades' => $waves,
            'spawned' => $spawned,
        ];
    }

    /**
     * One booster use. The hammer removes one tile with its detonation and the
     * full cascade after it; the shuffle mixes the pairs until the board has no
     * immediate run and keeps a valid move. Neither spends a move.
     *
     * @param list<int> $board
     * @param list<int> $specials
     *
     * @return array{board: list<int>, specials: list<int>, state: int, units: int, cascades: int}|null
     */
    public static function applyBoosterV2(array $board, array $specials, int $state, int $size, int $kinds, string $boosterType, int $cell): ?array
    {
        if (!self::isValidV2Board($board, $size, $kinds)
            || !self::isValidV2Specials($specials, $size)
            || $state < 1 || $state > 0xFFFFFFFF) {
            return null;
        }
        if ($boosterType === 'hammer') {
            $cells = $size * $size;
            if ($cell < 0 || $cell >= $cells) {
                return null;
            }
            $next = $board;
            $marks = $specials;
            $gone = array_fill(0, $cells, false);
            $gone[$cell] = true;
            self::detonateV2($gone, $marks, $next, $size, [], []);
            $units = self::countGone($gone);
            self::settleV2($next, $marks, $gone, $size, $kinds, $state);
            $waves = 1;
            $spawned = 0;
            self::cascadeV2($next, $marks, $state, $size, $kinds, null, null, $units, $waves, $spawned);

            return ['board' => $next, 'specials' => $marks, 'state' => $state, 'units' => $units, 'cascades' => $waves];
        }
        if ($boosterType === 'shuffle') {
            $next = $board;
            $marks = $specials;
            self::reshuffleV2($next, $marks, $state, $size, $kinds);

            return ['board' => $next, 'specials' => $marks, 'state' => $state, 'units' => 0, 'cascades' => 0];
        }

        return null;
    }

    /**
     * The first playable swap of the board, cells scanned in order with the
     * right neighbour before the lower one, or null on a dead board. The probe
     * state only matters for refills, never for the answer being null, so one
     * stands in for the real stream.
     *
     * @param list<int> $board
     * @param list<int> $specials
     *
     * @return list<int>|null
     */
    public static function findHintV2(array $board, array $specials, int $size, int $kinds): ?array
    {
        if (!self::isValidV2Board($board, $size, $kinds) || !self::isValidV2Specials($specials, $size)) {
            return null;
        }
        $cells = $size * $size;
        for ($i = 0; $i < $cells; $i++) {
            $col = $i % $size;
            $row = intdiv($i, $size);
            if ($col + 1 < $size && self::playV2($board, $specials, 1, $size, $kinds, $i, $i + 1) !== null) {
                return [$i, $i + 1];
            }
            if ($row + 1 < $size && self::playV2($board, $specials, 1, $size, $kinds, $i, $i + $size) !== null) {
                return [$i, $i + $size];
            }
        }

        return null;
    }


    /**
     * @param list<int> $board
     * @param list<int> $specials
     *
     * @return array<string, mixed>|null
     */
    private static function comboV2(array $marks, int $a, int $b): ?array
    {
        $sa = $marks[$a];
        $sb = $marks[$b];
        if ($sa === 0 && $sb === 0) {
            return null;
        }
        if ($sa === self::SPECIAL_COLOR && $sb === self::SPECIAL_COLOR) {
            return ['kind' => 'all'];
        }
        if ($sa === self::SPECIAL_COLOR || $sb === self::SPECIAL_COLOR) {
            $bombPos = $sa === self::SPECIAL_COLOR ? $a : $b;

            return ['kind' => 'color', 'bomb' => $bombPos, 'partner' => $bombPos === $a ? $b : $a];
        }
        if ($sa !== self::SPECIAL_BOMB && $sb !== self::SPECIAL_BOMB) {
            return ['kind' => 'cross', 'center' => $b];
        }
        if ($sa === self::SPECIAL_BOMB && $sb === self::SPECIAL_BOMB) {
            return ['kind' => 'square', 'center' => $b];
        }

        return ['kind' => 'cross3', 'center' => $b];
    }

    /**
     * The cells a special swap combo clears before any chain reaction: the two
     * swapped tiles always go, the color bomb takes every tile of the partner
     * kind, and the line and bomb pairs sweep a cross, a triple cross or a big
     * square around the swap target.
     *
     * @param list<int> $board
     * @param list<int> $specials
     *
     * @return list<int>
     */
    private static function comboCellsV2(array $combo, array $board, array $marks, int $size): array
    {
        $cells = $size * $size;
        $out = [];
        if ($combo['kind'] === 'all') {
            for ($i = 0; $i < $cells; $i++) {
                $out[] = $i;
            }

            return $out;
        }
        if ($combo['kind'] === 'color') {
            $bombPos = $combo['bomb'];
            $partnerPos = $combo['partner'];
            $partnerKind = $board[$partnerPos];
            $out[] = $bombPos;
            $out[] = $partnerPos;
            for ($i = 0; $i < $cells; $i++) {
                if ($board[$i] === $partnerKind) {
                    $out[] = $i;
                }
            }
            $partnerSpecial = $marks[$partnerPos];
            if ($partnerSpecial >= self::SPECIAL_ROW && $partnerSpecial <= self::SPECIAL_COLOR) {
                foreach (self::effectV2($partnerSpecial, $partnerPos, $board, $size) as $target) {
                    $out[] = $target;
                }
            }

            return $out;
        }
        $center = $combo['center'];
        $rowB = intdiv($center, $size);
        $colB = $center % $size;
        if ($combo['kind'] === 'cross') {
            for ($cx = 0; $cx < $size; $cx++) {
                $out[] = $rowB * $size + $cx;
                $out[] = $cx * $size + $colB;
            }
        } elseif ($combo['kind'] === 'cross3') {
            for ($ry = max(0, $rowB - 1); $ry <= min($size - 1, $rowB + 1); $ry++) {
                for ($cx = 0; $cx < $size; $cx++) {
                    $out[] = $ry * $size + $cx;
                }
            }
            for ($cx = max(0, $colB - 1); $cx <= min($size - 1, $colB + 1); $cx++) {
                for ($ry = 0; $ry < $size; $ry++) {
                    $out[] = $ry * $size + $cx;
                }
            }
        } else {
            for ($ry = max(0, $rowB - 2); $ry <= min($size - 1, $rowB + 2); $ry++) {
                for ($cx = max(0, $colB - 2); $cx <= min($size - 1, $colB + 2); $cx++) {
                    $out[] = $ry * $size + $cx;
                }
            }
        }

        return $out;
    }

    /**
     * The cells one special clears from its position: a row, a column, the
     * square around it, or every tile of its own kind for the color bomb.
     *
     * @param list<int> $board
     *
     * @return list<int>
     */
    private static function effectV2(int $special, int $cell, array $board, int $size): array
    {
        $cells = $size * $size;
        $row = intdiv($cell, $size);
        $col = $cell % $size;
        $targets = [];
        if ($special === self::SPECIAL_ROW) {
            for ($cx = 0; $cx < $size; $cx++) {
                $targets[] = $row * $size + $cx;
            }
        } elseif ($special === self::SPECIAL_COL) {
            for ($ry = 0; $ry < $size; $ry++) {
                $targets[] = $ry * $size + $col;
            }
        } elseif ($special === self::SPECIAL_BOMB) {
            for ($ry = max(0, $row - 1); $ry <= min($size - 1, $row + 1); $ry++) {
                for ($cx = max(0, $col - 1); $cx <= min($size - 1, $col + 1); $cx++) {
                    $targets[] = $ry * $size + $cx;
                }
            }
        } elseif ($special === self::SPECIAL_COLOR) {
            for ($i = 0; $i < $cells; $i++) {
                if ($board[$i] === $board[$cell]) {
                    $targets[] = $i;
                }
            }
        }

        return $targets;
    }

    /**
     * The chain reaction: every cleared tile that already carried a special
     * fires its effect, the tiles it clears fire in turn, and a fired map keeps
     * the queue from looping. The swapped tiles of a combo never fire again,
     * and the specials a wave just spawned are never cleared in that wave.
     *
     * @param list<bool> $gone
     * @param list<int> $specials
     * @param list<int> $board
     * @param list<int> $noTrigger
     * @param list<int> $noClear
     */
    private static function detonateV2(array &$gone, array $specials, array $board, int $size, array $noTrigger, array $noClear): void
    {
        $cells = $size * $size;
        $fired = array_fill(0, $cells, false);
        $queue = [];
        for ($i = 0; $i < $cells; $i++) {
            if ($gone[$i] && $specials[$i] >= self::SPECIAL_ROW && $specials[$i] <= self::SPECIAL_COLOR && !\in_array($i, $noTrigger, true)) {
                $queue[] = $i;
            }
        }
        while ($queue !== []) {
            $cell = array_shift($queue);
            if ($fired[$cell]) {
                continue;
            }
            $fired[$cell] = true;
            foreach (self::effectV2($specials[$cell], $cell, $board, $size) as $target) {
                if ($gone[$target] || \in_array($target, $noClear, true)) {
                    continue;
                }
                $gone[$target] = true;
                if ($specials[$target] >= self::SPECIAL_ROW && $specials[$target] <= self::SPECIAL_COLOR
                    && !$fired[$target] && !\in_array($target, $noTrigger, true)) {
                    $queue[] = $target;
                }
            }
        }
    }

    /**
     * Gravity and refill after a wave: every column keeps the order of its
     * surviving kind and special pairs, and the empty tops draw new kinds from
     * the stream top to bottom with no special.
     *
     * @param list<int> $board
     * @param list<int> $specials
     * @param list<bool> $gone
     */
    private static function settleV2(array &$board, array &$specials, array $gone, int $size, int $kinds, int &$state): void
    {
        for ($cx = 0; $cx < $size; $cx++) {
            $keep = [];
            for ($ry = 0; $ry < $size; $ry++) {
                $idx = $ry * $size + $cx;
                if (!$gone[$idx]) {
                    $keep[] = [$board[$idx], $specials[$idx]];
                }
            }
            $vacant = $size - \count($keep);
            for ($top = 0; $top < $vacant; $top++) {
                $state = self::step($state);
                $board[$top * $size + $cx] = 1 + ($state % $kinds);
                $specials[$top * $size + $cx] = 0;
            }
            for ($ry = $vacant; $ry < $size; $ry++) {
                $board[$ry * $size + $cx] = $keep[$ry - $vacant][0];
                $specials[$ry * $size + $cx] = $keep[$ry - $vacant][1];
            }
        }
    }

    /**
     * The match waves after the first: each wave groups the runs, spawns the
     * deserved specials on the swap cells of the opening wave or the lowest
     * cell otherwise, clears the rest, detonates, counts and settles, until no
     * run is left.
     *
     * @param list<int> $board
     * @param list<int> $specials
     */
    private static function cascadeV2(array &$board, array &$marks, int &$state, int $size, int $kinds, ?int $swapA, ?int $swapB, int &$units, int &$waves, int &$spawned): void
    {
        $cells = $size * $size;
        while (true) {
            $scan = self::findMatchesV2($board, $size, $kinds);
            if ($scan['groups'] === []) {
                break;
            }
            $waves += 1;
            $gone = array_fill(0, $cells, false);
            $spawnCells = [];
            foreach ($scan['groups'] as $group) {
                if ($group['special'] === self::SPECIAL_NONE) {
                    foreach ($group['cells'] as $cell) {
                        $gone[$cell] = true;
                    }
                    continue;
                }
                $spawnCell = $group['cells'][0];
                if ($waves === 1 && \is_int($swapB) && \in_array($swapB, $group['cells'], true)) {
                    $spawnCell = $swapB;
                } elseif ($waves === 1 && \is_int($swapA) && \in_array($swapA, $group['cells'], true)) {
                    $spawnCell = $swapA;
                }
                $marks[$spawnCell] = $group['special'];
                $spawned += 1;
                $spawnCells[] = $spawnCell;
                foreach ($group['cells'] as $cell) {
                    if ($cell !== $spawnCell) {
                        $gone[$cell] = true;
                    }
                }
            }
            self::detonateV2($gone, $marks, $board, $size, [], $spawnCells);
            $cleared = self::countGone($gone);
            if ($cleared === 0) {
                break;
            }
            $units += $cleared * $waves;
            self::settleV2($board, $marks, $gone, $size, $kinds, $state);
        }
    }

    /**
     * @param list<bool> $gone
     */
    private static function countGone(array $gone): int
    {
        $cleared = 0;
        foreach ($gone as $flag) {
            if ($flag) {
                $cleared++;
            }
        }

        return $cleared;
    }

    /**
     * The deterministic reshuffle: sixteen Fisher-Yates passes over the kind and
     * special pairs, the first pass without a run and with a valid move wins,
     * and a stubborn board tries single adjacent swaps before giving up.
     *
     * @param list<int> $board
     * @param list<int> $specials
     */
    private static function reshuffleV2(array &$board, array &$specials, int &$state, int $size, int $kinds): void
    {
        $cells = $size * $size;
        $settled = false;
        for ($attempt = 0; $attempt < 16 && !$settled; $attempt++) {
            for ($i = $cells - 1; $i >= 1; $i--) {
                $state = self::step($state);
                $j = $state % ($i + 1);
                [$board[$i], $board[$j]] = [$board[$j], $board[$i]];
                [$specials[$i], $specials[$j]] = [$specials[$j], $specials[$i]];
            }
            $scan = self::findMatchesV2($board, $size, $kinds);
            if ($scan['groups'] === [] && self::findHintV2($board, $specials, $size, $kinds) !== null) {
                $settled = true;
            }
        }
        if ($settled) {
            return;
        }
        for ($i = 0; $i + 1 < $cells; $i++) {
            if (($i % $size) + 1 >= $size) {
                continue;
            }
            [$board[$i], $board[$i + 1]] = [$board[$i + 1], $board[$i]];
            [$specials[$i], $specials[$i + 1]] = [$specials[$i + 1], $specials[$i]];
            $scan = self::findMatchesV2($board, $size, $kinds);
            if ($scan['groups'] === [] && self::findHintV2($board, $specials, $size, $kinds) !== null) {
                return;
            }
            [$board[$i], $board[$i + 1]] = [$board[$i + 1], $board[$i]];
            [$specials[$i], $specials[$i + 1]] = [$specials[$i + 1], $specials[$i]];
        }
        // Deterministic fallback: rebuild a zero-match playable board while keeping specials in place.
        for ($i = 0; $i < $cells; $i++) {
            $row = intdiv($i, $size);
            $col = $i % $size;
            $leftBlock = $col >= 2 && $board[$i - 1] === $board[$i - 2] ? $board[$i - 1] : 0;
            $upBlock = $row >= 2 && $board[$i - $size] === $board[$i - 2 * $size] ? $board[$i - $size] : 0;
            $state = self::step($state);
            $pick = ($state % $kinds) + 1;
            for ($step = 0; $step < $kinds; $step++) {
                $candidate = (($pick - 1 + $step) % $kinds) + 1;
                if ($candidate !== $leftBlock && $candidate !== $upBlock) {
                    $board[$i] = $candidate;
                    break;
                }
            }
        }
        if (self::findHintV2($board, $specials, $size, $kinds) === null && $size >= 3 && $kinds >= 3) {
            $chosen = $board[0];
            $other = ($chosen % $kinds) + 1;
            $alt = (($chosen + 1) % $kinds) + 1;
            $board[1] = $chosen;
            $board[2] = $other;
            $board[$size] = $other;
            $board[$size + 1] = $alt;
            $board[$size + 2] = $chosen;
            if ($size >= 4 && $board[3] === $other) {
                $board[3] = $alt;
            }
            if ($size >= 4 && $board[$size + 3] === $chosen) {
                $board[$size + 3] = $alt;
            }
            if ($size >= 3 && $board[2 * $size + 2] === $chosen) {
                $board[2 * $size + 2] = $alt;
            }
            if ($size >= 3 && $board[2 * $size] === $other) {
                $board[2 * $size] = $alt;
            }
            if ($size >= 3 && $board[2 * $size + 1] === $alt) {
                $board[2 * $size + 1] = $chosen;
            }
        }
    }

    /**
     * @param list<int> $board
     */
    private static function isValidV2Board(array $board, int $size, int $kinds): bool
    {
        $cells = $size * $size;
        if (!\is_int($size) || $size < 2 || $size > 12
            || !\is_int($kinds) || $kinds < 2 || $kinds > 8
            || !array_is_list($board) || \count($board) !== $cells) {
            return false;
        }
        foreach ($board as $kindOf) {
            if (!\is_int($kindOf) || $kindOf < 1 || $kindOf > $kinds) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<int> $specials
     */
    private static function isValidV2Specials(array $specials, int $size): bool
    {
        $cells = $size * $size;
        if (!array_is_list($specials) || \count($specials) !== $cells) {
            return false;
        }
        foreach ($specials as $mark) {
            if (!\is_int($mark) || $mark < self::SPECIAL_NONE || $mark > self::SPECIAL_COLOR) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<int> $board
     */
    private static function isValidBoard(array $board): bool
    {
        if (!array_is_list($board) || \count($board) !== self::CELLS) {
            return false;
        }
        foreach ($board as $kind) {
            if (!\is_int($kind) || $kind < 1 || $kind > self::KINDS) {
                return false;
            }
        }

        return true;
    }

    /**
     * Marks the runs of one direction: the lines of the board horizontally for
     * a vertical flag of false, the columns vertically for true.
     *
     * @param list<int> $board
     * @param list<bool> $matched
     */
    private static function markLine(array $board, array &$matched, bool $vertical): void
    {
        for ($line = 0; $line < self::SIZE; $line++) {
            $run = 1;
            for ($pos = 1; $pos <= self::SIZE; $pos++) {
                $before = $vertical ? ($pos - 1) * self::SIZE + $line : $line * self::SIZE + ($pos - 1);
                $at = $pos < self::SIZE ? ($vertical ? $pos * self::SIZE + $line : $line * self::SIZE + $pos) : -1;
                if ($at >= 0 && $board[$at] === $board[$before]) {
                    $run++;
                } else {
                    if ($run >= 3) {
                        for ($k = $pos - $run; $k < $pos; $k++) {
                            $matched[$vertical ? $k * self::SIZE + $line : $line * self::SIZE + $k] = true;
                        }
                    }
                    $run = 1;
                }
            }
        }
    }
}
