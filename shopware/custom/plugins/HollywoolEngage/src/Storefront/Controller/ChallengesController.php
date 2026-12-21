<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Controller;

use Hollywool\Engage\Service\ChallengeService;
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

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID], '_loginRequired' => true, PlatformRequest::ATTRIBUTE_NO_STORE => true])]
class ChallengesController extends StorefrontController
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly ChallengeService $challenges,
        private readonly OriginGuard $origins,
    ) {
    }

    #[Route(path: '/account/club/challenges/claim', name: 'frontend.hollywool.engage.challenges.claim', methods: ['POST'], defaults: ['XmlHttpRequest' => true])]
    public function claim(Request $request, SalesChannelContext $context): JsonResponse
    {
        if (!$this->config->challenges($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);
        }
        $body = $request->request->all();
        $key = $body['key'] ?? null;
        if (!\is_string($key) || mb_strlen($key) > 32) {
            return new JsonResponse(['ok' => false, 'reason' => 'badRequest']);
        }

        return new JsonResponse($this->challenges->claim(
            $customer->getId(),
            $context->getSalesChannelId(),
            $key,
            new \DateTimeImmutable('now'),
            $context->getContext(),
        ));
    }
}
