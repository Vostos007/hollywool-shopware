<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Hollywool\Engage\Service\Game\ReadyCheck;

/**
 * The registry of the game rules: the container hands in every service tagged
 * hollywool.engage.game_rules as one iteration, in declaration order. A repeated
 * type is a wiring mistake and fails when the registry is built.
 */
class GameRulesRegistry
{
    /** @var list<GameRules> */
    private array $games = [];

    /** @var array<string, GameRules> */
    private array $byType = [];

    /** @param iterable<GameRules> $games */
    public function __construct(iterable $games)
    {
        foreach ($games as $gameRules) {
            if (isset($this->byType[$gameRules->type()])) {
                throw new \LogicException('duplicate game type: ' . $gameRules->type());
            }
            $this->byType[$gameRules->type()] = $gameRules;
            $this->games[] = $gameRules;
        }
    }

    public function get(string $type): GameRules
    {
        if (!isset($this->byType[$type])) {
            throw new \InvalidArgumentException('unknown game type: ' . $type);
        }

        return $this->byType[$type];
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_map(static fn (GameRules $gameRules): string => $gameRules->type(), $this->games);
    }

    public function isReady(GameRules $gameRules, ?string $locale = null): bool
    {
        return !($gameRules instanceof ReadyCheck) || $gameRules->isReady($locale);
    }

    /** @return list<GameRules> */
    public function withPages(?string $locale = null): array
    {
        $games = [];
        foreach ($this->games as $gameRules) {
            if (!$this->isReady($gameRules, $locale)) {
                continue;
            }
            if ($gameRules->page() !== null) {
                $games[] = $gameRules;
            }
        }

        return $games;
    }
}
