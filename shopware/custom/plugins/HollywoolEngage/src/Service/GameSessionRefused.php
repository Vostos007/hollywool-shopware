<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * Service signal: the award port refused the game points, so the whole acceptance
 * transaction rolls back and the session row stays open. The service catches it and
 * answers awardingOff to the caller.
 */
final class GameSessionRefused extends \RuntimeException
{
}
