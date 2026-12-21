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
 */
final class PairsGame implements GameRules
{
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
        return [
            'deck' => PairsRules::deal($numbers['cards'], $random),
            'cards' => $numbers['cards'],
            'showMs' => $numbers['showMs'],
        ];
    }

    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult
    {
        $deck = $deal['deck'] ?? [];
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
}
