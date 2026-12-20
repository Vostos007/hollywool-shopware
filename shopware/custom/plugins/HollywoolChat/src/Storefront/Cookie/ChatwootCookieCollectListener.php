<?php declare(strict_types=1);

namespace Hollywool\Chat\Storefront\Cookie;

use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Service\CookieProvider;
use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;

final class ChatwootCookieCollectListener
{
    /**
     * Чат работает всегда (решение владельца 06.09), поэтому его куки объявлены
     * технически необходимыми, а не «удобством»: группа comfort features
     * переключаема, и тумблер, который ничего не выключает, вводил бы покупателя
     * в заблуждение. Объявляются куки, которые ставит сам виджет Chatwoot —
     * прежней куки-разрешения больше нет, согласие не спрашивается.
     */
    public function __invoke(CookieGroupCollectEvent $event): void
    {
        $group = $event->cookieGroupCollection->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED);
        if ($group === null) {
            return;
        }

        $entries = $group->getEntries() ?? new CookieEntryCollection();
        $group->setEntries($entries);

        $entry = new CookieEntry('cw_conversation');
        $entry->name = 'hollywool.chatwoot.cookie.name';
        $entry->description = 'hollywool.chatwoot.cookie.description';
        $entries->add($entry);

        // SDK 4.17 при опознании посетителя ставит ещё и семейство `cw_user_*`
        // (docs/audit/CHATWOOT_UPGRADE_AUDIT_2026-08-26.md, строки 71-72). Раз чат
        // грузится без согласия и чистки куки больше нет, эти куки остаются у
        // посетителя — значит, обязаны быть названы в раскрытии, а не молчать.
        $userEntry = new CookieEntry('cw_user_*');
        $userEntry->name = 'hollywool.chatwoot.cookie.user.name';
        $userEntry->description = 'hollywool.chatwoot.cookie.user.description';
        $entries->add($userEntry);
    }
}
