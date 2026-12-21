<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * Service signal: prize issuing was refused, so the whole opening transaction rolls
 * back and no opening row stays behind. The service catches it and answers
 * awardingOff to the caller.
 */
final class CalendarOpeningRefused extends \RuntimeException
{
}
