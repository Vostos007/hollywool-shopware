<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * The judged party: the points before the engine clamp, the move count and the
 * extra numbers the game adds for the answer and the award payload.
 */
final readonly class GameResult
{
    /**
     * @param array<string, int> $stats
     */
    public function __construct(
        public int $points,
        public int $moves,
        public array $stats,
    ) {
    }
}
