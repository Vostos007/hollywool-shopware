<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\GameResult;
use Hollywool\Engage\Service\GameRules;

/**
 * The basket catch game over the shared rules interface: the numbers keep the
 * catch clamps, the deal carries the item schedule, the basket geometry and the
 * basket speed, and the judgement replays the party over the move journal. The
 * field is 1000 units wide and the basket starts in the centre at 500.
 *
 * The journal is a list of at most 3000 moves, a move is a list of two integers
 * [x, t]: the basket centre in field units and milliseconds from the party start.
 * The first move is always [500, 0]. The judgement checks structure, time bounds
 * and the basket speed between neighbours.
 */
final class CatchRules implements GameRules
{
    private const FIRST_ITEM_MS = 1500;
    private const SPREAD_PERCENT = 30;
    private const X_MIN = 60;
    private const X_MAX = 940;
    private const MAX_MOVES = 3000;
    private const BALL = 0;
    private const KNOT = 1;
    private const GOLDEN = 2;
    private const UNITS_BALL = 1;
    private const UNITS_GOLDEN = 3;
    private const UNITS_KNOT = -2;
    private const COMBO_BONUS_EVERY = 5;

    public function type(): string
    {
        return 'catch';
    }

    public function page(): ?string
    {
        return 'catch';
    }

    public function defaults(): array
    {
        return [
            'DurationSeconds' => 45,
            'ItemGapMs' => 900,
            'BasketHalfWidth' => 90,
            'MaxSpeedPerSec' => 1500,
            'GoldenShare' => 10,
            'KnotShare' => 25,
            'TargetUnits' => 20,
            'MinUnits' => 5,
            'PointsBest' => 0,
        ];
    }

    public function numbers(EngageConfig $config, ?string $salesChannelId): array
    {
        $duration = min(120, max(20, $config->gameInt($this->type(), 'DurationSeconds', $salesChannelId)));
        $targetUnits = min(1000, max(1, $config->gameInt($this->type(), 'TargetUnits', $salesChannelId)));

        return [
            'durationSeconds' => $duration,
            'itemGapMs' => min(2000, max(400, $config->gameInt($this->type(), 'ItemGapMs', $salesChannelId))),
            'basketHalfWidth' => min(200, max(40, $config->gameInt($this->type(), 'BasketHalfWidth', $salesChannelId))),
            'maxSpeedPerSec' => min(3000, max(400, $config->gameInt($this->type(), 'MaxSpeedPerSec', $salesChannelId))),
            'goldenShare' => min(30, max(0, $config->gameInt($this->type(), 'GoldenShare', $salesChannelId))),
            'knotShare' => min(50, max(0, $config->gameInt($this->type(), 'KnotShare', $salesChannelId))),
            'targetUnits' => $targetUnits,
            'minUnits' => min($targetUnits, max(0, $config->gameInt($this->type(), 'MinUnits', $salesChannelId))),
            'pointsBest' => max(0, $config->gameInt($this->type(), 'PointsBest', $salesChannelId)),
            'minSeconds' => (int) ceil($duration),
        ];
    }

    /**
     * The item schedule of a new session: every item carries its fall time in
     * milliseconds, its field x, its kind (0 ball, 1 dark knot, 2 golden ball)
     * and its wave 1..5 (the later the fall, the faster the wool drops; the
     * judgement never reads the wave, so old deals without it stay replayable).
     * The first item never falls before 1500 ms, the gap between items
     * is ItemGapMs with a random spread of plus or minus 30 percent and every
     * random number comes from the handed in closure only.
     */
    public function deal(array $numbers, \Closure $random): array
    {
        $durationMs = $numbers['durationSeconds'] * 1000;
        $gap = $numbers['itemGapMs'];
        $waveSpan = max(1, $durationMs - self::FIRST_ITEM_MS);
        $items = [];
        $t = self::FIRST_ITEM_MS + $random(0, $gap);
        while ($t < $durationMs) {
            $items[] = [
                't' => $t,
                'x' => $random(self::X_MIN, self::X_MAX),
                'k' => $this->kindOf((int) $numbers['goldenShare'], (int) $numbers['knotShare'], $random),
                'w' => min(5, 1 + intdiv(max(0, $t - self::FIRST_ITEM_MS) * 5, $waveSpan)),
            ];
            $t += (int) round($gap * (100 + $random(-self::SPREAD_PERCENT, self::SPREAD_PERCENT)) / 100);
        }

        return [
            'durationMs' => $durationMs,
            'basketHalfWidth' => $numbers['basketHalfWidth'],
            'maxSpeedPerSec' => $numbers['maxSpeedPerSec'],
            'targetUnits' => $numbers['targetUnits'],
            'waveCount' => 5,
            'items' => $items,
        ];
    }

    /**
     * Replays the party over the stored deal and the move journal. The basket
     * position at an item time is the x of the last move whose time is not
     * above the item time; the item is caught when the distance between the
     * item x and the basket x stays within the basket half width. Null on any
     * broken journal: a non list, more than 3000 moves, a move of another
     * shape, an x out of the field or a neighbour move pair faster than the
     * dealt basket speed.
     */
    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult
    {
        $halfWidth = (int) ($deal['basketHalfWidth'] ?? $numbers['basketHalfWidth'] ?? 0);
        $speed = (int) ($deal['maxSpeedPerSec'] ?? $numbers['maxSpeedPerSec'] ?? 0);
        $items = $deal['items'] ?? [];
        if (!\is_array($items)) {
            return null;
        }
        if (!array_is_list($journal) || $journal === [] || \count($journal) > self::MAX_MOVES) {
            return null;
        }
        $moves = [];
        foreach ($journal as $move) {
            if (!\is_array($move) || !array_is_list($move) || \count($move) !== 2
                || !\is_int($move[0]) || !\is_int($move[1])) {
                return null;
            }
            if ($move[0] < 0 || $move[0] > 1000 || $move[1] < 0 || $move[1] > $deal['durationMs']) {
                return null;
            }
            if ($moves === []) {
                if ($move !== [500, 0]) {
                    return null;
                }
            } else {
                $previous = $moves[\count($moves) - 1];
                if ($move[1] - $previous[1] < 16) {
                    return null;
                }
                $allowed = max(1, (int) round($speed * ($move[1] - $previous[1]) / 1000));
                if (\abs($move[0] - $previous[0]) > $allowed) {
                    return null;
                }
            }
            $moves[] = $move;
        }

        $caught = 0;
        $golden = 0;
        $knots = 0;
        $units = 0;
        $combo = 0;
        $bestCombo = 0;
        $moveIndex = 0;
        $moveCount = \count($moves);
        $basketX = null;
        foreach ($items as $item) {
            if (!\is_array($item)) {
                return null;
            }
            $t = (int) ($item['t'] ?? 0);
            while ($moveIndex < $moveCount && $moves[$moveIndex][1] <= $t) {
                $basketX = $moves[$moveIndex][0];
                $moveIndex++;
            }
            if ($basketX === null) {
                continue;
            }
            $x = (int) ($item['x'] ?? 0);
            if (\abs($x - $basketX) > $halfWidth) {
                continue;
            }
            $kind = (int) ($item['k'] ?? self::BALL);
            if ($kind === self::KNOT) {
                $knots++;
                $units += self::UNITS_KNOT;
                $combo = 0;
            } elseif ($kind === self::GOLDEN) {
                $golden++;
                $units += self::UNITS_GOLDEN;
                $combo++;
            } else {
                $caught++;
                $units += self::UNITS_BALL;
                $combo++;
            }
            if ($kind !== self::KNOT && $combo % self::COMBO_BONUS_EVERY === 0) {
                $units += 1;
            }
            if ($combo > $bestCombo) {
                $bestCombo = $combo;
            }
        }
        if ($units < 0) {
            $units = 0;
        }
        $targetUnits = max(1, (int) ($numbers['targetUnits'] ?? 1));
        $units = min($units, $targetUnits);
        $minUnits = max(0, (int) ($numbers['minUnits'] ?? 0));
        $pointsBest = max(0, (int) ($numbers['pointsBest'] ?? 0));
        if ($units < $minUnits) {
            $points = 0;
        } elseif ($units >= $targetUnits) {
            $points = $pointsBest;
        } else {
            $points = intdiv($pointsBest, $targetUnits) * $units
                + intdiv((2 * ($pointsBest % $targetUnits) * $units + $targetUnits), 2 * $targetUnits);
        }

        return new GameResult($points, $moveCount, [
            'caught' => $caught,
            'golden' => $golden,
            'knots' => $knots,
            'bestCombo' => $bestCombo,
            'units' => $units,
        ]);
    }

    /** The kind of one item: golden takes its share of the roll, the dark
     * knot the next share, everything else is an ordinary ball. */
    private function kindOf(int $goldenShare, int $knotShare, \Closure $random): int
    {
        $roll = $random(1, 100);
        if ($roll <= $goldenShare) {
            return self::GOLDEN;
        }
        if ($roll <= $goldenShare + $knotShare) {
            return self::KNOT;
        }

        return self::BALL;
    }
}
