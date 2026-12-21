<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Controller;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\RatingService;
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
 * Full weekly rating page of the club (up to 50 places). Requires a logged-in
 * non-guest customer and both the club and rating flags; never cached or indexed.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID], '_loginRequired' => true, PlatformRequest::ATTRIBUTE_NO_STORE => true])]
class RatingController extends StorefrontController
{
    public function __construct(
        private readonly GenericPageLoader $pageLoader,
        private readonly EngageConfig $config,
        private readonly RatingService $ratings,
    ) {
    }

    #[Route(path: '/account/club/rating', name: 'frontend.hollywool.engage.rating', methods: ['GET'])]
    public function rating(Request $request, SalesChannelContext $context): Response
    {
        if (!$this->config->rating($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }

        $page = $this->pageLoader->load($request, $context);
        $page->getMetaInformation()?->setRobots('noindex,nofollow');

        $rating = $this->ratings->state(
            $customer->getId(),
            $context->getSalesChannelId(),
            new \DateTimeImmutable('now'),
            50,
        );

        return $this->renderStorefront('@HollywoolEngage/storefront/page/account/club/rating.html.twig', [
            'page' => $page,
            'rating' => $rating,
        ]);
    }
}
