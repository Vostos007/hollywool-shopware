<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Twig;

use Hollywool\Engage\Service\CalendarService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\EnergyService;
use Hollywool\Engage\Service\CoinService;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\ChallengeService;
use Hollywool\Engage\Service\RatingService;
use Hollywool\Engage\Service\StreakService;
use Hollywool\Engage\Service\TaskService;
use Hollywool\Engage\Service\WheelService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class EngageTwigExtension extends AbstractExtension implements \Twig\Extension\ExtensionInterface
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly CalendarService $calendars,
        private readonly TaskService $tasks,
        private readonly ?WheelService $wheels = null,
        private readonly ?GameRulesRegistry $gamesRules = null,
        private readonly ?RatingService $ratings = null,
        private readonly ?EnergyService $energy = null,
        private readonly ?CoinService $coins = null,
        private readonly ?StreakService $streaks = null,
        private readonly ?ChallengeService $challenges = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('hw_engage_club', fn (SalesChannelContext $c): bool => $this->config->club($c->getSalesChannelId())),
            new TwigFunction('hw_engage_calendar', fn (SalesChannelContext $c): array => $this->calendarState($c)),
            new TwigFunction('hw_engage_tasks', fn (SalesChannelContext $c): array => $this->tasksState($c)),
            new TwigFunction('hw_engage_wheel', fn (SalesChannelContext $c, string $locale, int|false|null $remaining = null): array => $this->wheelState($c, $locale, $remaining)),
            new TwigFunction('hw_engage_games', fn (SalesChannelContext $c): array => $this->gamesState($c)),
            new TwigFunction('hw_engage_rating', fn (SalesChannelContext $c): array => $this->ratingState($c)),
            new TwigFunction('hw_engage_wallet', fn (SalesChannelContext $c): array => $this->walletState($c)),
            new TwigFunction('hw_engage_streak', fn (SalesChannelContext $c): array => $this->streakState($c)),
            new TwigFunction('hw_engage_challenges', fn (SalesChannelContext $c): array => $this->challengesState($c)),
            new TwigFunction('hw_engage_club_action', fn (array $tasks, array $challenges, array $calendar, array $wheel, array $wallet, array $games, int|false|null $remaining): string => ClubAction::choose($tasks, $challenges, $calendar, $wheel, $wallet, $games, $remaining)),
        ];
    }

    private function calendarState(SalesChannelContext $context): array
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            return ['enabled' => false, 'canClaim' => false, 'date' => null, 'today' => null, 'doors' => [], 'streak' => 0];
        }
        return $this->calendars->state($customer->getId(), $context->getSalesChannelId(), new \DateTimeImmutable('now'));
    }

    private function tasksState(SalesChannelContext $context): array
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            return ['enabled' => false, 'tasks' => [], 'awarding' => false];
        }
        $now = new \DateTimeImmutable('now');
        $this->tasks->syncNewsletter($customer->getId(), (string) $customer->getEmail(), $context->getSalesChannelId(), $now);
        return $this->tasks->state($customer->getId(), $context->getSalesChannelId(), $now, $context->getLanguageInfo()->localeCode);
    }

    private function wheelState(SalesChannelContext $context, string $locale, int|false|null $remaining): array
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            return ['enabled' => false, 'configured' => false, 'canClaim' => false, 'sectors' => [], 'spunToday' => false, 'lastResult' => null];
        }
        return $this->wheels?->state($customer->getId(), $context->getSalesChannelId(), $locale, new \DateTimeImmutable('now'), $remaining)
            ?? ['enabled' => false, 'configured' => false, 'canClaim' => false, 'sectors' => [], 'spunToday' => false, 'lastResult' => null];
    }

    private function walletState(SalesChannelContext $context): array
    {
        $empty = ['enabled' => false, 'coins' => 0, 'energy' => 0, 'max' => 0,
            'minutesToNext' => 0, 'exchangeCost' => 0, 'exchangeEnabled' => false];
        $customer = $context->getCustomer();
        $channel = $context->getSalesChannelId();
        if ($customer === null || $customer->getGuest() || !$this->config->energy($channel)
            || $this->energy === null || $this->coins === null) {
            return $empty;
        }
        $state = $this->energy->state($customer->getId(), $channel, new \DateTimeImmutable('now'));
        $cost = $this->config->coinsPerEnergy($channel);

        return ['enabled' => true, 'coins' => $this->coins->balance($customer->getId()),
            'energy' => $state['energy'], 'max' => $state['max'], 'minutesToNext' => $state['minutesToNext'],
            'exchangeCost' => $cost, 'exchangeEnabled' => $cost > 0];
    }

    private function streakState(SalesChannelContext $context): array
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            return ['enabled' => false, 'current' => 0, 'best' => 0, 'bonusEvery' => 0, 'nextBonusIn' => null, 'bonusPoints' => 0];
        }

        return $this->streaks?->state($customer->getId(), $context->getSalesChannelId(), new \DateTimeImmutable('now'))
            ?? ['enabled' => false, 'current' => 0, 'best' => 0, 'bonusEvery' => 0, 'nextBonusIn' => null, 'bonusPoints' => 0];
    }

    private function challengesState(SalesChannelContext $context): array
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            return ['enabled' => false, 'day' => null, 'points' => 0, 'awarding' => false, 'list' => []];
        }

        return $this->challenges?->state($customer->getId(), $context->getSalesChannelId(), new \DateTimeImmutable('now'))
            ?? ['enabled' => false, 'day' => null, 'points' => 0, 'awarding' => false, 'list' => []];
    }

    private function gamesState(SalesChannelContext $context): array
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            return ['enabled' => false, 'list' => [], 'pointsBest' => 0];
        }
        $channel = $context->getSalesChannelId();
        $list = [];
        $pointsBest = 0;
        foreach ($this->gamesRules?->withPages($context->getLanguageInfo()->localeCode) ?? [] as $gameRules) {
            $numbers = $gameRules->numbers($this->config, $channel);
            $pointsBest = max($pointsBest, $numbers['pointsBest']);
            $list[] = ['type' => $gameRules->type(), 'title' => 'hollywool.engage.game.' . $gameRules->type() . '.title', 'pointsBest' => $numbers['pointsBest']];
        }
        return ['enabled' => $this->config->games($channel), 'list' => $list, 'pointsBest' => $pointsBest, 'energyCost' => $this->config->gamesEnergyCost($channel)];
    }

    /**
     * Weekly rating state for the member from the context; a guest or missing
     * service gets enabled false.
     *
     * @return array<string, mixed>
     */
    private function ratingState(SalesChannelContext $context): array
    {
        if ($this->ratings === null) {
            return ['enabled' => false, 'from' => null, 'to' => null, 'top' => [], 'me' => null, 'total' => 0];
        }
        $customer = $context->getCustomer();
        $customerId = ($customer !== null && !$customer->getGuest()) ? $customer->getId() : null;

        return $this->ratings->state($customerId, $context->getSalesChannelId(), new \DateTimeImmutable('now'));
    }
}
