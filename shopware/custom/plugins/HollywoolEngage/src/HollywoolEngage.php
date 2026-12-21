<?php declare(strict_types=1);

namespace Hollywool\Engage;

use Shopware\Core\Framework\Plugin;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;

class HollywoolEngage extends Plugin
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Closed award slice: the core loads only Resources/config/services.* on its
        // own, so this file is loaded here, after the open services.xml, and its
        // alias lands on the adapter. The file stays out of the open snapshot, so a
        // bare checkout without it keeps building.
        $awardServices = $this->getPath() . '/Resources/config/services_award.xml';
        if (is_file($awardServices)) {
            (new XmlFileLoader($container, new FileLocator($this->getPath())))
                ->load('Resources/config/services_award.xml');
        }
    }
}
