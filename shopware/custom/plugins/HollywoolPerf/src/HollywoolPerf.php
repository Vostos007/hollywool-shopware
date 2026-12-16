<?php declare(strict_types=1);

namespace Hollywool\Perf;

use Shopware\Core\Framework\Plugin;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class HollywoolPerf extends Plugin
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

    }
}
