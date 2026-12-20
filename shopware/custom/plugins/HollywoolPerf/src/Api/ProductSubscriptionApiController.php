<?php declare(strict_types=1);

namespace Hollywool\Perf\Api;

use Hollywool\Perf\Service\ProductSubscriptionService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class ProductSubscriptionApiController extends AbstractController
{
    public function __construct(private readonly ProductSubscriptionService $subscriptionService)
    {
    }

    #[Route(path: '/api/_action/hollywool/product-subscription/notify-restocked', name: 'api.action.hollywool.product_subscription.notify_restocked', methods: ['POST'])]
    public function notifyRestocked(Request $request, Context $context): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        if (!\is_array($payload)) {
            $payload = [];
        }

        $productIds = $payload['productIds'] ?? [];
        if (!\is_array($productIds)) {
            $productIds = [];
        }

        $summary = $this->subscriptionService->notifyRestocked(
            array_values(array_filter($productIds, 'is_string')),
            $context,
            (bool) ($payload['dryRun'] ?? false)
        );

        return new JsonResponse($summary);
    }
}
