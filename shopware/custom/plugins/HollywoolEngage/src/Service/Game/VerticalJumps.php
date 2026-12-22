<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

use Hollywool\Engage\Service\GameResult;

/** Fixed-step server simulation for version 2 jumps sessions. */
final class VerticalJumps
{
    private const STEP_MS = 20;
    private const SPEED = 2000;
    private const MAX_MOVES = 500;

    /** @return array<string, mixed> */
    public static function deal(int $seed, int $level, int $durationMs): array
    {
        $level = max(1, min(5, $level));
        $state = $seed & 0x7fffffff;
        $next = static function (int $max) use (&$state): int {
            $state = (int) (($state * 1103515245 + 12345) & 0x7fffffff);
            return intdiv($state, 65536) % $max;
        };
        $targetHeight = 3000 + $level * 450;
        $platforms = [['x' => 500, 'y' => 0, 'kind' => 0, 'button' => 0, 'phase' => 0]];
        $direction = $next(2) === 0 ? -1 : 1;
        $x = 500;
        for ($i = 1; $i <= intdiv($targetHeight, 150) + 2; ++$i) {
            $x += $direction * (($i === 1 ? 230 : ($level === 1 ? 100 : 85)) + $next(45));
            if ($x < 165 || $x > 835) {
                $edge = $x < 165 ? 165 : 835;
                $x = $level === 1 ? $edge : 2 * $edge - $x;
                $direction = -$direction;
            }
            $kind = $next(5);
            $below = $platforms[$i - 1]['kind'];
            // On the highest levels a normal bounce cannot skip a broken shelf.
            if ($kind === 2 && ($below === 2 || ($level >= 4 && $below < 3))) {
                $kind = 0;
            }
            $platforms[] = [
                'x' => $x,
                'y' => $i * 150,
                'kind' => $kind,
                'button' => $next(4) === 0 ? 1 : 0,
                'phase' => $next(120),
            ];
        }
        return [
            'rulesVersion' => 2,
            'levelId' => $level,
            'seed' => $seed,
            'durationMs' => $durationMs,
            'targetHeight' => $targetHeight,
            'bounceVelocity' => 37 - $level,
            'platforms' => $platforms,
        ];
    }

    /** @param array<string, mixed> $deal @param list<mixed> $journal @param array<string, mixed> $numbers */
    public static function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult
    {
        $duration = $deal['durationMs'] ?? null;
        $platforms = $deal['platforms'] ?? null;
        $target = $deal['targetHeight'] ?? null;
        $bounce = $deal['bounceVelocity'] ?? null;
        if (($deal['rulesVersion'] ?? null) !== 2 || !is_int($duration) || $duration <= 0
            || !is_int($target) || $target <= 0 || !is_int($bounce) || $bounce < 1 || !is_array($platforms) || !array_is_list($platforms)
            || count($platforms) < 2 || $elapsedMs < 0 || !array_is_list($journal)
            || $journal === [] || count($journal) > self::MAX_MOVES || $journal[0] !== [500, 0]) {
            return null;
        }
        foreach ($platforms as $platform) {
            if (!is_array($platform) || !is_int($platform['x'] ?? null) || !is_int($platform['y'] ?? null)
                || !is_int($platform['kind'] ?? null) || !is_int($platform['button'] ?? null)
                || !is_int($platform['phase'] ?? null)) {
                return null;
            }
        }
        $previous = null;
        foreach ($journal as $move) {
            if (!is_array($move) || !array_is_list($move) || count($move) !== 2
                || !is_int($move[0]) || !is_int($move[1]) || $move[0] < 0 || $move[0] > 1000
                || $move[1] < 0 || $move[1] > min($elapsedMs, $duration)) {
                return null;
            }
            if ($previous !== null && ($move[1] <= $previous[1]
                || abs($move[0] - $previous[0]) * 1000 > self::SPEED * ($move[1] - $previous[1]))) {
                return null;
            }
            $previous = $move;
        }
        $x = 500;
        $y = 0;
        $velocity = $bounce;
        $highest = 0;
        $cleared = 0;
        $stars = 0;
        $hit = 0;
        $won = 0;
        $visited = [];
        $broken = [];
        $moveIndex = 1;
        $runMs = 0;
        $limit = min($duration, $elapsedMs);
        for ($t = self::STEP_MS; $t <= $limit; $t += self::STEP_MS) {
            while (isset($journal[$moveIndex]) && $journal[$moveIndex][1] <= $t) {
                $x = $journal[$moveIndex][0];
                ++$moveIndex;
            }
            $previousY = $y;
            $y += $velocity;
            $velocity -= 2;
            if ($velocity < 0) {
                foreach (array_reverse($platforms, true) as $index => $platform) {
                    if (isset($broken[$index]) || $previousY < $platform['y'] || $y > $platform['y']) {
                        continue;
                    }
                    $platformX = $platform['x'];
                    if ($platform['kind'] === 1) {
                        $phase = (intdiv($t, self::STEP_MS) + $platform['phase']) % 120;
                        $platformX += $phase < 60 ? $phase - 30 : 90 - $phase;
                    }
                    if (abs($x - $platformX) > 130) {
                        continue;
                    }
                    $y = $platform['y'];
                    $velocity = $platform['kind'] === 3 ? $bounce + 10 : ($platform['kind'] === 4 ? $bounce + 6 : $bounce);
                    if ($platform['kind'] === 2) {
                        $broken[$index] = true;
                    }
                    if (!isset($visited[$index]) && $index > 0) {
                        $visited[$index] = true;
                        ++$cleared;
                        $stars += $platform['button'];
                    }
                    break;
                }
            }
            $highest = max($highest, $y);
            $runMs = $t;
            if ($highest >= $target) {
                $won = 1;
                break;
            }
            if ($y < $highest - 900 || $y < -150) {
                $hit = 1;
                break;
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
        return new GameResult($points, count($journal), [
            'cleared' => $cleared, 'stars' => $stars, 'hit' => $hit, 'units' => $units,
            'runMs' => $runMs, 'height' => $highest, 'won' => $won,
        ]);
    }
}
