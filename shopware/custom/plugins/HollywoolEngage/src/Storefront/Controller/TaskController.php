<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Controller;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\TaskService;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Task endpoints of the club page: collecting a reward, marking a manual task and
 * answering the code word. Form bodies, JSON answers, no caching. The routes carry
 * _loginRequired: a guest or unauthenticated visitor on these JSON routes receives
 * HTTP 403 ("Customer is not logged in.") from the core before the controller runs;
 * the flag and guest checks below stay as a second line (404) for direct callers.
 * The Origin header must carry the shop host before anything is read or written.
 * A parameter that is not a string answers the promised refusal without a PHP
 * warning; lengths are measured after trim. An awarding switch that is off or a
 * refused award answers awardingOff with HTTP 200, without touching the completion.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID], '_loginRequired' => true, PlatformRequest::ATTRIBUTE_NO_STORE => true])]
class TaskController extends StorefrontController
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly TaskService $tasks,
        private readonly OriginGuard $origins,
    ) {
    }

    #[Route(path: '/account/club/tasks/claim', name: 'frontend.hollywool.engage.tasks.claim', methods: ['POST'], defaults: ['XmlHttpRequest' => true])]
    public function claim(Request $request, SalesChannelContext $context): JsonResponse
    {
        if (!$this->config->tasks($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);
        }
        $key = $request->request->get('key', '');
        if (!\is_string($key)) {
            return new JsonResponse(['ok' => false, 'reason' => 'nothing']);
        }
        $key = trim($key);
        if ($key === '' || mb_strlen($key) > 64) {
            return new JsonResponse(['ok' => false, 'reason' => 'nothing']);
        }

        return new JsonResponse($this->tasks->claim(
            $customer->getId(),
            $key,
            $context->getSalesChannelId(),
            $context->getContext(),
            new \DateTimeImmutable('now'),
        ));
    }

    /**
     * The customer pressed a manual task button: the server writes the completion
     * when the key belongs to the manual plan. The same guard order as claim:
     * tasks flag, member, Origin, then the key.
     */
    #[Route(path: '/account/club/tasks/done', name: 'frontend.hollywool.engage.tasks.done', methods: ['POST'], defaults: ['XmlHttpRequest' => true])]
    public function done(Request $request, SalesChannelContext $context): JsonResponse
    {
        if (!$this->config->tasks($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);
        }
        $key = $request->request->get('key', '');
        if (!\is_string($key)) {
            return new JsonResponse(['ok' => false, 'reason' => 'nothing']);
        }
        $key = trim($key);
        if ($key === '' || mb_strlen($key) > 64) {
            return new JsonResponse(['ok' => false, 'reason' => 'nothing']);
        }

        return new JsonResponse($this->tasks->done(
            $customer->getId(),
            $key,
            $context->getSalesChannelId(),
            new \DateTimeImmutable('now'),
        ));
    }

    #[Route(path: '/account/club/tasks/codeword', name: 'frontend.hollywool.engage.tasks.codeword', methods: ['POST'], defaults: ['XmlHttpRequest' => true])]
    public function codeword(Request $request, SalesChannelContext $context): JsonResponse
    {
        if (!$this->config->tasks($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);
        }
        $word = $request->request->get('word', '');
        if (!\is_string($word)) {
            return new JsonResponse(['ok' => false, 'reason' => 'wrongWord']);
        }
        $word = trim($word);
        if (mb_strlen($word) > 64) {
            return new JsonResponse(['ok' => false, 'reason' => 'wrongWord']);
        }

        return new JsonResponse($this->tasks->codeword(
            $customer->getId(),
            $context->getSalesChannelId(),
            $word,
            new \DateTimeImmutable('now'),
        ));
    }
}
