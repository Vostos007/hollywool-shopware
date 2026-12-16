<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Content\Cms\SalesChannel\Struct\ImageStruct;
use Shopware\Core\Content\Cms\SalesChannel\Struct\TextStruct;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Navigation\NavigationPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Dynamically populates the homepage "Choose what to knit" (.hw-home-projects)
 * two-card block from live catalog data (owner 11.12.2026):
 *   - left card: newest uploaded active digital PDF pattern (createdAt DESC)
 *   - right card: bestselling active digital PDF pattern (sales DESC, distinct from left)
 */
final class HomeProjectsPatternsSubscriber implements EventSubscriberInterface
{
    private const COPY_BY_LOCALE = [
        'de' => [
            'subtitle' => 'Digitale Strickanleitung (PDF)',
            'cta' => 'Anleitung ansehen',
        ],
        'fr' => [
            'subtitle' => 'Modèle de tricot numérique (PDF)',
            'cta' => 'Voir le modèle',
        ],
        'ru' => [
            'subtitle' => 'Цифровая схема вязания (PDF)',
            'cta' => 'Посмотреть схему',
        ],
        'en' => [
            'subtitle' => 'Digital knitting pattern (PDF)',
            'cta' => 'View the pattern',
        ],
    ];

    public function __construct(
        private readonly SalesChannelRepository $salesChannelProductRepository,
        private readonly SeoUrlPlaceholderHandlerInterface $seoUrlPlaceholderHandler,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            NavigationPageLoadedEvent::class => ['onNavigationPageLoaded', -20],
        ];
    }

    public function onNavigationPageLoaded(NavigationPageLoadedEvent $event): void
    {
        $cmsPage = $event->getPage()->getCmsPage();
        if ($cmsPage === null || $cmsPage->getSections() === null) {
            return;
        }

        $targetBlock = null;
        foreach ($cmsPage->getSections() as $section) {
            $blocks = $section->getBlocks();
            if ($blocks === null) {
                continue;
            }
            foreach ($blocks as $block) {
                $cssClass = (string) ($block->getCssClass() ?? '');
                if (preg_match('/(^|\s)hw-home-projects(\s|$)/', $cssClass) === 1) {
                    $targetBlock = $block;
                    break 2;
                }
            }
        }

        if ($targetBlock === null || $targetBlock->getSlots() === null) {
            return;
        }

        $context = $event->getSalesChannelContext();
        $newest = $this->fetchNewestPattern($context);
        if ($newest === null) {
            return;
        }
        $bestseller = $this->fetchBestsellerPattern($context, $newest->getId());

        $locale = strtolower(explode('-', (string) $context->getLanguageInfo()->localeCode)[0]);
        $copy = self::COPY_BY_LOCALE[$locale] ?? self::COPY_BY_LOCALE['en'];

        $this->applyCard($targetBlock->getSlots()->getSlot('left-image'), $targetBlock->getSlots()->getSlot('left-text'), $newest, $copy);
        if ($bestseller !== null) {
            $this->applyCard($targetBlock->getSlots()->getSlot('center-image'), $targetBlock->getSlots()->getSlot('center-text'), $bestseller, $copy);
        }
    }

    private function basePatternCriteria(): Criteria
    {
        return (new Criteria())
            ->addFilter(new EqualsFilter('active', true))
            ->addFilter(new EqualsFilter('parentId', null))
            ->addFilter(new EqualsFilter('type', ProductDefinition::TYPE_DIGITAL))
            ->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('coverId', null)]))
            ->addAssociation('cover.media');
    }

    private function fetchNewestPattern(SalesChannelContext $context): ?SalesChannelProductEntity
    {
        $criteria = $this->basePatternCriteria()
            ->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING))
            ->setLimit(1);

        $first = $this->salesChannelProductRepository->search($criteria, $context)->first();

        return $first instanceof SalesChannelProductEntity ? $first : null;
    }

    private function fetchBestsellerPattern(SalesChannelContext $context, string $excludeId): ?SalesChannelProductEntity
    {
        $criteria = $this->basePatternCriteria()
            ->addSorting(new FieldSorting('sales', FieldSorting::DESCENDING))
            ->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING))
            ->setLimit(4);

        foreach ($this->salesChannelProductRepository->search($criteria, $context)->getEntities() as $candidate) {
            if ($candidate instanceof SalesChannelProductEntity && $candidate->getId() !== $excludeId) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array{subtitle: string, cta: string} $copy
     */
    private function applyCard(mixed $imageSlot, mixed $textSlot, SalesChannelProductEntity $pattern, array $copy): void
    {
        $media = $pattern->getCover()?->getMedia();
        $name = trim((string) ($pattern->getTranslation('name') ?? $pattern->getName() ?? ''));
        if ($media === null || $name === '') {
            return;
        }

        $url = $this->seoUrlPlaceholderHandler->generate('frontend.detail.page', ['productId' => $pattern->getId()]);

        if ($imageSlot !== null) {
            $data = $imageSlot->getData();
            if ($data instanceof ImageStruct) {
                $data->setMedia($media);
                $data->setMediaId($media->getId());
                $data->setUrl($url);
            }
            $config = $imageSlot->getConfig() ?? [];
            $config['url'] = array_merge($config['url'] ?? ['source' => 'static'], ['value' => $url]);
            $imageSlot->setConfig($config);
            $translated = $imageSlot->getTranslated();
            $translatedConfig = \is_array($translated['config'] ?? null) ? $translated['config'] : $config;
            $translatedConfig['url'] = array_merge($translatedConfig['url'] ?? ['source' => 'static'], ['value' => $url]);
            $translated['config'] = $translatedConfig;
            $imageSlot->setTranslated($translated);
            $fieldConfig = $imageSlot->getFieldConfig();
            if ($fieldConfig !== null && $fieldConfig->get('url') !== null) {
                $fieldConfig->get('url')->assign(['value' => $url]);
            }
        }

        if ($textSlot !== null) {
            $data = $textSlot->getData();
            if ($data instanceof TextStruct) {
                $data->setContent(self::renderCardHtml($name, $url, $copy['subtitle'], $copy['cta']));
            }
        }
    }

    public static function renderCardHtml(string $name, string $url, string $subtitle, string $cta): string
    {
        $escUrl = htmlspecialchars($url, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $escName = htmlspecialchars($name, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $escSub = htmlspecialchars($subtitle, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $escCta = htmlspecialchars($cta, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

        return sprintf(
            '<h3><a href="%s">%s</a></h3><p>%s</p><p><a href="%s">%s</a></p>',
            $escUrl,
            $escName,
            $escSub,
            $escUrl,
            $escCta
        );
    }
}
