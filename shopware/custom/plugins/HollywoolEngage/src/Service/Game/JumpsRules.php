<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\GameResult;
use Hollywool\Engage\Service\GameRules;

/**
 * Runner game rules: the server deals a schedule of ground barriers and overhead
 * shelves with bonus stars, then replays the player's jump timestamps to count
 * cleared obstacles, stars and points.
 */
final class JumpsRules implements GameRules
{
    public function type(): string
    {
        return 'jumps';
    }

    public function page(): ?string
    {
        return 'jumps';
    }

    public function defaults(): array
    {
        return [
            'DurationSeconds' => 40,
            'JumpMs' => 700,
            'MinGapMs' => 900,
            'MaxGapMs' => 1600,
            'OverhangShare' => 30,
            'StarShare' => 40,
            'TargetUnits' => 24,
            'MinCleared' => 5,
            'PointsBest' => 0,
        ];
    }

    public function numbers(EngageConfig $config, ?string $salesChannelId): array
    {
        $type = $this->type();
        $minGapMs = min(2000, max(400, $config->gameInt($type, 'MinGapMs', $salesChannelId)));
        $maxGapMs = min(2500, max(400, $config->gameInt($type, 'MaxGapMs', $salesChannelId)));
        if ($maxGapMs <= $minGapMs) {
            $maxGapMs = $minGapMs + 100;
        }
        $targetUnits = min(1000, max(1, $config->gameInt($type, 'TargetUnits', $salesChannelId)));

        return [
            'durationSeconds' => min(120, max(20, $config->gameInt($type, 'DurationSeconds', $salesChannelId))),
            'jumpMs' => min(1200, max(300, $config->gameInt($type, 'JumpMs', $salesChannelId))),
            'minGapMs' => $minGapMs,
            'maxGapMs' => $maxGapMs,
            'overhangShare' => min(60, max(0, $config->gameInt($type, 'OverhangShare', $salesChannelId))),
            'starShare' => min(100, max(0, $config->gameInt($type, 'StarShare', $salesChannelId))),
            'targetUnits' => $targetUnits,
            'minCleared' => min($targetUnits, max(0, $config->gameInt($type, 'MinCleared', $salesChannelId))),
            'pointsBest' => max(0, $config->gameInt($type, 'PointsBest', $salesChannelId)),
            'minSeconds' => 3,
        ];
    }

    public function deal(array $numbers, \Closure $random): array
    {
        if (($numbers['legacyJumps'] ?? false) !== true) {
            return VerticalJumps::deal($random(0, 0x7fffffff), (int) ($numbers['levelId'] ?? 1), $numbers['durationSeconds'] * 1000);
        }
        $durationMs = $numbers['durationSeconds'] * 1000;
        $minGapMs = $numbers['minGapMs'];
        $maxGapMs = $numbers['maxGapMs'];
        $overhangShare = $numbers['overhangShare'];
        $starShare = $numbers['starShare'];
        $obstacles = [];
        $t = 1500 + $random(0, $maxGapMs - $minGapMs);

        while ($t <= $durationMs) {
            $kind = $random(1, 100) <= $overhangShare ? 1 : 0;
            $star = $kind === 0 && $random(1, 100) <= $starShare ? 1 : 0;
            $obstacles[] = ['t' => $t, 'kind' => $kind, 'star' => $star];
            $t += $random($minGapMs, $maxGapMs);
        }

        return [
            'durationMs' => $durationMs,
            'jumpMs' => $numbers['jumpMs'],
            'obstacles' => $obstacles,
        ];
    }

    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult
    {
        if (($deal['rulesVersion'] ?? null) === 2) {
            return VerticalJumps::judge($deal, $journal, $elapsedMs, $numbers);
        }
        $obstacles = $deal['obstacles'] ?? null;
        $durationMs = $deal['durationMs'] ?? null;
        $jumpMs = $deal['jumpMs'] ?? null;
        if (!\is_array($obstacles) || !\is_int($durationMs) || !\is_int($jumpMs) || $durationMs <= 0 || $jumpMs <= 0) {
            return null;
        }
        if (!array_is_list($journal) || \count($journal) > 500) {
            return null;
        }

        $acceptedJumps = [];
        $airUntil = -1;
        $prevRawT = -1;
        foreach ($journal as $move) {
            if (!\is_array($move) || !array_is_list($move) || \count($move) !== 1) {
                return null;
            }
            $t = $move[0];
            if (!\is_int($t) || $t < 0 || $t > $durationMs || $t < $prevRawT) {
                return null;
            }
            $prevRawT = $t;
            if ($t <= $airUntil) {
                continue;
            }
            $airUntil = $t + $jumpMs;
            $acceptedJumps[] = [$t, $airUntil];
        }

        $cleared = 0;
        $stars = 0;
        $hit = 0;
        $limitMs = min($durationMs, $elapsedMs);
        $runMs = $limitMs;
        $jumpIndex = 0;
        $jumpCount = \count($acceptedJumps);

        foreach ($obstacles as $obstacle) {
            if (!\is_array($obstacle) || !\is_int($obstacle['t'] ?? null) || !\is_int($obstacle['kind'] ?? null)) {
                return null;
            }
            $obsT = $obstacle['t'];
            $kind = $obstacle['kind'];
            $star = (int) ($obstacle['star'] ?? 0);
            if ($obsT > $limitMs) {
                continue;
            }

            while ($jumpIndex < $jumpCount && $acceptedJumps[$jumpIndex][1] < $obsT) {
                $jumpIndex++;
            }
            $inAir = $jumpIndex < $jumpCount
                && $obsT >= $acceptedJumps[$jumpIndex][0]
                && $obsT <= $acceptedJumps[$jumpIndex][1];
            $passed = $kind === 0 ? $inAir : !$inAir;

            if (!$passed) {
                $hit = 1;
                $runMs = $obsT;
                break;
            }
            $cleared++;
            if ($kind === 0 && $star === 1) {
                $stars++;
            }
        }

        $units = $cleared + 2 * $stars;
        $pointsBest = max(0, (int) ($numbers['pointsBest'] ?? 0));
        $targetUnits = max(1, (int) ($numbers['targetUnits'] ?? 1));
        $minCleared = max(0, (int) ($numbers['minCleared'] ?? 0));
        if ($cleared < $minCleared || $pointsBest <= 0) {
            $points = 0;
        } elseif ($units >= $targetUnits) {
            $points = $pointsBest;
        } else {
            $points = intdiv($pointsBest, $targetUnits) * $units
                + intdiv(2 * ($pointsBest % $targetUnits) * $units + $targetUnits, 2 * $targetUnits);
        }

        return new GameResult($points, \count($journal), [
            'cleared' => $cleared,
            'stars' => $stars,
            'hit' => $hit,
            'units' => $units,
            'runMs' => $runMs,
        ]);
    }
}
