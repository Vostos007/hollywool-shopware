<?php declare(strict_types=1);

namespace Hollywool\Perf\Api;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class ProductStockApiController extends AbstractController
{
    /**
     * @param EntityRepository<\Shopware\Core\Content\Product\ProductCollection> $productRepository
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityRepository $productRepository,
    ) {
    }

    #[Route(path: '/api/_action/hollywool/product-stock/compare-and-set', name: 'api.action.hollywool.product_stock.compare_and_set', methods: ['POST'])]
    public function compareAndSet(Request $request, Context $context): JsonResponse
    {
        if ($context->getVersionId() !== Defaults::LIVE_VERSION) {
            return new JsonResponse(['error' => 'stock compare-and-set requires live version'], 400);
        }

        $payload = json_decode($request->getContent(), true);
        $updates = \is_array($payload) ? ($payload['updates'] ?? null) : null;
        if (!\is_array($updates) || \count($updates) > 100) {
            return new JsonResponse(['error' => 'updates must be an array of at most 100 items'], 400);
        }

        foreach ($updates as $update) {
            if (!\is_array($update)
                || !\is_string($update['id'] ?? null)
                || !Uuid::isValid($update['id'])
                || !\is_int($update['expectedStock'] ?? null)
                || !\is_int($update['stock'] ?? null)
                || $update['stock'] < 0
            ) {
                return new JsonResponse(['error' => 'invalid stock update'], 400);
            }
        }

        $attempt = 0;
        while (true) {
            ++$attempt;
            try {
                $result = $this->connection->transactional(function () use ($updates, $context): array {
                    $applied = [];
                    $conflicts = [];
                    $writes = [];
                    foreach ($updates as $update) {
                        $actualStock = $this->connection->fetchOne(
                            'SELECT `stock` FROM `product` WHERE `id` = :id AND `version_id` = :versionId FOR UPDATE',
                            [
                                'id' => Uuid::fromHexToBytes($update['id']),
                                'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                            ],
                            ['id' => ParameterType::BINARY, 'versionId' => ParameterType::BINARY]
                        );
                        if ($actualStock === false || (int) $actualStock !== $update['expectedStock']) {
                            $conflicts[] = [
                                'id' => $update['id'],
                                'expectedStock' => $update['expectedStock'],
                                'actualStock' => $actualStock === false ? null : (int) $actualStock,
                            ];
                            continue;
                        }

                        $writes[] = ['id' => $update['id'], 'stock' => $update['stock']];
                        $applied[] = $update['id'];
                    }

                    if ($writes !== []) {
                        $this->productRepository->update($writes, $context);
                    }

                    return ['applied' => $applied, 'conflicts' => $conflicts];
                });
                break;
            } catch (DriverException $exception) {
                $retryable = $exception->getCode() === 1020 || $exception instanceof RetryableException;
                if (!$retryable || $attempt >= 3) {
                    throw $exception;
                }
            }
        }

        return new JsonResponse($result);
    }
}
