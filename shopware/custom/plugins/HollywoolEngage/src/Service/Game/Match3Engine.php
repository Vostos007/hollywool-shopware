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

    private const CELLS = self::SIZE * self::SIZE;

    private const MAX_SEED = 2147483647;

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
