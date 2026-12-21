<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

/**
 * Optional filter for games whose stored deal carries server-only keys
 * (such as an answer key) that must not reach the client on start().
 */
interface DealFilter
{
    /**
     * Returns the client-safe subset of the stored deal.
     *
     * @param array<string, mixed> $deal
     *
     * @return array<string, mixed>
     */
    public function publicDeal(array $deal): array;
}
