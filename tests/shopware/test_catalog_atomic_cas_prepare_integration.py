from pathlib import Path
import os
import subprocess

import pytest


ROOT = Path(__file__).resolve().parents[2]
FIXTURE = Path(__file__).with_name("catalog_atomic_cas_prepare_integration.php")


def test_integration_fixture_contains_real_media_race_and_replacement_guards() -> None:
    fixture = FIXTURE.read_text(encoding="utf-8")
    for needle in (
        "proc_open",
        "CAS_MEDIA_WORKER_PAYLOAD",
        "CAS_MEDIA_WORKER_BASE_URL",
        "CAS_MEDIA_WORKER_TOKEN",
        "CATALOG_CAS_TEST_BASE_URL",
        "Authorization: Bearer ",
        "race media blob was not visible before worker launch",
        "callCasHttp",
        "callMediaSealHttp",
        "uploadMediaHttp",
        "PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT",
        "CAS_TEST_ADMIN_TOKEN",
        "HTTP_AUTHORIZATION' => 'Bearer '",
        "disposable Shopware Admin API bearer token is required",
        "catalog_cas_media_hash_conflict",
        "setIsAdmin(false)",
        "media seal without ACL was not forbidden",
        "http_build_query",
        "CONTENT_LENGTH",
        "request->query->get('extension')",
        "INSERT INTO hollywool_catalog_media_evidence",
        "identical concurrent seals did not leave one complete immutable evidence row",
        "preinserted same-PK evidence did not produce a conflict",
        "preinserted conflict changed or left incomplete immutable evidence",
        "hollywool_cas_repository_attempts",
        "catalog_cas_media_evidence_conflict",
        "prepare after media replacement",
        "receipt after media replacement",
        "activate after media replacement",
        "rollback after media replacement",
        "requestFingerprint",
        "mediaRevisionFingerprint",
        "createdAt",
        "remainingEvidence",
        "remainingTriggers",
        "remainingCounterTables",
    ):
        assert needle in fixture
    assert "dashedUuid" not in fixture
    assert "pcntl_fork" not in fixture
    worker = fixture[fixture.index("function mediaSealWorkerCode"):fixture.index("/** @return array", fixture.index("function mediaSealWorkerCode"))]
    for forbidden in (
        "container",
        "MediaService",
        "KernelFactory",
        "DriverManager",
        "DbalKernelPluginLoader",
        "CatalogAtomicCasApiController",
        "Symfony\\Component\\Dotenv",
    ):
        assert forbidden not in worker


def test_isolated_shopware_prepare_kernel_dal_contract() -> None:
    """Run prepare against disposable Shopware/MariaDB when the stack is supplied."""
    container = os.environ.get("CATALOG_CAS_TEST_CONTAINER")
    database = os.environ.get("CATALOG_CAS_TEST_DATABASE")
    base_url = os.environ.get("CATALOG_CAS_TEST_BASE_URL")
    if not container or not database or not base_url:
        pytest.skip("set CATALOG_CAS_TEST_CONTAINER, CATALOG_CAS_TEST_DATABASE, and CATALOG_CAS_TEST_BASE_URL for the disposable Shopware integration proof")
    assert container.replace("-", "").replace("_", "").isalnum()
    assert database.replace("-", "").replace("_", "").isalnum()
    assert database.startswith("cas_atomic_")
    assert "\n" not in base_url and "\r" not in base_url
    integration = FIXTURE.read_text(encoding="utf-8")
    token = os.environ.get("CATALOG_CAS_TEST_TOKEN")
    if token is not None:
        assert "\n" not in token and "\r" not in token
    command = ["docker", "exec", "-i", "-u", "root"]
    if token:
        command.extend(["-e", f"CAS_TEST_ADMIN_TOKEN={token}"])
    command.extend(["-e", f"CATALOG_CAS_TEST_BASE_URL={base_url}"])
    command.extend([container, "sh", "-lc", f"export CAS_TEST_DB={database}; php"])
    completed = subprocess.run(
        command,
        input=integration,
        text=True,
        capture_output=True,
        check=False,
    )
    assert completed.returncode == 0, completed.stdout + completed.stderr
    assert completed.stdout.strip() == "prepare-kernel-dal-ok-clean"
