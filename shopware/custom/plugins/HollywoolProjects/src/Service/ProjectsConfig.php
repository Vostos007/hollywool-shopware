<?php declare(strict_types=1);

namespace Hollywool\Projects\Service;

use Shopware\Core\System\SystemConfig\SystemConfigService;

/** Four independent flags per sales channel, all off by default. */
class ProjectsConfig
{
    private const PREFIX = 'HollywoolProjects.config.';

    public function __construct(private readonly SystemConfigService $config)
    {
    }

    public function privateProjects(?string $salesChannelId): bool
    {
        return $this->config->getBool(self::PREFIX . 'privateProjects', $salesChannelId);
    }

    public function publicGallery(?string $salesChannelId): bool
    {
        return $this->config->getBool(self::PREFIX . 'publicGallery', $salesChannelId);
    }

    /** Comments and reactions only make sense on a public work. */
    public function comments(?string $salesChannelId): bool
    {
        return $this->publicGallery($salesChannelId) && $this->config->getBool(self::PREFIX . 'comments', $salesChannelId);
    }

    public function indexing(?string $salesChannelId): bool
    {
        return $this->publicGallery($salesChannelId) && $this->config->getBool(self::PREFIX . 'indexing', $salesChannelId);
    }
}
