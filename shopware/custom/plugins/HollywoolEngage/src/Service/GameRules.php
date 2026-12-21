<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * One game's rules: identity, page, numbers and the two pure moves of a session,
 * the deal and the judgement. The session engine drives every game through this
 * interface and never names a concrete game.
 *
 * The common journal contract: the journal is a list of moves, a move is a list
 * of integers, and the last element of a move is the move time in milliseconds
 * counted from the session start; the times never decrease and never exceed the
 * session duration. judge checks the structure of the journal, the engine checks
 * the times.
 */
interface GameRules
{
    /** The registry key, [a-z0-9_]{1,32}, unique in the registry. */
    public function type(): string;

    /** The page file name inside the club games/ directory, without the extension;
     * null while the game has no page of its own. */
    public function page(): ?string;

    /** Neutral starting numbers: the config key without the games prefix and its
     * starting value; config.xml mirrors them field by field. */
    public function defaults(): array;

    /** The game numbers for the channel, validated and clamped; the array always
     * carries the keys pointsBest and minSeconds. Before deal() and judge(), the
     * session service adds the key locale (string page locale code, defaulting to
     * en-GB for guests or empty values), and rules read it when needed. */
    public function numbers(EngageConfig $config, ?string $salesChannelId): array;

    /** The deal of a new session, stored in full in the session row; if the rule
     * implements Game\DealFilter, only publicDeal() is sent on start. The random
     * substitute has the signature fn (int $min, int $max): int and stands in for
     * random_int in the tests. */
    public function deal(array $numbers, \Closure $random): array;

    /** Replays the party over the stored deal and the move journal; null means a
     * broken journal. */
    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult;
}
