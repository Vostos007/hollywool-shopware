<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Hollywool\Perf\Storefront\Twig\MetaTitleTwigExtension;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Builds the product meta title dynamically at runtime so each variant title
 * carries its distinguishing name/options instead of a truncated generic value
 * left by the import.
 *
 * Rule (runtime only, no DB writes; works on every locale via translated values):
 *  - variant pages only (product has parentId);
 *  - candidate = product.translated.name + selected options (group order, joined
 *    by " – ", options already present in the name are not doubled);
 *  - the stored metaTitle wins ONLY when its base (minus the " | shopName"
 *    suffix) is NOT a (case/space-insensitive) substring of the candidate — a
 *    genuine custom title is not a substring and is preserved; a truncated
 *    generic import value IS a substring (adds no information) and is replaced;
 *  - never use productNumber as visible title content;
 *  - use the shared word-boundary title builder, keeping the brand whole.
 */
class DynamicMetaTitleSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            ProductPageLoadedEvent::class => 'onProductPageLoaded',
        ];
    }

    public function onProductPageLoaded(ProductPageLoadedEvent $event): void
    {
        $page = $event->getPage();
        $product = $page->getProduct();
        $meta = $page->getMetaInformation();
        if ($product === null || $meta === null) {
            return;
        }

        if ($product->getParentId() === null) {
            return; // parent / standalone — no variant distinction to add
        }

        $name = trim((string) ($product->getTranslated()['name'] ?? $product->getName() ?? ''));
        if ($name === '') {
            return;
        }

        // Candidate = name + selected options not already in the name, group order.
        $options = $page->getSelectedOptions();
        $parts = [$name];
        foreach ($options as $option) {
            $label = trim((string) ($option->getTranslated()['name'] ?? $option->getName() ?? ''));
            if ($label !== '' && mb_stripos($name, $label) === false) {
                $parts[] = $label;
            }
        }
        $candidate = implode(' – ', array_filter($parts, static fn ($p) => $p !== ''));

        // Current metaTitle base, minus the trailing " | shopName" suffix (kept as-is).
        $current = trim((string) $meta->getMetaTitle());
        $builder = new MetaTitleTwigExtension();
        // A cut suffix is repaired from stored copy by Twig, never from a name.
        if ($builder->title($current) !== html_entity_decode($current, ENT_QUOTES | ENT_HTML5, 'UTF-8')) {
            return;
        }
        $base = $current;
        if ($current !== '') {
            $pipe = mb_strrpos($current, ' | ');
            if ($pipe !== false) {
                $base = trim(mb_substr($current, 0, $pipe));
            }
        }

        // Preserve a real custom title: rebuild only when the stored base adds no
        // information — i.e. it is a (case/space-insensitive) substring of the
        // candidate (a truncated generic import value). A genuine custom title is
        // not a substring and stays as the owner wrote it.
        if ($base !== '' && !str_contains($this->norm($candidate), $this->norm($base))) {
            return;
        }

        if ($builder->replacementRisk($current, $candidate, $event->getRequest()->getPathInfo()) !== '') {
            return;
        }
        // A candidate made only of the article number yields nothing: keep the stored title.
        $built = $builder->identityTitle($candidate, (string) $product->getProductNumber());
        if ($built !== '') {
            $meta->setMetaTitle($built);
        }
    }

    private function norm(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value));

        return mb_strtolower((string) $collapsed);
    }
}
