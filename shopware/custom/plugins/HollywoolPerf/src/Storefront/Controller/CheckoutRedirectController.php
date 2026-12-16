<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Controller;

use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class CheckoutRedirectController extends StorefrontController
{
    #[Route(
        path: '/checkout',
        name: 'frontend.hollywool.checkout.index',
        options: ['seo' => false],
        defaults: [PlatformRequest::ATTRIBUTE_NO_STORE => true],
        methods: [Request::METHOD_GET]
    )]
    public function index(): Response
    {
        return $this->redirectToRoute('frontend.checkout.cart.page');
    }
}
