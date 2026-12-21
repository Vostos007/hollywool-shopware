<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

/**
 * Optional readiness check for games whose availability depends on external
 * data (such as a question bank that may be absent from a public tree).
 */
interface ReadyCheck
{
    public function isReady(?string $locale = null): bool;
}
