<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

/**
 * Optional server side hint support for games whose stored deal carries a
 * hidden answer key. The rule alone decides which options a hint removes,
 * because only it can see which options are wrong.
 */
interface DealHints
{
    /**
     * Two wrong option indexes to remove for the question, or null when the
     * question or the deal cannot carry a hint. The random substitute has the
     * signature fn (int $min, int $max): int.
     *
     * @param array<string, mixed> $deal
     *
     * @return list<int>|null
     */
    public function hint(array $deal, int $questionIndex, \Closure $random): ?array;
}
