<?php declare(strict_types=1);

namespace Hollywool\Projects\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/** Same view model for the public page, the author's preview and the product-page cards. */
class ProjectViewBuilder
{
    public function __construct(private readonly ProjectStore $store, private readonly Connection $db)
    {
    }

    public static function customerId(SalesChannelContext $context): ?string
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            return null;
        }
        // Write access needs a confirmed account (double opt-in finished, when it is on).
        if ($customer->getDoubleOptInRegistration() && $customer->getDoubleOptInConfirmDate() === null) {
            return null;
        }

        return $customer->getId();
    }

    /**
     * @param array<string,mixed> $snapshot
     *
     * @return array<string,mixed>
     */
    public function detail(array $snapshot, string $languageId, string $salesChannelId): array
    {
        $ids = [];
        foreach ($snapshot['materials'] ?? [] as $material) {
            if (!empty($material['productId'])) {
                $ids[] = $material['productId'];
            }
        }
        if (!empty($snapshot['patternProductId'])) {
            $ids[] = $snapshot['patternProductId'];
        }
        $labels = $this->store->productLabels($ids, $languageId, $salesChannelId);
        $snapshot['labels'] = $labels;

        return $snapshot;
    }

    public function productIdByNumber(string $number, string $salesChannelId): ?string
    {
        $number = trim($number);
        if ($number === '') {
            return null;
        }
        // A variant takes visibility and the active flag from its parent when it has none of its own.
        $id = $this->db->fetchOne(
            'SELECT LOWER(HEX(p.`id`)) FROM `product` p
             LEFT JOIN `product` pp ON pp.`id` = p.`parent_id` AND pp.`version_id` = p.`version_id`
             JOIN `product_visibility` v ON (v.`product_id` = p.`id` OR v.`product_id` = p.`parent_id`)
                  AND v.`product_version_id` = p.`version_id` AND v.`sales_channel_id` = :s AND v.`visibility` >= 10
             WHERE p.`product_number` = :n AND p.`version_id` = :v AND COALESCE(p.`active`, pp.`active`) = 1 LIMIT 1',
            ['n' => $number, 's' => Uuid::fromHexToBytes($salesChannelId), 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );

        return $id === false ? null : (string) $id;
    }
}
