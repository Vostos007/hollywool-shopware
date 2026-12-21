<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Tells the staff about a physical wheel prize: one plain text mail with the day,
 * the prize label, the customer number and the customer address, sent after the
 * spin transaction has committed. The customer read runs in a CLI context. Three
 * cases, none of them an exception: an empty sender address from the core mail
 * setting sends no mail, a customer that is not found sends no mail, and the
 * normal case sends exactly one mail.
 */
final class PhysicalPrizeNotifier
{
    public function __construct(
        private readonly EntityRepository $customers,
        private readonly MailerInterface $mailer,
        private readonly SystemConfigService $config,
    ) {
    }

    public function notify(string $customerId, string $label, string $date, string $toAddress, ?string $salesChannelId = null): void
    {
        $senderAddress = $this->config->getString('core.basicInformation.email', $salesChannelId)
            ?: $this->config->getString('core.mailerSettings.senderAddress', $salesChannelId);
        if ($senderAddress === '') {
            return;
        }
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('id', $customerId));
        $customer = null;
        foreach ($this->customers->search($criteria, Context::createCLIContext()) as $entity) {
            $customer = $entity;
        }
        if ($customer === null) {
            return;
        }
        $this->mailer->send((new Email())
            ->from($senderAddress)
            ->to($toAddress)
            ->subject('Engage wheel prize needs processing')
            ->text(\sprintf(
                '%s | %s | %s | %s',
                $date,
                $label,
                (string) $customer->getCustomerNumber(),
                (string) $customer->getEmail(),
            )));
    }
}
