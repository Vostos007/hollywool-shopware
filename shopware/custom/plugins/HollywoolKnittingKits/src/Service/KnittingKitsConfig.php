<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Service;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/** Plugin config; storefront UI stays off until wave 7 (ticket 35). */
final class KnittingKitsConfig
{
    private const PREFIX = 'HollywoolKnittingKits.config.';

    /** @var list<true|int|string> values that count as "on" for a boolean flag */
    private const ON_VALUES = [true, 1, '1', 'true'];

    public function __construct(private readonly SystemConfigService $systemConfigService)
    {
    }

    public function storefrontVisible(?string $salesChannelId): bool
    {
        // system:config:set stores CLI values as strings, the admin UI as real bools.
        $value = $this->systemConfigService->get(self::PREFIX . 'storefrontVisible', $salesChannelId);

        return \in_array($value, self::ON_VALUES, true);
    }

    /** On unless switched off: the schematics are on by default (owner 06.12: mockup functions on). */
    public function schematicsVisible(?string $salesChannelId): bool
    {
        $value = $this->systemConfigService->get(self::PREFIX . 'schematicsVisible', $salesChannelId);

        return !\in_array($value, [false, 0, '0', 'false'], true);
    }

    public function ownerPreviewAllowed(SalesChannelContext $context): bool
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest() || !$customer->getActive()) {
            return false;
        }
        // Preview credentials are scoped to this channel. A global value must never grant access.
        $config = $this->systemConfigService->getDomain(
            rtrim(self::PREFIX, '.'), $context->getSalesChannelId(), false,
        );
        $allowed = $config[self::PREFIX . 'previewCustomerId'] ?? null;

        return \is_string($allowed) && preg_match('/^[0-9a-f]{32}$/D', $allowed) === 1
            && $allowed === $customer->getId();
    }

    public function atomicGuardEnabled(?string $salesChannelId): bool
    {
        $value = $this->systemConfigService->get(self::PREFIX . 'atomicGuardEnabled', $salesChannelId);

        return !\in_array($value, [false, 0, '0'], true);
    }
}
