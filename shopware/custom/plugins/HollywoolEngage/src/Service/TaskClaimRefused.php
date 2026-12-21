<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * A refused task award inside the claim transaction. Thrown between the status
 * update and the port answer: the transaction rolls the row back to pending, and
 * claim() answers awardingOff, like the calendar does with its refused prize.
 */
final class TaskClaimRefused extends \RuntimeException
{
}
