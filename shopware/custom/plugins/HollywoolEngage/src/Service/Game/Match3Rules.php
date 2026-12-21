<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\GameResult;
use Hollywool\Engage\Service\GameRules;

/**
 * The match three game over the shared rules interface: the numbers keep the
 * clamps of the order, the deal carries the board seed and the play time, and
 * the judgement replays the party over the static engine. The journal is a
 * list of at most 500 moves [a, b, t]: the two swapped cells and the move time
 * in milliseconds from the session start (time last, matching the GameRules
 * and GameSessionService common journal contract); a move that swaps no
 * neighbours or clears no run is ignored and is not an action, and a broken
 * journal answers null. The page stays null until the page of the order C8-B
 * exists, so the registry hides the game from the club list and the page route
 * answers 404.
 */
final class Match3Rules implements GameRules
{
    private const MAX_MOVES = 500;

    private const MAX_SEED = 2147483647;

    public function type(): string
    {
        return 'match3';
    }

    public function page(): ?string
    {
        return 'match3';
    }

    public function defaults(): array
    {
        return ['DurationSeconds' => 60, 'TargetUnits' => 40, 'MinUnits' => 8, 'PointsBest' => 0];
    }

    public function numbers(EngageConfig $config, ?string $salesChannelId): array
    {
        $duration = min(180, max(30, $config->gameInt($this->type(), 'DurationSeconds', $salesChannelId)));
        $target = min(1000, max(1, $config->gameInt($this->type(), 'TargetUnits', $salesChannelId)));
        $minUnits = min($target, max(0, $config->gameInt($this->type(), 'MinUnits', $salesChannelId)));
        $pointsBest = max(0, $config->gameInt($this->type(), 'PointsBest', $salesChannelId));

        return [
            'durationSeconds' => $duration,
            'targetUnits' => $target,
            'minUnits' => $minUnits,
            'pointsBest' => $pointsBest,
            'minSeconds' => 5,
        ];
    }

    public function deal(array $numbers, \Closure $random): array
    {
        return [
            'durationMs' => $numbers['durationSeconds'] * 1000,
            'seed' => max(1, min(self::MAX_SEED, (int) $random(1, self::MAX_SEED))),
        ];
    }

    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult
    {
        $seed = $deal['seed'] ?? null;
        $durationMs = $deal['durationMs'] ?? null;
        if (!\is_int($seed) || $seed < 1 || $seed > self::MAX_SEED
            || !\is_int($durationMs) || $durationMs < 0) {
            return null;
        }
        if (!array_is_list($journal) || \count($journal) > self::MAX_MOVES) {
            return null;
        }
        $previousTime = 0;
        foreach ($journal as $move) {
            if (!\is_array($move) || !array_is_list($move) || \count($move) !== 3) {
                return null;
            }
            foreach ($move as $value) {
                if (!\is_int($value)) {
                    return null;
                }
            }
            if ($move[0] < 0 || $move[0] >= Match3Engine::SIZE * Match3Engine::SIZE
                || $move[1] < 0 || $move[1] >= Match3Engine::SIZE * Match3Engine::SIZE
                || $move[2] < 0 || $move[2] > $durationMs || $move[2] < $previousTime) {
                return null;
            }
            $previousTime = $move[2];
        }
        $generated = Match3Engine::generate($seed);
        $board = $generated['board'];
        $state = $generated['state'];
        $valid = 0;
        $units = 0;
        $cascades = 0;
        $best = 0;
        foreach ($journal as $move) {
            $played = Match3Engine::play($board, $state, $move[0], $move[1]);
            if ($played === null) {
                continue;
            }
            $board = $played['board'];
            $state = $played['state'];
            $valid++;
            $units += $played['units'];
            $cascades += $played['cascades'];
            $best = max($best, $played['units']);
        }
        $target = max(1, $numbers['targetUnits']);
        $pointsBest = max(0, $numbers['pointsBest']);
        $units = min($units, $target);
        $points = 0;
        if ($units >= $numbers['minUnits']) {
            if ($units >= $target) {
                $points = $pointsBest;
            } else {
                $points = intdiv($pointsBest, $target) * $units
                    + intdiv((2 * ($pointsBest % $target) * $units + $target), 2 * $target);
            }
        }

        return new GameResult($points, \count($journal), [
            'valid' => $valid,
            'units' => $units,
            'cascades' => $cascades,
            'best' => $best,
        ]);
    }
}
