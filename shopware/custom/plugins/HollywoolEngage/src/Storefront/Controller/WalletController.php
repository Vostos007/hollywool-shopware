<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Controller;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\EnergyService;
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
 * An empty POST exchanges the configured coin price for one energy unit.
 * The route carries _loginRequired and XmlHttpRequest => true, so on an XHR
 * request from a guest or anonymous visitor the Shopware core answers 403
 * (Customer is not logged in.) before the controller runs.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID], '_loginRequired' => true, PlatformRequest::ATTRIBUTE_NO_STORE => true])]
class WalletController extends StorefrontController
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly EnergyService $wallet,
        private readonly OriginGuard $origins,
    ) {
    }

    #[Route(path: '/account/club/wallet/energy', name: 'frontend.hollywool.engage.wallet.energy', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function energy(Request $request, SalesChannelContext $context): JsonResponse
    {
        if (!$this->config->energy($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'originDenied'], 403);
        }

        return new JsonResponse($this->wallet->buy(
            $customer->getId(),
            $context->getSalesChannelId(),
            new \DateTimeImmutable('now'),
        ));
    }
}
