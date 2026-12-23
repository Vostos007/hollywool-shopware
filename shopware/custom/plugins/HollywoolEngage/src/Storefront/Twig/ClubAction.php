<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Twig;

final class ClubAction
{
    /** A null allowance is unlimited. False means the allowance could not be read. */
    public static function choose(array $tasks, array $challenges, array $calendar, array $wheel, array $wallet, array $games, int|false|null $remaining): string
    {
        if ($remaining !== false) {
            $fits = static fn (int $points): bool => $remaining === null || $points <= $remaining;
            $challengePoints = $challenges['points'] ?? 0;
            if (($challenges['enabled'] ?? false) && ($challenges['awarding'] ?? false) && $challengePoints > 0 && $fits($challengePoints)) {
                foreach ($challenges['list'] ?? [] as $challenge) {
                    if (($challenge['done'] ?? false) && !($challenge['claimed'] ?? false)) {
                        return 'challenges';
                    }
                }
            }
            if (($tasks['enabled'] ?? false) && ($tasks['awarding'] ?? false)) {
                foreach ($tasks['tasks'] ?? [] as $task) {
                    if (($task['status'] ?? '') === 'claimable' && $fits($task['points'])) {
                        return 'tasks';
                    }
                }
            }
            if (($calendar['canClaim'] ?? false) && isset($calendar['claimPoints']) && $fits($calendar['claimPoints'])) {
                return 'calendar';
            }
            if ($wheel['canClaim'] ?? false) {
                return 'wheel';
            }
        }
        if ((!($wallet['enabled'] ?? false) || ($wallet['energy'] ?? 0) >= ($games['energyCost'] ?? 1)) && ($games['enabled'] ?? false) && !empty($games['list'])) {
            return 'games';
        }

        return 'catalog';
    }
}
