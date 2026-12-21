<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Controller;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Service\TaskService;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Storefront\Page\GenericPageLoader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The club page: heading, intro, the tasks block, the calendar grid and a games
 * block. The route needs a logged-in customer and the club flag. A visitor without
 * a session is sent to the login page by the core before this controller runs
 * (_loginRequired on the class); the flag check and the guest checks below answer
 * 404 for everyone who does reach the method. With the tasks block on, the visit of
 * the day is written here (a switched off daily task writes nothing).
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID], '_loginRequired' => true, PlatformRequest::ATTRIBUTE_NO_STORE => true])]
class ClubController extends StorefrontController
{
    public function __construct(
        private readonly GenericPageLoader $pageLoader,
        private readonly EngageConfig $config,
        private readonly ProfileStore $profiles,
        private readonly TaskService $tasks,
    ) {
    }

    #[Route(path: '/account/club', name: 'frontend.hollywool.engage.club', methods: ['GET'])]
    public function club(Request $request, SalesChannelContext $context): Response
    {
        if (!$this->config->club($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }

        $page = $this->pageLoader->load($request, $context);
        $page->getMetaInformation()?->setRobots('noindex,nofollow');
        $this->profiles->ensureProfile($customer->getId(), $context->getSalesChannelId());
        if ($this->config->tasks($context->getSalesChannelId())) {
            try {
                $this->tasks->recordDailyVisit($customer->getId(), $context->getSalesChannelId(), new \DateTimeImmutable('now'));
            } catch (\InvalidArgumentException) {
                // daily_visit switched off (0 points): the visit writes nothing.
            }
        }

        return $this->renderStorefront('@HollywoolEngage/storefront/page/account/club/index.html.twig', [
            'page' => $page,
        ]);
    }
}
