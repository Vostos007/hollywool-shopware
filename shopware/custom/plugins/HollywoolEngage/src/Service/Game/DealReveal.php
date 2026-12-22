<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

/**
 * Optional per question reveal support for games whose stored deal carries a
 * hidden answer key. The client asks for the reveal of a question only after
 * it has locked its own answer, so the answer key never reaches the browser
 * before the answer exists.
 */
interface DealReveal
{
    /**
     * The correct option index and the master tip of the question, or null
     * when the question or the deal cannot be revealed.
     *
     * @param array<string, mixed> $deal
     *
     * @return array{correct: int, tip: ?string}|null
     */
    public function reveal(array $deal, int $questionIndex): ?array;
}
