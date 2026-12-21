<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * Pure pairs game rules, no database and no configuration: the deal, the party
 * replay over a move journal and the score. The journal replay validates the
 * structure and the card indices; the wall clock of the moves belongs to the
 * service, because only it knows when the session started.
 */
final class PairsRules
{
    /**
     * Pair numbers by position: every number of a cardCount/2 deck exactly twice,
     * Fisher and Yates order. The random substitute has the signature
     * fn (int $min, int $max): int and stands in for random_int in the tests.
     *
     * @return list<int>
     */
    public static function deal(int $cardCount, ?\Closure $random = null): array
    {
        $pairs = intdiv($cardCount, 2);
        $deck = [];
        for ($pair = 0; $pair < $pairs; $pair++) {
            $deck[] = $pair;
            $deck[] = $pair;
        }
        $pick = $random ?? static fn (int $min, int $max): int => random_int($min, $max);
        for ($i = \count($deck) - 1; $i >= 1; $i--) {
            $j = $pick(0, $i);
            [$deck[$i], $deck[$j]] = [$deck[$j], $deck[$i]];
        }

        return $deck;
    }

    /**
     * Replays the party over the stored deal. The journal is a list of moves, a move
     * is a list of three integers [a, b, t]: two positions and the move time in
     * milliseconds. A move removes two cards when both are still in play and carry
     * the same pair number. Null on any broken journal without the time rules: the
     * structure, the ranges and the 1000 move cap; the service checks the times.
     *
     * @param list<mixed> $journal
     *
     * @return array{matched: int, moves: int}|null
     */
    public static function simulate(array $deck, array $journal): ?array
    {
        if (!array_is_list($journal) || \count($journal) > 1000) {
            return null;
        }
        $cardCount = \count($deck);
        $inPlay = array_fill(0, $cardCount, true);
        $matched = 0;
        foreach ($journal as $move) {
            if (!\is_array($move) || !array_is_list($move) || \count($move) !== 3) {
                return null;
            }
            foreach ($move as $value) {
                if (!\is_int($value)) {
                    return null;
                }
            }
            $a = $move[0];
            $b = $move[1];
            if ($a < 0 || $a >= $cardCount || $b < 0 || $b >= $cardCount || $a === $b) {
                return null;
            }
            if ($inPlay[$a] && $inPlay[$b] && $deck[$a] === $deck[$b]) {
                $inPlay[$a] = false;
                $inPlay[$b] = false;
                $matched++;
            }
        }

        return ['matched' => $matched, 'moves' => \count($journal)];
    }

    /**
     * Points of a full party, only the move count decides: best at pairs moves or
     * fewer, worst at double pairs or more, linear between, never above best and
     * never below worst. Best 0 or a worst above best keep the whole game at 0.
     */
    public static function score(int $moves, int $pairs, int $best, int $worst): int
    {
        if ($best <= 0 || $worst > $best) {
            return 0;
        }
        if ($moves <= $pairs) {
            return $best;
        }
        if ($moves >= 2 * $pairs) {
            return $worst;
        }
        $points = $best - (int) round(($best - $worst) * ($moves - $pairs) / $pairs);

        return max($worst, min($best, $points));
    }
}
