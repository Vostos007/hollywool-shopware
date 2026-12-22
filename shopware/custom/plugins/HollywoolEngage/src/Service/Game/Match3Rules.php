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
 *
 * Version two deals carry rulesVersion 2 with one of the 25 handcrafted
 * levels: board size, kinds, move budget, unit target, star thresholds and a
 * one piece stock of each booster. The v2 journal adds booster ops: [-1, cell,
 * t] spends the hammer, [-2, 0, t] the shuffle, [-3, 0, t] grants five extra
 * moves; the v2 judge replays the party over the v2 engine, counts the stars
 * against the deal thresholds and clamps the units to the target of the
 * numbers. A level outside 1..25 clamps to the nearest level at deal time; a
 * v2 journal that uses a booster twice or beyond the move budget answers
 * null. Deals without rulesVersion keep the v1 shape and the v1 judgement.
 */
final class Match3Rules implements GameRules
{
    private const MAX_MOVES = 500;

    private const MAX_SEED = 2147483647;

    private const EXTRA_MOVES_GRANT = 5;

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
        $levelId = max(1, min(Match3Engine::LEVEL_COUNT, (int) ($numbers['levelId'] ?? 1)));
        $cfg = Match3Engine::levelConfig($levelId);

        return [
            'rulesVersion' => 2,
            'levelId' => $cfg['id'],
            'size' => $cfg['size'],
            'kinds' => $cfg['kinds'],
            'movesLimit' => $cfg['moves'],
            'targetUnits' => $cfg['targetUnits'],
            'stars' => $cfg['stars'],
            'boosters' => $cfg['boosters'],
            'durationMs' => $numbers['durationSeconds'] * 1000,
            'seed' => max(1, min(self::MAX_SEED, (int) $random(1, self::MAX_SEED))),
        ];
    }

    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult
    {
        if (($deal['rulesVersion'] ?? 1) === 2) {
            return $this->judgeV2($deal, $journal, $numbers);
        }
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

    /**
     * The v2 judgement: the deal sheet and the booster stock are rechecked
     * against the level table, the journal is validated in the v2 op shape,
     * the party is replayed over generateV2/playV2/applyBoosterV2, and the
     * stats carry the level, the stars and the booster count. A journal that
     * spends a booster it no longer owns, steps past the move budget or uses
     * an unknown negative op code answers null.
     *
     * @param array<string, mixed> $deal
     * @param array<int, mixed> $journal
     * @param array<string, int|string> $numbers
     */
    private function judgeV2(array $deal, array $journal, array $numbers): ?GameResult
    {
        $levelId = $deal['levelId'] ?? null;
        $size = $deal['size'] ?? null;
        $kinds = $deal['kinds'] ?? null;
        $movesLimit = $deal['movesLimit'] ?? null;
        $seed = $deal['seed'] ?? null;
        $durationMs = $deal['durationMs'] ?? null;
        if (!\is_int($levelId) || $levelId < 1 || $levelId > Match3Engine::LEVEL_COUNT
            || !\is_int($size) || !\is_int($kinds) || !\is_int($movesLimit)
            || !\is_int($seed) || $seed < 1 || $seed > self::MAX_SEED
            || !\is_int($durationMs) || $durationMs < 0) {
            return null;
        }
        try {
            $cfg = Match3Engine::levelConfig($levelId);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if ($cfg['size'] !== $size || $cfg['kinds'] !== $kinds || $cfg['moves'] !== $movesLimit
            || ($deal['targetUnits'] ?? null) !== $cfg['targetUnits']
            || ($deal['stars'] ?? null) !== $cfg['stars']
            || ($deal['boosters'] ?? null) !== $cfg['boosters']) {
            return null;
        }
        if (!array_is_list($journal) || \count($journal) > self::MAX_MOVES) {
            return null;
        }
        $cells = $size * $size;
        $lastMs = 0;
        foreach ($journal as $entry) {
            if (!\is_array($entry) || !array_is_list($entry) || \count($entry) !== 3) {
                return null;
            }
            foreach ($entry as $value) {
                if (!\is_int($value)) {
                    return null;
                }
            }
            $stamp = $entry[2];
            if ($stamp < 0 || $stamp > $durationMs || $stamp < $lastMs) {
                return null;
            }
            $lastMs = $stamp;
        }

        $generated = Match3Engine::generateV2($seed, $levelId);
        $board = $generated['board'];
        $specials = $generated['specials'];
        $state = $generated['state'];
        $movesAllowed = $movesLimit;
        $movesUsed = 0;
        $boostersLeft = $cfg['boosters'];
        $boostersUsed = 0;
        $valid = 0;
        $units = 0;
        $cascades = 0;
        $best = 0;
        foreach ($journal as $entry) {
            $op = $entry[0];
            $arg = $entry[1];
            if ($op >= 0) {
                if ($op >= $cells || $arg < 0 || $arg >= $cells) {
                    return null;
                }
                if ($movesUsed >= $movesAllowed) {
                    return null;
                }
                $played = Match3Engine::playV2($board, $specials, $state, $size, $kinds, $op, $arg);
                if ($played !== null) {
                    $board = $played['board'];
                    $specials = $played['specials'];
                    $state = $played['state'];
                    $movesUsed++;
                    $valid++;
                    $units += $played['units'];
                    $cascades += $played['cascades'];
                    $best = max($best, $played['units']);
                }
                continue;
            }
            if ($op === -1) {
                if (($boostersLeft['hammer'] ?? 0) <= 0 || $arg < 0 || $arg >= $cells) {
                    return null;
                }
                $boostersLeft['hammer']--;
                $boostersUsed++;
                $smashed = Match3Engine::applyBoosterV2($board, $specials, $state, $size, $kinds, 'hammer', $arg);
                if ($smashed !== null) {
                    $board = $smashed['board'];
                    $specials = $smashed['specials'];
                    $state = $smashed['state'];
                    $units += $smashed['units'];
                    $cascades += $smashed['cascades'];
                    $best = max($best, $smashed['units']);
                }
                continue;
            }
            if ($op === -2) {
                if (($boostersLeft['shuffle'] ?? 0) <= 0 || $arg !== 0) {
                    return null;
                }
                $boostersLeft['shuffle']--;
                $boostersUsed++;
                $mixed = Match3Engine::applyBoosterV2($board, $specials, $state, $size, $kinds, 'shuffle', -1);
                if ($mixed !== null) {
                    $board = $mixed['board'];
                    $specials = $mixed['specials'];
                    $state = $mixed['state'];
                }
                continue;
            }
            if ($op !== -3) {
                return null;
            }
            if (($boostersLeft['extraMoves'] ?? 0) <= 0 || $arg !== 0) {
                return null;
            }
            $boostersLeft['extraMoves']--;
            $boostersUsed++;
            $movesAllowed += self::EXTRA_MOVES_GRANT;
        }

        $starCount = 0;
        foreach ($cfg['stars'] as $threshold) {
            if ($units >= $threshold) {
                $starCount++;
            }
        }
        $target = max(1, $numbers['targetUnits']);
        $pointsBest = max(0, $numbers['pointsBest']);
        $cappedUnits = min($units, $target);
        $points = 0;
        if ($cappedUnits >= $numbers['minUnits']) {
            if ($cappedUnits >= $target) {
                $points = $pointsBest;
            } else {
                $points = intdiv($pointsBest, $target) * $cappedUnits
                    + intdiv((2 * ($pointsBest % $target) * $cappedUnits + $target), 2 * $target);
            }
        }

        return new GameResult($points, \count($journal), [
            'valid' => $valid,
            'units' => $cappedUnits,
            'cascades' => $cascades,
            'best' => $best,
            'levelId' => $levelId,
            'stars' => $starCount,
            'boostersUsed' => $boostersUsed,
        ]);
    }
}
