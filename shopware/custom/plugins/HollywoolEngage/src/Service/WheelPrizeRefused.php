<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * Service signal: prize issuing was refused, so the whole spin transaction rolls
 * back and no spin row stays behind. The service catches it and answers
 * awardingOff to the caller.
 */
final class WheelPrizeRefused extends \RuntimeException
{
}
