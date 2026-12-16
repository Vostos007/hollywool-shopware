<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Shopware\Core\System\SystemConfig\Util\ConfigReader;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ConfigDefaultTwigExtension extends AbstractExtension
{
    /** @var array<string, mixed>|null */
    private ?array $defaults = null;

    public function __construct(private readonly ConfigReader $reader)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('hollywool_config_default', [$this, 'getDefault'])];
    }

    public function getDefault(string $name): mixed
    {
        // File-only plugin releases can render before Shopware saves new defaults.
        if ($this->defaults === null) {
            $this->defaults = [];
            foreach ($this->reader->read(__DIR__ . '/../../Resources/config/config.xml') as $card) {
                foreach ($card['elements'] as $element) {
                    if (isset($element['defaultValue'])) {
                        $this->defaults[$element['name']] = $element['defaultValue'];
                    }
                }
            }
        }

        return $this->defaults[$name] ?? null;
    }
}
