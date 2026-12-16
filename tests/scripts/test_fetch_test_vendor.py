"""scripts/fetch_test_vendor.py: the third-party test copies come back from their manifests.

`--check` reads the manifests of this tree as they are: it passes here, and a corrupted byte
or a missing file in a temporary copy of the tree fails with the file named. The network part
(composer, npm) is not driven here: the copy step is fed with local stand-ins instead.
"""

from __future__ import annotations

import base64
import email.message
import gzip
import hashlib
import http.client
import importlib.util
import io
import json
import shutil
import subprocess
import sys
import tarfile
import urllib.request
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
MODULE = ROOT / "scripts" / "fetch_test_vendor.py"
VICTIM = "tests/shopware/pdp_v2_render/vendor/twig/src/Environment.php"
EDITED = "tests/shopware/pdp_v2_render/vendor/twig/src/Environment.php"
PDP_SUMS = "tests/shopware/pdp_v2_render/VENDOR_SHA256SUMS"
LEAFLET_SUMS = (
    "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/vendor/"
    "leaflet-1.9.4/SHA256SUMS"
)


@pytest.fixture(scope="module")
def vendor():
    spec = importlib.util.spec_from_file_location("fetch_test_vendor", MODULE)
    assert spec is not None and spec.loader is not None
    module = importlib.util.module_from_spec(spec)
    sys.modules.setdefault(
        "fetch_test_vendor", module
    )  # dataclasses look the module up while loading
    spec.loader.exec_module(module)
    return module


def _copy_of_the_manifests(vendor, target: Path) -> Path:
    """The manifests alone, in an empty root: enough for whatever is refused while they are read."""
    for relative in vendor.MANIFESTS:
        destination = target / relative
        destination.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / relative, destination)
    return target


def _copy_of_the_listed_files(vendor, target: Path) -> Path:
    """The manifests and the files they list, copied out of this tree into an empty root."""
    _copy_of_the_manifests(vendor, target)
    for vendor_set in vendor.load_sets(ROOT):
        for path in vendor_set.files:
            destination = target / vendor_set.base / path
            destination.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT / vendor_set.base / path, destination)
    return target


def _run(*argv: str) -> subprocess.CompletedProcess[str]:
    """The script as its own process: its real exit code, and stderr as its user sees it."""
    return subprocess.run(
        [sys.executable, str(MODULE), *argv], capture_output=True, text=True, check=False
    )


def _tar_gz(*members: tuple[str, bytes | None]) -> bytes:
    """A registry tarball of `(name, bytes)` files; `None` in place of bytes makes a directory."""
    buffer = io.BytesIO()
    with tarfile.open(fileobj=buffer, mode="w:gz") as archive:
        for name, data in members:
            info = tarfile.TarInfo(name)
            if data is None:
                info.type = tarfile.DIRTYPE
                archive.addfile(info)
            else:
                info.size = len(data)
                archive.addfile(info, io.BytesIO(data))
    return buffer.getvalue()


def _served_tarball(vendor, data: bytes) -> dict[str, bytes]:
    """The registry's answers for a tarball: its integrity value is whatever `data` hashes to."""
    tarball_url = f"{vendor.NPM_REGISTRY}/leaflet/-/leaflet-1.9.4.tgz"
    integrity = "sha512-" + base64.b64encode(hashlib.sha512(data).digest()).decode()
    record = json.dumps({"dist": {"tarball": tarball_url, "integrity": integrity}}).encode()
    return {f"{vendor.NPM_REGISTRY}/leaflet/1.9.4": record, tarball_url: data}


def _open_checkout(vendor, target: Path) -> tuple[Path, list]:
    """A copy of the tree without the third-party files: what the open repository checks out."""
    tree = _copy_of_the_listed_files(vendor, target)
    sets = vendor.load_sets(tree)
    for vendor_set in sets:
        for path, entry in vendor_set.files.items():
            if isinstance(entry, vendor.Copied):
                (tree / vendor_set.base / path).unlink()
    return tree, sets


def _readers_of_this_tree(vendor) -> dict:
    """Every package file answered from this tree's copies, as the downloads would."""
    sources: dict[tuple[str, str, str], Path] = {}
    for vendor_set in vendor.load_sets(ROOT):
        versions = vendor_set.composer | vendor_set.npm
        for path, entry in vendor_set.files.items():
            if isinstance(entry, vendor.Copied):
                package = (entry.package, versions[entry.package])
                sources[(*package, entry.package_path)] = ROOT / vendor_set.base / path

    def reader(package: tuple[str, str]):
        def read(package_path: str) -> bytes | None:
            source = sources.get((*package, package_path))
            return source.read_bytes() if source is not None else None

        return read

    return {key[:2]: reader(key[:2]) for key in sources}


def test_check_passes_on_this_tree(vendor) -> None:
    assert vendor.main(["--check"]) == 0


def test_check_names_a_corrupted_byte(vendor, tmp_path, capsys) -> None:
    tree = _copy_of_the_listed_files(vendor, tmp_path / "tree")
    victim = tree / VICTIM
    assert vendor.main(["--check", "--root", str(tree)]) == 0  # the copy is sound before the edit
    content = bytearray(victim.read_bytes())
    content[0] ^= 0x01
    victim.write_bytes(content)

    assert vendor.main(["--check", "--root", str(tree)]) == 1
    assert f"{VICTIM}: sha256 differs from the manifest" in capsys.readouterr().err


def test_check_names_a_missing_file(vendor, tmp_path, capsys) -> None:
    tree = _copy_of_the_listed_files(vendor, tmp_path / "tree")
    assert vendor.main(["--check", "--root", str(tree)]) == 0  # the copy is sound before the edit
    (tree / VICTIM).unlink()

    assert vendor.main(["--check", "--root", str(tree)]) == 1
    assert f"{VICTIM}: missing (run scripts/fetch_test_vendor.py)" in capsys.readouterr().err


def test_restore_brings_back_every_listed_file(vendor, tmp_path) -> None:
    tree, sets = _open_checkout(vendor, tmp_path / "tree")

    assert vendor.restore(sets, _readers_of_this_tree(vendor), tree) == []
    assert vendor.check(sets, tree) == []


def test_restore_copies_nothing_when_one_package_file_differs(vendor, tmp_path) -> None:
    tree, sets = _open_checkout(vendor, tmp_path / "tree")
    readers = _readers_of_this_tree(vendor)
    honest = readers["twig/twig", "3.26.0"]
    readers["twig/twig", "3.26.0"] = lambda path: (
        honest(path) + b"\n" if path.endswith("Environment.php") else honest(path)
    )

    problems = vendor.restore(sets, readers, tree)

    assert problems == [f"{EDITED}: differs from its manifest (twig/twig 3.26.0)"]
    assert not (tree / EDITED).exists()
    assert not (tree / "tests/shopware/pdp_v2_render/core_snippets/storefront.en.json").exists()


def test_installer_runs_only_when_its_signature_matches(vendor, tmp_path, monkeypatch) -> None:
    installer = b"<?php echo 'installer';"
    served = {vendor.INSTALLER_URL: installer, vendor.INSTALLER_SIG_URL: b"0" * 96}
    calls: list[list[str]] = []

    def fake_run(command, **_):
        calls.append(command)
        Path(command[2].split("=", 1)[1], "composer.phar").write_bytes(b"phar")

    monkeypatch.setattr(vendor, "download", lambda url: served[url])
    monkeypatch.setattr(vendor.subprocess, "run", fake_run)
    monkeypatch.setattr(
        vendor.shutil, "which", lambda name: "/usr/bin/php" if name == "php" else None
    )

    with pytest.raises(vendor.VendorError, match=r"installer\.sig"):
        vendor.composer_command(None, tmp_path)
    assert calls == []

    served[vendor.INSTALLER_SIG_URL] = hashlib.sha384(installer).hexdigest().encode()
    assert vendor.composer_command(None, tmp_path) == [
        "/usr/bin/php",
        str(tmp_path / "composer.phar"),
    ]
    assert len(calls) == 1


def test_npm_tarball_is_read_only_after_its_integrity_check(vendor, monkeypatch) -> None:
    def tarball(padding: bytes = b"") -> bytes:
        buffer = io.BytesIO()
        with tarfile.open(fileobj=buffer, mode="w:gz") as archive:
            info = tarfile.TarInfo("package/dist/leaflet.js")
            info.size = 4 + len(padding)
            archive.addfile(info, io.BytesIO(b"leaf" + padding))
        return buffer.getvalue()

    tarball_url = f"{vendor.NPM_REGISTRY}/leaflet/-/leaflet-1.9.4.tgz"
    integrity = "sha512-" + base64.b64encode(hashlib.sha512(tarball()).digest()).decode()
    served = {
        f"{vendor.NPM_REGISTRY}/leaflet/1.9.4": json.dumps(
            {"dist": {"tarball": tarball_url, "integrity": integrity}}
        ).encode(),
        tarball_url: tarball(),
    }
    monkeypatch.setattr(vendor, "download", lambda url: served[url])

    read = vendor.npm_reader("leaflet", "1.9.4")
    assert read("dist/leaflet.js") == b"leaf"
    assert read("dist/missing.js") is None

    served[tarball_url] = tarball(b"!")  # other bytes, the same claimed integrity
    with pytest.raises(vendor.VendorError, match="integrity"):
        vendor.npm_reader("leaflet", "1.9.4")


@pytest.mark.parametrize(
    "line",
    [
        f"{'a' * 64}  ../x  twig/twig  LICENSE",
        f"{'a' * 64}  ./x  twig/twig  ../../LICENSE",
        f"{'a' * 64}  /etc/passwd  twig/twig  LICENSE",
        f"{'a' * 64}  ./x  unknown/pkg  LICENSE",
        f"{'a' * 64}  ./x  -  LICENSE",
    ],
)
def test_manifest_cannot_point_outside_the_tree_or_at_an_unversioned_package(vendor, line) -> None:
    with pytest.raises(vendor.VendorError):
        vendor.parse_mapped_sums(line, {"twig/twig": "3.26.0"})


@pytest.mark.parametrize(
    "line", ["twig/twig ^3.26 source", "--help 1.0 source", "twig/twig 3.* source"]
)
def test_version_must_be_exact_before_it_reaches_the_composer_command_line(vendor, line) -> None:
    with pytest.raises(vendor.VendorError, match="exact version"):
        vendor.parse_versions(line)


COVERED = (  # the directories a manifest covers: a file there that it does not list is named
    "tests/shopware/pdp_v2_render/vendor",
    "tests/shopware/pdp_v2_render/core_snippets",
    "tests/shopware/pdp_v2_render/core_views",
    "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/vendor/leaflet-1.9.4",
)
AUTOLOAD = "tests/shopware/pdp_v2_render/core_views/storefront/layout/header/header.html.twig"


@pytest.mark.parametrize("covered", COVERED)
def test_check_names_a_file_no_manifest_lists(vendor, tmp_path, capsys, covered: str) -> None:
    tree = _copy_of_the_listed_files(vendor, tmp_path / "tree")
    # Next to a manifest, outside the covered directories: not this script's business.
    (tree / "tests/shopware/pdp_v2_render/autoload_twig.php").write_text("ours")
    assert vendor.main(["--check", "--root", str(tree)]) == 0
    stray = tree / covered / "stray.txt"
    stray.write_text("nobody lists this")

    assert vendor.main(["--check", "--root", str(tree)]) == 1
    assert f"{covered}/stray.txt: not listed in" in capsys.readouterr().err


def test_restore_writes_nothing_over_a_file_no_manifest_lists(vendor, tmp_path) -> None:
    tree, sets = _open_checkout(vendor, tmp_path / "tree")
    (tree / "tests/shopware/pdp_v2_render/core_views/stray.txt").write_text("nobody lists this")

    assert vendor.restore(sets, _readers_of_this_tree(vendor), tree) == [
        "tests/shopware/pdp_v2_render/core_views/stray.txt: not listed in "
        "tests/shopware/pdp_v2_render/VENDOR_SHA256SUMS"
    ]
    assert not (tree / EDITED).exists()


def test_check_refuses_a_path_through_a_symlink(vendor, tmp_path, capsys) -> None:
    tree = _copy_of_the_listed_files(vendor, tmp_path / "tree")
    copies = tree / "tests/shopware/pdp_v2_render"
    elsewhere = tmp_path / "elsewhere"
    elsewhere.mkdir()
    # A directory of the copies moved there, a byte spoiled in it, and a symlink put in its place.
    (copies / "vendor").rename(elsewhere / "vendor")
    (elsewhere / "vendor/twig/src/Environment.php").write_bytes(b"spoiled")
    (copies / "vendor").symlink_to(elsewhere / "vendor", target_is_directory=True)
    # A listed file moved there, spoiled, and a symlink put in its place.
    (tree / AUTOLOAD).rename(elsewhere / "header.html.twig")
    (elsewhere / "header.html.twig").write_bytes(b"spoiled")
    (tree / AUTOLOAD).symlink_to(elsewhere / "header.html.twig")

    assert vendor.main(["--check", "--root", str(tree)]) == 1
    err = capsys.readouterr().err
    assert "sha256 differs" not in err  # nothing behind a symlink was read
    assert f"{AUTOLOAD}: {AUTOLOAD} is a symlink: not read" in err
    directory = "tests/shopware/pdp_v2_render/vendor"
    assert f"{VICTIM}: {directory} is a symlink: not read" in err


def test_restore_writes_nothing_through_a_symlink(vendor, tmp_path) -> None:
    tree, sets = _open_checkout(vendor, tmp_path / "tree")
    elsewhere = tmp_path / "elsewhere"  # where the symlink would lead the copies
    elsewhere.mkdir()
    images = tree / vendor.LEAFLET / "images"
    images.rmdir()
    images.symlink_to(elsewhere, target_is_directory=True)

    problems = vendor.restore(sets, _readers_of_this_tree(vendor), tree)

    assert problems and all("symlink" in problem for problem in problems)
    assert list(elsewhere.iterdir()) == []
    assert not (tree / VICTIM).exists()


def test_package_file_through_a_symlink_is_refused(vendor, tmp_path) -> None:
    package = tmp_path / "vendor" / "twig" / "twig"
    (package / "src").mkdir(parents=True)
    honest = package / "src" / "Environment.php"
    honest.write_bytes(b"honest")
    outside = tmp_path / "outside"
    outside.mkdir()
    read = vendor.file_reader(tmp_path / "vendor", "twig/twig")
    assert read("src/Environment.php") == b"honest" and read("src/absent.php") is None

    # The file replaced by a symlink to a byte-identical copy outside the package.
    (outside / "Environment.php").write_bytes(b"honest")
    honest.unlink()
    honest.symlink_to(outside / "Environment.php")
    with pytest.raises(vendor.VendorError, match="symlink"):
        read("src/Environment.php")

    # The directory replaced by a symlink to its copy outside the package.
    honest.unlink()
    (package / "src").rmdir()
    (outside / "src").mkdir()
    (outside / "src" / "Environment.php").write_bytes(b"honest")
    (package / "src").symlink_to(outside / "src", target_is_directory=True)
    with pytest.raises(vendor.VendorError, match="symlink"):
        read("src/Environment.php")


@pytest.mark.parametrize("moved", ["file", "directory"])
def test_a_manifest_through_a_symlink_is_refused(vendor, tmp_path, capsys, moved: str) -> None:
    tree = _copy_of_the_listed_files(vendor, tmp_path / "tree")
    # A manifest (or the directory of one) moved elsewhere unchanged, a symlink left in its place.
    manifest = f"{vendor.LEAFLET}/SHA256SUMS"
    link = vendor.LEAFLET if moved == "directory" else manifest
    elsewhere = tmp_path / "elsewhere"
    elsewhere.mkdir()
    (tree / link).rename(elsewhere / Path(link).name)
    (tree / link).symlink_to(elsewhere / Path(link).name, target_is_directory=moved == "directory")

    assert vendor.main(["--check", "--root", str(tree)]) == 2
    assert f"{manifest}: {link} is a symlink: not read" in capsys.readouterr().err


class Reply:
    """What the transport hands back for a URL: a status with headers, a body read on demand."""

    def __init__(self, url: str, status: int = 200, location: str | None = None) -> None:
        self.url, self.code, self.bodies = url, status, 0
        self.headers = email.message.Message()
        if location is not None:
            self.headers["Location"] = location

    msg = ""

    def info(self) -> email.message.Message:
        return self.headers

    def geturl(self) -> str:
        return self.url

    def read(self) -> bytes:
        self.bodies += 1
        return b"body"

    def close(self) -> None:  # urllib reads and closes the response it redirects from
        return None

    def __enter__(self) -> "Reply":  # noqa: UP037 - the class is still being defined
        return self

    def __exit__(self, *_: object) -> None:
        return None


@pytest.fixture
def wire(vendor, monkeypatch) -> tuple[dict[str, Reply], list[str]]:
    """The transport in place of the network: `served[url]` answers a URL, `asked` lists them."""

    def do_open(
        handler: object, http_class: object, request: urllib.request.Request, **_: object
    ) -> Reply:
        asked.append(request.full_url)
        return served[request.full_url]

    served: dict[str, Reply] = {}
    asked: list[str] = []
    monkeypatch.setattr(vendor.urllib.request.AbstractHTTPHandler, "do_open", do_open)
    return served, asked


def test_download_reads_https_allow_listed_hosts_only(vendor, wire) -> None:
    served, asked = wire
    registry = f"{vendor.NPM_REGISTRY}/leaflet"

    served[registry] = Reply(registry)
    assert vendor.download(registry) == b"body" and served[registry].bodies == 1

    # Second line: a response that says it came from another host is not read.
    served[registry] = Reply("https://cdn.example.org/leaflet.tgz")
    with pytest.raises(vendor.VendorError, match="not a package source"):
        vendor.download(registry)
    assert served[registry].bodies == 0

    for url in ("http://registry.npmjs.org/leaflet", "https://evil.example/leaflet"):
        with pytest.raises(vendor.VendorError, match="not a package source"):
            vendor.download(url)
    assert asked == [registry] * 2  # the refused URLs were never asked


@pytest.mark.parametrize("status", [301, 302, 303, 307, 308])
def test_download_refuses_a_redirect_before_it_is_followed(vendor, wire, status: int) -> None:
    served, asked = wire
    source = f"{vendor.NPM_REGISTRY}/leaflet/1.9.4"
    location = f"{vendor.NPM_REGISTRY}/-/leaflet-1.9.4.tgz"
    served[source] = Reply(source, status, location)
    served[location] = Reply(location)

    with pytest.raises(vendor.VendorError) as refused:
        vendor.download(source)

    assert f"{source}: answers {status} with Location {location}" in str(refused.value)
    assert asked == [source]  # the Location was never asked


def test_npm_integrity_has_to_be_sha512(vendor, monkeypatch) -> None:
    tarball = b"tarball bytes"
    tarball_url = f"{vendor.NPM_REGISTRY}/leaflet/-/leaflet-1.9.4.tgz"
    record = f"{vendor.NPM_REGISTRY}/leaflet/1.9.4"

    def served(integrity: str) -> dict[str, bytes]:
        return {
            record: json.dumps({"dist": {"tarball": tarball_url, "integrity": integrity}}).encode(),
            tarball_url: tarball,
        }

    # A true hash of the true tarball, in a weaker algorithm: still refused.
    weak = base64.b64encode(hashlib.sha256(tarball).digest()).decode()
    unknown = (
        "md5-" + base64.b64encode(hashlib.md5(tarball, usedforsecurity=False).digest()).decode()
    )
    for integrity in (f"sha256-{weak}", unknown, ""):
        monkeypatch.setattr(vendor, "download", served(integrity).__getitem__)
        with pytest.raises(vendor.VendorError, match="not sha512"):
            vendor.npm_reader("leaflet", "1.9.4")


@pytest.mark.parametrize("damage", ["missing", "corrupted"])
def test_restore_writes_nothing_when_a_file_written_here_is_not_right(
    vendor, tmp_path, damage: str
) -> None:
    tree, sets = _open_checkout(vendor, tmp_path / "tree")
    autoload = tree / AUTOLOAD
    if damage == "missing":
        autoload.unlink()
        expected = (
            f"{AUTOLOAD}: missing: written in this repository, this script does not restore it"
        )
    else:
        autoload.write_bytes(autoload.read_bytes() + b"\n")
        expected = f"{AUTOLOAD}: sha256 differs from the manifest"

    assert vendor.restore(sets, _readers_of_this_tree(vendor), tree) == [expected]
    assert not (tree / VICTIM).exists()


def test_restore_renames_every_file_from_a_temporary_file_beside_it(
    vendor, tmp_path, monkeypatch
) -> None:
    tree, sets = _open_checkout(vendor, tmp_path / "tree")
    real_replace = vendor.os.replace
    renamed: list[tuple[Path, Path]] = []

    def spy(source: Path, target: Path) -> None:
        renamed.append((Path(source), Path(target)))
        real_replace(source, target)

    monkeypatch.setattr(vendor.os, "replace", spy)

    assert vendor.restore(sets, _readers_of_this_tree(vendor), tree) == []
    copied = sum(isinstance(entry, vendor.Copied) for s in sets for entry in s.files.values())
    assert len(renamed) == copied
    assert all(source.parent == target.parent for source, target in renamed)
    assert not list(tree.rglob(".*"))  # no temporary file left
    assert vendor.check(sets, tree) == []

    renamed.clear()  # a second restore over a sound tree renames nothing
    assert vendor.restore(sets, _readers_of_this_tree(vendor), tree) == []
    assert renamed == []


def test_a_failed_write_keeps_the_earlier_files_and_leaves_no_temporary_one(
    vendor, tmp_path, monkeypatch
) -> None:
    tree, sets = _open_checkout(vendor, tmp_path / "tree")
    real_replace = vendor.os.replace
    written: list[Path] = []

    def replace_until_the_second(source: Path, target: Path) -> None:
        if written:
            raise OSError(28, "No space left on device")
        real_replace(source, target)
        written.append(Path(target))

    monkeypatch.setattr(vendor.os, "replace", replace_until_the_second)

    with pytest.raises(vendor.VendorError, match="No space left on device"):
        vendor.restore(sets, _readers_of_this_tree(vendor), tree)
    assert len(written) == 1 and written[0].is_file()  # the first file is in place, the rest not
    assert vendor.unlisted(sets, tree) == []


# A line deleted from a manifest is invisible to the script in a clean checkout: the file is
# neither restored nor checked. Each manifest is pinned by its sha256 here, so any edit of a
# manifest (also of the leaflet one, which git shows as binary) changes this test in review.
# Update a digest only together with the copies its manifest describes.
EXPECTED_MANIFESTS = {
    PDP_SUMS: "7defb70aeba340cf705e956f9381092b5730d15faae7ee13bc9dc8443dd63032",
    LEAFLET_SUMS: ("79fdd643f3c0ff798829b38d856da75e81dd5d4e9f84440b177fe8ba13a0c433"),
}


def test_every_manifest_is_pinned_by_its_digest(vendor):
    sets = vendor.load_sets(ROOT)
    found = {s.manifest: hashlib.sha256((ROOT / s.manifest).read_bytes()).hexdigest() for s in sets}
    assert found == EXPECTED_MANIFESTS


@pytest.mark.parametrize("link", ["twig/twig", "twig"])  # the package directory, or one above it
def test_a_package_directory_that_is_a_symlink_is_refused(vendor, tmp_path, link) -> None:
    real = tmp_path / "elsewhere"
    (real / "twig" / "src").mkdir(parents=True)
    (real / "twig" / "src" / "Environment.php").write_bytes(b"honest")
    vendor_dir = tmp_path / "vendor"
    linked = vendor_dir / link
    linked.parent.mkdir(parents=True, exist_ok=True)
    linked.symlink_to(real / "twig" if link == "twig/twig" else real)
    with pytest.raises(vendor.VendorError, match="symlink"):
        vendor.file_reader(vendor_dir, "twig/twig")("src/Environment.php")


def test_a_directory_the_walk_cannot_list_is_a_problem(vendor, tmp_path, monkeypatch) -> None:
    covered = tmp_path / "vendor"
    (covered / "locked").mkdir(parents=True)
    walk = vendor.os.walk

    def failing_walk(top, onerror=None, **kwargs):
        if onerror is not None:
            onerror(PermissionError(13, "Permission denied", str(covered / "locked")))
        yield from walk(top, onerror=onerror, **kwargs)

    monkeypatch.setattr(vendor.os, "walk", failing_walk)
    vendor_set = vendor.VendorSet(
        manifest="SHA256SUMS", base=Path(), roots=("vendor",), composer={}, npm={}, files={}
    )
    problems = vendor.unlisted([vendor_set], tmp_path)
    assert any("locked: cannot be listed" in p for p in problems)


def test_a_covered_directory_not_there_yet_is_no_problem(vendor, tmp_path) -> None:
    vendor_set = vendor.VendorSet(
        manifest="SHA256SUMS", base=Path(), roots=("vendor",), composer={}, npm={}, files={}
    )
    assert vendor.unlisted([vendor_set], tmp_path) == []


# An expected failure is exit 2 with one line: never a traceback, never exit 1 by accident.


@pytest.mark.parametrize("index", [0, 2])  # a versions file; the leaflet manifest
def test_a_manifest_that_is_not_utf8_exits_2_with_one_line(vendor, tmp_path, index: int) -> None:
    tree = _copy_of_the_manifests(vendor, tmp_path / "tree")
    manifest = vendor.MANIFESTS[index]
    path = tree / manifest
    path.write_bytes(b"\xff" + path.read_bytes())  # one line that is not UTF-8

    done = _run("--check", "--root", str(tree))  # its own process: an escaped exception is exit 1

    lines = done.stderr.splitlines()
    assert done.returncode == 2
    assert len(lines) == 1
    assert lines[0].startswith(f"fetch_test_vendor: {manifest}: cannot read the manifest")


@pytest.mark.parametrize("kind", ["list", "int", "dict"])
def test_a_registry_record_whose_dist_values_are_not_strings_is_refused(
    vendor, monkeypatch, kind: str
) -> None:
    record_url = f"{vendor.NPM_REGISTRY}/leaflet/1.9.4"
    tarball_url = f"{vendor.NPM_REGISTRY}/leaflet/-/leaflet-1.9.4.tgz"
    served = _served_tarball(vendor, b"tarball")
    record = json.loads(served[record_url])
    record["dist"]["tarball"] = {"list": [tarball_url], "int": 7, "dict": {tarball_url: 1}}[kind]
    served[record_url] = json.dumps(record).encode()
    monkeypatch.setattr(vendor, "download", served.__getitem__)

    with pytest.raises(vendor.VendorError, match=r"dist\.tarball and dist\.integrity"):
        vendor.npm_reader("leaflet", "1.9.4")

    record["dist"].update(tarball=tarball_url, integrity=[record["dist"]["integrity"]])
    served[record_url] = json.dumps(record).encode()
    with pytest.raises(vendor.VendorError, match=r"dist\.tarball and dist\.integrity"):
        vendor.npm_reader("leaflet", "1.9.4")


@pytest.mark.parametrize("damage", ["not gzip", "cut gzip", "not tar"])
def test_a_tarball_that_cannot_be_read_is_a_vendor_error(vendor, monkeypatch, damage: str) -> None:
    honest = _tar_gz(("package/dist/leaflet.js", b"leaf"))
    data = {
        "not gzip": b"\x00" * 64,
        "cut gzip": honest[: len(honest) // 2],
        "not tar": gzip.compress(b"garbage" * 40),
    }[damage]
    monkeypatch.setattr(vendor, "download", _served_tarball(vendor, data).__getitem__)

    with pytest.raises(vendor.VendorError, match="not a readable tarball"):
        vendor.npm_reader("leaflet", "1.9.4")


def test_an_interrupted_download_body_is_a_vendor_error(vendor, wire) -> None:
    served, _ = wire
    url = f"{vendor.NPM_REGISTRY}/leaflet/1.9.4"

    class Cut(Reply):
        def __init__(self, url: str, failure: Exception) -> None:
            super().__init__(url)
            self.failure = failure

        def read(self) -> bytes:
            raise self.failure

    for failure in (http.client.IncompleteRead(b"part", 100), ConnectionResetError(104, "reset")):
        served[url] = Cut(url, failure)
        with pytest.raises(vendor.VendorError, match="download failed"):
            vendor.download(url)


def test_a_workdir_that_cannot_be_made_is_exit_2_with_one_line(vendor, tmp_path, capsys) -> None:
    (tmp_path / "file").write_text("a file: nothing can be made below it")
    workdir = tmp_path / "file" / "workdir"

    assert vendor.main(["--root", str(ROOT), "--workdir", str(workdir)]) == 2

    err = capsys.readouterr().err
    assert err.count("\n") == 1
    assert err.startswith("fetch_test_vendor: the work directory cannot be made (")


def test_a_composer_that_cannot_be_started_is_exit_2_with_one_line(
    vendor, tmp_path, capsys
) -> None:
    composer = tmp_path / "no-such-composer"
    argv = ["--root", str(ROOT), "--composer", str(composer), "--workdir", str(tmp_path / "wd")]

    assert vendor.main(argv) == 2

    err = capsys.readouterr().err.splitlines()  # the line before it is the composer progress line
    assert (
        err[-1] == f"fetch_test_vendor: {composer}: cannot be started (No such file or directory)"
    )


def test_an_unreadable_package_file_is_a_vendor_error(vendor, tmp_path, monkeypatch) -> None:
    package = tmp_path / "vendor" / "twig" / "twig" / "src"
    package.mkdir(parents=True)
    (package / "Environment.php").write_bytes(b"honest")
    read = vendor.file_reader(tmp_path / "vendor", "twig/twig")
    assert read("src/Environment.php") == b"honest"

    def refuse(self: Path) -> bytes:  # a real chmod 000 would not stop root
        raise PermissionError(13, "Permission denied", str(self))

    monkeypatch.setattr(Path, "read_bytes", refuse)
    with pytest.raises(vendor.VendorError, match="Permission denied"):
        read("src/Environment.php")


def test_an_os_error_that_reaches_main_is_exit_2_with_one_line(vendor, monkeypatch, capsys) -> None:
    def refuse(root: Path) -> list[vendor.VendorSet]:
        raise PermissionError(13, "Permission denied", str(root))

    monkeypatch.setattr(vendor, "load_sets", refuse)

    assert vendor.main(["--root", str(ROOT), "--check"]) == 2

    assert capsys.readouterr().err.count("\n") == 1


@pytest.mark.parametrize(
    "outside", ["autoload_extra.php", "core_views_extra/storefront/base.html.twig"]
)
def test_a_destination_outside_the_covered_directories_is_refused_at_load(
    vendor, tmp_path, capsys, outside: str
) -> None:
    tree = _copy_of_the_manifests(vendor, tmp_path / "tree")
    with (tree / PDP_SUMS).open("a") as stream:  # beside the covered directories: never looked at
        stream.write(f"{'a' * 64}  ./{outside}  -  -\n")

    assert vendor.main(["--root", str(tree), "--check"]) == 2

    assert capsys.readouterr().err == (
        f"fetch_test_vendor: {PDP_SUMS}: {outside}: not under a covered directory "
        "(core_snippets/ core_views/ vendor/)\n"
    )


@pytest.mark.parametrize(
    "added, listed",
    [
        ("core_snippets/storefront.en.json/child", "core_snippets/storefront.en.json"),  # in a file
        ("vendor/twig/src", "vendor/twig/src/Environment.php"),  # the directory of listed files
    ],
)
def test_a_destination_that_is_a_directory_of_another_is_refused_at_load(
    vendor, tmp_path, capsys, added: str, listed: str
) -> None:
    tree = _copy_of_the_manifests(vendor, tmp_path / "tree")
    with (tree / PDP_SUMS).open("a") as stream:
        stream.write(f"{'a' * 64}  ./{added}  -  -\n")

    assert vendor.main(["--root", str(tree), "--check"]) == 2

    err = capsys.readouterr().err
    above = min(added, listed)
    assert err.count("\n") == 1
    assert f"fetch_test_vendor: {PDP_SUMS}: {above} is a destination and a directory of " in err


def test_a_package_listed_twice_is_refused(vendor, tmp_path, capsys) -> None:
    for again in ("twig/twig 3.26.0 source", "twig/twig 3.28.0 source"):
        with pytest.raises(vendor.VendorError, match="listed twice"):
            vendor.parse_versions("twig/twig 3.26.0 source\n" + again)

    tree = _copy_of_the_listed_files(vendor, tmp_path / "tree")
    versions = tree / "tests/shopware/pdp_v2_render/VENDOR_VERSIONS"
    first = next(
        line
        for line in versions.read_text().splitlines()
        if line.strip() and not line.startswith("#")
    )
    with versions.open("a") as stream:
        stream.write(first + "\n")  # the sound tree around it would show nothing

    assert vendor.main(["--root", str(tree), "--check"]) == 2
    assert "listed twice" in capsys.readouterr().err


def test_a_composer_path_with_a_slash_is_taken_from_the_callers_directory(
    vendor, tmp_path, monkeypatch
) -> None:
    monkeypatch.chdir(tmp_path)
    composer = tmp_path / "tools" / "composer"
    composer.parent.mkdir()
    composer.write_text('#!/bin/sh\npwd > "$0".cwd\n')  # leaves behind where it was started from
    composer.chmod(0o755)
    workdir = tmp_path / "workdir"
    workdir.mkdir()
    monkeypatch.setattr(vendor.shutil, "which", lambda name: "/usr/bin/php")

    assert vendor.composer_command("composer", workdir) == ["composer"]  # a bare name stays
    assert vendor.composer_command("tools/composer", workdir) == [str(composer)]
    assert vendor.composer_command("./composer.phar", workdir) == [
        "/usr/bin/php",
        str(tmp_path / "composer.phar"),
    ]

    command = vendor.composer_command("./tools/composer", workdir)
    vendor.run_composer(command, workdir, {"twig/twig": "3.26.0"})
    # Started, and from its throwaway project: a relative path is not found there.
    assert Path(f"{composer}.cwd").read_text().strip().startswith(str(workdir))


def test_a_tarball_member_outside_package_is_refused(vendor, monkeypatch) -> None:
    # The layout npm writes: directory entries, which tarfile reads back without the slash.
    layout = _tar_gz(
        ("package/", None), ("package/dist/", None), ("package/dist/leaflet.js", b"leaf")
    )
    monkeypatch.setattr(vendor, "download", _served_tarball(vendor, layout).__getitem__)
    assert vendor.npm_reader("leaflet", "1.9.4")("dist/leaflet.js") == b"leaf"

    # `package` as a file: where the root directory should be.
    for stray in ("evil.js", "../evil.js", "package"):
        tarball = _tar_gz(("package/dist/leaflet.js", b"leaf"), (stray, b"evil"))
        monkeypatch.setattr(vendor, "download", _served_tarball(vendor, tarball).__getitem__)
        with pytest.raises(vendor.VendorError, match="lies outside package/"):
            vendor.npm_reader("leaflet", "1.9.4")


def test_a_tarball_file_listed_twice_is_refused(vendor, monkeypatch) -> None:
    twice = _tar_gz(("package/dist/leaflet.js", b"one"), ("package/dist/leaflet.js", b"two"))
    monkeypatch.setattr(vendor, "download", _served_tarball(vendor, twice).__getitem__)

    with pytest.raises(vendor.VendorError, match="is in the tarball twice"):
        vendor.npm_reader("leaflet", "1.9.4")


def test_a_file_and_directory_conflict_is_found_past_a_sibling(vendor) -> None:
    # Sorted, `vendor/foo.php` lies between `vendor/foo` and `vendor/foo/bar`.
    files = dict.fromkeys(("vendor/foo", "vendor/foo.php", "vendor/foo/bar"))
    vendor_set = vendor.VendorSet(
        manifest="SHA256SUMS", base=Path(), roots=("vendor",), composer={}, npm={}, files=files
    )
    conflict = "vendor/foo is a destination and a directory of vendor/foo/bar"
    with pytest.raises(vendor.VendorError, match=conflict):
        vendor._destinations_sound(vendor_set)
