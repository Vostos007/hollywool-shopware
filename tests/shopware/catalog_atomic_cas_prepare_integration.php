<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Hollywool\Perf\Api\CatalogAtomicCasApiController;
use Shopware\Core\Defaults;
use Shopware\Core\Content\Media\MediaService;
use Hollywool\Perf\Migration\Migration1790000000CatalogMediaEvidence;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\DbalKernelPluginLoader;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

$root = '/var/www/html';
$loader = require $root . '/vendor/autoload.php';
(new Dotenv())->bootEnv($root . '/.env');
$pluginLoader = new DbalKernelPluginLoader($loader, null, Kernel::getConnection());
$kernel = KernelFactory::create('dev', true, $loader, $pluginLoader);
$kernel->boot();
$container = $kernel->getContainer();
$source = new AdminApiSource(null, null);
$source->setIsAdmin(true);
$context = Context::createDefaultContext($source);
$adminBearerToken = getenv('CAS_TEST_ADMIN_TOKEN');
if (!is_string($adminBearerToken) || trim($adminBearerToken) === '' || preg_match('/[\r\n]/', $adminBearerToken) === 1) {
    throw new RuntimeException('disposable Shopware Admin API bearer token is required for HTTP integration requests');
}
$db = $container->get(Connection::class);
$products = $container->get('product.repository');
$categories = $container->get('category.repository');
$properties = $container->get('property_group.repository');
$medias = $container->get('media.repository');
$controller = $container->get(CatalogAtomicCasApiController::class);
$mediaServiceProperty = new ReflectionProperty($controller, 'mediaService');
$mediaServiceProperty->setAccessible(true);
$mediaService = $mediaServiceProperty->getValue($controller);
if (!$mediaService instanceof MediaService) {
    throw new RuntimeException('controller did not receive the Shopware media service through DI');
}
$reflection = new ReflectionClass($controller);
$readState = $reflection->getMethod('readState');
$readState->setAccessible(true);
$dalCreate = $reflection->getMethod('dalCreate');
$dalCreate->setAccessible(true);
$hashValue = $reflection->getMethod('hashValue');
$hashValue->setAccessible(true);
$familyFingerprint = $reflection->getMethod('familyFingerprint');
$familyFingerprint->setAccessible(true);

function callMediaSeal(CatalogAtomicCasApiController $controller, array $payload, Context $context): array
{
    $response = $controller->sealMedia(Request::create('/api/_action/hollywool/catalog/atomic-cas/media-seal', 'POST', [], [], [], [], json_encode($payload, JSON_THROW_ON_ERROR)), $context);
    return [$response->getStatusCode(), json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)];
}

function callKernelJson(Kernel $kernel, string $path, array $payload, Context $context, string $adminBearerToken): array
{
    $request = Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $adminBearerToken], json_encode($payload, JSON_THROW_ON_ERROR));
    $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context);
    $response = $kernel->handle($request);
    $content = $response->getContent();
    $body = $content === false || $content === '' ? [] : json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    return [$response->getStatusCode(), is_array($body) ? $body : []];
}

function uploadMediaHttp(Kernel $kernel, string $mediaId, string $fileName, string $blob, Context $context, string $adminBearerToken): void
{
    $query = http_build_query(['extension' => 'txt', 'fileName' => $fileName], '', '&', PHP_QUERY_RFC3986);
    $path = '/api/_action/media/' . $mediaId . '/upload?' . $query;
    $request = Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'CONTENT_LENGTH' => (string) strlen($blob), 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $adminBearerToken], $blob);
    $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context);
    if ($request->query->get('extension') !== 'txt' || $request->query->get('fileName') !== $fileName) {
        throw new RuntimeException('media upload query parameters were not placed in the request query');
    }
    $response = $kernel->handle($request);
    if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
        throw new RuntimeException('authenticated media upload failed: ' . $response->getStatusCode() . ' ' . (string) $response->getContent());
    }
}

function callCasHttp(Kernel $kernel, array $payload, Context $context, string $adminBearerToken): array
{
    return callKernelJson($kernel, '/api/_action/hollywool/catalog/atomic-cas', $payload, $context, $adminBearerToken);
}

function callMediaSealHttp(Kernel $kernel, array $payload, Context $context, string $adminBearerToken): array
{
    return callKernelJson($kernel, '/api/_action/hollywool/catalog/atomic-cas/media-seal', $payload, $context, $adminBearerToken);
}

function mediaSealWorkerCode(): string
{
    return <<<'PHP'
$baseUrl = rtrim((string) getenv('CAS_MEDIA_WORKER_BASE_URL'), '/');
$adminBearerToken = (string) getenv('CAS_MEDIA_WORKER_TOKEN');
try {
    $payload = json_decode(base64_decode((string) getenv('CAS_MEDIA_WORKER_PAYLOAD'), true), true, 512, JSON_THROW_ON_ERROR);
    $parsedBaseUrl = parse_url($baseUrl);
    if ($baseUrl === '' || !is_array($parsedBaseUrl) || !in_array(strtolower((string) ($parsedBaseUrl['scheme'] ?? '')), ['http', 'https'], true) || !isset($parsedBaseUrl['host']) || preg_match('/[\r\n]/', $baseUrl) === 1 || $adminBearerToken === '' || preg_match('/[\r\n]/', $adminBearerToken) === 1) {
        throw new RuntimeException('worker HTTP configuration is missing');
    }
    fwrite(STDOUT, json_encode(['status' => 'ready'], JSON_THROW_ON_ERROR) . "\n");
    if (trim((string) fgets(STDIN)) !== 'go') {
        throw new RuntimeException('barrier closed');
    }
    $requestBody = json_encode($payload, JSON_THROW_ON_ERROR);
    $requestContext = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nAccept: application/json\r\nAuthorization: Bearer " . $adminBearerToken . "\r\n", 'content' => $requestBody, 'ignore_errors' => true, 'timeout' => 30]]);
    $rawResponse = @file_get_contents($baseUrl . '/api/_action/hollywool/catalog/atomic-cas/media-seal', false, $requestContext);
    $statusCode = 599;
    foreach ($http_response_header ?? [] as $responseHeader) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', (string) $responseHeader, $matches) === 1) {
            $statusCode = (int) $matches[1];
            break;
        }
    }
    $receipt = is_string($rawResponse) && $rawResponse !== '' ? json_decode($rawResponse, true, 512, JSON_THROW_ON_ERROR) : null;
    if (!is_array($receipt)) {
        fwrite(STDOUT, json_encode(['status' => $statusCode, 'error' => 'invalid_http_response'], JSON_THROW_ON_ERROR) . "\n");
        exit(1);
    }
    fwrite(STDOUT, json_encode(['status' => $statusCode, 'receipt' => $receipt], JSON_THROW_ON_ERROR) . "\n");
    exit(0);
} catch (Throwable) {
    fwrite(STDOUT, json_encode(['status' => 599, 'error' => 'worker_failed'], JSON_THROW_ON_ERROR) . "\n");
    exit(1);
}
PHP;
}

/** @return array{parent:array{status:int,body:array},child:array{status:int,body:array}} */
function concurrentMediaSeal(string $baseUrl, string $adminBearerToken, array $parentPayload, array $childPayload): array
{
    $workerCode = mediaSealWorkerCode();
    $workers = [];
    try {
        foreach ([$parentPayload, $childPayload] as $payload) {
            $workerEnvironment = [
                'CAS_MEDIA_WORKER_PAYLOAD' => base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)),
                'CAS_MEDIA_WORKER_BASE_URL' => $baseUrl,
                'CAS_MEDIA_WORKER_TOKEN' => $adminBearerToken,
            ];
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open([PHP_BINARY, '-r', $workerCode], $descriptors, $pipes, '/var/www/html', $workerEnvironment);
            if (!is_resource($process)) {
                throw new RuntimeException('media seal worker could not start');
            }
            $workers[] = ['process' => $process, 'pipes' => $pipes];
        }
        $readiness = [];
        foreach ($workers as $worker) {
            $readyLine = fgets($worker['pipes'][1]);
            $ready = $readyLine === false ? null : json_decode($readyLine, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($ready) || ($ready['status'] ?? null) !== 'ready') {
                throw new RuntimeException('media seal worker readiness failed');
            }
            $readiness[] = $ready;
        }
        if (count($readiness) !== 2) {
            throw new RuntimeException('media seal workers did not become ready');
        }
        foreach ($workers as $worker) {
            fwrite($worker['pipes'][0], "go\n");
            fclose($worker['pipes'][0]);
        }
        $responses = [];
        foreach ($workers as $worker) {
            $responseLine = fgets($worker['pipes'][1]);
            $response = $responseLine === false ? null : json_decode($responseLine, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($response) || !isset($response['status']) || (!isset($response['receipt']) && !isset($response['error'])) || (isset($response['receipt']) && !is_array($response['receipt']))) {
                throw new RuntimeException('media seal worker returned malformed response');
            }
            $responses[] = ['status' => (int) $response['status'], 'body' => is_array($response['receipt'] ?? null) ? $response['receipt'] : ['error' => (string) ($response['error'] ?? 'worker_failed')]];
        }
        foreach ($workers as $index => $worker) {
            fclose($worker['pipes'][1]);
            fclose($worker['pipes'][2]);
            if (proc_close($worker['process']) !== 0) {
                throw new RuntimeException('media seal worker failed');
            }
            $workers[$index]['process'] = null;
        }
        return ['parent' => $responses[0], 'child' => $responses[1]];
    } finally {
        foreach ($workers as $worker) {
            foreach ([0, 1, 2] as $pipe) {
                if (isset($worker['pipes'][$pipe]) && is_resource($worker['pipes'][$pipe])) {
                    fclose($worker['pipes'][$pipe]);
                }
            }
            if (is_resource($worker['process'])) {
                $status = proc_get_status($worker['process']);
                if ($status['running']) {
                    proc_terminate($worker['process']);
                }
                proc_close($worker['process']);
            }
        }
    }
}

function installRepositoryAttemptCounter(Connection $db): void
{
    $db->executeStatement('DROP TRIGGER IF EXISTS hollywool_cas_product_attempt_insert');
    $db->executeStatement('DROP TRIGGER IF EXISTS hollywool_cas_product_attempt_update');
    $db->executeStatement('DROP TABLE IF EXISTS hollywool_cas_repository_attempts');
    $db->executeStatement('CREATE TABLE hollywool_cas_repository_attempts (id TINYINT PRIMARY KEY, attempted INT NOT NULL) ENGINE=MyISAM');
    $db->executeStatement('INSERT INTO hollywool_cas_repository_attempts (id, attempted) VALUES (1, 0)');
    $db->executeStatement('CREATE TRIGGER hollywool_cas_product_attempt_insert BEFORE INSERT ON product FOR EACH ROW UPDATE hollywool_cas_repository_attempts SET attempted = attempted + 1 WHERE id = 1');
    $db->executeStatement('CREATE TRIGGER hollywool_cas_product_attempt_update BEFORE UPDATE ON product FOR EACH ROW UPDATE hollywool_cas_repository_attempts SET attempted = attempted + 1 WHERE id = 1');
}

function repositoryAttemptCount(Connection $db): int
{
    return (int) $db->fetchOne('SELECT attempted FROM hollywool_cas_repository_attempts WHERE id = 1');
}

function removeRepositoryAttemptCounter(Connection $db): void
{
    $db->executeStatement('DROP TRIGGER IF EXISTS hollywool_cas_product_attempt_insert');
    $db->executeStatement('DROP TRIGGER IF EXISTS hollywool_cas_product_attempt_update');
    $db->executeStatement('DROP TABLE IF EXISTS hollywool_cas_repository_attempts');
}
function fourTranslations(array $languageIds, string $prefix): array
{
    $translations = [];
    foreach ($languageIds as $index => $languageId) {
        $translations[$languageId] = ['name' => $prefix . '-' . $index, 'description' => $prefix . '-description-' . $index];
    }
    return $translations;
}

function sealRequestFingerprint(string $operationId, string $mediaId, string $sha256): string
{
    $payload = ['operationId' => strtolower($operationId), 'mediaId' => strtolower($mediaId), 'sha256' => strtolower($sha256)];
    ksort($payload, SORT_STRING);
    return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

$ids = [
    'parent' => Uuid::randomHex(),
    'ready' => Uuid::randomHex(),
    'hold' => Uuid::randomHex(),
    'category' => Uuid::randomHex(),
    'group' => Uuid::randomHex(),
    'option' => Uuid::randomHex(),
    'media' => Uuid::randomHex(),
    'mediaEvidenceOperation' => Uuid::randomHex(),
    'raceMedia' => Uuid::randomHex(),
    'raceEvidenceOperation' => Uuid::randomHex(),
    'raceConflictOperation' => Uuid::randomHex(),
];
$created = [];
$passed = false;
$attemptCounterInstalled = false;
$connectionParams = $db->getParams();
try {
    $expectedDatabase = getenv('CAS_TEST_DB');
    if (is_string($expectedDatabase) && $expectedDatabase !== '' && (string) $db->fetchOne('SELECT DATABASE()') !== $expectedDatabase) {
        throw new RuntimeException('kernel is connected to a database other than the requested disposable database');
    }
    $manufacturerColumnCount = (int) $db->fetchOne("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'product' AND column_name = 'product_manufacturer_id'");
    $legacyManufacturerColumnCount = (int) $db->fetchOne("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'product' AND column_name = 'manufacturer_id'");
    if ($manufacturerColumnCount !== 1 || $legacyManufacturerColumnCount !== 0) {
        throw new RuntimeException('isolated Shopware schema does not expose product_manufacturer_id as the product manufacturer column');
    }
    installRepositoryAttemptCounter($db);
    $attemptCounterInstalled = true;
    $liveLocaleCodes = ['en-GB', 'de-DE', 'fr-FR', 'ru-RU'];
    $languageRows = $db->fetchAllAssociative("SELECT LOWER(HEX(language.id)) AS id, locale.code AS code FROM language INNER JOIN locale ON locale.id = language.locale_id WHERE locale.code IN ('en-GB', 'de-DE', 'fr-FR', 'ru-RU')");
    $languageIdsByCode = [];
    foreach ($languageRows as $languageRow) {
        $languageIdsByCode[(string) $languageRow['code']] = strtolower((string) $languageRow['id']);
    }
    if (count($languageIdsByCode) !== 4 || ($languageIdsByCode['en-GB'] ?? null) !== strtolower(Defaults::LANGUAGE_SYSTEM) || count(array_unique($languageIdsByCode)) !== 4) {
        throw new RuntimeException('isolated database does not have the approved four live locales');
    }
    $languageIds = array_map(static fn (string $code): string => $languageIdsByCode[$code], $liveLocaleCodes);
    $taxId = strtolower((string) $db->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY id LIMIT 1'));
    if (!Uuid::isValid($taxId)) {
        throw new RuntimeException('isolated database has no tax');
    }
    $currencyId = Defaults::CURRENCY;
    $categoryName = 'CAS prepare category ' . substr($ids['category'], 0, 8);
    $categories->create([['id' => $ids['category'], 'name' => $categoryName]], $context);
    $created['category'] = true;
    $properties->create([['id' => $ids['group'], 'name' => 'CAS prepare group', 'options' => [['id' => $ids['option'], 'name' => 'CAS prepare option']]]], $context);
    $created['group'] = true;
    $medias->create([['id' => $ids['media'], 'private' => true]], $context);
    (new Migration1790000000CatalogMediaEvidence())->update($db);
    $mediaBlob = 'catalog atomic cas evidence fixture';
    uploadMediaHttp($kernel, $ids['media'], 'cas-prepare-' . substr($ids['media'], 0, 8) . '.txt', $mediaBlob, $context, $adminBearerToken);
    $wrongMediaSeal = ['operationId' => Uuid::randomHex(), 'action' => 'seal', 'mediaId' => $ids['media'], 'sha256' => str_repeat('0', 64)];
    [$wrongMediaSealStatus, $wrongMediaSealBody] = callMediaSealHttp($kernel, $wrongMediaSeal, $context, $adminBearerToken);
    if ($wrongMediaSealStatus !== 409 || ($wrongMediaSealBody['error'] ?? null) !== 'catalog_cas_media_hash_conflict') {
        throw new RuntimeException('private media wrong SHA was not rejected: ' . json_encode([$wrongMediaSealStatus, $wrongMediaSealBody], JSON_THROW_ON_ERROR));
    }
    [$sealStatus, $sealReceipt] = callMediaSealHttp($kernel, ['operationId' => $ids['mediaEvidenceOperation'], 'action' => 'seal', 'mediaId' => $ids['media'], 'sha256' => hash('sha256', $mediaBlob)], $context, $adminBearerToken);
    if ($sealStatus !== 200 || ($sealReceipt['status'] ?? null) !== 'sealed') {
        throw new RuntimeException('media evidence seal failed: ' . json_encode([$sealStatus, $sealReceipt], JSON_THROW_ON_ERROR));
    }
    $noAclSource = new AdminApiSource(null, null);
    $noAclSource->setIsAdmin(false);
    $noAclContext = Context::createDefaultContext($noAclSource);
    [$noAclSealStatus, $noAclSealBody] = callMediaSealHttp($kernel, ['operationId' => Uuid::randomHex(), 'action' => 'seal', 'mediaId' => $ids['media'], 'sha256' => hash('sha256', $mediaBlob)], $noAclContext, $adminBearerToken);
    if ($noAclSealStatus !== 403) {
        throw new RuntimeException('media seal without ACL was not forbidden: ' . json_encode([$noAclSealStatus, $noAclSealBody], JSON_THROW_ON_ERROR));
    }
    $mediaEvidence = [$ids['media'] => ['mediaId' => $ids['media'], 'evidenceOperationId' => $ids['mediaEvidenceOperation'], 'sha256' => $sealReceipt['sha256'], 'mediaRevisionFingerprint' => $sealReceipt['mediaRevisionFingerprint']]];
    $created['media'] = true;

    $raceMediaBlob = 'catalog atomic cas concurrent seal fixture';
    $medias->create([['id' => $ids['raceMedia'], 'private' => true]], $context);
    uploadMediaHttp($kernel, $ids['raceMedia'], 'cas-race-' . substr($ids['raceMedia'], 0, 8) . '.txt', $raceMediaBlob, $context, $adminBearerToken);
    $created['raceMedia'] = true;
    $raceSha = hash('sha256', $raceMediaBlob);
    $raceBlobVisible = false;
    $context->scope(Context::SYSTEM_SCOPE, static function (Context $systemContext) use ($mediaService, $ids, &$raceBlobVisible): void {
        $stream = $mediaService->loadFileStream($ids['raceMedia'], $systemContext);
        try {
            $raceBlobVisible = !$stream->eof();
        } finally {
            $stream->close();
        }
    });
    if (!$raceBlobVisible) {
        throw new RuntimeException('race media blob was not visible before worker launch');
    }
    $sameSealPayload = ['operationId' => $ids['raceEvidenceOperation'], 'action' => 'seal', 'mediaId' => $ids['raceMedia'], 'sha256' => $raceSha];
    $workerBaseUrl = getenv('CATALOG_CAS_TEST_BASE_URL');
    $workerBaseUrlParts = is_string($workerBaseUrl) ? parse_url($workerBaseUrl) : false;
    if (!is_string($workerBaseUrl) || !is_array($workerBaseUrlParts) || !in_array(strtolower((string) ($workerBaseUrlParts['scheme'] ?? '')), ['http', 'https'], true) || !isset($workerBaseUrlParts['host']) || preg_match('/[\r\n]/', $workerBaseUrl) === 1) {
        throw new RuntimeException('CATALOG_CAS_TEST_BASE_URL is required for the HTTP media seal race');
    }
    $sameSealRace = concurrentMediaSeal($workerBaseUrl, $adminBearerToken, $sameSealPayload, $sameSealPayload);
    if ($sameSealRace['parent']['status'] !== 200 || $sameSealRace['child']['status'] !== 200) {
        throw new RuntimeException('identical concurrent seals did not both return the deterministic receipt: ' . json_encode($sameSealRace, JSON_THROW_ON_ERROR));
    }
    $raceEvidenceCount = (int) $db->fetchOne('SELECT COUNT(*) FROM hollywool_catalog_media_evidence WHERE operation_id = UNHEX(?) AND media_id = UNHEX(?)', [$ids['raceEvidenceOperation'], $ids['raceMedia']]);
    $raceEvidenceRow = $db->fetchAssociative('SELECT LOWER(HEX(operation_id)) AS operationId, LOWER(HEX(media_id)) AS mediaId, LOWER(HEX(request_fingerprint)) AS requestFingerprint, LOWER(HEX(sha256)) AS sha256, LOWER(HEX(media_revision_fingerprint)) AS mediaRevisionFingerprint, created_at AS createdAt FROM hollywool_catalog_media_evidence WHERE operation_id = UNHEX(?) AND media_id = UNHEX(?)', [$ids['raceEvidenceOperation'], $ids['raceMedia']]);
    if ($raceEvidenceCount !== 1 || $raceEvidenceRow === false || strtolower((string) $raceEvidenceRow['operationId']) !== strtolower($ids['raceEvidenceOperation']) || strtolower((string) $raceEvidenceRow['mediaId']) !== strtolower($ids['raceMedia']) || strtolower((string) $raceEvidenceRow['requestFingerprint']) !== sealRequestFingerprint($sameSealPayload['operationId'], $sameSealPayload['mediaId'], $raceSha) || strtolower((string) $raceEvidenceRow['sha256']) !== $raceSha || !is_string($raceEvidenceRow['mediaRevisionFingerprint']) || strlen((string) $raceEvidenceRow['mediaRevisionFingerprint']) !== 64 || !is_string($raceEvidenceRow['createdAt']) || $raceEvidenceRow['createdAt'] === '' || $sameSealRace['parent']['body'] !== $sameSealRace['child']['body'] || $raceEvidenceRow['mediaRevisionFingerprint'] !== strtolower((string) $sameSealRace['parent']['body']['mediaRevisionFingerprint'])) {
        throw new RuntimeException('identical concurrent seals did not leave one complete immutable evidence row');
    }
    $mediaRevision = $reflection->getMethod('mediaRevision');
    $mediaRevision->setAccessible(true);
    $conflictRequestFingerprint = str_repeat('ab', 32);
    $conflictMediaRevision = bin2hex($mediaRevision->invoke($controller, $ids['raceMedia'], $raceSha));
    $conflictConnection = DriverManager::getConnection($connectionParams);
    $conflictConnection->executeStatement(
        'INSERT INTO hollywool_catalog_media_evidence (operation_id, media_id, request_fingerprint, sha256, media_revision_fingerprint, created_at) VALUES (UNHEX(?), UNHEX(?), UNHEX(?), UNHEX(?), UNHEX(?), ?)',
        [$ids['raceConflictOperation'], $ids['raceMedia'], $conflictRequestFingerprint, $raceSha, $conflictMediaRevision, (new DateTimeImmutable())->format('Y-m-d H:i:s.v')],
    );
    $conflictConnection->close();
    $conflictEvidenceBefore = $db->fetchAssociative('SELECT LOWER(HEX(operation_id)) AS operationId, LOWER(HEX(media_id)) AS mediaId, LOWER(HEX(request_fingerprint)) AS requestFingerprint, LOWER(HEX(sha256)) AS sha256, LOWER(HEX(media_revision_fingerprint)) AS mediaRevisionFingerprint, created_at AS createdAt FROM hollywool_catalog_media_evidence WHERE operation_id = UNHEX(?) AND media_id = UNHEX(?)', [$ids['raceConflictOperation'], $ids['raceMedia']]);
    if ($conflictEvidenceBefore === false) {
        throw new RuntimeException('preinserted same-PK evidence was not committed');
    }
    $differentSealPayload = ['operationId' => $ids['raceConflictOperation'], 'action' => 'seal', 'mediaId' => $ids['raceMedia'], 'sha256' => $raceSha];
    [$differentSealStatus, $differentSealBody] = callMediaSeal($controller, $differentSealPayload, $context);
    if ($differentSealStatus !== 409 || ($differentSealBody['error'] ?? null) !== 'catalog_cas_media_evidence_conflict') {
        throw new RuntimeException('preinserted same-PK evidence did not produce a conflict: ' . json_encode([$differentSealStatus, $differentSealBody], JSON_THROW_ON_ERROR));
    }
    $conflictEvidenceCount = (int) $db->fetchOne('SELECT COUNT(*) FROM hollywool_catalog_media_evidence WHERE operation_id = UNHEX(?) AND media_id = UNHEX(?)', [$ids['raceConflictOperation'], $ids['raceMedia']]);
    $conflictEvidenceRow = $db->fetchAssociative('SELECT LOWER(HEX(operation_id)) AS operationId, LOWER(HEX(media_id)) AS mediaId, LOWER(HEX(request_fingerprint)) AS requestFingerprint, LOWER(HEX(sha256)) AS sha256, LOWER(HEX(media_revision_fingerprint)) AS mediaRevisionFingerprint, created_at AS createdAt FROM hollywool_catalog_media_evidence WHERE operation_id = UNHEX(?) AND media_id = UNHEX(?)', [$ids['raceConflictOperation'], $ids['raceMedia']]);
    if ($conflictEvidenceCount !== 1 || $conflictEvidenceRow === false || $conflictEvidenceRow !== $conflictEvidenceBefore || strtolower((string) $conflictEvidenceRow['operationId']) !== strtolower($ids['raceConflictOperation']) || strtolower((string) $conflictEvidenceRow['mediaId']) !== strtolower($ids['raceMedia']) || strtolower((string) $conflictEvidenceRow['requestFingerprint']) !== $conflictRequestFingerprint || strtolower((string) $conflictEvidenceRow['sha256']) !== $raceSha || strtolower((string) $conflictEvidenceRow['mediaRevisionFingerprint']) !== $conflictMediaRevision || !is_string($conflictEvidenceRow['createdAt']) || $conflictEvidenceRow['createdAt'] === '') {
        throw new RuntimeException('preinserted conflict changed or left incomplete immutable evidence');
    }

    $makePatch = static function (string $id, string $number, string $name, ?string $parentId, bool $withMedia, array $languageIds, string $taxId, string $currencyId, string $categoryId, string $optionId, string $mediaId, string $evidenceOperationId): array {
        return [
            'productNumber' => $number,
            'name' => $name,
            'description' => $name . '-description',
            'translations' => fourTranslations($languageIds, $name),
            'price' => [['currencyId' => $currencyId, 'gross' => 10.0, 'net' => 10.0, 'linked' => false]],
            'purchasePrices' => [['currencyId' => $currencyId, 'gross' => 4.0, 'net' => 4.0, 'linked' => false]],
            'taxId' => $taxId,
            'stock' => 0,
            'minPurchase' => 1,
            'categories' => [['id' => $categoryId]],
            'options' => $parentId === null ? [] : [['id' => $optionId]],
            'configurator' => $parentId === null ? [['id' => $optionId]] : [],
            'media' => $withMedia ? [['id' => $mediaId, 'position' => 1, 'evidenceOperationId' => $evidenceOperationId]] : [],
            'customFields' => [],
            'active' => false,
            'parentId' => $parentId,
        ];
    };
    $entries = [
        ['id' => $ids['parent'], 'productNumber' => 'CAS-PREP-P-' . substr($ids['parent'], 0, 8), 'role' => 'parent', 'patch' => $makePatch($ids['parent'], 'CAS-PREP-P-' . substr($ids['parent'], 0, 8), 'CAS-PREP-P', null, false, $languageIds, $taxId, $currencyId, $ids['category'], $ids['option'], $ids['media'], $ids['mediaEvidenceOperation'])],
        ['id' => $ids['ready'], 'productNumber' => 'CAS-PREP-R-' . substr($ids['ready'], 0, 8), 'role' => 'variant', 'patch' => $makePatch($ids['ready'], 'CAS-PREP-R-' . substr($ids['ready'], 0, 8), 'CAS-PREP-R', $ids['parent'], true, $languageIds, $taxId, $currencyId, $ids['category'], $ids['option'], $ids['media'], $ids['mediaEvidenceOperation'])],
        ['id' => $ids['hold'], 'productNumber' => 'CAS-PREP-H-' . substr($ids['hold'], 0, 8), 'role' => 'variant', 'patch' => $makePatch($ids['hold'], 'CAS-PREP-H-' . substr($ids['hold'], 0, 8), 'CAS-PREP-H', $ids['parent'], false, $languageIds, $taxId, $currencyId, $ids['category'], $ids['option'], $ids['media'], $ids['mediaEvidenceOperation'])],
    ];
    $prepareEntries = [];
    $writes = [];
    foreach ($entries as $entry) {
        $prepareEntries[] = ['id' => $entry['id'], 'productNumber' => $entry['productNumber'], 'expected' => ['absent' => true], 'patch' => $entry['patch']];
        $writes[] = $dalCreate->invoke($controller, $entry['id'], $entry['patch']);
    }
    $db->beginTransaction();
    try {
        $products->create($writes, $context);
        $previewStates = [];
        foreach ($entries as $entry) {
            $previewStates[$entry['id']] = $readState->invoke($controller, $entry['id'])['state'];
        }
        $expectedFingerprint = $familyFingerprint->invoke(null, $previewStates, $mediaEvidence);
    } finally {
        $db->rollBack();
    }
    $created['products'] = true;
    $prepare = ['operationId' => Uuid::randomHex(), 'action' => 'prepare', 'parentId' => $ids['parent'], 'expectedResultFingerprint' => $expectedFingerprint, 'family' => ['parent' => $prepareEntries[0], 'variants' => [$prepareEntries[1], $prepareEntries[2]]]];
    [$status, $receipt] = callCasHttp($kernel, $prepare, $context, $adminBearerToken);
    if ($status !== 200 || ($receipt['status'] ?? null) !== 'prepared' || ($receipt['readyProductIds'] ?? []) !== [$ids['ready']] || ($receipt['holdProductIds'] ?? []) !== [$ids['hold']]) {
        throw new RuntimeException('prepare ready/hold contract failed: ' . json_encode([$status, $receipt], JSON_THROW_ON_ERROR));
    }
    $created['prepared'] = true;
    [$replayStatus, $replay] = callCasHttp($kernel, $prepare, $context, $adminBearerToken);
    if ($replayStatus !== 200 || $replay !== $receipt) {
        throw new RuntimeException('prepare replay changed the receipt');
    }
    [$receiptStatus, $receiptBody] = callCasHttp($kernel, ['operationId' => $prepare['operationId'], 'action' => 'receipt', 'parentId' => $ids['parent']], $context, $adminBearerToken);
    if ($receiptStatus !== 200 || ($receiptBody['status'] ?? null) !== 'prepared' || ($receiptBody['actualResultFingerprint'] ?? null) !== $receipt['resultFingerprint']) {
        throw new RuntimeException('receipt read did not match prepared state');
    }
    $activeStates = [];
    foreach ($entries as $entry) {
        $activeStates[$entry['id']] = $readState->invoke($controller, $entry['id'])['state'];
    }
    $activeStates[$ids['parent']]['active'] = true;
    $activeStates[$ids['ready']]['active'] = true;
    $activate = ['operationId' => Uuid::randomHex(), 'action' => 'activate', 'parentId' => $ids['parent'], 'sourceOperationId' => $prepare['operationId'], 'sourceResultFingerprint' => $receipt['resultFingerprint'], 'expectedResultFingerprint' => $familyFingerprint->invoke(null, $activeStates, $mediaEvidence)];
    [$activateStatus, $activateReceipt] = callCasHttp($kernel, $activate, $context, $adminBearerToken);
    if ($activateStatus !== 200 || !$readState->invoke($controller, $ids['parent'])['state']['active'] || !$readState->invoke($controller, $ids['ready'])['state']['active'] || $readState->invoke($controller, $ids['hold'])['state']['active']) {
        throw new RuntimeException('subset activation failed: ' . json_encode([$activateStatus, $activateReceipt], JSON_THROW_ON_ERROR));
    }
    $rollbackStates = [];
    foreach ($entries as $entry) {
        $rollbackStates[$entry['id']] = $readState->invoke($controller, $entry['id'])['state'];
    }
    $rollbackStates[$ids['parent']]['active'] = false;
    $rollbackStates[$ids['ready']]['active'] = false;
    $rollback = ['operationId' => Uuid::randomHex(), 'action' => 'rollback', 'parentId' => $ids['parent'], 'sourceOperationId' => $activate['operationId'], 'sourceResultFingerprint' => $activateReceipt['resultFingerprint'], 'expectedResultFingerprint' => $familyFingerprint->invoke(null, $rollbackStates, $mediaEvidence)];
    [$rollbackStatus] = callCasHttp($kernel, $rollback, $context, $adminBearerToken);
    if ($rollbackStatus !== 200 || $readState->invoke($controller, $ids['parent'])['state']['active'] || $readState->invoke($controller, $ids['ready'])['state']['active']) {
        throw new RuntimeException('rollback failed');
    }
    $activeAgainStates = [];
    foreach ($entries as $entry) {
        $activeAgainStates[$entry['id']] = $readState->invoke($controller, $entry['id'])['state'];
    }
    $activeAgainStates[$ids['parent']]['active'] = true;
    $activeAgainStates[$ids['ready']]['active'] = true;
    $activateAgain = ['operationId' => Uuid::randomHex(), 'action' => 'activate', 'parentId' => $ids['parent'], 'sourceOperationId' => $prepare['operationId'], 'sourceResultFingerprint' => $receipt['resultFingerprint'], 'expectedResultFingerprint' => $familyFingerprint->invoke(null, $activeAgainStates, $mediaEvidence)];
    [$activateAgainStatus, $activateAgainReceipt] = callCasHttp($kernel, $activateAgain, $context, $adminBearerToken);
    if ($activateAgainStatus !== 200) {
        throw new RuntimeException('second activation failed');
    }
    $rollbackBeforeOwnerEdit = $rollbackStates;
    $ownerRawCustomFields = $readState->invoke($controller, $ids['parent'])['rawCustomFields'];
    $db2 = DriverManager::getConnection($connectionParams);
    $db2->executeStatement("UPDATE product_translation SET custom_fields = JSON_SET(COALESCE(custom_fields, JSON_OBJECT()), '$.owner', 'owner-edit') WHERE product_id = UNHEX(?) AND product_version_id = UNHEX(?) AND language_id = UNHEX(?)", [$ids['parent'], Defaults::LIVE_VERSION, Defaults::LANGUAGE_SYSTEM]);
    $ownerRollback = ['operationId' => Uuid::randomHex(), 'action' => 'rollback', 'parentId' => $ids['parent'], 'sourceOperationId' => $activateAgain['operationId'], 'sourceResultFingerprint' => $activateAgainReceipt['resultFingerprint'], 'expectedResultFingerprint' => $familyFingerprint->invoke(null, $rollbackBeforeOwnerEdit, $mediaEvidence)];
    [$ownerRollbackStatus] = callCasHttp($kernel, $ownerRollback, $context, $adminBearerToken);
    if ($ownerRollbackStatus !== 409 || !$readState->invoke($controller, $ids['parent'])['state']['active']) {
        throw new RuntimeException('owner edit before rollback was not held');
    }
    $db2->executeStatement('UPDATE product_translation SET custom_fields = ? WHERE product_id = UNHEX(?) AND product_version_id = UNHEX(?) AND language_id = UNHEX(?)', [json_encode($ownerRawCustomFields, JSON_THROW_ON_ERROR), $ids['parent'], Defaults::LIVE_VERSION, Defaults::LANGUAGE_SYSTEM]);
    if ($readState->invoke($controller, $ids['parent'])['rawCustomFields'] !== $ownerRawCustomFields) {
        throw new RuntimeException('owner edit fixture was not restored before media replacement checks');
    }
    $db2->close();

    $productIds = [$ids['parent'], $ids['ready'], $ids['hold']];
    $productCountBeforeMediaReplacement = (int) $db->fetchOne('SELECT COUNT(*) FROM product WHERE id IN (UNHEX(?), UNHEX(?), UNHEX(?)) AND version_id = UNHEX(?)', [$ids['parent'], $ids['ready'], $ids['hold'], Defaults::LIVE_VERSION]);
    $replacementBlob = 'catalog atomic cas replaced evidence fixture';
    uploadMediaHttp($kernel, $ids['media'], 'cas-replaced-' . substr($ids['media'], 0, 8) . '.txt', $replacementBlob, $context, $adminBearerToken);
    $db->executeStatement('UPDATE media SET file_name = CONCAT(file_name, \'-metadata\') WHERE id = UNHEX(?)', [$ids['media']]);
    $assertMediaHold = static function (string $label, array $result, int $attemptsBefore, int $productCountBefore, Connection $database, array $productIds): void {
        if ($result[0] !== 409 || ($result[1]['error'] ?? null) !== 'catalog_cas_media_evidence_conflict' || repositoryAttemptCount($database) !== $attemptsBefore) {
            throw new RuntimeException($label . ' did not HOLD before a repository write: ' . json_encode($result, JSON_THROW_ON_ERROR));
        }
        $placeholders = implode(',', array_fill(0, count($productIds), 'UNHEX(?)'));
        $productCountAfter = (int) $database->fetchOne('SELECT COUNT(*) FROM product WHERE id IN (' . $placeholders . ') AND version_id = UNHEX(?)', [...$productIds, Defaults::LIVE_VERSION]);
        if ($productCountAfter !== $productCountBefore) {
            throw new RuntimeException($label . ' changed the product count');
        }
    };
    $attemptsBeforeReplacementPrepare = repositoryAttemptCount($db);
    $replacementPrepare = callCasHttp($kernel, $prepare, $context, $adminBearerToken);
    $assertMediaHold('prepare after media replacement', $replacementPrepare, $attemptsBeforeReplacementPrepare, $productCountBeforeMediaReplacement, $db, $productIds);
    $attemptsBeforeReplacementReceipt = repositoryAttemptCount($db);
    $replacementReceipt = callCasHttp($kernel, ['operationId' => $prepare['operationId'], 'action' => 'receipt', 'parentId' => $ids['parent']], $context, $adminBearerToken);
    $assertMediaHold('receipt after media replacement', $replacementReceipt, $attemptsBeforeReplacementReceipt, $productCountBeforeMediaReplacement, $db, $productIds);
    $attemptsBeforeReplacementActivate = repositoryAttemptCount($db);
    $replacementActivate = callCasHttp($kernel, $activateAgain, $context, $adminBearerToken);
    $assertMediaHold('activate after media replacement', $replacementActivate, $attemptsBeforeReplacementActivate, $productCountBeforeMediaReplacement, $db, $productIds);
    $staleRollback = ['operationId' => Uuid::randomHex(), 'action' => 'rollback', 'parentId' => $ids['parent'], 'sourceOperationId' => $activateAgain['operationId'], 'sourceResultFingerprint' => $activateAgainReceipt['resultFingerprint'], 'expectedResultFingerprint' => $familyFingerprint->invoke(null, $rollbackBeforeOwnerEdit, $mediaEvidence)];
    $attemptsBeforeReplacementRollback = repositoryAttemptCount($db);
    $replacementRollback = callCasHttp($kernel, $staleRollback, $context, $adminBearerToken);
    $assertMediaHold('rollback after media replacement', $replacementRollback, $attemptsBeforeReplacementRollback, $productCountBeforeMediaReplacement, $db, $productIds);
    $conflictPrepare = $prepare;
    $conflictPrepare['operationId'] = Uuid::randomHex();
    [$conflictStatus, $conflictBody] = callCasHttp($kernel, $conflictPrepare, $context, $adminBearerToken);
    if ($conflictStatus !== 409 || ($conflictBody['status'] ?? null) !== 'HOLD') {
        throw new RuntimeException('product number conflict was not held');
    }
    $tooLarge = $prepare;
    $tooLarge['operationId'] = Uuid::randomHex();
    $tooLarge['family']['variants'] = [];
    for ($index = 0; $index < 50; ++$index) {
        $variant = $prepareEntries[1];
        $variantId = Uuid::randomHex();
        $variantNumber = 'CAS-TOO-LARGE-' . $index . '-' . substr($variantId, 0, 8);
        $variant['id'] = $variantId;
        $variant['productNumber'] = $variantNumber;
        $variant['patch']['productNumber'] = $variantNumber;
        $tooLarge['family']['variants'][] = $variant;
    }
    [$tooLargeStatus] = callCasHttp($kernel, $tooLarge, $context, $adminBearerToken);
    if ($tooLargeStatus !== 400) {
        throw new RuntimeException('family size bound was not enforced');
    }
    $passed = true;
} finally {
    try {
        if (isset($db2) && $db2 instanceof Connection) {
            $db2->close();
        }
    } catch (Throwable) {
    }
    try {
        $db->close();
    } catch (Throwable) {
    }
    try {
        $kernel->shutdown();
    } catch (Throwable) {
    }
    $cleanupKernel = null;
    try {
        $cleanupConnection = DriverManager::getConnection($connectionParams);
        $cleanupLoader = new DbalKernelPluginLoader($loader, null, $cleanupConnection);
        $cleanupKernel = KernelFactory::create('dev', true, $loader, $cleanupLoader);
        $cleanupKernel->boot();
        $cleanupContainer = $cleanupKernel->getContainer();
        $cleanupContext = Context::createDefaultContext($source);
        $cleanupProducts = $cleanupContainer->get('product.repository');
        $cleanupCategories = $cleanupContainer->get('category.repository');
        $cleanupProperties = $cleanupContainer->get('property_group.repository');
        $cleanupMedias = $cleanupContainer->get('media.repository');
        if ($attemptCounterInstalled) {
            removeRepositoryAttemptCounter($cleanupConnection);
            $attemptCounterInstalled = false;
        }
        if (!empty($created['products'])) {
            $cleanupProducts->delete(array_map(static fn (string $id): array => ['id' => $id], [$ids['parent'], $ids['ready'], $ids['hold']]), $cleanupContext);
        }
        if (!empty($created['category'])) {
            $cleanupCategories->delete([['id' => $ids['category']]], $cleanupContext);
        }
        if (!empty($created['group'])) {
            $cleanupProperties->delete([['id' => $ids['group']]], $cleanupContext);
        }
        if (!empty($created['media'])) {
            $cleanupMedias->delete([['id' => $ids['media']]], $cleanupContext);
        }
        if (!empty($created['raceMedia'])) {
            $cleanupMedias->delete([['id' => $ids['raceMedia']]], $cleanupContext);
        }
        $remainingEvidence = (int) $cleanupConnection->fetchOne('SELECT COUNT(*) FROM hollywool_catalog_media_evidence WHERE media_id IN (UNHEX(?), UNHEX(?))', [$ids['media'], $ids['raceMedia']]);
        $remainingMedia = (int) $cleanupConnection->fetchOne('SELECT COUNT(*) FROM media WHERE id IN (UNHEX(?), UNHEX(?))', [$ids['media'], $ids['raceMedia']]);
        $remainingTriggers = (int) $cleanupConnection->fetchOne("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME IN ('hollywool_cas_product_attempt_insert', 'hollywool_cas_product_attempt_update')");
        $remainingCounterTables = (int) $cleanupConnection->fetchOne("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hollywool_cas_repository_attempts' AND ENGINE = 'MyISAM'");
        if ($remainingEvidence !== 0 || $remainingMedia !== 0 || $remainingTriggers !== 0 || $remainingCounterTables !== 0) {
            throw new RuntimeException('isolated fixture cleanup left evidence, media, trigger, or counter rows');
        }
        $cleanupConnection->close();
    } finally {
        if ($cleanupKernel instanceof Kernel) {
            try {
                $cleanupKernel->shutdown();
            } catch (Throwable) {
            }
        }
    }
}
if ($passed) {
    echo "prepare-kernel-dal-ok-clean\n";
}
