<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Twig;

use Hollywool\Engage\Service\BudgetCapService;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class ClubCardExtension extends AbstractExtension
{
    public function __construct(
        private readonly BudgetCapService $caps,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $pointsService = null,
        private readonly ?\Closure $pointsConfig = null,
        private readonly ?\Closure $pointsCalculator = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('hw_engage_card', fn (SalesChannelContext $context): array => $this->card($context)),
            new TwigFunction('hw_engage_allowance', fn (SalesChannelContext $context): int|false|null => $this->allowance($context)),
        ];
    }

    private function allowance(SalesChannelContext $context): int|false|null
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            return false;
        }
        try {
            return $this->caps->remainingForCustomer($customer->getId(), $context->getSalesChannelId());
        } catch (\Throwable $error) {
            $this->logger->warning('Club point allowance could not be read.', ['exception' => $error::class]);

            return false;
        }
    }

    private function card(SalesChannelContext $context): array
    {
        $customer = $context->getCustomer();
        $channel = $context->getSalesChannelId();
        if ($customer === null || $customer->getGuest()
            || ($customer->getBoundSalesChannelId() ?? $customer->getSalesChannelId()) !== $channel) {
            return [];
        }
        $result = ['points' => null, 'money' => null, 'monthly' => null];
        try {
            $result['monthly'] = $this->caps->monthlyCustomerUsage($customer->getId(), $channel);
        } catch (\Throwable $error) {
            $this->logger->warning('Club monthly allowance could not be read.', ['exception' => $error::class]);
        }
        try {
            $config = ($this->pointsConfig)?->__invoke();
            $service = ($this->pointsService)?->__invoke();
            $calculator = ($this->pointsCalculator)?->__invoke();
            if ($config !== null && $service !== null && $calculator !== null && $config->isEnabled($channel)) {
                $result['points'] = $service->readAvailablePoints($customer->getId());
                $currency = $context->getCurrency();
                if ($config->isRedemptionEnabled($channel) && (!$config->eurOnly($channel) || $currency->getIsoCode() === 'EUR')) {
                    $result['money'] = $calculator->pointsToMoney($result['points'], $channel, $currency->getFactor());
                }
            }
        } catch (\Throwable $error) {
            $this->logger->warning('Club points could not be read.', ['exception' => $error::class]);
        }

        return $result;
    }
}
