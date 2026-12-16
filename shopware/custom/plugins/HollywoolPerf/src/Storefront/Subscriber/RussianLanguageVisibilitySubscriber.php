<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Pagelet\Header\HeaderPageletLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class RussianLanguageVisibilitySubscriber implements EventSubscriberInterface
{
    private const RUSSIAN_PUBLIC_RELEASE_CONFIG = 'HollywoolPerf.config.russianPublicReleaseEnabled';

    public function __construct(private readonly SystemConfigService $systemConfigService)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [HeaderPageletLoadedEvent::class => 'onHeaderLoaded'];
    }

    public function onHeaderLoaded(HeaderPageletLoadedEvent $event): void
    {
        $salesChannelId = $event->getSalesChannelContext()->getSalesChannelId();
        if ((bool) $this->systemConfigService->get(self::RUSSIAN_PUBLIC_RELEASE_CONFIG, $salesChannelId)) {
            return;
        }

        $languages = $event->getPagelet()->getLanguages();
        foreach ($languages as $language) {
            $translationCode = $language->getTranslationCode();
            if ($translationCode !== null && str_starts_with(strtolower((string) $translationCode->getCode()), 'ru')) {
                $languages->remove($language->getId());
            }
        }
    }
}
