<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Controller;

use Hollywool\Engage\Service\CalendarService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\OriginGuard;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Door opening endpoint. The request body is never read: the server knows the day
 * itself. The route carries _loginRequired: a guest or unauthenticated visitor on
 * this JSON route receives HTTP 403 ("Customer is not logged in.") from the core
 * before the controller runs; the flag and guest checks below stay as a second line
 * (404) for direct callers. The Origin header must carry the shop host before
 * anything is opened. A prize switch that is off or a refused award answers
 * awardingOff with HTTP 200, without a row.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID], '_loginRequired' => true, PlatformRequest::ATTRIBUTE_NO_STORE => true])]
class CalendarController extends StorefrontController
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly CalendarService $calendars,
        private readonly OriginGuard $origins,
    ) {
    }

    #[Route(path: '/account/club/calendar/open', name: 'frontend.hollywool.engage.calendar.open', methods: ['POST'], defaults: ['XmlHttpRequest' => true])]
    public function open(Request $request, SalesChannelContext $context): JsonResponse
    {
        if (!$this->config->calendar($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);
        }

        return new JsonResponse($this->calendars->open(
            $customer->getId(),
            $context->getSalesChannelId(),
            $context->getContext(),
            new \DateTimeImmutable('now'),
        ));
    }
}
