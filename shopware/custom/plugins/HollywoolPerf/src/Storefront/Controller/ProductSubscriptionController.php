<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Controller;

use Hollywool\Perf\Service\ProductSubscriptionService;
use Hollywool\Perf\Service\NotifyMeCartLink;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItemFactoryRegistry;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class ProductSubscriptionController extends StorefrontController
{
    public function __construct(
        private readonly ProductSubscriptionService $subscriptionService,
        private readonly NotifyMeCartLink $cartLink,
        private readonly CartService $cartService,
        private readonly LineItemFactoryRegistry $lineItemFactoryRegistry
    ) {
    }

    #[Route(path: '/hollywool/product-subscription/subscribe', name: 'frontend.hollywool.product_subscription.subscribe', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function subscribe(Request $request, SalesChannelContext $context): Response
    {
        $email = trim((string) $request->request->get('email'));
        $productId = (string) $request->request->get('productId');
        $notificationConsent = $request->request->getBoolean('notificationConsent');
        $marketingOptIn = $request->request->getBoolean('marketingConsent');

        if (!filter_var($email, \FILTER_VALIDATE_EMAIL) || !Uuid::isValid($productId)) {
            return $this->subscriptionResponse($request, false, 'hollywool.stock.subscribeInvalidEmail');
        }

        if (!$notificationConsent) {
            return $this->subscriptionResponse($request, false, 'hollywool.stock.subscribeConsentRequired');
        }

        try {
            $this->subscriptionService->subscribe(
                $productId,
                $email,
                $context->getSalesChannelId(),
                $context->getContext()->getLanguageId(),
                $context->getCustomerId(),
                $notificationConsent,
                $marketingOptIn
            );
        } catch (\InvalidArgumentException $e) {
            return $this->subscriptionResponse($request, false, 'error.message-default');
        }

        return $this->subscriptionResponse($request, true, 'hollywool.stock.subscribeSuccess');
    }

    #[Route(
        path: '/hw/notify-me/cart',
        name: 'frontend.hollywool.product_subscription.cart',
        options: ['seo' => false],
        defaults: [PlatformRequest::ATTRIBUTE_NO_STORE => true],
        methods: [Request::METHOD_GET]
    )]
    public function cartLink(Request $request, SalesChannelContext $context): Response
    {
        try {
            $payload = $this->cartLink->verify(
                $request->query->all(),
                time(),
                (string) $request->attributes->get(RequestTransformer::STOREFRONT_URL),
                $context->getSalesChannelId()
            );
        } catch (\InvalidArgumentException) {
            return new Response('', Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-store']);
        }

        try {
            $cart = $this->cartService->getCart($context->getToken(), $context);
            if (!$cart->has($payload['productId'])) {
                $lineItem = $this->lineItemFactoryRegistry->create([
                    'id' => $payload['productId'],
                    'referencedId' => $payload['productId'],
                    'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
                    'quantity' => $payload['quantity'],
                ], $context);
                $this->cartService->add($cart, $lineItem, $context);
                $this->addFlash(self::SUCCESS, $this->trans('checkout.addToCartSuccess', ['%count%' => $payload['quantity']]));
            }
        } catch (\Throwable) {
            $this->addFlash(self::DANGER, $this->trans('error.message-default'));

            return $this->redirectToRoute('frontend.checkout.cart.page');
        }

        if ($context->getCustomerId() === null) {
            return $this->redirectToRoute('frontend.account.login.page', [
                'redirectTo' => 'frontend.checkout.cart.page',
            ]);
        }

        return $this->redirectToRoute('frontend.checkout.cart.page');
    }

    private function subscriptionResponse(Request $request, bool $success, string $snippet): Response
    {
        if ($request->isXmlHttpRequest()) {
            return new JsonResponse([
                'success' => $success,
                'message' => $this->trans($snippet),
            ], $success ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
        }

        $this->addFlash($success ? self::SUCCESS : self::DANGER, $this->trans($snippet));

        return new RedirectResponse($request->headers->get('referer') ?: '/');
    }
}
