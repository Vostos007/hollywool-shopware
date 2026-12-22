<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\GameResult;
use Hollywool\Engage\Service\GameRules;
use Hollywool\Engage\Service\PairsRules;

/**
 * The pairs game over the shared rules interface: the numbers keep the pairs
 * clamps, the deal carries the deck, the card count and the visible time, and the
 * judgement replays the party over the static pairs rules. The deal array holds
 * the deck under the key deck, so the engine stores and hands back the whole deal
 * as one JSON field.
 *
 * Version two deals carry rulesVersion 2 with one of the five handcrafted
 * levels: the card count of the level grid, the preview time of the level and
 * the error limit of the level table. The v2 journal is the opening journal of
 * PairsRules::simulateOpenings, the v2 judgement rechecks the level sheet
 * against the level table and a party over the error limit loses its points
 * even when every pair was found. A level outside 1..5 clamps to the nearest
 * level at deal time; a level handed in through the start options folds into
 * the numbers before the deal, exactly like the match three level. Deals
 * without rulesVersion keep the v1 shape and the v1 judgement, so sessions
 * started before the switch stay replayable.
 */
final class PairsGame implements GameRules
{
    private const MOTIF_COUNT = 20;

    public function type(): string
    {
        return 'pairs';
    }

    public function page(): ?string
    {
        return 'pairs';
    }

    public function defaults(): array
    {
        return ['Cards' => 12, 'ShowMs' => 3250, 'MinSeconds' => 10, 'PointsBest' => 0, 'PointsWorst' => 0];
    }

    public function numbers(EngageConfig $config, ?string $salesChannelId): array
    {
        $cards = $config->gameInt($this->type(), 'Cards', $salesChannelId);

        return [
            'cards' => $cards < 4 || $cards > 40 || $cards % 2 !== 0 ? 12 : $cards,
            'showMs' => min(10000, max(0, $config->gameInt($this->type(), 'ShowMs', $salesChannelId))),
            'minSeconds' => max(0, $config->gameInt($this->type(), 'MinSeconds', $salesChannelId)),
            'pointsBest' => max(0, $config->gameInt($this->type(), 'PointsBest', $salesChannelId)),
            'pointsWorst' => max(0, $config->gameInt($this->type(), 'PointsWorst', $salesChannelId)),
        ];
    }

    public function deal(array $numbers, \Closure $random): array
    {
        $cfg = PairsRules::levelConfig((int) ($numbers['levelId'] ?? 1));
        $deck = PairsRules::deal($cfg['cards'], $random);
        $offset = $random(0, self::MOTIF_COUNT - 1);

        return [
            'rulesVersion' => 2,
            'levelId' => $cfg['id'],
            'deck' => array_map(static fn (int $pair): int => ($pair + $offset) % self::MOTIF_COUNT, $deck),
            'cards' => $cfg['cards'],
            'showMs' => $cfg['showMs'],
            'errorLimit' => $cfg['errorLimit'],
        ];
    }

    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult
    {
        $deck = $deal['deck'] ?? [];
        if (!\is_array($deck)) {
            return null;
        }
        if (($deal['rulesVersion'] ?? 1) === 2) {
            return $this->judgeOpenings($deal, $deck, $journal, $numbers);
        }
        $simulated = PairsRules::simulate(\is_array($deck) ? $deck : [], $journal);
        if ($simulated === null) {
            return null;
        }
        $pairs = intdiv(\count($deck), 2);
        $matched = $simulated['matched'];
        $points = $matched === $pairs
            ? PairsRules::score($simulated['moves'], $pairs, $numbers['pointsBest'], $numbers['pointsWorst'])
            : 0;

        return new GameResult($points, $simulated['moves'], ['matched' => $matched]);
    }

    /**
     * The v2 judgement: the level sheet of the deal is rechecked against the
     * level table, the journal is replayed over the opening replay and a party
     * over the level error limit loses its points even with every pair found.
     * The stats carry the matched pairs, the errors and the level.
     *
     * @param array<string, mixed> $deal
     * @param list<int> $deck
     * @param array<int, mixed> $journal
     * @param array<string, int> $numbers
     */
    private function judgeOpenings(array $deal, array $deck, array $journal, array $numbers): ?GameResult
    {
        $levelId = $deal['levelId'] ?? null;
        $cards = $deal['cards'] ?? null;
        $showMs = $deal['showMs'] ?? null;
        $errorLimit = $deal['errorLimit'] ?? null;
        if (!\is_int($levelId) || $levelId < 1 || $levelId > PairsRules::LEVEL_COUNT
            || !\is_int($cards) || $cards < 4 || $cards % 2 !== 0 || $cards !== \count($deck)
            || !\is_int($showMs) || $showMs < 0
            || !\is_int($errorLimit) || $errorLimit < 0) {
            return null;
        }
        $cfg = PairsRules::levelConfig($levelId);
        if ($cfg['cards'] !== $cards || $cfg['showMs'] !== $showMs || $cfg['errorLimit'] !== $errorLimit) {
            return null;
        }
        $simulated = PairsRules::simulateOpenings($deck, $journal);
        if ($simulated === null) {
            return null;
        }
        if ($errorLimit > 0 && $simulated['errors'] > $errorLimit) {
            $previous = PairsRules::simulateOpenings($deck, \array_slice($journal, 0, -1));
            if ($previous === null || $previous['errors'] > $errorLimit) {
                return null;
            }
        }
        $pairs = intdiv(\count($deck), 2);
        $matched = $simulated['matched'];
        $complete = $matched === $pairs && !($errorLimit > 0 && $simulated['errors'] > $errorLimit);
        $points = $complete
            ? PairsRules::score($simulated['moves'], $pairs, $numbers['pointsBest'], $numbers['pointsWorst'])
            : 0;

        return new GameResult($points, $simulated['moves'], [
            'matched' => $matched,
            'errors' => $simulated['errors'],
            'levelId' => $levelId,
        ]);
    }
}
