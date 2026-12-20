from pathlib import Path
import subprocess
import textwrap


ROOT = Path(__file__).resolve().parents[2]
CONTROLLER = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Api/CatalogAtomicCasApiController.php"
MIGRATION = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Migration/Migration1790000000CatalogMediaEvidence.php"


def test_media_evidence_boundary_is_wired_and_does_not_use_media_custom_fields() -> None:
    code = CONTROLLER.read_text(encoding="utf-8")
    services = (ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/services.xml").read_text(encoding="utf-8")
    assert "media." + "custom_fields" not in code
    assert "MediaService" in code and "loadFileStream" in code
    assert "Context::SYSTEM_SCOPE" in code
    assert "loadFileStream($mediaId, $systemContext)" in code
    assert "path: '/api/_action/hollywool/catalog/atomic-cas/media-seal'" in code
    assert "PlatformRequest::ATTRIBUTE_ACL => ['media:update']" in code
    assert "Shopware\\Core\\Content\\Media\\MediaService" in services
    assert "lockPrepareMediaEvidence" in code
    assert "lockReceiptMediaEvidence" in code
    assert "familyFingerprint" in code


def test_seal_serializes_same_media_and_rechecks_revision_after_a_unique_race() -> None:
    code = CONTROLLER.read_text(encoding="utf-8")
    seal = code[code.index("public function sealMedia"):code.index("private function assertAdmin")]
    assert "SELECT id FROM media WHERE id = :mediaId FOR UPDATE" in seal
    assert "hashMediaBlob($mediaId, $context)" in seal
    assert "mediaRevision($mediaId, $actualSha)" in seal
    assert "isUniqueViolation($exception)" in seal
    assert "mediaRevision($mediaId, $expectedSha)" in seal


def test_migration_executes_the_immutable_evidence_schema() -> None:
    harness = textwrap.dedent(
        r"""
        <?php declare(strict_types=1);
        namespace Doctrine\DBAL { class Connection { public string $sql = ''; public function executeStatement(string $sql): int { $this->sql = $sql; return 0; } } }
        namespace Shopware\Core\Framework\Migration { abstract class MigrationStep {} }
        namespace {
        require getenv('CATALOG_CAS_ROOT') . '/shopware/custom/plugins/HollywoolPerf/src/Migration/Migration1790000000CatalogMediaEvidence.php';
        $migration = new \Hollywool\Perf\Migration\Migration1790000000CatalogMediaEvidence();
        $db = new \Doctrine\DBAL\Connection();
        if ($migration->getCreationTimestamp() !== 1790000000) throw new \RuntimeException('timestamp');
        $migration->update($db);
        foreach (['hollywool_catalog_media_evidence', 'operation_id` BINARY(16)', 'media_id` BINARY(16)', 'request_fingerprint` BINARY(32)', 'sha256` BINARY(32)', 'media_revision_fingerprint` BINARY(32)', 'created_at` DATETIME(3)', 'PRIMARY KEY (`operation_id`, `media_id`)', 'idx.hollywool_catalog_media_evidence.media_id', 'FOREIGN KEY (`media_id`) REFERENCES `media` (`id`)'] as $needle) {
            if (strpos($db->sql, $needle) === false) throw new \RuntimeException('missing schema fragment: ' . $needle);
        }
        if (stripos($db->sql, 'DROP TABLE') !== false || stripos($db->sql, 'ON DUPLICATE KEY UPDATE') !== false) throw new \RuntimeException('migration is destructive or upserting');
        echo "migration-runtime-ok\n";
        }
        """
    )
    result = subprocess.run(
        ["php"],
        input=harness.lstrip(),
        text=True,
        capture_output=True,
        env={"CATALOG_CAS_ROOT": str(ROOT)},
        check=False,
    )
    assert result.returncode == 0, result.stdout + result.stderr
    assert result.stdout.strip() == "migration-runtime-ok"


def test_media_seal_handles_concurrent_replay_conflict_and_blob_replacement() -> None:
    harness = textwrap.dedent(
        r"""
        <?php declare(strict_types=1);
        namespace Doctrine\DBAL {
            class ParameterType { public const BINARY = 'binary'; }
            class Connection {
                public ?array $evidence = null;
                public ?string $forceUnique = null;
                public ?array $racedEvidence = null;
                public function transactional(\Closure $callback): mixed { $before = $this->evidence; try { return $callback(); } catch (\Throwable $e) { $this->evidence = $before; throw $e; } }
                public function fetchAssociative(string $sql, array $params = [], array $types = []): array|false {
                    if (str_contains($sql, 'hollywool_catalog_media_evidence')) return $this->racedEvidence ?? $this->evidence ?? false;
                    return ['id' => strtolower((string) ($params['id'] ?? $params['mediaId'] ?? '')), 'fileName' => 'fixture', 'fileExtension' => 'png', 'mimeType' => 'image/png', 'fileSize' => 4, 'path' => 'fixture.png', 'private' => 1, 'updatedAt' => null];
                }
                public function insert(string $table, array $data, array $types = []): int {
                    $candidate = ['operationId' => bin2hex($data['operation_id']), 'mediaId' => bin2hex($data['media_id']), 'requestFingerprint' => bin2hex($data['request_fingerprint']), 'sha256' => bin2hex($data['sha256']), 'mediaRevisionFingerprint' => bin2hex($data['media_revision_fingerprint'])];
                    if ($this->forceUnique !== null) {
                        $this->racedEvidence = $candidate;
                        if ($this->forceUnique === 'different') $this->racedEvidence['requestFingerprint'] = str_repeat('f', 64);
                        throw new \RuntimeException('SQLSTATE[23000]: 1062 Duplicate entry');
                    }
                    $this->evidence = $candidate;
                    return 1;
                }
            }
        }
        namespace Shopware\Core { class Defaults { public const LIVE_VERSION = 'f0000000000000000000000000000000'; public const LANGUAGE_SYSTEM = '80000000000000000000000000000000'; } class PlatformRequest { public const ATTRIBUTE_ROUTE_SCOPE = '_scope'; public const ATTRIBUTE_ACL = '_acl'; } }
        namespace Shopware\Core\Content\Media {
            final class Stream { public int $offset = 0; public function __construct(public string $body) {} public function eof(): bool { return $this->offset >= strlen($this->body); } public function read(int $length): string { $chunk = substr($this->body, $this->offset, $length); $this->offset += strlen($chunk); return $chunk; } public function close(): void {} }
            class MediaService { public string $body = 'blob'; public bool $private = true; public function loadFileStream(string $id, object $context): Stream { if ($this->private && $context->getScope() !== \Shopware\Core\Framework\Context::SYSTEM_SCOPE) throw new \RuntimeException('private media requires system scope'); return new Stream($this->body); } }
        }
        namespace Shopware\Core\Framework\Api\Context { class AdminApiSource {} }
        namespace Shopware\Core\Framework { class Context { public const SYSTEM_SCOPE = 'system'; private string $scope = 'user'; public function __construct(private object $source, private string $versionId, private string $languageId = \Shopware\Core\Defaults::LANGUAGE_SYSTEM) {} public function getSource(): object { return $this->source; } public function getVersionId(): string { return $this->versionId; } public function getLanguageId(): string { return $this->languageId; } public function getScope(): string { return $this->scope; } public function scope(string $scope, \Closure $callback): mixed { $previous = $this->scope; $this->scope = $scope; try { return $callback($this); } finally { $this->scope = $previous; } } } }
        namespace Shopware\Core\Framework\DataAbstractionLayer { class EntityRepository {} }
        namespace Shopware\Core\Framework\Routing { class ApiRouteScope { public const ID = 'api'; } }
        namespace Shopware\Core\Framework\Uuid { class Uuid { public static function isValid(string $value): bool { return (bool) preg_match('/^[a-f0-9]{32}$/i', str_replace('-', '', $value)); } public static function fromHexToBytes(string $value): string { return strtolower(str_replace('-', '', $value)); } } }
        namespace Symfony\Bundle\FrameworkBundle\Controller { class AbstractController {} }
        namespace Symfony\Component\HttpFoundation { class Request { public function __construct(private string $content) {} public function getContent(): string { return $this->content; } } class JsonResponse { public function __construct(private mixed $data, private int $status) {} public function getStatusCode(): int { return $this->status; } public function getData(bool $assoc = false): mixed { return $this->data; } } }
        namespace Symfony\Component\Routing\Attribute { #[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)] class Route { public function __construct(...$args) {} } }
        namespace {
        require getenv('CATALOG_CAS_ROOT') . '/shopware/custom/plugins/HollywoolPerf/src/Api/CatalogAtomicCasApiException.php';
        require getenv('CATALOG_CAS_ROOT') . '/shopware/custom/plugins/HollywoolPerf/src/Api/CatalogAtomicCasApiController.php';
        $db = new \Doctrine\DBAL\Connection(); $repo = new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(); $media = new \Shopware\Core\Content\Media\MediaService();
        $controller = new \Hollywool\Perf\Api\CatalogAtomicCasApiController($db, $repo, $media); $ctx = new \Shopware\Core\Framework\Context(new \Shopware\Core\Framework\Api\Context\AdminApiSource(), \Shopware\Core\Defaults::LIVE_VERSION);
        $payload = ['operationId' => str_repeat('a', 32), 'action' => 'seal', 'mediaId' => str_repeat('b', 32), 'sha256' => hash('sha256', 'blob')];
        $request = static fn (array $body): \Symfony\Component\HttpFoundation\JsonResponse => $controller->sealMedia(new \Symfony\Component\HttpFoundation\Request(json_encode($body, JSON_THROW_ON_ERROR)), $ctx);
        $wrong = $payload; $wrong['operationId'] = str_repeat('c', 32); $wrong['sha256'] = str_repeat('0', 64); $wrongResponse = $request($wrong); if ($wrongResponse->getStatusCode() !== 409 || $db->evidence !== null) throw new \RuntimeException('wrong private-media SHA was not rejected without evidence');
        $first = $request($payload); if ($first->getStatusCode() !== 200) throw new \RuntimeException('first private-media seal failed'); $stored = $db->evidence;
        $replay = $request($payload); if ($replay->getStatusCode() !== 200 || $db->evidence !== $stored) throw new \RuntimeException('replay changed evidence');
        $db->evidence = null; $db->racedEvidence = null; $db->forceUnique = 'same';
        $racedReplay = $request($payload); if ($racedReplay->getStatusCode() !== 200 || $db->racedEvidence === null) throw new \RuntimeException('identical concurrent seal was not replayed');
        $db->evidence = null; $db->racedEvidence = null; $db->forceUnique = 'different';
        $racedConflict = $request($payload); if ($racedConflict->getStatusCode() !== 409 || $db->racedEvidence === null) throw new \RuntimeException('differing concurrent seal was accepted');
        $db->forceUnique = null; $db->racedEvidence = null; $db->evidence = $stored;
        $media->body = 'changed'; $changed = $request($payload); if ($changed->getStatusCode() !== 409 || $db->evidence !== $stored) throw new \RuntimeException('changed blob was accepted');
        $db->evidence = null; $media->body = 'blob'; $media->private = false; $public = $payload; $public['operationId'] = str_repeat('d', 32); $publicResponse = $request($public); if ($publicResponse->getStatusCode() !== 200) throw new \RuntimeException('public media seal failed');
        echo "seal-runtime-ok\n";
        }
        """
    )
    result = subprocess.run(
        ["php"],
        input=harness.lstrip(),
        text=True,
        capture_output=True,
        env={"CATALOG_CAS_ROOT": str(ROOT)},
        check=False,
    )
    assert result.returncode == 0, result.stdout + result.stderr
    assert result.stdout.strip() == "seal-runtime-ok"
