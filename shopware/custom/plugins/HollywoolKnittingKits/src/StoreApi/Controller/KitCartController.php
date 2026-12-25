<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\StoreApi\Controller;

use Hollywool\KnittingKits\Cart\KitCustomFieldPayloadSanitizerProcessor;
use Hollywool\KnittingKits\Kit\PatternRate;
use Hollywool\KnittingKits\Service\KitAtomicAddService;
use Hollywool\KnittingKits\Service\KnittingKitsConfig;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Store API entry for atomic kit add. Hidden until wave 7: with storefrontVisible
 * off, the route answers 404 before touching the cart.
 */
#[Route(defaults: ['_routeScope' => ['store-api']])]
final class KitCartController extends AbstractController
{
    public function __construct(
        private readonly KitAtomicAddService $kitAdd,
        private readonly KnittingKitsConfig $config,
        private readonly ?\Hollywool\Loyalty\Cart\KitPatternRedemption $patternRedemption = null,
    ) {
    }

    #[Route(
        path: '/store-api/hollywool/kit/add',
        name: 'store-api.hollywool.kit.add',
        methods: ['POST'],
    )]
    public function add(Request $request, SalesChannelContext $context): Response
    {
        if (!$this->config->storefrontVisible($context->getSalesChannelId())) {
            // Wave 7 opens the kit page; until then the route does not exist for shoppers.
            return new JsonResponse(
                ['success' => false, 'reason' => 'storefront_not_visible'],
                Response::HTTP_NOT_FOUND,
            );
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!\is_array($payload)) {
            return new JsonResponse(['success' => false, 'reason' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        $recipeKey = (string) ($payload['recipeKey'] ?? '');
        $idempotencyKey = (string) ($payload['idempotencyKey'] ?? '');
        $revision = $payload['revision'] ?? null;
        $roles = $payload['roleVariants'] ?? [];
        $points = \array_key_exists('patternPoints', $payload) ? $payload['patternPoints'] : 0;
        $editPoints = \array_key_exists('editPatternPoints', $payload) ? $payload['editPatternPoints'] : false;
        if ($recipeKey === '' || !\is_array($roles) || !\is_int($revision) || !\is_int($points) || !\is_bool($editPoints)) {
            return new JsonResponse(['success' => false, 'reason' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
        }

        // The request names the rate its points were priced at. When that is not the current rate, it is
        // refused: the buyer is asked to reload the page, nothing is spent. Without the field it passes
        // only at the default rate. (The same decision as on the kit page, see PatternRate.)
        $pricedAtRate = $payload['patternPointsRate'] ?? null;
        $postedRate = \is_int($pricedAtRate) && $pricedAtRate > 0 ? $pricedAtRate : null;
        if ($points > 0 && $this->patternRedemption !== null
            && PatternRate::changed($points, $postedRate, $this->patternRedemption->currentRate($context), $pricedAtRate !== null)) {
            return new JsonResponse(['success' => false, 'reason' => 'pattern_points_rate_changed'], Response::HTTP_CONFLICT);
        }

        $roleVariants = [];
        foreach ($roles as $role => $variantId) {
            if (!\is_string($role) || !\is_string($variantId)) {
                continue;
            }
            $roleVariants[$role] = $variantId;
        }

        $patternProductId = isset($payload['includePatternProductId'])
            ? (string) $payload['includePatternProductId']
            : null;
        if ($patternProductId !== null && $patternProductId !== '' && !Uuid::isValid($patternProductId)) {
            return new JsonResponse(['success' => false, 'reason' => 'invalid_pattern_id'], Response::HTTP_BAD_REQUEST);
        }

        $result = $this->kitAdd->add(
            $context,
            $recipeKey,
            $roleVariants,
            $patternProductId !== '' ? $patternProductId : null,
            $idempotencyKey,
            $revision,
            patternPoints: $points,
            editPatternPoints: $editPoints,
            patternPointsRate: $postedRate,
        );

        $cart = $result['cart'];
        KitCustomFieldPayloadSanitizerProcessor::sanitizeCart($cart);
        $status = $result['success'] ? Response::HTTP_OK : Response::HTTP_CONFLICT;

        return new JsonResponse(
            [
                'success' => $result['success'],
                'reason' => $result['reason'],
                'cart' => $cart,
            ],
            $status,
        );
    }
}
