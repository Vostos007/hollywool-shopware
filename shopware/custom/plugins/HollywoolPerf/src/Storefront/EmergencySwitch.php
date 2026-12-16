<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront;

use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * V109 functions ship on; their flag is only an emergency switch (owner 06.12 and 07.12,
 * V109-PLAN.md). A key the shop never stored (plugin files deployed without a plugin update,
 * so config.xml defaults were not written) reads as on; only an explicit off turns the
 * function off.
 */
final class EmergencySwitch
{
    public static function isOn(SystemConfigService $config, string $key, ?string $salesChannelId = null): bool
    {
        $stored = $config->get($key, $salesChannelId);
        if ($stored === null) {
            return true;
        }

        return filter_var($stored, \FILTER_VALIDATE_BOOLEAN);
    }
}
