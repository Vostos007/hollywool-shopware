<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * Pure pairs game rules, no database and no configuration: the level table,
 * the deal, the party replay over a move journal and the score. The journal
 * replay validates the structure and the card indices; the wall clock of the
 * moves belongs to the service, because only it knows when the session started.
 *
 * Version two deals play over the opening journal: a move is [card, t], every
 * opening of a closed card in order, and the replay pairs the openings two by
 * two into attempts. The card indices are the stable deal positions and never
 * depend on the column count of the client grid, so a phone in portrait and a
 * desktop in landscape write the same journal for the same party.
 */
final class PairsRules
{
    /** The handcrafted level ladder: the grid grows from 4x3 over 4x4 to 5x4,
     * then the preview shortens from 3250 ms towards 1800 ms and the fifth
     * level adds the error limit. */
    private const LEVELS = [
        1 => ['cards' => 12, 'showMs' => 3250, 'errorLimit' => 0],
        2 => ['cards' => 16, 'showMs' => 2750, 'errorLimit' => 0],
        3 => ['cards' => 20, 'showMs' => 2250, 'errorLimit' => 0],
        4 => ['cards' => 20, 'showMs' => 2000, 'errorLimit' => 0],
        5 => ['cards' => 20, 'showMs' => 1800, 'errorLimit' => 7],
    ];

    public const LEVEL_COUNT = 5;

    /**
     * The level sheet of one level: id, cards, showMs and errorLimit. A level
     * outside 1..LEVEL_COUNT clamps to the nearest level of the ladder, so a
     * stored deal of an older rules version keeps a valid sheet.
     *
     * @return array{id: int, cards: int, showMs: int, errorLimit: int}
     */
    public static function levelConfig(int $levelId): array
    {
        $id = max(1, min(self::LEVEL_COUNT, $levelId));

        return ['id' => $id] + self::LEVELS[$id];
    }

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
     * Replays the v2 party over the stored deal: the journal is a list of
     * openings, a move is a list of two integers [card, t], the index of a
     * closed card and the opening time in milliseconds. Openings pair up two
     * by two into attempts: two equal pair numbers remove both cards, two
     * different numbers close both again and count one error. Null on any
     * broken journal: a non list, more than 1000 openings, a move of another
     * shape, a card outside the deck or an opening of a card that is open or
     * already found; the service checks the times.
     *
     * @param list<mixed> $journal
     *
     * @return array{matched: int, errors: int, moves: int}|null
     */
    public static function simulateOpenings(array $deck, array $journal): ?array
    {
        if (!array_is_list($journal) || \count($journal) > 1000) {
            return null;
        }
        $cardCount = \count($deck);
        $state = array_fill(0, $cardCount, 0);
        $matched = 0;
        $errors = 0;
        $moves = 0;
        $open = -1;
        foreach ($journal as $move) {
            if (!\is_array($move) || !array_is_list($move) || \count($move) !== 2) {
                return null;
            }
            if (!\is_int($move[0]) || !\is_int($move[1])) {
                return null;
            }
            $card = $move[0];
            if ($card < 0 || $card >= $cardCount) {
                return null;
            }
            if ($state[$card] !== 0) {
                return null;
            }
            if ($open === -1) {
                $state[$card] = 1;
                $open = $card;
                continue;
            }
            $moves++;
            if ($deck[$open] === $deck[$card]) {
                $state[$open] = 2;
                $state[$card] = 2;
                $matched++;
            } else {
                $state[$open] = 0;
                $state[$card] = 0;
                $errors++;
            }
            $open = -1;
        }

        return ['matched' => $matched, 'errors' => $errors, 'moves' => $moves];
    }

    /**
     * Replays the v1 party over the stored deal. The journal is a list of moves, a move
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
