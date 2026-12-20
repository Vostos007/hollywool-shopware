<?php declare(strict_types=1);

/**
 * Backlog a3ea2ce7 (draft): the PDP canonical must not point at a dead parent.
 *
 * Drives the REAL canonical block of
 * HollywoolPerf storefront/page/product-detail/meta.html.twig with minimal
 * stubs (seoUrl and app are stubbed; the block itself is the shipped bytes):
 *   case A — orphan variant (parent loaded, active = false): canonical SELF;
 *   case B — live family (parent loaded, active = true): canonical PARENT;
 *   case C — parent association not loaded: current behaviour, canonical PARENT;
 *   case D — visitor came through the parent URL: canonical PARENT.
 * Case A is red before the template guard exists.
 *
 * Usage: php pdp_orphan_canonical_runtime.php  (exit 0 = all cases hold)
 */

namespace Symfony\Component\HttpFoundation {
    class ParameterBag extends \ArrayObject
    {
        public function get(string $key, mixed $default = null): mixed
        {
            return isset($this[$key]) ? $this[$key] : $default;
        }
    }

    class Request
    {
        public ParameterBag $attributes;

        public function __construct(array $attributes = [])
        {
            $this->attributes = new ParameterBag($attributes);
        }
    }
}

namespace {
    require __DIR__ . '/pdp_v2_render/autoload_twig.php';

    final class HwParentProduct
    {
        public function __construct(private bool $active) {}

        public function isActive(): bool
        {
            return $this->active;
        }
    }

    final class HwProduct
    {
        public function __construct(
            private ?string $parentId,
            private ?HwParentProduct $parent,
            private string $id = 'child-uuid-4444',
            private ?string $canonicalProductId = null,
            private ?bool $parentActive = null,
            private ?bool $canonicalProductActive = null,
        ) {}

        public function getParentId(): ?string
        {
            return $this->parentId;
        }

        public function getParent(): ?HwParentProduct
        {
            return $this->parent;
        }

        public function getId(): string
        {
            return $this->id;
        }

        public function getCanonicalProductId(): ?string
        {
            return $this->canonicalProductId;
        }

        public function getExtensions(): array
        {
            $parentActive = $this->parentActive ?? $this->parent?->isActive();
            if ($parentActive === null && $this->canonicalProductActive === null) {
                return [];
            }

            return ['hollywoolParentLiveness' => new class($parentActive, $this->canonicalProductActive) {
                public function __construct(private ?bool $parentActive, private ?bool $canonicalProductActive) {}

                public function get(string $key): ?bool
                {
                    return match ($key) {
                        'parentActive' => $this->parentActive,
                        'canonicalProductActive' => $this->canonicalProductActive,
                        default => null,
                    };
                }
            }];
        }

        public function getCover(): object
        {
            return new class {
                public function getMedia(): object
                {
                    return new class {
                        public function getMediaType(): object
                        {
                            return new class {
                                public function getName(): string
                                {
                                    return 'IMAGE';
                                }
                            };
                        }

                        public function getUrl(): string
                        {
                            return '/media/cover.jpg';
                        }
                    };
                }
            };
        }

        public function getManufacturer(): ?object
        {
            return null;
        }

        public function getCalculatedPrice(): object
        {
            return new class {
                public function getUnitPrice(): float
                {
                    return 1.0;
                }
            };
        }

        public function getCalculatedPrices(): object
        {
            return new class {
                public function getCount(): int
                {
                    return 0;
                }
            };
        }
    }

    final class HwApp
    {
        public function __construct(
            private array $routeParams,
            private string $route = 'frontend.detail.page',
        ) {}

        public function getRequest(): object
        {
            return new \Symfony\Component\HttpFoundation\Request([
                '_route' => $this->route,
                '_route_params' => $this->routeParams,
            ]);
        }
    }

    $source = file_get_contents(__DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/page/product-detail/meta.html.twig');
    $canonicalBlock = explode('{% block layout_head_canonical %}', $source, 2)[1];
    $canonicalBlock = explode('{% endblock %}', $canonicalBlock, 2)[0];

    $environment = new \Twig\Environment(new \Twig\Loader\ArrayLoader(['block' => $canonicalBlock]), ['autoescape' => false, 'strict_variables' => true]);
    require_once __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/MetaTitleTwigExtension.php';
    $environment->addExtension(new \Hollywool\Perf\Storefront\Twig\MetaTitleTwigExtension());
    $environment->registerUndefinedFunctionCallback(function (string $name) {
        if ($name === 'seoUrl') {
            return new \Twig\TwigFunction($name, static function (string $route, array $params = []) {
                if (($params['productId'] ?? '') === 'parent-uuid-1111') {
                    return '/detail/parent-uuid-1111';
                }

                return '/detail/' . ($params['productId'] ?? 'none');
            }, ['is_variadic' => false, 'needs_environment' => false]);
        }

        return false;
    });

    function hw_render_case(\Twig\Environment $environment, object $product, array $routeParams, array $extra = []): string
    {
        return $environment->render('block', array_merge([
            'page' => new class($product) {
                public function __construct(private object $product) {}

                public function getProduct(): object
                {
                    return $this->product;
                }
            },
            'app' => new HwApp($routeParams),
        ], $extra));
    }

    // Case A: orphan variant — parent loaded but retired → canonical SELF.
    $orphan = new HwProduct('parent-uuid-1111', new HwParentProduct(false));
    $out = hw_render_case($environment, $orphan, ['productId' => 'child-uuid-4444']);
    if (!str_contains($out, '/detail/child-uuid-4444') || str_contains($out, '/detail/parent-uuid-1111')) {
        fwrite(STDERR, "case A: orphan variant must canonicalize to SELF, got: $out\n");
        exit(1);
    }

    // Case B: live family — parent loaded and active → canonical PARENT.
    $live = new HwProduct('parent-uuid-1111', new HwParentProduct(true));
    $out = hw_render_case($environment, $live, ['productId' => 'child-uuid-4444']);
    if (!str_contains($out, '/detail/parent-uuid-1111')) {
        fwrite(STDERR, "case B: live family must keep parent canonical, got: $out\n");
        exit(1);
    }

    // Case C: parent association not loaded → current behaviour (PARENT).
    $unloaded = new HwProduct('parent-uuid-1111', null, parentActive: true);
    $out = hw_render_case($environment, $unloaded, ['productId' => 'child-uuid-4444']);
    if (!str_contains($out, '/detail/parent-uuid-1111')) {
        fwrite(STDERR, "case C: unloaded parent must keep current behaviour, got: $out\n");
        exit(1);
    }

    // Case D: the visitor URL IS the parent path → canonical PARENT.
    $out = hw_render_case($environment, $orphan, ['productId' => 'parent-uuid-1111']);
    if (!str_contains($out, '/detail/parent-uuid-1111')) {
        fwrite(STDERR, "case D: parent-path visit must keep parent canonical, got: $out\n");
        exit(1);
    }

    // Case E: a dead canonicalProductId is no safer than a dead parent. It
    // must self-canonicalize; a live canonical product still consolidates.
    $deadCanonical = new HwProduct(null, null, canonicalProductId: 'dead-canonical-uuid', canonicalProductActive: false);
    $out = hw_render_case($environment, $deadCanonical, ['productId' => 'child-uuid-4444']);
    if (!str_contains($out, '/detail/child-uuid-4444') || str_contains($out, 'dead-canonical-uuid')) {
        fwrite(STDERR, "case E: dead canonical product must self-canonicalize, got: $out\n");
        exit(1);
    }
    $liveCanonical = new HwProduct(null, null, canonicalProductId: 'live-canonical-uuid', canonicalProductActive: true);
    $out = hw_render_case($environment, $liveCanonical, ['productId' => 'child-uuid-4444']);
    if (!str_contains($out, '/detail/live-canonical-uuid')) {
        fwrite(STDERR, "case E: live canonical product must remain canonical, got: $out\n");
        exit(1);
    }

    // Case F: OpenGraph must follow the same self-canonical decision as the
    // link tag; otherwise crawlers still receive the dead parent URL.
    $ogBlock = explode('{% block layout_head_meta_tags_opengraph %}', $source, 2)[1];
    $ogBlock = explode('{% endblock %}', $ogBlock, 2)[0];
    $ogEnvironment = new \Twig\Environment(new \Twig\Loader\ArrayLoader(['block' => $ogBlock]), ['autoescape' => false, 'strict_variables' => true]);
    $ogEnvironment->addExtension(new \Hollywool\Perf\Storefront\Twig\MetaTitleTwigExtension());
    $ogEnvironment->registerUndefinedFunctionCallback(function (string $name) {
        if ($name === 'seoUrl') {
            return new \Twig\TwigFunction($name, static function (string $route, array $params = []) {
                return '/detail/' . ($params['productId'] ?? 'none');
            });
        }
        return false;
    });
    $ogEnvironment->addFunction(new \Twig\TwigFunction('config', static fn (): string => 'Hollywool'));
    $context = new class {
        public function getCurrency(): object
        {
            return new class {
                public function getItemRounding(): object
                {
                    return new class {
                        public function getDecimals(): int
                        {
                            return 2;
                        }
                    };
                }

                public function getIsoCode(): string
                {
                    return 'EUR';
                }
            };
        }
    };
    $out = hw_render_case($ogEnvironment, $orphan, ['productId' => 'child-uuid-4444'], [
        'metaTitle' => 'Child',
        'metaDescription' => 'Description',
        'context' => $context,
    ]);
    if (!str_contains($out, 'content="/detail/child-uuid-4444"') || str_contains($out, 'parent-uuid-1111')) {
        fwrite(STDERR, "case E: orphan OpenGraph must use SELF, got: $out\n");
        exit(1);
    }

    // Case G: hreflang follows the same self-canonical decision. A live child
    // remains suppressed in favour of its parent; a dead-parent child exposes
    // its own language alternates instead of disappearing from the cluster.
    $layoutSource = file_get_contents(__DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/layout/meta.html.twig');
    $hreflangBlock = explode('{% block layout_head_meta_tags_hreflangs %}', $layoutSource, 2)[1];
    $hreflangBlock = explode('{% endblock %}', $hreflangBlock, 2)[0];
    $hreflangEnvironment = new \Twig\Environment(new \Twig\Loader\ArrayLoader(['block' => $hreflangBlock]), ['autoescape' => false, 'strict_variables' => true]);
    $hreflangEnvironment->addExtension(new \Hollywool\Perf\Storefront\Twig\MetaTitleTwigExtension());
    $hrefLang = [['locale' => 'de-DE', 'url' => 'https://hollywool.eu/de/child']];
    $out = hw_render_case($hreflangEnvironment, $orphan, ['productId' => 'child-uuid-4444'], ['hrefLang' => $hrefLang]);
    if (!str_contains($out, 'hreflang="de-DE"')) {
        fwrite(STDERR, "case G: orphan hreflang must render child alternates, got: $out\n");
        exit(1);
    }
    $out = hw_render_case($hreflangEnvironment, $live, ['productId' => 'child-uuid-4444'], ['hrefLang' => $hrefLang]);
    if (str_contains($out, 'hreflang="de-DE"')) {
        fwrite(STDERR, "case G: live-parent child must keep hreflang suppression, got: $out\n");
        exit(1);
    }

    echo "ok";
}
