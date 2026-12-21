<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Controller;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\WheelService;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Wheel spin endpoint. The request body is never read: the server picks the sector
 * itself from the customer, the day and the pick key. The route carries
 * _loginRequired: a guest or unauthenticated visitor on this JSON route receives
 * HTTP 403 ("Customer is not logged in.") from the core before the controller runs;
 * the flag and guest checks below stay as a second line (404) for direct callers.
 * The Origin header must carry the shop host before anything is spun. A prize
 * switch that is off or a refused award answers awardingOff with HTTP 200, without
 * a row.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID], '_loginRequired' => true, PlatformRequest::ATTRIBUTE_NO_STORE => true])]
class WheelController extends StorefrontController
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly WheelService $wheels,
        private readonly OriginGuard $origins,
    ) {
    }

    #[Route(path: '/account/club/wheel/spin', name: 'frontend.hollywool.engage.wheel.spin', methods: ['POST'], defaults: ['XmlHttpRequest' => true])]
    public function spin(Request $request, SalesChannelContext $context): JsonResponse
    {
        if (!$this->config->wheel($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);
        }

        return new JsonResponse($this->wheels->spin(
            $customer->getId(),
            $context->getSalesChannelId(),
            $context->getContext(),
            new \DateTimeImmutable('now'),
        ));
    }
}
