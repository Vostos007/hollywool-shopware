<?php declare(strict_types=1);

namespace Hollywool\Perf\Api;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One small, server-side CAS boundary for the catalog target plan.
 * The operation journal lives in the system product translation custom_fields
 * column. Media upload evidence is immutable database state, sealed only after
 * the server hashes the blob from Shopware's media filesystem.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
final class CatalogAtomicCasApiController extends AbstractController
{
    private const MAX_PRODUCTS = 50;
    private const MAX_BODY_BYTES = 1_000_000;
    private const LEDGER_KEY = '_hollywool_catalog_cas';
    private const MAX_PREPARE_FAMILY = 50;
    private const PREPARE_TRANSLATION_COUNT = 4;
    private const HOLD_REASON_NO_PHOTO = 'no_photo';

    /** @var list<string> */
    private const PREPARE_LOCALE_CODES = ['en-GB', 'de-DE', 'fr-FR', 'ru-RU'];

    /** @var list<string> */
    private const PATCH_FIELDS = [
        'name', 'description', 'translations', 'price', 'purchasePrices',
        'media', 'parentId', 'options', 'customFields', 'categories', 'active', 'configurator',
        'taxId', 'manufacturerId', 'minPurchase', 'ean',
    ];

    /** @var array<string, list<string>> */
    private const NESTED_FIELDS = [
        'price' => ['currencyId', 'gross', 'net', 'linked', 'listPrice', 'regulationPrice'],
        'purchasePrices' => ['currencyId', 'gross', 'net', 'linked', 'listPrice', 'regulationPrice'],
        'translations' => ['name', 'description', 'metaTitle', 'metaDescription', 'customFields'],
        'media' => ['id', 'position', 'evidenceOperationId'],
        'categories' => ['id'],
        'options' => ['id'],
        'configurator' => ['id'],
    ];

    /**
     * @param EntityRepository<object> $productRepository
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityRepository $productRepository,
        private readonly ?MediaService $mediaService = null,
    ) {
    }

    #[Route(
        path: '/api/_action/hollywool/catalog/atomic-cas',
        name: 'api.action.hollywool.catalog.atomic_cas',
        methods: ['POST'],
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['product:update']],
    )]
    public function mutate(Request $request, Context $context): JsonResponse
    {
        $normalized = null;
        try {
            $this->assertAdmin($context);
            if ($context->getLanguageId() !== Defaults::LANGUAGE_SYSTEM) {
                throw new CatalogAtomicCasApiException('system language is required', 'catalog_cas_wrong_language', 400);
            }
            if ($context->getVersionId() !== Defaults::LIVE_VERSION) {
                throw new CatalogAtomicCasApiException('live version is required', 'catalog_cas_wrong_version', 400);
            }
            if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
                throw new CatalogAtomicCasApiException('request body is too large', 'catalog_cas_payload_too_large', 413);
            }

            $payload = $this->decode($request);
            $normalized = $this->validatePayload($payload);
            $requestFingerprint = self::hashValue($normalized);

            if ($normalized['action'] === 'receipt') {
                return $this->readReceipt($normalized);
            }
            if ($normalized['action'] === 'prepare') {
                return new JsonResponse($this->prepareFamily($normalized, $context, $requestFingerprint), 200);
            }
            if ($normalized['familyMode'] === true) {
                return new JsonResponse($this->mutatePreparedFamily($normalized, $context, $requestFingerprint), 200);
            }

            // Translation-only edits can collide with a storefront SEO index write.
            // Keep the DAL write and CAS receipt atomic and run indexing through Shopware's queue.
            if ($normalized['action'] === 'apply' && $this->onlyTranslationPatches($normalized['products'])) {
                $context = clone $context;
                $context->addState(EntityIndexerRegistry::USE_INDEXING_QUEUE);
            }

            $receipt = $this->connection->transactional(function () use ($context, $normalized, $requestFingerprint): array {
                $ids = array_column($normalized['products'], 'id');
                $this->lockFamily($ids);
                $states = [];
                $rawCustomFields = [];
                foreach ($ids as $id) {
                    $state = $this->readState($id);
                    $states[$id] = $state['state'];
                    $rawCustomFields[$id] = $state['rawCustomFields'];
                }

                $replay = $this->findReplay($ids, $rawCustomFields, $normalized['operationId'], $requestFingerprint);
                if ($replay !== null) {
                    return $replay;
                }

                $this->assertSourceOperation($normalized, $rawCustomFields, $states);
                $writes = [];
                $finalCustomFields = $rawCustomFields;
                foreach ($normalized['products'] as $product) {
                    $id = $product['id'];
                    $this->assertExpected($id, $states[$id], $product['expected'], $product['patch']);
                    $patch = $product['patch'];
                    $this->assertNoRelationDeletes($states[$id], $patch);
                    $this->assertForeignReferences($id, $patch);
                    $writes[] = $this->dalPatch($id, $patch, $rawCustomFields[$id]);
                    if (array_key_exists('customFields', $patch)) {
                        $finalCustomFields[$id] = $this->mergeCustomFields($rawCustomFields[$id], $patch['customFields']);
                    }
                }

                if ($normalized['action'] === 'activate' && $normalized['products'] === []) {
                    throw new CatalogAtomicCasApiException('activation requires products', 'catalog_cas_invalid_payload', 400);
                }
                if ($writes !== []) {
                    $this->productRepository->update($writes, $context);
                }

                $resultStates = [];
                foreach ($ids as $id) {
                    $resultStates[$id] = $this->readState($id)['state'];
                }
                $resultFingerprint = self::hashValue($resultStates);
                if ($resultFingerprint !== $normalized['expectedResultFingerprint']) {
                    throw new CatalogAtomicCasApiException('expected result fingerprint does not match; HOLD', 'catalog_cas_result_conflict', 409);
                }
                $receipt = [
                    'operationId' => $normalized['operationId'],
                    'action' => $normalized['action'],
                    'status' => 'applied',
                    'resultFingerprint' => $resultFingerprint,
                    'productIds' => $ids,
                ];

                $ledgerWrites = [];
                foreach ($ids as $id) {
                    $customFields = $finalCustomFields[$id];
                    $customFields[self::LEDGER_KEY][$normalized['operationId']] = [
                        'requestFingerprint' => $requestFingerprint,
                        'resultFingerprint' => $resultFingerprint,
                        'receipt' => $receipt,
                    ];
                    $ledgerWrites[] = ['id' => $id, 'customFields' => $customFields];
                }
                $this->productRepository->update($ledgerWrites, $context);

                return $receipt;
            });

            return new JsonResponse($receipt, 200);
        } catch (CatalogAtomicCasApiException $exception) {
            return new JsonResponse([
                'status' => $exception->statusCode === 409 ? 'HOLD' : 'rejected',
                'error' => $exception->errorCode,
                'detail' => $exception->getMessage(),
                'mutated' => false,
                'conflicts' => $exception->conflicts,
            ], $exception->statusCode);
        } catch (\Throwable $exception) {
            if (is_array($normalized) && $normalized['action'] === 'prepare' && $this->isUniqueViolation($exception)) {
                return new JsonResponse([
                    'status' => 'HOLD',
                    'error' => 'catalog_cas_identity_conflict',
                    'detail' => 'a deterministic product id or product number is already owned',
                    'mutated' => false,
                ], 409);
            }
            throw $exception;
        }
    }

    #[Route(
        path: '/api/_action/hollywool/catalog/atomic-cas/media-seal',
        name: 'api.action.hollywool.catalog.atomic_cas_media_seal',
        methods: ['POST'],
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['media:update']],
    )]
    public function sealMedia(Request $request, Context $context): JsonResponse
    {
        try {
            $this->assertAdmin($context);
            if ($context->getLanguageId() !== Defaults::LANGUAGE_SYSTEM) {
                throw new CatalogAtomicCasApiException('system language is required', 'catalog_cas_wrong_language', 400);
            }
            if ($context->getVersionId() !== Defaults::LIVE_VERSION) {
                throw new CatalogAtomicCasApiException('live version is required', 'catalog_cas_wrong_version', 400);
            }
            if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
                throw new CatalogAtomicCasApiException('request body is too large', 'catalog_cas_payload_too_large', 413);
            }
            $payload = $this->decode($request);
            $this->onlyKeys($payload, ['operationId', 'action', 'mediaId', 'sha256']);
            $operationId = strtolower((string) ($payload['operationId'] ?? ''));
            $mediaId = strtolower((string) ($payload['mediaId'] ?? ''));
            $expectedSha = strtolower((string) ($payload['sha256'] ?? ''));
            if (!Uuid::isValid($operationId) || $payload['action'] !== 'seal' || !Uuid::isValid($mediaId) || preg_match('/^[a-f0-9]{64}$/', $expectedSha) !== 1) {
                throw new CatalogAtomicCasApiException('seal requires operationId, mediaId, action=seal, and a SHA-256', 'catalog_cas_invalid_payload', 400);
            }
            if ($this->mediaService === null) {
                throw new CatalogAtomicCasApiException('media filesystem service is unavailable', 'catalog_cas_media_service_unavailable', 503);
            }
            $requestFingerprint = hash('sha256', json_encode(self::canonicalize($this->normalizeSealPayload($operationId, $mediaId, $expectedSha)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), true);
            try {
                $receipt = $this->connection->transactional(function () use ($context, $operationId, $mediaId, $expectedSha, $requestFingerprint): array {
                    $mediaRow = $this->connection->fetchAssociative(
                        'SELECT id FROM media WHERE id = :mediaId FOR UPDATE',
                        ['mediaId' => Uuid::fromHexToBytes($mediaId)],
                        ['mediaId' => ParameterType::BINARY],
                    );
                    if ($mediaRow === false) {
                        throw new CatalogAtomicCasApiException('media does not exist', 'catalog_cas_unknown_media', 422);
                    }
                    $actualSha = $this->hashMediaBlob($mediaId, $context);
                    if (!hash_equals($expectedSha, $actualSha)) {
                        throw new CatalogAtomicCasApiException('media blob SHA-256 does not match the sealed expectation', 'catalog_cas_media_hash_conflict', 409);
                    }
                    $revision = $this->mediaRevision($mediaId, $actualSha);
                    $row = $this->connection->fetchAssociative(
                        'SELECT LOWER(HEX(operation_id)) AS operationId, LOWER(HEX(media_id)) AS mediaId, HEX(request_fingerprint) AS requestFingerprint, HEX(sha256) AS sha256, HEX(media_revision_fingerprint) AS mediaRevisionFingerprint FROM hollywool_catalog_media_evidence WHERE operation_id = :operationId AND media_id = :mediaId FOR UPDATE',
                        ['operationId' => Uuid::fromHexToBytes($operationId), 'mediaId' => Uuid::fromHexToBytes($mediaId)],
                        ['operationId' => ParameterType::BINARY, 'mediaId' => ParameterType::BINARY],
                    );
                    $expected = ['requestFingerprint' => bin2hex($requestFingerprint), 'sha256' => $expectedSha, 'mediaRevisionFingerprint' => bin2hex($revision)];
                    if ($row !== false) {
                        $actual = [
                            'requestFingerprint' => strtolower((string) $row['requestFingerprint']),
                            'sha256' => strtolower((string) $row['sha256']),
                            'mediaRevisionFingerprint' => strtolower((string) $row['mediaRevisionFingerprint']),
                        ];
                        if ($actual !== $expected) {
                            throw new CatalogAtomicCasApiException('media evidence operation is already sealed with another payload', 'catalog_cas_media_evidence_conflict', 409);
                        }
                    } else {
                        $this->connection->insert('hollywool_catalog_media_evidence', [
                            'operation_id' => Uuid::fromHexToBytes($operationId),
                            'media_id' => Uuid::fromHexToBytes($mediaId),
                            'request_fingerprint' => $requestFingerprint,
                            'sha256' => hex2bin($expectedSha),
                            'media_revision_fingerprint' => $revision,
                            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
                        ], [
                            'operation_id' => ParameterType::BINARY,
                            'media_id' => ParameterType::BINARY,
                            'request_fingerprint' => ParameterType::BINARY,
                            'sha256' => ParameterType::BINARY,
                            'media_revision_fingerprint' => ParameterType::BINARY,
                        ]);
                    }
                    return [
                        'operationId' => $operationId,
                        'mediaId' => $mediaId,
                        'sha256' => $expectedSha,
                        'mediaRevisionFingerprint' => bin2hex($revision),
                        'status' => 'sealed',
                    ];
                });
            } catch (\Throwable $exception) {
                if (!$this->isUniqueViolation($exception)) {
                    throw $exception;
                }
                $receipt = $this->connection->transactional(function () use ($operationId, $mediaId, $expectedSha, $requestFingerprint): array {
                    $mediaRow = $this->connection->fetchAssociative(
                        'SELECT id FROM media WHERE id = :mediaId FOR UPDATE',
                        ['mediaId' => Uuid::fromHexToBytes($mediaId)],
                        ['mediaId' => ParameterType::BINARY],
                    );
                    if ($mediaRow === false) {
                        throw new CatalogAtomicCasApiException('media does not exist', 'catalog_cas_unknown_media', 422);
                    }
                    $row = $this->connection->fetchAssociative(
                        'SELECT LOWER(HEX(operation_id)) AS operationId, LOWER(HEX(media_id)) AS mediaId, HEX(request_fingerprint) AS requestFingerprint, HEX(sha256) AS sha256, HEX(media_revision_fingerprint) AS mediaRevisionFingerprint FROM hollywool_catalog_media_evidence WHERE operation_id = :operationId AND media_id = :mediaId FOR UPDATE',
                        ['operationId' => Uuid::fromHexToBytes($operationId), 'mediaId' => Uuid::fromHexToBytes($mediaId)],
                        ['operationId' => ParameterType::BINARY, 'mediaId' => ParameterType::BINARY],
                    );
                    if ($row === false || strtolower((string) $row['requestFingerprint']) !== bin2hex($requestFingerprint) || strtolower((string) $row['sha256']) !== $expectedSha || !hash_equals(strtolower((string) $row['mediaRevisionFingerprint']), bin2hex($this->mediaRevision($mediaId, $expectedSha)))) {
                        throw new CatalogAtomicCasApiException('media evidence operation is already sealed with another payload', 'catalog_cas_media_evidence_conflict', 409);
                    }
                    return ['operationId' => $operationId, 'mediaId' => $mediaId, 'sha256' => $expectedSha, 'mediaRevisionFingerprint' => strtolower((string) $row['mediaRevisionFingerprint']), 'status' => 'sealed'];
                });
            }
            return new JsonResponse($receipt, 200);
        } catch (CatalogAtomicCasApiException $exception) {
            return new JsonResponse([
                'status' => $exception->statusCode === 409 ? 'HOLD' : 'rejected',
                'error' => $exception->errorCode,
                'detail' => $exception->getMessage(),
                'mutated' => false,
            ], $exception->statusCode);
        }
    }

    private function assertAdmin(Context $context): void
    {
        if (!$context->getSource() instanceof AdminApiSource) {
            throw new CatalogAtomicCasApiException('authenticated Admin API source is required', 'catalog_cas_admin_required', 401);
        }
    }

    /** @return array<string,mixed> */
    private function decode(Request $request): array
    {
        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new CatalogAtomicCasApiException('request body must contain valid JSON', 'catalog_cas_invalid_json', 400, $exception);
        }
        if (!is_array($payload) || array_keys($payload) === range(0, count($payload) - 1)) {
            throw new CatalogAtomicCasApiException('request body must be an object', 'catalog_cas_invalid_payload', 400);
        }
        return $payload;
    }

    /** @return array<string,mixed> */
    private function validatePayload(array $payload): array
    {
        $this->onlyKeys($payload, [
            'operationId', 'action', 'products', 'sourceOperationId', 'sourceResultFingerprint',
            'expectedResultFingerprint', 'parentId', 'family', 'parent', 'variants',
        ]);
        $operationId = $payload['operationId'] ?? null;
        $action = $payload['action'] ?? null;
        if (!is_string($operationId) || !Uuid::isValid($operationId)) {
            throw new CatalogAtomicCasApiException('operationId must be a UUID', 'catalog_cas_invalid_payload', 400);
        }
        if (!is_string($action) || !in_array($action, ['apply', 'prepare', 'activate', 'rollback', 'receipt'], true)) {
            throw new CatalogAtomicCasApiException('action is not supported', 'catalog_cas_invalid_payload', 400);
        }
        if ($action === 'receipt') {
            return $this->validateReceiptPayload($payload, strtolower($operationId));
        }
        if ($action === 'prepare') {
            return $this->validatePreparePayload($payload, strtolower($operationId));
        }
        $this->onlyKeys($payload, [
            'operationId', 'action', 'products', 'sourceOperationId', 'sourceResultFingerprint',
            'expectedResultFingerprint', 'parentId',
        ]);
        if (array_key_exists('parentId', $payload) && array_key_exists('products', $payload)) {
            throw new CatalogAtomicCasApiException('parentId is only valid for family lifecycle actions', 'catalog_cas_invalid_payload', 400);
        }
        if (array_key_exists('parentId', $payload) && !array_key_exists('products', $payload)) {
            return $this->validatePreparedLifecyclePayload($payload, strtolower($operationId), $action);
        }

        $expectedResultFingerprint = $payload['expectedResultFingerprint'] ?? null;
        if (!is_string($expectedResultFingerprint) || !preg_match('/^[a-f0-9]{64}$/', $expectedResultFingerprint)) {
            throw new CatalogAtomicCasApiException('expectedResultFingerprint must be a SHA-256 hash', 'catalog_cas_invalid_payload', 400);
        }
        $products = $payload['products'] ?? null;
        if (!is_array($products) || $products === [] || count($products) > self::MAX_PRODUCTS || array_keys($products) !== range(0, count($products) - 1)) {
            throw new CatalogAtomicCasApiException('products must be a non-empty array of at most 50 items', 'catalog_cas_invalid_payload', 400);
        }
        $normalizedProducts = [];
        $seen = [];
        foreach ($products as $product) {
            if (!is_array($product) || array_keys($product) === range(0, count($product) - 1)) {
                throw new CatalogAtomicCasApiException('each product must be an object', 'catalog_cas_invalid_payload', 400);
            }
            $this->onlyKeys($product, ['id', 'expected', 'patch']);
            $id = strtolower((string) ($product['id'] ?? ''));
            if (!Uuid::isValid($id) || isset($seen[$id])) {
                throw new CatalogAtomicCasApiException('product ids must be unique UUIDs', 'catalog_cas_invalid_payload', 400);
            }
            $patch = $product['patch'] ?? null;
            $expected = $product['expected'] ?? null;
            if (!is_array($patch) || $patch === [] || array_keys($patch) === range(0, count($patch) - 1)) {
                throw new CatalogAtomicCasApiException('patch must be a non-empty object', 'catalog_cas_invalid_payload', 400);
            }
            $patch = $this->validatePatch($patch, $action);
            $this->validateExpectedGuards($expected, $patch);
            $seen[$id] = true;
            $normalizedProducts[] = ['id' => $id, 'expected' => $expected, 'patch' => $patch];
        }
        if ($action !== 'apply') {
            $source = $payload['sourceOperationId'] ?? null;
            $fingerprint = $payload['sourceResultFingerprint'] ?? null;
            if (!is_string($source) || !Uuid::isValid($source) || !is_string($fingerprint) || !preg_match('/^[a-f0-9]{64}$/', $fingerprint)) {
                throw new CatalogAtomicCasApiException('activation and rollback need the source operation fingerprint', 'catalog_cas_invalid_payload', 400);
            }
        }
        return [
            'operationId' => strtolower($operationId),
            'action' => $action,
            'products' => $normalizedProducts,
            'sourceOperationId' => isset($payload['sourceOperationId']) ? strtolower((string) $payload['sourceOperationId']) : null,
            'sourceResultFingerprint' => $payload['sourceResultFingerprint'] ?? null,
            'expectedResultFingerprint' => $expectedResultFingerprint,
            'familyMode' => false,
        ];
    }

    /** @return array<string,mixed> */
    private function validateReceiptPayload(array $payload, string $operationId): array
    {
        $this->onlyKeys($payload, ['operationId', 'action', 'parentId']);
        $parentId = strtolower((string) ($payload['parentId'] ?? ''));
        if (!Uuid::isValid($parentId)) {
            throw new CatalogAtomicCasApiException('parentId must be a UUID', 'catalog_cas_invalid_payload', 400);
        }
        return ['operationId' => $operationId, 'action' => 'receipt', 'parentId' => $parentId, 'familyMode' => false];
    }

    /** @return array<string,mixed> */
    private function validatePreparedLifecyclePayload(array $payload, string $operationId, string $action): array
    {
        if (!in_array($action, ['activate', 'rollback'], true)) {
            throw new CatalogAtomicCasApiException('family lifecycle only supports activate or rollback', 'catalog_cas_invalid_payload', 400);
        }
        $this->onlyKeys($payload, ['operationId', 'action', 'parentId', 'sourceOperationId', 'sourceResultFingerprint', 'expectedResultFingerprint']);
        $parentId = strtolower((string) ($payload['parentId'] ?? ''));
        $source = strtolower((string) ($payload['sourceOperationId'] ?? ''));
        $sourceFingerprint = $payload['sourceResultFingerprint'] ?? null;
        $expectedFingerprint = $payload['expectedResultFingerprint'] ?? null;
        if (!Uuid::isValid($parentId) || !Uuid::isValid($source) || !is_string($sourceFingerprint) || !preg_match('/^[a-f0-9]{64}$/', $sourceFingerprint) || !is_string($expectedFingerprint) || !preg_match('/^[a-f0-9]{64}$/', $expectedFingerprint)) {
            throw new CatalogAtomicCasApiException('family lifecycle requires valid parent and receipt fingerprints', 'catalog_cas_invalid_payload', 400);
        }
        return [
            'operationId' => $operationId,
            'action' => $action,
            'parentId' => $parentId,
            'sourceOperationId' => $source,
            'sourceResultFingerprint' => $sourceFingerprint,
            'expectedResultFingerprint' => $expectedFingerprint,
            'familyMode' => true,
        ];
    }

    /** @return array<string,mixed> */
    private function validatePreparePayload(array $payload, string $operationId): array
    {
        $this->onlyKeys($payload, ['operationId', 'action', 'parentId', 'family', 'expectedResultFingerprint']);
        $expectedFingerprint = $payload['expectedResultFingerprint'] ?? null;
        if (!is_string($expectedFingerprint) || !preg_match('/^[a-f0-9]{64}$/', $expectedFingerprint)) {
            throw new CatalogAtomicCasApiException('expectedResultFingerprint must be a SHA-256 hash', 'catalog_cas_invalid_payload', 400);
        }
        $family = $payload['family'] ?? null;
        if (!is_array($family) || array_keys($family) === range(0, count($family) - 1)) {
            throw new CatalogAtomicCasApiException('family must contain parent and variants; legacy parent/variants shape is rejected', 'catalog_cas_invalid_payload', 400);
        }
        $this->onlyKeys($family, ['parent', 'variants']);
        $parent = $family['parent'] ?? null;
        $variants = $family['variants'] ?? null;
        if (!is_array($parent) || !is_array($variants) || !array_is_list($variants) || $variants === [] || count($variants) + 1 > self::MAX_PREPARE_FAMILY) {
            throw new CatalogAtomicCasApiException('family must contain at most 50 products', 'catalog_cas_invalid_payload', 400);
        }
        $parentId = strtolower((string) ($payload['parentId'] ?? ($parent['id'] ?? '')));
        if (!Uuid::isValid($parentId) || strtolower((string) ($parent['id'] ?? '')) !== $parentId) {
            throw new CatalogAtomicCasApiException('parentId must match family.parent.id', 'catalog_cas_invalid_payload', 400);
        }
        $languageIds = $this->approvedPrepareLanguageIds();
        $entries = [];
        $entries[] = $this->validatePrepareEntry($parent, 'parent', $parentId, $languageIds);
        foreach ($variants as $variant) {
            $entries[] = $this->validatePrepareEntry($variant, 'variant', $parentId, $languageIds);
        }
        $ids = [];
        $numbers = [];
        foreach ($entries as $entry) {
            if (isset($ids[$entry['id']]) || isset($numbers[$entry['productNumber']])) {
                throw new CatalogAtomicCasApiException('family ids and productNumbers must be unique', 'catalog_cas_invalid_payload', 400);
            }
            $ids[$entry['id']] = true;
            $numbers[$entry['productNumber']] = true;
        }
        return [
            'operationId' => $operationId,
            'action' => 'prepare',
            'parentId' => $parentId,
            'family' => $entries,
            'expectedResultFingerprint' => $expectedFingerprint,
            'familyMode' => true,
        ];
    }

    /** @return array<string,mixed> */
    private function validatePrepareEntry(mixed $entry, string $role, string $parentId, array $languageIds): array
    {
        if (!is_array($entry) || array_keys($entry) === range(0, count($entry) - 1)) {
            throw new CatalogAtomicCasApiException('family entries must be objects', 'catalog_cas_invalid_payload', 400);
        }
        $this->onlyKeys($entry, ['id', 'productNumber', 'expected', 'patch']);
        $id = strtolower((string) ($entry['id'] ?? ''));
        $productNumber = $entry['productNumber'] ?? null;
        $expected = $entry['expected'] ?? null;
        $patch = $entry['patch'] ?? null;
        if (!Uuid::isValid($id) || !is_string($productNumber) || $productNumber === '' || strlen($productNumber) > 255 || preg_match('/[\\x00-\\x1f]/', $productNumber) || !is_array($patch) || $patch === []) {
            throw new CatalogAtomicCasApiException('family entries need valid deterministic ids, productNumbers, and patches', 'catalog_cas_invalid_payload', 400);
        }
        $isAbsent = $expected === ['absent' => true];
        if (!$isAbsent) {
            $patch = $this->validatePatch($patch, 'prepare');
            $required = ['name', 'description', 'translations', 'price', 'purchasePrices', 'taxId', 'stock', 'minPurchase', 'parentId', 'media', 'categories', 'options', 'configurator', 'customFields', 'active'];
            if (array_diff($required, array_keys($patch)) !== []) {
                throw new CatalogAtomicCasApiException('existing prepared family rows need the complete canonical patch', 'catalog_cas_invalid_payload', 400);
            }
            $probe = $patch;
            $probe['productNumber'] = $productNumber;
            $patch = $this->validatePreparePatch($probe, $role, $parentId, $productNumber, $languageIds);
            unset($patch['productNumber']);
            $this->validateExpectedGuards($expected, $patch);
        } else {
            $patch = $this->validatePreparePatch($patch, $role, $parentId, $productNumber, $languageIds);
        }
        if ($isAbsent && $role === 'parent' && array_key_exists('parentId', $patch) && $patch['parentId'] !== null) {
            throw new CatalogAtomicCasApiException('the prepared parent cannot have a parent', 'catalog_cas_invalid_payload', 400);
        }
        if ($isAbsent && $role === 'variant' && strtolower((string) ($patch['parentId'] ?? '')) !== $parentId) {
            throw new CatalogAtomicCasApiException('prepared variants must point to the prepared parent', 'catalog_cas_invalid_payload', 400);
        }
        if (!$isAbsent && !isset($expected['id']) && !isset($expected['productNumber'])) {
            // Existing rows are guarded by the fields that are actually changed.
        }
        return ['id' => $id, 'productNumber' => $productNumber, 'role' => $role, 'expected' => $expected, 'patch' => $patch, 'create' => $isAbsent];
    }

    /** @return list<string> */
    private function approvedPrepareLanguageIds(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT LOWER(HEX(language.id)) AS id, locale.code AS code FROM language INNER JOIN locale ON locale.id = language.locale_id WHERE locale.code IN ('en-GB', 'de-DE', 'fr-FR', 'ru-RU')",
        );
        $byCode = [];
        $seenIds = [];
        foreach ($rows as $row) {
            $code = $row['code'] ?? null;
            $id = isset($row['id']) ? strtolower((string) $row['id']) : '';
            if (!is_string($code) || !in_array($code, self::PREPARE_LOCALE_CODES, true) || !Uuid::isValid($id) || isset($byCode[$code]) || isset($seenIds[$id])) {
                throw new CatalogAtomicCasApiException('live locale configuration is not the approved four-locale set', 'catalog_cas_locale_configuration', 422);
            }
            $byCode[$code] = $id;
            $seenIds[$id] = true;
        }
        if (count($byCode) !== self::PREPARE_TRANSLATION_COUNT || ($byCode['en-GB'] ?? null) !== strtolower(Defaults::LANGUAGE_SYSTEM)) {
            throw new CatalogAtomicCasApiException('live locale configuration is not the approved four-locale set', 'catalog_cas_locale_configuration', 422);
        }
        return array_values(array_map(static fn (string $code): string => $byCode[$code], self::PREPARE_LOCALE_CODES));
    }

    /** @param array<string,mixed> $expected @param array<string,mixed> $patch */
    private function validateExpectedGuards(mixed $expected, array $patch): void
    {
        if (!is_array($expected) || $expected === [] || array_keys($expected) === range(0, count($expected) - 1) || array_diff(array_keys($expected), array_keys($patch)) !== [] || array_diff(array_keys($patch), array_keys($expected)) !== []) {
            throw new CatalogAtomicCasApiException('expected must exactly cover every patched field', 'catalog_cas_invalid_payload', 400);
        }
        foreach ($expected as $field => $guard) {
            if (!is_string($field) || !is_array($guard) || array_keys($guard) === range(0, count($guard) - 1) || array_diff(array_keys($guard), ['hash', 'value']) !== [] || !isset($guard['hash']) || !is_string($guard['hash']) || !preg_match('/^[a-f0-9]{64}$/', $guard['hash'])) {
                throw new CatalogAtomicCasApiException('each expected field needs a SHA-256 hash', 'catalog_cas_invalid_payload', 400);
            }
            if (array_key_exists('value', $guard) && self::hashValue($guard['value']) !== $guard['hash']) {
                throw new CatalogAtomicCasApiException('expected value does not match its hash', 'catalog_cas_invalid_payload', 400);
            }
        }
    }

    /** @return array<string,mixed> */
    private function validatePreparePatch(array $patch, string $role, string $parentId, string $productNumber, array $languageIds): array
    {
        $allowed = [
            'productNumber', 'name', 'description', 'translations', 'price', 'purchasePrices',
            'taxId', 'manufacturerId', 'stock', 'minPurchase', 'ean', 'parentId', 'media',
            'categories', 'options', 'customFields', 'active', 'configurator',
        ];
        $this->onlyKeys($patch, $allowed);
        if (($patch['productNumber'] ?? $productNumber) !== $productNumber) {
            throw new CatalogAtomicCasApiException('productNumber must match the deterministic family entry', 'catalog_cas_invalid_payload', 400);
        }
        $patch['productNumber'] = $productNumber;
        if (array_key_exists('active', $patch) && $patch['active'] !== false) {
            throw new CatalogAtomicCasApiException('prepare always creates inactive products', 'catalog_cas_invalid_payload', 400);
        }
        $patch['active'] = false;
        if (array_key_exists('stock', $patch) && (!is_int($patch['stock']) || $patch['stock'] !== 0)) {
            throw new CatalogAtomicCasApiException('prepared products must start with stock zero', 'catalog_cas_stock_policy', 422);
        }
        $patch['stock'] = 0;
        if (!isset($patch['name']) || !is_string($patch['name']) || $patch['name'] === '' || strlen($patch['name']) > 65535) {
            throw new CatalogAtomicCasApiException('prepared products need a bounded name', 'catalog_cas_invalid_payload', 400);
        }
        if (array_key_exists('description', $patch) && $patch['description'] !== null && (!is_string($patch['description']) || strlen($patch['description']) > 65535)) {
            throw new CatalogAtomicCasApiException('description must be a bounded string', 'catalog_cas_invalid_payload', 400);
        }
        foreach (['taxId', 'manufacturerId'] as $reference) {
            if (array_key_exists($reference, $patch) && (!is_string($patch[$reference]) || !Uuid::isValid($patch[$reference]))) {
                throw new CatalogAtomicCasApiException($reference . ' must be a UUID', 'catalog_cas_invalid_payload', 400);
            }
        }
        if (array_key_exists('minPurchase', $patch) && (!is_int($patch['minPurchase']) || $patch['minPurchase'] < 1)) {
            throw new CatalogAtomicCasApiException('minPurchase must be a positive integer', 'catalog_cas_invalid_payload', 400);
        }
        if (array_key_exists('ean', $patch) && ($patch['ean'] !== null && (!is_string($patch['ean']) || strlen($patch['ean']) > 255))) {
            throw new CatalogAtomicCasApiException('ean must be a bounded string', 'catalog_cas_invalid_payload', 400);
        }
        foreach (['price', 'purchasePrices'] as $field) {
            if (!array_key_exists($field, $patch)) {
                throw new CatalogAtomicCasApiException('prepared products need ' . $field, 'catalog_cas_invalid_payload', 400);
            }
            $this->validatePriceList($field, $patch[$field]);
        }
        $translationIds = array_map('strtolower', array_keys(is_array($patch['translations'] ?? null) ? $patch['translations'] : []));
        sort($translationIds, SORT_STRING);
        $expectedTranslationIds = $languageIds;
        sort($expectedTranslationIds, SORT_STRING);
        if (!is_array($patch['translations'] ?? null) || array_keys($patch['translations']) === range(0, count($patch['translations']) - 1) || $translationIds !== $expectedTranslationIds) {
            throw new CatalogAtomicCasApiException('prepared products need the exact live locale translation set', 'catalog_cas_invalid_payload', 400);
        }
        foreach ($patch['translations'] as $languageId => $translation) {
            if (!is_string($languageId) || !Uuid::isValid($languageId) || !is_array($translation) || array_keys($translation) === range(0, count($translation) - 1)) {
                throw new CatalogAtomicCasApiException('translations must be keyed by language UUID', 'catalog_cas_invalid_payload', 400);
            }
            $this->onlyKeys($translation, self::NESTED_FIELDS['translations']);
            if (!isset($translation['name']) || !is_string($translation['name']) || $translation['name'] === '' || strlen($translation['name']) > 65535) {
                throw new CatalogAtomicCasApiException('every translation needs a bounded name', 'catalog_cas_invalid_payload', 400);
            }
            if (array_key_exists('description', $translation) && $translation['description'] !== null && (!is_string($translation['description']) || strlen($translation['description']) > 65535)) {
                throw new CatalogAtomicCasApiException('translation description must be a bounded string', 'catalog_cas_invalid_payload', 400);
            }
            if (isset($translation['customFields']) && (!is_array($translation['customFields']) || array_key_exists(self::LEDGER_KEY, $translation['customFields']))) {
                throw new CatalogAtomicCasApiException('translation customFields uses a reserved key', 'catalog_cas_invalid_payload', 400);
            }
        }
        foreach (['categories', 'options', 'configurator'] as $field) {
            if (!array_key_exists($field, $patch)) {
                throw new CatalogAtomicCasApiException('prepared products need ' . $field, 'catalog_cas_invalid_payload', 400);
            }
            $this->validateList($field, $patch[$field]);
        }
        if ($role === 'variant' && $patch['options'] === []) {
            throw new CatalogAtomicCasApiException('prepared variants need a property option', 'catalog_cas_invalid_payload', 400);
        }
        if ($role === 'parent' && $patch['configurator'] === []) {
            throw new CatalogAtomicCasApiException('prepared parent needs configurator settings for its variants', 'catalog_cas_invalid_payload', 400);
        }
        if ($role === 'parent' && $patch['options'] !== []) {
            throw new CatalogAtomicCasApiException('property options belong on variants', 'catalog_cas_invalid_payload', 400);
        }
        if ($role === 'variant' && $patch['configurator'] !== []) {
            throw new CatalogAtomicCasApiException('configurator settings belong on the prepared parent', 'catalog_cas_invalid_payload', 400);
        }
        if (!array_key_exists('media', $patch)) {
            throw new CatalogAtomicCasApiException('prepared products need a media relation list', 'catalog_cas_invalid_payload', 400);
        }
        $this->validatePrepareMedia($patch['media']);
        $patch['customFields'] ??= [];
        if (!is_array($patch['customFields']) || array_key_exists(self::LEDGER_KEY, $patch['customFields'])) {
            throw new CatalogAtomicCasApiException('customFields must be an object without the reserved journal key', 'catalog_cas_invalid_payload', 400);
        }
        if ($role === 'parent') {
            if (array_key_exists('parentId', $patch) && $patch['parentId'] !== null) {
                throw new CatalogAtomicCasApiException('prepared parentId must be null', 'catalog_cas_invalid_payload', 400);
            }
            $patch['parentId'] = null;
        } else {
            if (!isset($patch['parentId']) || !is_string($patch['parentId']) || strtolower($patch['parentId']) !== $parentId) {
                throw new CatalogAtomicCasApiException('prepared variants must point to their parent', 'catalog_cas_invalid_payload', 400);
            }
            $patch['parentId'] = $parentId;
        }
        return $patch;
    }

    private function validatePrepareMedia(mixed $value): void
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_PREPARE_FAMILY) {
            throw new CatalogAtomicCasApiException('media must be a bounded list', 'catalog_cas_invalid_payload', 400);
        }
        foreach ($value as $media) {
            if (!is_array($media) || array_keys($media) === range(0, count($media) - 1)) {
                throw new CatalogAtomicCasApiException('media entries must be objects', 'catalog_cas_invalid_payload', 400);
            }
            $this->onlyKeys($media, ['id', 'position', 'evidenceOperationId']);
            if (!isset($media['id']) || !is_string($media['id']) || !Uuid::isValid($media['id'])) {
                throw new CatalogAtomicCasApiException('media entries need an existing media UUID', 'catalog_cas_invalid_payload', 400);
            }
            if (array_key_exists('position', $media) && (!is_int($media['position']) || $media['position'] < 1)) {
                throw new CatalogAtomicCasApiException('media position must be a positive integer', 'catalog_cas_invalid_payload', 400);
            }
            if (!isset($media['evidenceOperationId']) || !is_string($media['evidenceOperationId']) || !Uuid::isValid($media['evidenceOperationId'])) {
                throw new CatalogAtomicCasApiException('media entries need a sealed evidenceOperationId', 'catalog_cas_invalid_payload', 400);
            }
        }
    }

    /** @param array<string,mixed> $patch @return array<string,mixed> */
    private function validatePatch(array $patch, string $action): array
    {
        $allowedFields = self::PATCH_FIELDS;
        if ($action === 'prepare') {
            $allowedFields[] = 'stock';
        }
        $unknown = array_diff(array_keys($patch), $allowedFields);
        if ($unknown !== []) {
            throw new CatalogAtomicCasApiException('unowned patch field: ' . (string) reset($unknown), 'catalog_cas_unowned_field', 422);
        }
        if ($action === 'activate' && ($patch !== ['active' => true])) {
            throw new CatalogAtomicCasApiException('activation may only set active=true', 'catalog_cas_invalid_payload', 400);
        }
        if ($action === 'rollback' && ($patch !== ['active' => false])) {
            throw new CatalogAtomicCasApiException('rollback may only set active=false', 'catalog_cas_invalid_payload', 400);
        }
        foreach ($patch as $field => $value) {
            if ($field === 'active' && !is_bool($value)) {
                throw new CatalogAtomicCasApiException('active must be boolean', 'catalog_cas_invalid_payload', 400);
            }
            if (in_array($field, ['name', 'description'], true) && $value !== null && (!is_string($value) || strlen($value) > 65535)) {
                throw new CatalogAtomicCasApiException($field . ' must be a bounded string', 'catalog_cas_invalid_payload', 400);
            }
            if (in_array($field, ['media', 'categories', 'options', 'configurator'], true)) {
                if ($field === 'media' && $action !== 'prepare' && is_array($value) && array_filter($value, static fn (mixed $media): bool => is_array($media) && array_key_exists('sha256', $media)) !== []) {
                    throw new CatalogAtomicCasApiException('media sha256 is only valid in prepare', 'catalog_cas_unowned_field', 422);
                }
                $this->validateList($field, $value);
            }
            if (in_array($field, ['price', 'purchasePrices'], true)) {
                $this->validatePriceList($field, $value);
                foreach ($value as $price) {
                    foreach (['currencyId'] as $reference) {
                        if (isset($price[$reference]) && (!is_string($price[$reference]) || !Uuid::isValid($price[$reference]))) {
                            throw new CatalogAtomicCasApiException($reference . ' must be a UUID', 'catalog_cas_invalid_payload', 400);
                        }
                    }
                    foreach (['gross', 'net'] as $amount) {
                        if (isset($price[$amount]) && !is_int($price[$amount]) && !is_float($price[$amount])) {
                            throw new CatalogAtomicCasApiException($amount . ' must be numeric', 'catalog_cas_invalid_payload', 400);
                        }
                    }
                }
            }
            if ($field === 'translations') {
                if (!is_array($value) || array_keys($value) === range(0, count($value) - 1)) {
                    throw new CatalogAtomicCasApiException('translations must be an object', 'catalog_cas_invalid_payload', 400);
                }
                foreach ($value as $translation) {
                    if (!is_array($translation)) {
                        throw new CatalogAtomicCasApiException('translation values must be objects', 'catalog_cas_invalid_payload', 400);
                    }
                    $this->onlyKeys($translation, self::NESTED_FIELDS['translations']);
                    if (isset($translation['customFields']) && (!is_array($translation['customFields']) || array_key_exists(self::LEDGER_KEY, $translation['customFields']))) {
                        throw new CatalogAtomicCasApiException('translation customFields uses a reserved key', 'catalog_cas_invalid_payload', 400);
                    }
                    foreach (['metaTitle', 'metaDescription'] as $field) {
                        if (array_key_exists($field, $translation) && $translation[$field] !== null && (!is_string($translation[$field]) || strlen($translation[$field]) > 65535)) {
                            throw new CatalogAtomicCasApiException('translation metadata must be a bounded string', 'catalog_cas_invalid_payload', 400);
                        }
                    }
                }
            }
            if ($field === 'customFields' && (!is_array($value) || array_key_exists(self::LEDGER_KEY, $value))) {
                throw new CatalogAtomicCasApiException('customFields must be an object without the reserved journal key', 'catalog_cas_invalid_payload', 400);
            }
            if ($field === 'parentId' && $value !== null && (!is_string($value) || !Uuid::isValid($value))) {
                throw new CatalogAtomicCasApiException('parentId must be null or a UUID', 'catalog_cas_invalid_payload', 400);
            }
            if (in_array($field, ['taxId', 'manufacturerId'], true) && (!is_string($value) || !Uuid::isValid($value))) {
                throw new CatalogAtomicCasApiException($field . ' must be a UUID', 'catalog_cas_invalid_payload', 400);
            }
            if ($field === 'minPurchase' && (!is_int($value) || $value < 1)) {
                throw new CatalogAtomicCasApiException('minPurchase must be a positive integer', 'catalog_cas_invalid_payload', 400);
            }
            if ($field === 'ean' && ($value !== null && (!is_string($value) || strlen($value) > 255))) {
                throw new CatalogAtomicCasApiException('ean must be a bounded string', 'catalog_cas_invalid_payload', 400);
            }
            if ($field === 'stock' && (!is_int($value) || $value !== 0)) {
                throw new CatalogAtomicCasApiException('prepared products must start with stock zero', 'catalog_cas_stock_policy', 422);
            }
        }
        return $patch;
    }

    private function validateList(string $field, mixed $value): void
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_PRODUCTS) {
            throw new CatalogAtomicCasApiException($field . ' must be a bounded list', 'catalog_cas_invalid_payload', 400);
        }
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new CatalogAtomicCasApiException($field . ' items must be objects', 'catalog_cas_invalid_payload', 400);
            }
            $this->onlyKeys($item, self::NESTED_FIELDS[$field]);
            if (!isset($item['id']) || !is_string($item['id']) || !Uuid::isValid($item['id'])) {
                throw new CatalogAtomicCasApiException($field . ' references must be UUIDs', 'catalog_cas_invalid_payload', 400);
            }
        }
    }

    private function validatePriceList(string $field, mixed $value): void
    {
        if (!is_array($value) || $value === [] || !array_is_list($value) || count($value) > self::MAX_PRODUCTS) {
            throw new CatalogAtomicCasApiException($field . ' must be a bounded list', 'catalog_cas_invalid_payload', 400);
        }
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new CatalogAtomicCasApiException($field . ' items must be objects', 'catalog_cas_invalid_payload', 400);
            }
            $this->onlyKeys($item, self::NESTED_FIELDS[$field]);
            if (!isset($item['currencyId']) || !is_string($item['currencyId']) || !Uuid::isValid($item['currencyId'])) {
                throw new CatalogAtomicCasApiException($field . ' items need a currencyId UUID', 'catalog_cas_invalid_payload', 400);
            }
            if (!array_key_exists('linked', $item) || !is_bool($item['linked'])) {
                throw new CatalogAtomicCasApiException($field . ' items need a linked boolean', 'catalog_cas_invalid_payload', 400);
            }
            foreach (['gross', 'net'] as $amount) {
                if (!array_key_exists($amount, $item) || (!is_int($item[$amount]) && !is_float($item[$amount])) || !is_finite((float) $item[$amount]) || $item[$amount] < 0) {
                    throw new CatalogAtomicCasApiException($field . ' amounts must be finite non-negative numbers', 'catalog_cas_invalid_payload', 400);
                }
            }
            foreach (['listPrice', 'regulationPrice'] as $nestedPrice) {
                if (!array_key_exists($nestedPrice, $item) || $item[$nestedPrice] === null) {
                    continue;
                }
                if (!is_array($item[$nestedPrice])) {
                    throw new CatalogAtomicCasApiException($nestedPrice . ' must be an object or null', 'catalog_cas_invalid_payload', 400);
                }
                $this->onlyKeys($item[$nestedPrice], ['gross', 'net', 'linked']);
                foreach (['gross', 'net'] as $amount) {
                    if (array_key_exists($amount, $item[$nestedPrice]) && ((!is_int($item[$nestedPrice][$amount]) && !is_float($item[$nestedPrice][$amount])) || !is_finite((float) $item[$nestedPrice][$amount]) || $item[$nestedPrice][$amount] < 0)) {
                        throw new CatalogAtomicCasApiException($nestedPrice . ' amounts must be finite non-negative numbers', 'catalog_cas_invalid_payload', 400);
                    }
                }
                if (array_key_exists('linked', $item[$nestedPrice]) && !is_bool($item[$nestedPrice]['linked'])) {
                    throw new CatalogAtomicCasApiException($nestedPrice . ' linked must be boolean', 'catalog_cas_invalid_payload', 400);
                }
            }
        }
    }

    /** @param array<string,mixed> $value @param list<string> $allowed */
    private function onlyKeys(array $value, array $allowed): void
    {
        $unknown = array_diff(array_keys($value), $allowed);
        if ($unknown !== []) {
            throw new CatalogAtomicCasApiException('unknown payload field: ' . (string) reset($unknown), 'catalog_cas_invalid_payload', 400);
        }
    }

    /** @param list<string> $ids */
    private function lockFamily(array $ids): void
    {
        sort($ids, SORT_STRING);
        $params = ['versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)];
        $placeholders = [];
        foreach ($ids as $index => $id) {
            $key = 'id' . $index;
            $placeholders[] = ':'.$key;
            $params[$key] = Uuid::fromHexToBytes($id);
        }
        $in = implode(',', $placeholders);
        $types = array_fill_keys(array_keys($params), ParameterType::BINARY);
        $rows = $this->connection->fetchAllAssociative("SELECT id FROM product WHERE id IN ($in) AND version_id = :versionId FOR UPDATE", $params, $types);
        if (count($rows) !== count($ids)) {
            throw new CatalogAtomicCasApiException('every product must be an existing live product', 'catalog_cas_unknown_product', 422);
        }
        foreach (['product_translation', 'product_media', 'product_category', 'product_option', 'product_configurator_setting'] as $table) {
            $this->connection->fetchAllAssociative("SELECT product_id FROM `$table` WHERE product_id IN ($in) AND product_version_id = :versionId FOR UPDATE", $params, $types);
        }
    }

    /** @param list<array<string,mixed>> $entries @return array<string,array<string,string>> */
    private function lockPrepareMediaEvidence(array $entries): array
    {
        $pairs = [];
        foreach ($entries as $entry) {
            foreach ($entry['patch']['media'] ?? [] as $media) {
                $mediaId = strtolower((string) $media['id']);
                $operationId = strtolower((string) $media['evidenceOperationId']);
                $key = $mediaId . ':' . $operationId;
                $pairs[$key] = ['mediaId' => $mediaId, 'operationId' => $operationId];
            }
        }
        uasort($pairs, static fn (array $left, array $right): int => [$left['mediaId'], $left['operationId']] <=> [$right['mediaId'], $right['operationId']]);
        $byMedia = [];
        foreach ($pairs as $pair) {
            if (isset($byMedia[$pair['mediaId']])) {
                throw new CatalogAtomicCasApiException('a media id may have only one evidence operation in a family', 'catalog_cas_media_evidence_conflict', 409);
            }
            $mediaRow = $this->connection->fetchAssociative(
                'SELECT LOWER(HEX(id)) AS id FROM media WHERE id = :mediaId FOR UPDATE',
                ['mediaId' => Uuid::fromHexToBytes($pair['mediaId'])],
                ['mediaId' => ParameterType::BINARY],
            );
            if ($mediaRow === false) {
                throw new CatalogAtomicCasApiException('media references a missing entity', 'catalog_cas_foreign_reference', 422);
            }
            $evidence = $this->connection->fetchAssociative(
                'SELECT LOWER(HEX(operation_id)) AS operationId, LOWER(HEX(media_id)) AS mediaId, HEX(sha256) AS sha256, HEX(media_revision_fingerprint) AS mediaRevisionFingerprint FROM hollywool_catalog_media_evidence WHERE operation_id = :operationId AND media_id = :mediaId FOR UPDATE',
                ['operationId' => Uuid::fromHexToBytes($pair['operationId']), 'mediaId' => Uuid::fromHexToBytes($pair['mediaId'])],
                ['operationId' => ParameterType::BINARY, 'mediaId' => ParameterType::BINARY],
            );
            if ($evidence === false) {
                throw new CatalogAtomicCasApiException('media evidence is missing or stale; HOLD', 'catalog_cas_media_evidence_conflict', 409);
            }
            $sha256 = strtolower((string) $evidence['sha256']);
            $revision = strtolower((string) $evidence['mediaRevisionFingerprint']);
            if (preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1 || preg_match('/^[a-f0-9]{64}$/', $revision) !== 1 || strtolower((string) $evidence['mediaId']) !== $pair['mediaId'] || strtolower((string) $evidence['operationId']) !== $pair['operationId']) {
                throw new CatalogAtomicCasApiException('media evidence row is malformed; HOLD', 'catalog_cas_media_evidence_conflict', 409);
            }
            $currentRevision = bin2hex($this->mediaRevision($pair['mediaId'], $sha256));
            if (!hash_equals($revision, $currentRevision)) {
                throw new CatalogAtomicCasApiException('media revision changed since seal; HOLD', 'catalog_cas_media_evidence_conflict', 409);
            }
            $byMedia[$pair['mediaId']] = ['mediaId' => $pair['mediaId'], 'evidenceOperationId' => $pair['operationId'], 'sha256' => $sha256, 'mediaRevisionFingerprint' => $revision];
        }
        return $byMedia;
    }

    /** @param array<string,array<string,string>> $mediaEvidence @return array<string,array<string,string>> */
    private function lockReceiptMediaEvidence(array $mediaEvidence): array
    {
        $pairs = [];
        foreach ($mediaEvidence as $mediaId => $evidence) {
            if (!is_array($evidence) || strtolower((string) ($evidence['mediaId'] ?? '')) !== strtolower((string) $mediaId) || !Uuid::isValid((string) ($evidence['evidenceOperationId'] ?? ''))) {
                throw new CatalogAtomicCasApiException('prepared receipt media evidence is malformed; HOLD', 'catalog_cas_media_evidence_conflict', 409);
            }
            $pairs[] = ['id' => strtolower((string) $mediaId), 'operationId' => strtolower((string) $evidence['evidenceOperationId'])];
        }
        usort($pairs, static fn (array $left, array $right): int => [$left['id'], $left['operationId']] <=> [$right['id'], $right['operationId']]);
        $actual = [];
        foreach ($pairs as $pair) {
            $mediaRow = $this->connection->fetchAssociative(
                'SELECT LOWER(HEX(id)) AS id FROM media WHERE id = :mediaId FOR UPDATE',
                ['mediaId' => Uuid::fromHexToBytes($pair['id'])],
                ['mediaId' => ParameterType::BINARY],
            );
            if ($mediaRow === false) {
                throw new CatalogAtomicCasApiException('prepared receipt references missing media; HOLD', 'catalog_cas_media_evidence_conflict', 409);
            }
            $row = $this->connection->fetchAssociative(
                'SELECT LOWER(HEX(operation_id)) AS operationId, LOWER(HEX(media_id)) AS mediaId, HEX(sha256) AS sha256, HEX(media_revision_fingerprint) AS mediaRevisionFingerprint FROM hollywool_catalog_media_evidence WHERE operation_id = :operationId AND media_id = :mediaId FOR UPDATE',
                ['operationId' => Uuid::fromHexToBytes($pair['operationId']), 'mediaId' => Uuid::fromHexToBytes($pair['id'])],
                ['operationId' => ParameterType::BINARY, 'mediaId' => ParameterType::BINARY],
            );
            if ($row === false) {
                throw new CatalogAtomicCasApiException('prepared receipt media evidence is missing; HOLD', 'catalog_cas_media_evidence_conflict', 409);
            }
            $sha256 = strtolower((string) $row['sha256']);
            $revision = strtolower((string) $row['mediaRevisionFingerprint']);
            if (preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1 || preg_match('/^[a-f0-9]{64}$/', $revision) !== 1 || !hash_equals($revision, bin2hex($this->mediaRevision($pair['id'], $sha256)))) {
                throw new CatalogAtomicCasApiException('media revision changed since seal; HOLD', 'catalog_cas_media_evidence_conflict', 409);
            }
            $actual[$pair['id']] = ['mediaId' => $pair['id'], 'evidenceOperationId' => $pair['operationId'], 'sha256' => $sha256, 'mediaRevisionFingerprint' => $revision];
        }
        if (self::canonicalize($actual) !== self::canonicalize($mediaEvidence)) {
            throw new CatalogAtomicCasApiException('media evidence changed since prepare; HOLD', 'catalog_cas_media_evidence_conflict', 409);
        }
        return $actual;
    }

    /** @return array{state:array<string,mixed>,rawCustomFields:array<string,mixed>} */
    private function readState(string $id): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(id)) AS id, product_number AS productNumber, active, stock, min_purchase AS minPurchase, ean, LOWER(HEX(parent_id)) AS parentId, LOWER(HEX(tax_id)) AS taxId, LOWER(HEX(product_manufacturer_id)) AS manufacturerId, price, purchase_prices FROM product WHERE id = :id AND version_id = :versionId',
            ['id' => Uuid::fromHexToBytes($id), 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['id' => ParameterType::BINARY, 'versionId' => ParameterType::BINARY],
        );
        if ($row === false) {
            throw new CatalogAtomicCasApiException('product does not exist', 'catalog_cas_unknown_product', 422);
        }
        $translationRows = $this->relationRows('product_translation', $id, 'language_id', ['name', 'description', 'meta_title AS metaTitle', 'meta_description AS metaDescription', 'custom_fields']);
        $rawCustomFields = [];
        foreach ($translationRows as $translation) {
            if ($translation['id'] === strtolower(Defaults::LANGUAGE_SYSTEM) && is_array($translation['customFields'] ?? null)) {
                $rawCustomFields = $translation['customFields'];
                break;
            }
        }
        $state = [
            'id' => $id,
            'productNumber' => isset($row['productNumber']) ? (string) $row['productNumber'] : null,
            'active' => (bool) ($row['active'] ?? false),
            'stock' => isset($row['stock']) ? (int) $row['stock'] : 0,
            'minPurchase' => isset($row['minPurchase']) ? (int) $row['minPurchase'] : null,
            'ean' => $row['ean'] ?? null,
            'taxId' => ($row['taxId'] ?? null) !== null ? strtolower((string) $row['taxId']) : null,
            'manufacturerId' => ($row['manufacturerId'] ?? null) !== null ? strtolower((string) $row['manufacturerId']) : null,
            'parentId' => ($row['parentId'] ?? null) !== null ? strtolower((string) $row['parentId']) : null,
            'description' => $this->defaultTranslationDescription($id),
            'price' => $this->normalizePriceField($this->jsonColumn($row['price'])),
            'purchasePrices' => $this->normalizePriceField($this->jsonColumn($row['purchase_prices'])),
            'customFields' => $this->withoutLedger($rawCustomFields),
            'translations' => $translationRows,
            'media' => $this->relationRows('product_media', $id, 'media_id', ['position']),
            'categories' => $this->relationRows('product_category', $id, 'category_id', []),
            'options' => $this->relationRows('product_option', $id, 'property_group_option_id', []),
            'configurator' => $this->relationRows('product_configurator_setting', $id, 'property_group_option_id', []),
        ];
        $translations = [];
        foreach ($state['translations'] as $translation) {
            $translationId = $translation['id'];
            if (isset($translation['customFields']) && is_array($translation['customFields'])) {
                $translation['customFields'] = $this->withoutLedger($translation['customFields']);
            }
            unset($translation['id']);
            $translations[$translationId] = $translation;
        }
        $state['translations'] = $translations;
        $state['name'] = $this->defaultTranslationName($id);
        return ['state' => $state, 'rawCustomFields' => $rawCustomFields];
    }

    /** @return array<string,mixed> */
    private function jsonColumn(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $value === '' ? null : null;
        }
        $decoded = json_decode((string) $value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : (string) $value;
    }

    private function normalizePriceField(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_keys($value) !== range(0, count($value) - 1)) {
            $normalized = [];
            foreach ($value as $currencyId => $price) {
                if (is_array($price)) {
                    $price['currencyId'] ??= (string) $currencyId;
                    $normalized[] = $price;
                }
            }
            $value = $normalized;
        }
        $value = array_map(static function (mixed $price): mixed {
            if (!is_array($price)) {
                return $price;
            }
            // Serializer metadata saved with some prices; the Admin API never returns it, so no client can expect it.
            unset($price['apiAlias']);
            foreach (['listPrice', 'regulationPrice'] as $optionalField) {
                if (($price[$optionalField] ?? null) === null) {
                    unset($price[$optionalField]);
                }
            }
            return $price;
        }, $value);
        usort($value, static fn (mixed $left, mixed $right): int => strcmp((string) ($left['currencyId'] ?? ''), (string) ($right['currencyId'] ?? '')));
        return $value;
    }

    /** @param list<string> $columns @return list<array<string,mixed>> */
    private function relationRows(string $table, string $productId, string $idColumn, array $columns): array
    {
        $select = 'LOWER(HEX(`' . $idColumn . '`)) AS id';
        foreach ($columns as $column) {
            if (str_contains($column, ' AS ')) {
                [$source, $alias] = explode(' AS ', $column, 2);
                $select .= ', `' . $source . '` AS `' . $alias . '`';
            } else {
                $select .= ', `' . $column . '`';
            }
        }
        $rows = $this->connection->fetchAllAssociative(
            "SELECT $select FROM `$table` WHERE product_id = :id AND product_version_id = :versionId ORDER BY id",
            ['id' => Uuid::fromHexToBytes($productId), 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['id' => ParameterType::BINARY, 'versionId' => ParameterType::BINARY],
        );
        return array_map(static function (array $row): array {
            foreach ($row as $key => $value) {
                if ($key === 'custom_fields') {
                    $decoded = json_decode((string) $value, true);
                    $row['customFields'] = is_array($decoded) ? $decoded : null;
                    unset($row[$key]);
                    continue;
                }
                if ($key === 'position' && is_numeric($value)) {
                    $row[$key] = (int) $value;
                }
            }
            return $row;
        }, $rows);
    }

    private function defaultTranslationName(string $id): ?string
    {
        $name = $this->connection->fetchOne(
            'SELECT name FROM product_translation WHERE product_id = :id AND product_version_id = :versionId AND language_id = :languageId',
            ['id' => Uuid::fromHexToBytes($id), 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION), 'languageId' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)],
            ['id' => ParameterType::BINARY, 'versionId' => ParameterType::BINARY, 'languageId' => ParameterType::BINARY],
        );
        return $name === false || $name === null ? null : (string) $name;
    }

    private function defaultTranslationDescription(string $id): ?string
    {
        $description = $this->connection->fetchOne(
            'SELECT description FROM product_translation WHERE product_id = :id AND product_version_id = :versionId AND language_id = :languageId',
            ['id' => Uuid::fromHexToBytes($id), 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION), 'languageId' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)],
            ['id' => ParameterType::BINARY, 'versionId' => ParameterType::BINARY, 'languageId' => ParameterType::BINARY],
        );
        return $description === false || $description === null ? null : (string) $description;
    }

    /** @param array<string,mixed> $customFields @return array<string,mixed> */
    private function withoutLedger(mixed $customFields): array
    {
        if (!is_array($customFields)) {
            return [];
        }
        unset($customFields[self::LEDGER_KEY]);
        return $customFields;
    }

    /** @param array<string,mixed> $current @param array<string,mixed> $patch */
    private function mergeCustomFields(array $current, array $patch): array
    {
        $merged = array_replace($current, $patch);
        if (isset($current[self::LEDGER_KEY]) && is_array($current[self::LEDGER_KEY])) {
            $merged[self::LEDGER_KEY] = array_replace(
                $current[self::LEDGER_KEY],
                isset($merged[self::LEDGER_KEY]) && is_array($merged[self::LEDGER_KEY]) ? $merged[self::LEDGER_KEY] : [],
            );
        }
        return $merged;
    }

    /** @param array<string,mixed> $state @param array<string,mixed> $expected @param array<string,mixed> $patch */
    private function assertExpected(string $id, array $state, array $expected, array $patch): void
    {
        $conflicts = [];
        foreach ($patch as $field => $_value) {
            $actual = $state[$field] ?? null;
            $guard = $expected[$field];
            if (array_key_exists('value', $guard) && self::canonicalize($guard['value']) !== self::canonicalize($actual)) {
                $conflicts[$field] = ['expected' => $guard['value'], 'actual' => $actual];
                continue;
            }
            if (self::hashValue($actual) !== $guard['hash']) {
                $conflicts[$field] = ['expectedHash' => $guard['hash'], 'actualHash' => self::hashValue($actual)];
            }
        }
        if ($conflicts !== []) {
            throw new CatalogAtomicCasApiException('expected state changed; HOLD', 'catalog_cas_conflict', 409, null, $conflicts);
        }
    }

    /** @param array<string,mixed> $states @param array<string,mixed> $patch */
    private function assertNoRelationDeletes(array $state, array $patch): void
    {
        foreach (['media', 'categories', 'options', 'configurator'] as $field) {
            if (!array_key_exists($field, $patch)) {
                continue;
            }
            $current = array_fill_keys(array_column($state[$field] ?? [], 'id'), true);
            $next = array_fill_keys(array_column($patch[$field], 'id'), true);
            if (array_diff_key($current, $next) !== []) {
                throw new CatalogAtomicCasApiException('relation deletion is not allowed for ' . $field, 'catalog_cas_delete_rejected', 422);
            }
        }
        if (array_key_exists('customFields', $patch)) {
            $current = $state['customFields'] ?? [];
            if (is_array($current) && array_diff_key($current, $patch['customFields']) !== []) {
                throw new CatalogAtomicCasApiException('custom field deletion is not allowed', 'catalog_cas_delete_rejected', 422);
            }
        }
    }

    /** @param array<string,mixed> $patch */
    private function assertForeignReferences(string $productId, array $patch): void
    {
        if (isset($patch['parentId']) && $patch['parentId'] !== null && strtolower($patch['parentId']) === strtolower($productId)) {
            throw new CatalogAtomicCasApiException('parentId cannot point to the same product', 'catalog_cas_foreign_reference', 422);
        }
        if (isset($patch['parentId']) && $patch['parentId'] !== null && !$this->exists('product', $patch['parentId'])) {
            throw new CatalogAtomicCasApiException('parentId references a missing product', 'catalog_cas_foreign_reference', 422);
        }
        foreach ([
            'media' => 'media', 'categories' => 'category', 'options' => 'property_group_option', 'configurator' => 'property_group_option',
        ] as $field => $table) {
            if (!isset($patch[$field])) {
                continue;
            }
            foreach ($patch[$field] as $item) {
                if (!$this->exists($table, $item['id'])) {
                    throw new CatalogAtomicCasApiException($field . ' references a missing entity', 'catalog_cas_foreign_reference', 422);
                }
            }
        }
        foreach (['price', 'purchasePrices'] as $field) {
            foreach ($patch[$field] ?? [] as $price) {
                if (!$this->exists('currency', $price['currencyId'])) {
                    throw new CatalogAtomicCasApiException('currencyId references a missing entity', 'catalog_cas_foreign_reference', 422);
                }
            }
        }
    }

    private function exists(string $table, string $id): bool
    {
        return $this->connection->fetchOne("SELECT 1 FROM `$table` WHERE id = :id LIMIT 1", ['id' => Uuid::fromHexToBytes(strtolower($id))], ['id' => ParameterType::BINARY]) !== false;
    }

    /** @return array{operationId:string,mediaId:string,sha256:string} */
    private function normalizeSealPayload(string $operationId, string $mediaId, string $sha256): array
    {
        return ['operationId' => strtolower($operationId), 'mediaId' => strtolower($mediaId), 'sha256' => strtolower($sha256)];
    }

    private function hashMediaBlob(string $mediaId, Context $context): string
    {
        if ($this->mediaService === null) {
            throw new CatalogAtomicCasApiException('media filesystem service is unavailable', 'catalog_cas_media_service_unavailable', 503);
        }
        try {
            return $context->scope(Context::SYSTEM_SCOPE, function (Context $systemContext) use ($mediaId): string {
                $stream = $this->mediaService->loadFileStream($mediaId, $systemContext);
                try {
                    $hash = hash_init('sha256');
                    while (!$stream->eof()) {
                        $chunk = $stream->read(1024 * 1024);
                        if ($chunk === '') {
                            break;
                        }
                        hash_update($hash, $chunk);
                    }
                    return hash_final($hash);
                } finally {
                    $stream->close();
                }
            });
        } catch (\Throwable $exception) {
            throw new CatalogAtomicCasApiException('media blob could not be read from Shopware filesystem', 'catalog_cas_media_blob_unavailable', 409, $exception);
        }
    }

    private function mediaRevision(string $mediaId, string $sha256): string
    {
        $row = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(id)) AS id, file_name AS fileName, file_extension AS fileExtension, mime_type AS mimeType, file_size AS fileSize, path, private, updated_at AS updatedAt FROM media WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(strtolower($mediaId))],
            ['id' => ParameterType::BINARY],
        );
        if ($row === false) {
            throw new CatalogAtomicCasApiException('media does not exist', 'catalog_cas_unknown_media', 422);
        }
        $metadata = [
            'id' => strtolower((string) $row['id']),
            'fileName' => (string) ($row['fileName'] ?? ''),
            'fileExtension' => (string) ($row['fileExtension'] ?? ''),
            'mimeType' => (string) ($row['mimeType'] ?? ''),
            'fileSize' => $row['fileSize'] === null ? null : (int) $row['fileSize'],
            'path' => (string) ($row['path'] ?? ''),
            'private' => (bool) ($row['private'] ?? false),
            'updatedAt' => $row['updatedAt'] === null ? null : (string) $row['updatedAt'],
            'sha256' => strtolower($sha256),
        ];
        return hash('sha256', json_encode(self::canonicalize($metadata), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), true);
    }

    /** @param list<array<string,mixed>> $products */
    private function onlyTranslationPatches(array $products): bool
    {
        foreach ($products as $product) {
            if (array_keys($product['patch']) !== ['translations']) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,mixed> $patch @return array<string,mixed> */
    private function dalPatch(string $id, array $patch, array $rawCustomFields): array
    {
        $write = ['id' => $id];
        foreach ($patch as $field => $value) {
            if ($field === 'translations') {
                $value = array_map(static fn (array $translation): array => $translation, $value);
            }
            if ($field === 'customFields') {
                $value = $this->mergeCustomFields($rawCustomFields, $value);
            }
            if (in_array($field, ['price', 'purchasePrices'], true)) {
                $value = $this->normalizePriceField($value);
            }
            if ($field === 'media') {
                $value = array_map(function (array $media) use ($id): array {
                    $relationId = $this->connection->fetchOne(
                        'SELECT LOWER(HEX(id)) FROM product_media WHERE product_id = :productId AND product_version_id = :versionId AND media_id = :mediaId',
                        ['productId' => Uuid::fromHexToBytes($id), 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION), 'mediaId' => Uuid::fromHexToBytes($media['id'])],
                        ['productId' => ParameterType::BINARY, 'versionId' => ParameterType::BINARY, 'mediaId' => ParameterType::BINARY],
                    );
                    $write = [
                        'id' => $relationId === false ? Uuid::randomHex() : strtolower((string) $relationId),
                        'mediaId' => $media['id'],
                    ];
                    if (array_key_exists('position', $media)) {
                        $write['position'] = $media['position'];
                    }
                    return $write;
                }, $value);
            }
            if ($field === 'configurator') {
                $value = array_map(function (array $option) use ($id): array {
                    $relationId = $this->connection->fetchOne(
                        'SELECT LOWER(HEX(id)) FROM product_configurator_setting WHERE product_id = :productId AND product_version_id = :versionId AND property_group_option_id = :optionId',
                        ['productId' => Uuid::fromHexToBytes($id), 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION), 'optionId' => Uuid::fromHexToBytes($option['id'])],
                        ['productId' => ParameterType::BINARY, 'versionId' => ParameterType::BINARY, 'optionId' => ParameterType::BINARY],
                    );
                    return [
                        'id' => $relationId === false ? Uuid::randomHex() : strtolower((string) $relationId),
                        'optionId' => $option['id'],
                    ];
                }, $value);
            }
            $write[$field === 'configurator' ? 'configuratorSettings' : $field] = $value;
        }
        return $write;
    }

    /** @param list<string> $ids @param array<string,array<string,mixed>> $customFields */
    private function findReplay(array $ids, array $customFields, string $operationId, string $requestFingerprint): ?array
    {
        $found = [];
        foreach ($ids as $id) {
            $entry = $customFields[$id][self::LEDGER_KEY][$operationId] ?? null;
            if ($entry !== null) {
                if (!is_array($entry) || ($entry['requestFingerprint'] ?? null) !== $requestFingerprint || !isset($entry['receipt']) || !is_array($entry['receipt'])) {
                    throw new CatalogAtomicCasApiException('operationId was already used with another request', 'catalog_cas_operation_reuse', 409);
                }
                $found[] = $entry['receipt'];
            }
        }
        if ($found === []) {
            return null;
        }
        if (count($found) !== count($ids) || count(array_unique(array_map(static fn (array $receipt): string => self::hashValue($receipt), $found))) !== 1) {
            throw new CatalogAtomicCasApiException('operation journal is incomplete', 'catalog_cas_operation_incomplete', 409);
        }
        return $found[0];
    }

    /** @param array<string,mixed> $payload @param array<string,array<string,mixed>> $customFields @param array<string,array<string,mixed>> $states */
    /** @param array<string,array<string,string>>|null $mediaEvidence */
    private function assertSourceOperation(array $payload, array $customFields, array $states, ?array $mediaEvidence = null): void
    {
        if ($payload['action'] === 'apply') {
            return;
        }
        $source = $payload['sourceOperationId'];
        $fingerprint = $payload['sourceResultFingerprint'];
        foreach ($customFields as $id => $fields) {
            $entry = $fields[self::LEDGER_KEY][$source] ?? null;
            if (!is_array($entry) || ($entry['resultFingerprint'] ?? null) !== $fingerprint) {
                throw new CatalogAtomicCasApiException('source operation receipt is missing or stale', 'catalog_cas_source_conflict', 409);
            }
        }
        if ($mediaEvidence === null && self::hashValue($states) !== $fingerprint) {
            throw new CatalogAtomicCasApiException('source result fingerprint no longer matches; HOLD', 'catalog_cas_source_conflict', 409);
        }
        $actualFingerprint = $mediaEvidence === null ? self::hashValue($states) : self::familyFingerprint($states, $mediaEvidence);
        if ($actualFingerprint !== $fingerprint) {
            throw new CatalogAtomicCasApiException('source result fingerprint no longer matches; HOLD', 'catalog_cas_source_conflict', 409);
        }
    }

    /** @param list<array<string,mixed>> $entries @return array<string,array<string,string>> */
    private function lockPrepareIdentities(array $entries): array
    {
        $found = [];
        foreach ($entries as $entry) {
            $byId = $this->connection->fetchAssociative(
                'SELECT LOWER(HEX(id)) AS id, product_number AS productNumber FROM product WHERE id = :id AND version_id = :versionId FOR UPDATE',
                ['id' => Uuid::fromHexToBytes($entry['id']), 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
                ['id' => ParameterType::BINARY, 'versionId' => ParameterType::BINARY],
            );
            $byNumber = $this->connection->fetchAssociative(
                'SELECT LOWER(HEX(id)) AS id, product_number AS productNumber FROM product WHERE product_number = :productNumber AND version_id = :versionId FOR UPDATE',
                ['productNumber' => $entry['productNumber'], 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
                ['versionId' => ParameterType::BINARY],
            );
            if ($byId !== false) {
                $found[$entry['id']] = ['id' => strtolower((string) $byId['id']), 'productNumber' => (string) $byId['productNumber']];
            }
            if ($byNumber !== false && (!isset($found[$entry['id']]) || $found[$entry['id']]['id'] !== strtolower((string) $byNumber['id']))) {
                $found[$entry['id'] . ':number'] = ['id' => strtolower((string) $byNumber['id']), 'productNumber' => (string) $byNumber['productNumber']];
            }
        }
        $existingIds = [];
        foreach ($found as $row) {
            $existingIds[$row['id']] = true;
        }
        if ($existingIds !== []) {
            $this->lockFamily(array_keys($existingIds));
        }
        return $found;
    }

    /** @param array<string,mixed> $normalized */
    private function prepareFamily(array $normalized, Context $context, string $requestFingerprint): array
    {
        return $this->connection->transactional(function () use ($normalized, $context, $requestFingerprint): array {
            $entries = $normalized['family'];
            $identities = $this->lockPrepareIdentities($entries);
            $mediaEvidence = $this->lockPrepareMediaEvidence($entries);
            $ids = array_column($entries, 'id');
            $states = [];
            $rawCustomFields = [];
            $existingCount = 0;
            $createIdentityConflict = false;
            foreach ($entries as $entry) {
                $identity = $identities[$entry['id']] ?? null;
                if (isset($identities[$entry['id'] . ':number'])) {
                    throw new CatalogAtomicCasApiException('productNumber is already owned by another product', 'catalog_cas_identity_conflict', 409);
                }
                if ($identity !== null) {
                    ++$existingCount;
                    if ($identity['id'] !== $entry['id'] || $identity['productNumber'] !== $entry['productNumber']) {
                        throw new CatalogAtomicCasApiException('deterministic product identity is already owned', 'catalog_cas_identity_conflict', 409);
                    }
                    if ($entry['create']) {
                        $createIdentityConflict = true;
                    }
                    $state = $this->readState($entry['id']);
                    $states[$entry['id']] = $state['state'];
                    $rawCustomFields[$entry['id']] = $state['rawCustomFields'];
                }
            }
            if ($existingCount === count($entries)) {
                $replay = $this->findReplay($ids, $rawCustomFields, $normalized['operationId'], $requestFingerprint);
                if ($replay !== null) {
                    return $replay;
                }
                foreach ($entries as $entry) {
                    if ($entry['create']) {
                        throw new CatalogAtomicCasApiException('deterministic product identity is already owned', 'catalog_cas_identity_conflict', 409);
                    }
                    $this->assertExistingPrepareState($states[$entry['id']], $entry['role'], $normalized['parentId']);
                }
            } elseif ($existingCount > 0) {
                if ($createIdentityConflict) {
                    throw new CatalogAtomicCasApiException('deterministic product identity is already owned', 'catalog_cas_identity_conflict', 409);
                }
                foreach ($entries as $entry) {
                    if (isset($states[$entry['id']])) {
                        $this->assertExistingPrepareState($states[$entry['id']], $entry['role'], $normalized['parentId']);
                    }
                }
                foreach ($rawCustomFields as $fields) {
                    if (isset($fields[self::LEDGER_KEY][$normalized['operationId']])) {
                        throw new CatalogAtomicCasApiException('operation journal is incomplete; HOLD', 'catalog_cas_operation_incomplete', 409);
                    }
                }
            }

            $creates = [];
            $updates = [];
            foreach ($entries as $entry) {
                $id = $entry['id'];
                if (isset($states[$id])) {
                    $this->assertExpected($id, $states[$id], $entry['expected'], $entry['patch']);
                    $this->assertNoRelationDeletes($states[$id], $entry['patch']);
                    $this->assertPrepareReferences($id, $entry['patch'], $ids);
                    $updates[] = $this->dalPatch($id, $entry['patch'], $rawCustomFields[$id]);
                    continue;
                }
                if (!$entry['create']) {
                    throw new CatalogAtomicCasApiException('existing family entries need an expected state', 'catalog_cas_unknown_product', 422);
                }
                $this->assertPrepareReferences($id, $entry['patch'], $ids);
                $creates[] = $this->dalCreate($id, $entry['patch']);
            }
            if ($creates !== []) {
                $this->productRepository->create($creates, $context);
            }
            if ($updates !== []) {
                $this->productRepository->update($updates, $context);
            }

            $resultStates = [];
            $resultRawCustomFields = [];
            foreach ($ids as $id) {
                $state = $this->readState($id);
                $resultStates[$id] = $state['state'];
                $resultRawCustomFields[$id] = $state['rawCustomFields'];
            }
            $resultFingerprint = self::familyFingerprint($resultStates, $mediaEvidence);
            if ($resultFingerprint !== $normalized['expectedResultFingerprint']) {
                throw new CatalogAtomicCasApiException('expected result fingerprint does not match; HOLD', 'catalog_cas_result_conflict', 409);
            }
            $readyProductIds = [];
            $holdProductIds = [];
            $items = [];
            $familyHasReadyVariant = false;
            foreach ($entries as $entry) {
                if ($entry['role'] === 'variant' && $resultStates[$entry['id']]['media'] !== []) {
                    $familyHasReadyVariant = true;
                    break;
                }
            }
            foreach ($entries as $entry) {
                $id = $entry['id'];
                $ready = $entry['role'] === 'parent' ? $familyHasReadyVariant : $resultStates[$id]['media'] !== [];
                if ($entry['role'] === 'variant') {
                    if ($ready) {
                        $readyProductIds[] = $id;
                    } else {
                        $holdProductIds[] = $id;
                    }
                }
                $items[] = [
                    'id' => $id,
                    'productNumber' => $entry['productNumber'],
                    'role' => $entry['role'],
                    'status' => $ready ? 'ready' : 'hold',
                    'manualReason' => $ready ? null : self::HOLD_REASON_NO_PHOTO,
                ];
            }
            $receipt = [
                'operationId' => $normalized['operationId'],
                'action' => 'prepare',
                'status' => 'prepared',
                'parentId' => $normalized['parentId'],
                'productIds' => $ids,
                'readyProductIds' => $readyProductIds,
                'holdProductIds' => $holdProductIds,
                'items' => $items,
                'mediaEvidence' => $mediaEvidence,
                'resultFingerprint' => $resultFingerprint,
            ];
            $this->writeLedger($ids, $resultRawCustomFields, $normalized['operationId'], $requestFingerprint, $receipt, $context);
            return $receipt;
        });
    }

    /** @param array<string,mixed> $normalized */
    private function mutatePreparedFamily(array $normalized, Context $context, string $requestFingerprint): array
    {
        return $this->connection->transactional(function () use ($normalized, $context, $requestFingerprint): array {
            $this->lockFamily([$normalized['parentId']]);
            $parent = $this->readState($normalized['parentId']);
            $sourceEntry = $parent['rawCustomFields'][self::LEDGER_KEY][$normalized['sourceOperationId']] ?? null;
            if (!is_array($sourceEntry) || !isset($sourceEntry['receipt']) || !is_array($sourceEntry['receipt'])) {
                throw new CatalogAtomicCasApiException('source prepared receipt is missing', 'catalog_cas_source_conflict', 409);
            }
            $sourceReceipt = $sourceEntry['receipt'];
            if (($sourceEntry['resultFingerprint'] ?? null) !== $normalized['sourceResultFingerprint'] || ($sourceReceipt['parentId'] ?? null) !== $normalized['parentId']) {
                throw new CatalogAtomicCasApiException('source receipt is stale; HOLD', 'catalog_cas_source_conflict', 409);
            }
            $ids = $sourceReceipt['productIds'] ?? [];
            if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_PREPARE_FAMILY) {
                throw new CatalogAtomicCasApiException('source receipt family is invalid', 'catalog_cas_source_conflict', 409);
            }
            $this->lockFamily($ids);
            $parent = $this->readState($normalized['parentId']);
            $sourceEntry = $parent['rawCustomFields'][self::LEDGER_KEY][$normalized['sourceOperationId']] ?? null;
            if (!is_array($sourceEntry) || !isset($sourceEntry['receipt']) || !is_array($sourceEntry['receipt'])) {
                throw new CatalogAtomicCasApiException('source prepared receipt is missing', 'catalog_cas_source_conflict', 409);
            }
            $sourceReceipt = $sourceEntry['receipt'];
            if (($sourceEntry['resultFingerprint'] ?? null) !== $normalized['sourceResultFingerprint'] || ($sourceReceipt['parentId'] ?? null) !== $normalized['parentId']) {
                throw new CatalogAtomicCasApiException('source receipt is stale; HOLD', 'catalog_cas_source_conflict', 409);
            }
            $mediaEvidence = $this->lockReceiptMediaEvidence($sourceReceipt['mediaEvidence'] ?? []);
            $states = [];
            $rawCustomFields = [];
            foreach ($ids as $id) {
                $state = $this->readState($id);
                $states[$id] = $state['state'];
                $rawCustomFields[$id] = $state['rawCustomFields'];
            }
            $replay = $this->findReplay($ids, $rawCustomFields, $normalized['operationId'], $requestFingerprint);
            if ($replay !== null) {
                return $replay;
            }
            $this->assertSourceOperation($normalized, $rawCustomFields, $states, $mediaEvidence);
            if (($normalized['action'] === 'activate' && ($sourceReceipt['action'] ?? null) !== 'prepare') || ($normalized['action'] === 'rollback' && ($sourceReceipt['action'] ?? null) !== 'activate')) {
                throw new CatalogAtomicCasApiException('source receipt action is invalid for this lifecycle step', 'catalog_cas_source_conflict', 409);
            }
            $activatedIds = [];
            if ($normalized['action'] === 'activate') {
                $activatedIds = $sourceReceipt['readyProductIds'] ?? [];
                if ($activatedIds === []) {
                    throw new CatalogAtomicCasApiException('no prepared variant is READY for activation', 'catalog_cas_no_ready_products', 409);
                }
                $activatedIds[] = $normalized['parentId'];
            } else {
                $activatedIds = $sourceReceipt['activatedProductIds'] ?? [];
                if ($activatedIds === []) {
                    throw new CatalogAtomicCasApiException('source receipt has no activated products', 'catalog_cas_source_conflict', 409);
                }
            }
            $activatedIds = array_values(array_unique($activatedIds));
            $writes = [];
            foreach ($activatedIds as $id) {
                if (!isset($states[$id])) {
                    throw new CatalogAtomicCasApiException('source receipt references an unknown product', 'catalog_cas_source_conflict', 409);
                }
                $writes[] = ['id' => $id, 'active' => $normalized['action'] === 'activate'];
            }
            $this->productRepository->update($writes, $context);
            $resultStates = [];
            $resultRawCustomFields = [];
            foreach ($ids as $id) {
                $state = $this->readState($id);
                $resultStates[$id] = $state['state'];
                $resultRawCustomFields[$id] = $state['rawCustomFields'];
            }
            $resultFingerprint = self::familyFingerprint($resultStates, $mediaEvidence);
            if ($resultFingerprint !== $normalized['expectedResultFingerprint']) {
                throw new CatalogAtomicCasApiException('expected result fingerprint does not match; HOLD', 'catalog_cas_result_conflict', 409);
            }
            $receipt = [
                'operationId' => $normalized['operationId'],
                'action' => $normalized['action'],
                'status' => $normalized['action'] === 'activate' ? 'activated' : 'prepared',
                'parentId' => $normalized['parentId'],
                'productIds' => $ids,
                'readyProductIds' => $sourceReceipt['readyProductIds'] ?? [],
                'holdProductIds' => $sourceReceipt['holdProductIds'] ?? [],
                'activatedProductIds' => $normalized['action'] === 'activate' ? $activatedIds : [],
                'items' => $sourceReceipt['items'] ?? [],
                'mediaEvidence' => $mediaEvidence,
                'resultFingerprint' => $resultFingerprint,
            ];
            $this->writeLedger($ids, $resultRawCustomFields, $normalized['operationId'], $requestFingerprint, $receipt, $context);
            return $receipt;
        });
    }

    /** @return JsonResponse */
    private function readReceipt(array $normalized): JsonResponse
    {
        return $this->connection->transactional(function () use ($normalized): JsonResponse {
            if (!$this->exists('product', $normalized['parentId'])) {
                return new JsonResponse(['status' => 'not_found', 'actualResultFingerprint' => null], 404);
            }
            $this->lockFamily([$normalized['parentId']]);
            $parent = $this->readState($normalized['parentId']);
            $entry = $parent['rawCustomFields'][self::LEDGER_KEY][$normalized['operationId']] ?? null;
            if (!is_array($entry) || !isset($entry['receipt']) || !is_array($entry['receipt'])) {
                return new JsonResponse(['status' => 'not_found', 'actualResultFingerprint' => null], 404);
            }
            $receipt = $entry['receipt'];
            $ids = $receipt['productIds'] ?? [];
            if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_PREPARE_FAMILY) {
                return new JsonResponse(['status' => 'conflict', 'receipt' => $receipt, 'actualResultFingerprint' => null], 409);
            }
            $this->lockFamily($ids);
            $mediaEvidence = $this->lockReceiptMediaEvidence($receipt['mediaEvidence'] ?? []);
            $states = [];
            foreach ($ids as $id) {
                $states[$id] = $this->readState($id)['state'];
            }
            $actualFingerprint = self::familyFingerprint($states, $mediaEvidence);
            $status = $actualFingerprint === ($receipt['resultFingerprint'] ?? null)
                ? (($receipt['action'] ?? '') === 'activate' ? 'activated' : 'prepared')
                : 'conflict';
            return new JsonResponse([
                'status' => $status,
                'receipt' => $receipt,
                'resultFingerprint' => $receipt['resultFingerprint'] ?? null,
                'actualResultFingerprint' => $actualFingerprint,
            ], $status === 'conflict' ? 409 : 200);
        });
    }

    /** @param array<string,mixed> $rawCustomFields @param array<string,mixed> $receipt */
    private function writeLedger(array $ids, array $rawCustomFields, string $operationId, string $requestFingerprint, array $receipt, Context $context): void
    {
        $writes = [];
        foreach ($ids as $id) {
            $customFields = $rawCustomFields[$id] ?? [];
            $customFields[self::LEDGER_KEY][$operationId] = [
                'requestFingerprint' => $requestFingerprint,
                'resultFingerprint' => $receipt['resultFingerprint'],
                'receipt' => $receipt,
            ];
            $writes[] = ['id' => $id, 'customFields' => $customFields];
        }
        $this->productRepository->update($writes, $context);
    }

    /** @param array<string,mixed> $patch @param list<string> $familyIds */
    private function assertPrepareReferences(string $productId, array $patch, array $familyIds): void
    {
        if (isset($patch['parentId']) && $patch['parentId'] !== null && !in_array(strtolower($patch['parentId']), array_map('strtolower', $familyIds), true) && !$this->exists('product', $patch['parentId'])) {
            throw new CatalogAtomicCasApiException('parentId references a missing product', 'catalog_cas_foreign_reference', 422);
        }
        foreach ([
            'media' => 'media', 'categories' => 'category', 'options' => 'property_group_option', 'configurator' => 'property_group_option',
        ] as $field => $table) {
            foreach ($patch[$field] ?? [] as $item) {
                if (!$this->exists($table, $item['id'])) {
                    throw new CatalogAtomicCasApiException($field . ' references a missing entity', 'catalog_cas_foreign_reference', 422);
                }
            }
        }
        foreach (['price', 'purchasePrices'] as $field) {
            foreach ($patch[$field] ?? [] as $price) {
                if (!$this->exists('currency', $price['currencyId'])) {
                    throw new CatalogAtomicCasApiException('currencyId references a missing entity', 'catalog_cas_foreign_reference', 422);
                }
            }
        }
        foreach (['taxId', 'manufacturerId'] as $field) {
            if (isset($patch[$field]) && !$this->exists($field === 'taxId' ? 'tax' : 'product_manufacturer', $patch[$field])) {
                throw new CatalogAtomicCasApiException($field . ' references a missing entity', 'catalog_cas_foreign_reference', 422);
            }
        }
    }

    /** @param array<string,mixed> $state */
    private function assertExistingPrepareState(array $state, string $role, string $parentId): void
    {
        if (($state['active'] ?? false) !== false || ($state['stock'] ?? null) !== 0 || !is_string($state['name'] ?? null) || $state['name'] === '' || !is_int($state['minPurchase'] ?? null) || $state['minPurchase'] < 1 || !is_array($state['translations'] ?? null) || count($state['translations']) !== self::PREPARE_TRANSLATION_COUNT || !is_array($state['price'] ?? null) || $state['price'] === [] || !is_array($state['purchasePrices'] ?? null) || $state['purchasePrices'] === [] || !is_string($state['taxId'] ?? null) || !is_array($state['categories'] ?? null) || $state['categories'] === [] || !is_array($state['customFields'] ?? null)) {
            throw new CatalogAtomicCasApiException('existing family row is not a complete inactive canonical product; HOLD', 'catalog_cas_prepare_state_conflict', 409);
        }
        if ($role === 'parent' && (($state['parentId'] ?? null) !== null || ($state['options'] ?? []) !== [] || ($state['configurator'] ?? []) === [])) {
            throw new CatalogAtomicCasApiException('existing parent relation family is not canonical; HOLD', 'catalog_cas_prepare_state_conflict', 409);
        }
        if ($role === 'variant' && (strtolower((string) ($state['parentId'] ?? '')) !== $parentId || ($state['options'] ?? []) === [] || ($state['configurator'] ?? []) !== [])) {
            throw new CatalogAtomicCasApiException('existing variant relation family is not canonical; HOLD', 'catalog_cas_prepare_state_conflict', 409);
        }
    }

    /** @return array<string,mixed> */
    private function dalCreate(string $id, array $patch): array
    {
        $write = ['id' => $id];
        foreach ($patch as $field => $value) {
            if ($field === 'media') {
                $value = array_map(function (array $media) use ($id): array {
                    $row = ['id' => $this->deterministicRelationId($id . ':media:' . $media['id']), 'mediaId' => $media['id']];
                    if (array_key_exists('position', $media)) {
                        $row['position'] = $media['position'];
                    }
                    return $row;
                }, $value);
            }
            if ($field === 'configurator') {
                $value = array_map(function (array $option) use ($id): array {
                    return ['id' => $this->deterministicRelationId($id . ':configurator:' . $option['id']), 'optionId' => $option['id']];
                }, $value);
            }
            if ($field === 'translations') {
                $value = array_map(static fn (array $translation): array => $translation, $value);
            }
            if ($field === 'price' || $field === 'purchasePrices') {
                $value = $this->normalizePriceField($value);
            }
            $write[$field === 'configurator' ? 'configuratorSettings' : $field] = $value;
        }
        return $write;
    }

    private function deterministicRelationId(string $seed): string
    {
        return substr(hash('sha256', $seed), 0, 32);
    }

    private function isUniqueViolation(\Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $message = strtolower($current->getMessage());
            if (str_contains(strtolower($current::class), 'uniqueconstraint') || str_contains($message, 'duplicate') || str_contains($message, 'unique constraint') || str_contains($message, '1062')) {
                return true;
            }
        }
        return false;
    }

    /** @param mixed $value */
    private static function hashValue(mixed $value): string
    {
        return hash('sha256', json_encode(self::canonicalize($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $states @param array<string,array<string,string>> $mediaEvidence */
    private static function familyFingerprint(array $states, array $mediaEvidence): string
    {
        return self::hashValue(['productStates' => $states, 'mediaEvidence' => $mediaEvidence]);
    }

    /** @return mixed */
    private static function canonicalize(mixed $value): mixed
    {
        // JSON cannot tell 7.0 from 7: Shopware's API renders a stored 7.0 as 7
        // and the client sends 7 back, so a strict compare or a hash with
        // PRESERVE_ZERO_FRACTION saw a change that never happened (409 on every
        // write of 118 products with DOUBLE customFields, 23.09).
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 2 ** 53) {
            return (int) $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        if (array_keys($value) === range(0, count($value) - 1)) {
            return array_map([self::class, 'canonicalize'], $value);
        }
        $result = [];
        foreach ($value as $key => $item) {
            $result[(string) $key] = self::canonicalize($item);
        }
        ksort($result, SORT_STRING);
        return $result;
    }
}
