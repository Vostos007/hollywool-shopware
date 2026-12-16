<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Hollywool\Perf\Storefront\EmergencySwitch;
use Hollywool\Perf\Storefront\GeoIp\SalesCountryLookup;
use Hollywool\Perf\Storefront\GeoIp\ShippingCountryChoice;
use Hollywool\Perf\Storefront\GeoIp\VisitorCountrySource;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Routing\KernelListenerPriorities;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\Event\SalesChannelContextSwitchEvent;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Delivery country from where the visitor connects (owner 07.12: the country decides the
 * shipping cost; the buyer changes it in the cart and at checkout).
 *
 * Only the delivery country of the context is set, through the native context switch route
 * (the same one the cart's country form posts to). The address form is not touched: its
 * country stays empty and required (L366, #959) — the buyer still types the address and picks
 * its country.
 *
 * Once per session and only for a guest whose context still has the sales channel's default
 * country. The decision is stored in the session whatever it was (country set, unknown, not a
 * country we sell to), so a buyer who then picks the default country on purpose keeps it.
 * A first request without a session cookie is skipped: crawlers without cookies never get a
 * stored context, and a real visitor's next request (the header cart widget of the same page)
 * carries the cookie.
 *
 * Page cache: the switch takes effect from the next request. From then on the context
 * country differs from the default, and ShippingCountryCacheSubscriber puts it into the native
 * sw-cache-hash, so a cached page is never served to a visitor of another country. A cached
 * first page still shows the default country's numbers; the card's own quote endpoint
 * (/hollywool/shipping-quote) covers that view.
 *
 * Nothing about the visitor is written but the context country; the address is not stored or
 * logged here.
 *
 * The buyer's own choice (review round 3, finding 1): a delivery country the guest submits through
 * the native context switch (cart country form, checkout address) is marked in the session
 * (ShippingCountryChoice), so the card's quote treats it as chosen even when it is the default
 * country. The subscriber's own switch is not a choice and leaves no mark.
 *
 * Failures (review round 3, finding 3, 07.12): an exception in the lookup or in the switch is
 * caught, logged by its class only (a GeoIP message can carry the address) and the request goes
 * on. The session is marked decided only after the decision went through; a failed attempt is
 * counted and the next request tries again, at most MAX_ATTEMPTS times per session.
 *
 * The request that switches: the native ContextSwitchRoute reloads the context after saving it
 * and puts it on the current request (Shopware 6.7.12.1, ContextSwitchRoute::switchContext and
 * SalesChannelContextService::get), but it reloads with the sales channel and the token only, so
 * that context carries the sales channel's DEFAULT language, currency and domain (stand 07.12: a
 * ru-RU page rendered with lang="en-GB" and was cached under the new country's hash). The context
 * is therefore built once more with the request's own language, currency and domain, the
 * parameters the native SalesChannelRequestContextResolver uses, and the controller of this same
 * request reads the new country in the right language. A page served from the HTTP cache before
 * the switch still shows the default country's numbers; the card's quote endpoint answers with
 * the context country and its tariff, and the card redraws its scale from that one answer.
 */
class VisitorShippingCountrySubscriber implements EventSubscriberInterface
{
    public const SESSION_KEY = 'hollywool.visitor_country_decided';
    public const CONFIG_KEY = 'HollywoolPerf.config.visitorShippingCountryEnabled';
    public const FAILURES_KEY = 'hollywool.visitor_country_failures';
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly VisitorCountrySource $countrySource,
        private readonly SalesCountryLookup $salesCountries,
        private readonly AbstractContextSwitchRoute $contextSwitchRoute,
        private readonly SystemConfigService $systemConfig,
        private readonly LoggerInterface $logger,
        private readonly RequestStack $requestStack,
        private readonly SalesChannelContextServiceInterface $contextService,
    ) {
    }

    /** True while this subscriber's own switch runs: that switch is not the buyer's choice. */
    private bool $switching = false;

    public static function getSubscribedEvents(): array
    {
        return [
            // After the native context resolver, which runs at this priority on the same event.
            KernelEvents::CONTROLLER => [
                ['onController', KernelListenerPriorities::KERNEL_CONTROLLER_EVENT_CONTEXT_RESOLVE - 10],
            ],
            // Dispatched by the native route after the new context was saved.
            SalesChannelContextSwitchEvent::class => 'onContextSwitched',
        ];
    }

    /**
     * Pure gate, separate from Shopware types so it is tested without a kernel.
     */
    public static function shouldDecide(
        bool $isMainRequest,
        bool $isStorefront,
        bool $hasSessionCookie,
        bool $alreadyDecided,
        bool $isCustomer,
        bool $hasDefaultCountry,
    ): bool {
        return $isMainRequest && $isStorefront && $hasSessionCookie && !$alreadyDecided
            && !$isCustomer && $hasDefaultCountry;
    }

    /**
     * The country to switch to, or null to leave the context as it is.
     */
    public static function targetCountryId(?string $salesCountryId, string $currentCountryId): ?string
    {
        if ($salesCountryId === null || $salesCountryId === '' || $salesCountryId === $currentCountryId) {
            return null;
        }

        return $salesCountryId;
    }

    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        if (!$context instanceof SalesChannelContext || !$request->hasSession()) {
            return;
        }
        $session = $request->getSession();
        $current = $context->getShippingLocation()->getCountry()->getId();

        if (!self::shouldDecide(
            $event->isMainRequest(),
            $this->isStorefront($request),
            $request->hasPreviousSession(),
            (bool) $session->get(self::SESSION_KEY, false),
            $context->getCustomer() !== null,
            $current === $context->getSalesChannel()->getCountryId(),
        )) {
            return;
        }
        if (!EmergencySwitch::isOn($this->systemConfig, self::CONFIG_KEY, $context->getSalesChannelId())) {
            return;
        }

        try {
            $iso = $this->countrySource->countryIso($request);
            $country = $iso === null ? null : $this->salesCountries->byIso($iso, $context);
            $target = self::targetCountryId($country?->getId(), $current);
            if ($target !== null) {
                $this->switching = true;
                try {
                    $this->contextSwitchRoute->switchContext(new RequestDataBag(['countryId' => $target]), $context);
                } finally {
                    $this->switching = false;
                }
                // Puts the rebuilt context on the current request (native service behaviour).
                $this->contextService->get(new SalesChannelContextServiceParameters(
                    $context->getSalesChannelId(),
                    $context->getToken(),
                    $context->getLanguageId(),
                    $context->getCurrencyId(),
                    $context->getDomainId(),
                ));
            }
        } catch (\Throwable $e) {
            $attempt = (int) $session->get(self::FAILURES_KEY, 0) + 1;
            $session->set(self::FAILURES_KEY, $attempt);
            if ($attempt >= self::MAX_ATTEMPTS) {
                $session->set(self::SESSION_KEY, true);
            }
            $this->logger->warning('hollywool.visitor_country.failed', ['error' => $e::class, 'attempt' => $attempt]);

            return;
        }

        // Decided once, whatever the answer: an unknown origin is not asked again.
        $session->set(self::SESSION_KEY, true);
        $session->remove(self::FAILURES_KEY);
    }

    /**
     * A guest's delivery country submitted through the native switch is the buyer's choice.
     */
    public function onContextSwitched(SalesChannelContextSwitchEvent $event): void
    {
        if ($this->switching || $event->getSalesChannelContext()->getCustomer() !== null) {
            return;
        }
        $countryId = $event->getRequestDataBag()->get('countryId');
        if (!\is_string($countryId) || $countryId === '') {
            return;
        }
        $request = $this->requestStack->getMainRequest();
        if ($request === null || !$request->hasSession()) {
            return;
        }
        $session = $request->getSession();
        $session->set(ShippingCountryChoice::SESSION_KEY, true);
        // A chosen country is never overridden by the automatic one.
        $session->set(self::SESSION_KEY, true);
    }

    private function isStorefront(Request $request): bool
    {
        $scope = $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []);

        return \in_array(StorefrontRouteScope::ID, (array) $scope, true);
    }
}
