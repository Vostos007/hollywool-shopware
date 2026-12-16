#!/usr/bin/env python3
"""Restore the third-party copies the PHP and Twig tests read, from their packages.

The open repository carries none of those copies, only the manifests next to their places:

    tests/shopware/pdp_v2_render/VENDOR_VERSIONS, VENDOR_SHA256SUMS
        twig/twig, shopware/storefront views and snippets; covered: .../pdp_v2_render/vendor,
        .../core_views and .../core_snippets
    .../storefront/src/vendor/leaflet-1.9.4/SHA256SUMS
        Leaflet; covered: its own directory leaflet-1.9.4

    python3 scripts/fetch_test_vendor.py           # download, copy, verify
    python3 scripts/fetch_test_vendor.py --check   # verify the files in the tree, no network

composer installs the pinned packages into a temporary project (no scripts, no plugins);
Leaflet comes as its npm registry tarball, whose dist.integrity must be sha512. The script
itself downloads over https from an allow list of hosts, and every redirect is refused before
it is followed (the sources answer 200 without a Location). Only the files a manifest lists are
copied, and a covered directory may hold nothing else: every regular file under it has to be
listed by its manifest (the manifests themselves excepted). What lies next to a manifest
outside the covered directories (the PHP files of pdp_v2_render) is not looked at.
One missing file, one sha256 that differs from its manifest,
one file no manifest lists or one symlink in place of a file or a directory of the copies ends
the run with exit code 1 and the list of problems, before anything is written; a file written
in this repository (`-  -`) that is missing or differs counts the same. Nothing is read through
a symlink: not a manifest, not a file of the tree, not a file of the installed package. Each
file is written through a temporary file in its directory and a rename, so it is never seen
half written. A broken manifest (not UTF-8, a package listed twice, a destination outside the
covered directories or inside another destination), a failed download (an interrupted body too),
a tarball that cannot be read or holds a member outside `package/`, a failed composer run, a
composer that cannot be started, a work directory that cannot be made and any file that cannot be
read gives exit code 2 and names the cause (composer's own output is quoted whole).

Accepted limits: a manifest line deleted in a clean checkout is not detected, because the
manifests are reviewed repository source and a deleted line is a visible diff in review. A
directory swapped for a symlink by another process between a check and the read or write after
it is not caught: public CI runs one writer on a throwaway checkout. A write that fails after
others succeeded leaves a partial tree (the files written before it stay, the rest are missing)
and ends the run with exit code 2: CI stops on it.
"""

from __future__ import annotations

import argparse
import base64
import hashlib
import http.client
import io
import json
import os
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile
import urllib.parse
import urllib.request
from collections.abc import Callable, Iterator
from dataclasses import dataclass
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PDP = "tests/shopware/pdp_v2_render"
LEAFLET = (
    "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/vendor/leaflet-1.9.4"
)
MANIFESTS = (
    f"{PDP}/VENDOR_VERSIONS",
    f"{PDP}/VENDOR_SHA256SUMS",
    f"{LEAFLET}/SHA256SUMS",
)
OURS = "-"  # the package column of a file written in this repository: checked, never downloaded
PACKAGE = re.compile(r"[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*")
NPM_PACKAGE = re.compile(r"@?[A-Za-z0-9][A-Za-z0-9._-]*(?:/[A-Za-z0-9][A-Za-z0-9._-]*)?")
EXACT_VERSION = re.compile(r"v?\d+(\.\d+){1,3}")
MAPPED_LINE = re.compile(
    r"(?P<sha256>[0-9a-f]{64})  (?P<path>\S+)  (?P<package>\S+)  (?P<package_path>\S+)$"
)
NPM_SOURCE = re.compile(r"^# source: npm (\S+)@(\S+)\s*$", re.M)
COMPOSER_REQUIRE = (
    "require",
    "--no-scripts",
    "--no-plugins",
    "--ignore-platform-reqs",
    "--no-interaction",
)
INSTALLER_URL = "https://getcomposer.org/installer"
# The hash the getcomposer.org/download instruction compares with; that page links it here.
INSTALLER_SIG_URL = "https://composer.github.io/installer.sig"
NPM_REGISTRY = "https://registry.npmjs.org"
DOWNLOAD_HOSTS = frozenset({"getcomposer.org", "composer.github.io", "registry.npmjs.org"})

Reader = Callable[[str], "bytes | None"]


class VendorError(Exception):
    """A manifest or a download is unusable; the message says which and why."""


@dataclass(frozen=True)
class Copied:
    sha256: str
    package: str
    package_path: str


@dataclass(frozen=True)
class Own:
    """A file written in this repository: it is checked, never downloaded."""

    sha256: str


@dataclass(frozen=True)
class VendorSet:
    manifest: str  # root-relative; its paths are relative to `base`
    base: Path  # relative to the repository root
    roots: tuple[str, ...]  # relative to `base`: every file under them is listed or reported
    composer: dict[str, str]  # package -> exact version
    npm: dict[str, str]  # package -> exact version
    files: dict[str, Copied | Own]


def _content_lines(text: str) -> Iterator[str]:
    for line in text.splitlines():
        if line.strip() and not line.startswith("#"):
            yield line


def _safe_relpath(value: str) -> str:
    """A path out of a manifest: relative, forward slashes, no `..`, no empty part."""
    parts = [part for part in value.split("/") if part not in ("", ".")]
    if not parts or value.startswith("/") or "\\" in value or ".." in parts:
        raise VendorError(f"unsafe path in a manifest: {value!r}")
    return "/".join(parts)


def parse_versions(text: str) -> dict[str, str]:
    """`name version source` lines, as the VERSIONS files carry them."""
    versions: dict[str, str] = {}
    for line in _content_lines(text):
        name, *rest = line.split()
        version = rest[0] if rest else ""
        # Both go to the composer command line verbatim: no range, no option.
        if not PACKAGE.fullmatch(name) or not EXACT_VERSION.fullmatch(version):
            raise VendorError(f"not a package with an exact version: {line!r}")
        if name in versions:
            raise VendorError(f"{name}: listed twice")
        versions[name] = version.removeprefix("v")
    return versions


def parse_mapped_sums(text: str, versions: dict[str, str]) -> dict[str, Copied | Own]:
    """`sha256  path  package  path-inside-the-package` lines; `-  -` marks a file written here."""
    files: dict[str, Copied | Own] = {}
    for line in _content_lines(text):
        match = MAPPED_LINE.fullmatch(line)
        if match is None:
            raise VendorError(f"not `sha256  path  package  path-inside-the-package`: {line!r}")
        digest, raw_path, package, package_path = match.group(
            "sha256", "path", "package", "package_path"
        )
        path = _safe_relpath(raw_path)
        entry: Copied | Own
        if package == OURS and package_path == OURS:
            entry = Own(digest)
        elif package != OURS and package in versions:
            entry = Copied(digest, package, _safe_relpath(package_path))
        else:
            raise VendorError(
                f"{path}: {package!r} is neither a package of the versions file nor `- -`"
            )
        if path in files:
            raise VendorError(f"{path}: listed twice")
        files[path] = entry
    return files


def _read(root: Path, relative: str) -> str:
    try:
        _inside(root, root / relative)  # a manifest through a symlink is refused, like any file
        return (root / relative).read_text(encoding="utf-8")
    except (OSError, UnicodeDecodeError) as error:
        raise VendorError(f"{relative}: cannot read the manifest ({error})") from error


def _destinations_sound(vendor_set: VendorSet) -> None:
    """Every destination lies under a covered directory, and none is a directory of another."""
    covered = tuple(f"{root}/" for root in vendor_set.roots if root != ".")  # `.` covers everything
    for path in vendor_set.files:
        if covered and not path.startswith(covered):
            raise VendorError(
                f"{vendor_set.manifest}: {path}: not under a covered directory "
                f"({' '.join(covered)})"
            )
    files = set(vendor_set.files)
    for below in sorted(files):  # every parent directory of a destination must not be a destination
        parts = below.split("/")
        for depth in range(1, len(parts)):
            above = "/".join(parts[:depth])
            if above in files:
                raise VendorError(
                    f"{vendor_set.manifest}: {above} is a destination and a directory of {below}"
                )


def load_sets(root: Path) -> list[VendorSet]:
    pdp = parse_versions(_read(root, MANIFESTS[0]))
    leaflet = _read(root, MANIFESTS[2])
    sources = NPM_SOURCE.findall(leaflet)
    if len(sources) != 1:
        raise VendorError(
            f"{MANIFESTS[2]}: needs exactly one `# source: npm <name>@<version>` line"
        )
    name, version = sources[0]
    if not NPM_PACKAGE.fullmatch(name) or not EXACT_VERSION.fullmatch(version):
        raise VendorError(
            f"{MANIFESTS[2]}: not an npm package with an exact version: {name}@{version}"
        )
    npm = {name: version.removeprefix("v")}
    sets = [
        VendorSet(
            MANIFESTS[1],
            Path(PDP),  # only its directories of copies, not the PHP harness files around them
            ("core_snippets", "core_views", "vendor"),
            pdp,
            {},
            parse_mapped_sums(_read(root, MANIFESTS[1]), pdp),
        ),
        VendorSet(
            MANIFESTS[2],
            Path(LEAFLET),  # SHA256SUMS itself is the one file here that it does not list
            (".",),
            {},
            npm,
            parse_mapped_sums(leaflet, npm),
        ),
    ]
    for vendor_set in sets:
        _destinations_sound(vendor_set)  # before anything is read from the tree or a package
    return sets


def _from_allowed_host(url: str) -> None:
    """Only https from the hosts this script is written for: the URL asked, and as a second line
    the URL a response says it came from."""
    parts = urllib.parse.urlsplit(url)
    if parts.scheme != "https" or parts.netloc not in DOWNLOAD_HOSTS:
        raise VendorError(f"{url}: not a package source this script reads from")


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    """The sources answer 200 without a Location: a redirect is refused before it is followed."""

    def redirect_request(
        self,
        req: urllib.request.Request,
        _fp: object,
        code: int,
        _msg: str,
        _headers: object,
        newurl: str,
    ) -> None:
        raise VendorError(f"{req.full_url}: answers {code} with Location {newurl}: not followed")


def download(url: str) -> bytes:
    _from_allowed_host(url)
    request = urllib.request.Request(url, headers={"User-Agent": "fetch_test_vendor"})
    opener = urllib.request.build_opener(_NoRedirect())
    try:
        with opener.open(request, timeout=120) as response:
            _from_allowed_host(response.geturl())  # a response from elsewhere is not read there
            return bytes(response.read())
    except (OSError, http.client.HTTPException) as error:  # IncompleteRead is not an OSError
        raise VendorError(f"{url}: download failed ({error})") from error


def verify_installer(installer: bytes, signature: bytes) -> None:
    """The getcomposer.org instruction's check: sha384(installer) equals installer.sig."""
    expected = signature.decode("ascii", "replace").strip()
    if (
        not re.fullmatch(r"[0-9a-f]{96}", expected)
        or hashlib.sha384(installer).hexdigest() != expected
    ):
        raise VendorError("composer installer does not match installer.sig: it is not run")


def _php() -> str:
    php = shutil.which("php")
    if php is None:
        raise VendorError(
            "php is not installed: install composer or pass --composer <composer.phar>"
        )
    return php


def composer_command(option: str | None, workdir: Path) -> list[str]:
    """How to run composer: as given, from PATH, or installed by the signature-checked installer."""
    if option:
        if "/" in option:  # a relative path is meant from here, not from the throwaway project
            option = str(Path(option).resolve())
        return [_php(), option] if option.endswith(".phar") else [option]
    on_path = shutil.which("composer")
    if on_path:
        return [on_path]
    installer = workdir / "composer-setup.php"
    installer.write_bytes(download(INSTALLER_URL))
    verify_installer(installer.read_bytes(), download(INSTALLER_SIG_URL))
    subprocess.run(
        [_php(), str(installer), f"--install-dir={workdir}", "--filename=composer.phar", "--quiet"],
        cwd=workdir,
        check=True,
    )
    return [_php(), str(workdir / "composer.phar")]


def composer_groups(sets: list[VendorSet]) -> list[dict[str, str]]:
    """One composer project per version rank: a project cannot hold two versions of one package."""
    wanted: dict[str, set[str]] = {}
    for vendor_set in sets:
        for name, version in vendor_set.composer.items():
            wanted.setdefault(name, set()).add(version)
    ranks: list[dict[str, str]] = []
    for name in sorted(wanted):
        for rank, version in enumerate(sorted(wanted[name])):
            if len(ranks) == rank:
                ranks.append({})
            ranks[rank][name] = version
    return ranks


def run_composer(command: list[str], workdir: Path, packages: dict[str, str]) -> Path:
    """`composer require` the exact versions in a throwaway project; return its vendor directory."""
    project = Path(tempfile.mkdtemp(prefix="composer-", dir=workdir))
    composer_json = project / "composer.json"
    composer_json.write_text(
        json.dumps(
            {
                "name": "hollywool/test-vendor",
                "version": "1.0.0",
                "config": {
                    # composer >= 2.11 refuses versions with published security advisories. These
                    # copies are test fixtures of the versions the shop already runs, so the
                    # block is lifted for this throwaway project only.
                    "policy": {"advisories": {"block": False}},
                },
            },
            indent=4,
        )
        + "\n",
        encoding="utf-8",
    )
    # Whatever the environment says, composer.json and composer.lock are the throwaway ones, and
    # unless pointed elsewhere its home and cache stay in the temporary directory too.
    unset = ("COMPOSER_LOCK", "COMPOSER_DISABLE_NETWORK")
    env = {key: value for key, value in os.environ.items() if key not in unset}
    env["COMPOSER"] = str(composer_json)
    env["COMPOSER_ALLOW_SUPERUSER"] = "1"
    env.setdefault("COMPOSER_HOME", str(workdir / "composer-home"))
    env.setdefault("COMPOSER_CACHE_DIR", str(workdir / "composer-cache"))
    for directory in (env["COMPOSER_HOME"], env["COMPOSER_CACHE_DIR"]):
        Path(directory).mkdir(parents=True, exist_ok=True)
    print(f"composer: {len(packages)} package(s) into {project}", file=sys.stderr, flush=True)
    try:
        done = subprocess.run(
            [
                *command,
                *COMPOSER_REQUIRE,
                *(f"{name}:{version}" for name, version in sorted(packages.items())),
            ],
            cwd=project,
            env=env,
            check=False,
            capture_output=True,
            text=True,
        )
    except OSError as error:
        raise VendorError(f"{command[0]}: cannot be started ({error.strerror})") from error
    if done.returncode != 0:
        raise VendorError(
            f"composer require failed (exit {done.returncode}):\n{done.stdout}\n{done.stderr}"
        )
    return project / "vendor"


def npm_reader(name: str, version: str) -> Reader:
    """Read the files of the registry tarball by their path under its `package/` root."""
    try:
        dist = json.loads(download(f"{NPM_REGISTRY}/{name}/{version}"))["dist"]
        tarball_url, integrity = dist["tarball"], dist["integrity"]
        algorithm, _, encoded = integrity.partition("-")
        served_by = urllib.parse.urlsplit(tarball_url).netloc  # not a string: not a URL either
    except (AttributeError, KeyError, TypeError, ValueError) as error:
        raise VendorError(
            f"{NPM_REGISTRY}/{name}/{version}: not a registry record with dist.tarball and "
            f"dist.integrity ({error})"
        ) from error
    if algorithm != "sha512":  # weak or unknown: the tarball is not even downloaded
        raise VendorError(f"{tarball_url}: the registry integrity is {algorithm!r}, not sha512")
    if served_by != urllib.parse.urlsplit(NPM_REGISTRY).netloc:
        raise VendorError(f"{tarball_url}: not served by {NPM_REGISTRY}")
    tarball = download(tarball_url)
    if base64.b64encode(hashlib.sha512(tarball).digest()).decode("ascii") != encoded:
        raise VendorError(f"{tarball_url}: does not match the registry integrity value")
    members: dict[str, bytes] = {}
    try:
        with tarfile.open(fileobj=io.BytesIO(tarball), mode="r:gz") as archive:
            for member in archive.getmembers():
                # tarfile reads the directory entry `package/` back as `package`.
                placed = member.name + "/" if member.isdir() else member.name
                if not placed.startswith("package/"):
                    raise VendorError(
                        f"{tarball_url}: member {member.name!r} lies outside package/"
                    )
                if not member.isfile():
                    continue
                path = member.name.removeprefix("package/")
                if path in members:
                    raise VendorError(f"{tarball_url}: {path!r} is in the tarball twice")
                stream = archive.extractfile(member)
                members[path] = stream.read() if stream else b""
    except (tarfile.TarError, EOFError, OSError) as error:
        raise VendorError(f"{tarball_url}: not a readable tarball ({error})") from error
    return members.get


def file_reader(vendor: Path, package: str) -> Reader:
    """Read the files of an installed package: no component from `vendor` down may be a symlink."""

    def read(package_path: str) -> bytes | None:
        if vendor.is_symlink():
            raise VendorError(f"{vendor} is a symlink: not read")
        target = vendor.joinpath(*package.split("/"), *package_path.split("/"))
        try:
            return _read_inside(vendor, target)
        except (VendorError, OSError) as error:  # an unreadable file is not an absent one
            raise VendorError(f"package {package} in {vendor}: {error}") from error

    return read


def _symlink_below(base: Path, target: Path) -> Path | None:
    """The first component of `target` below `base` that is a symlink, or None."""
    current = base
    for part in target.relative_to(base).parts:
        current /= part
        if current.is_symlink():
            return current
    return None


def _inside(base: Path, target: Path) -> None:
    """Refuse a path through a symlink or resolving outside `base`: nothing there is read."""
    name = target.relative_to(base).as_posix()
    link = _symlink_below(base, target)
    if link is not None:
        raise VendorError(f"{name}: {link.relative_to(base).as_posix()} is a symlink: not read")
    if not target.resolve().is_relative_to(base.resolve()):
        raise VendorError(f"{name}: resolves outside {base}: not read")


def _read_inside(base: Path, target: Path) -> bytes | None:
    """The bytes of the regular file `target`, or None when there is none; through no symlink."""
    _inside(base, target)
    return target.read_bytes() if target.is_file() else None


def _write(target: Path, data: bytes) -> None:
    """Through a temporary file in the same directory: a file is never seen half written."""
    descriptor, name = tempfile.mkstemp(dir=target.parent, prefix=f".{target.name}.")
    temporary = Path(name)
    try:
        with os.fdopen(descriptor, "wb") as stream:
            stream.write(data)
        mask = os.umask(0)  # mkstemp makes the file 0600; a plain write leaves the umask its way
        os.umask(mask)
        temporary.chmod(0o666 & ~mask)
        temporary.replace(target)
    except BaseException:
        temporary.unlink(missing_ok=True)
        raise


def unlisted(sets: list[VendorSet], root: Path) -> list[str]:
    """What the covered directories hold besides listed files and the manifests, symlinks too."""
    problems: list[str] = []
    for vendor_set in sets:
        base = root / vendor_set.base
        for covered in vendor_set.roots:
            top = base / covered
            try:
                _inside(root, top)
            except VendorError as error:
                problems.append(str(error))
                continue
            unreadable: list[OSError] = []  # a directory the walk cannot list is a problem
            for directory, subdirectories, names in os.walk(top, onerror=unreadable.append):
                # A symlink to a directory is not walked into: it is reported like a stray file.
                strays = names + [n for n in subdirectories if (Path(directory) / n).is_symlink()]
                for name in strays:
                    found = Path(directory, name)
                    inside = found.relative_to(base).as_posix()
                    relative = found.relative_to(root).as_posix()
                    if relative in MANIFESTS or inside in vendor_set.files:
                        continue
                    symlink = " (a symlink, not read)" if found.is_symlink() else ""
                    problems.append(f"{relative}: not listed in {vendor_set.manifest}{symlink}")
            problems.extend(
                f"{error.filename}: cannot be listed ({error.strerror})"
                for error in unreadable
                if not isinstance(error, FileNotFoundError)  # not there yet: restore fills it
            )
    return problems


MISSING = "missing (run scripts/fetch_test_vendor.py)"
OWN_MISSING = "missing: written in this repository, this script does not restore it"


def check(sets: list[VendorSet], root: Path, kinds: tuple[type, ...] = (Copied, Own)) -> list[str]:
    """Why the listed files of these kinds are not in place with their sha256, and what the
    covered directories hold besides listed files; an empty list means the tree is sound."""
    problems: list[str] = []
    for vendor_set in sets:
        for path, entry in vendor_set.files.items():
            if not isinstance(entry, kinds):
                continue
            target = root / vendor_set.base / path
            name = target.relative_to(root).as_posix()
            try:
                data = _read_inside(root, target)
            except VendorError as error:
                problems.append(str(error))
                continue
            except OSError:
                data = None
            if data is None:
                problems.append(f"{name}: {OWN_MISSING if isinstance(entry, Own) else MISSING}")
            elif hashlib.sha256(data).hexdigest() != entry.sha256:
                problems.append(f"{name}: sha256 differs from the manifest")
    return problems + unlisted(sets, root)


def restore(sets: list[VendorSet], readers: dict[tuple[str, str], Reader], root: Path) -> list[str]:
    """Copy every listed file out of its package; on any problem copy nothing and return them."""
    staged: list[tuple[Path, bytes]] = []
    problems = check(sets, root, (Own,))  # the files written here have no other source
    for vendor_set in sets:
        versions = vendor_set.composer | vendor_set.npm
        for path, entry in vendor_set.files.items():
            if isinstance(entry, Own):
                continue
            target = root / vendor_set.base / path
            name = target.relative_to(root).as_posix()
            version = versions[entry.package]
            data = readers[entry.package, version](entry.package_path)
            if data is None:
                problems.append(f"{name}: absent from {entry.package} {version}")
            elif hashlib.sha256(data).hexdigest() != entry.sha256:
                problems.append(f"{name}: differs from its manifest ({entry.package} {version})")
            else:
                try:
                    current = _read_inside(root, target)
                except VendorError as error:
                    problems.append(str(error))
                    continue
                except OSError:
                    current = None  # cannot be looked at: it is written anew, or that fails below
                if current != data:
                    staged.append((target, data))
    if not problems:
        for target, data in staged:
            try:
                target.parent.mkdir(parents=True, exist_ok=True)
                _write(target, data)
            except OSError as error:
                raise VendorError(
                    f"{target.relative_to(root).as_posix()}: cannot be written ({error.strerror}); "
                    "the files written before it are in place, the rest are not"
                ) from error
    return problems


def fetch(
    sets: list[VendorSet], root: Path, composer: str | None, workdir_option: Path | None
) -> list[str]:
    try:
        if workdir_option:
            workdir, created = workdir_option.resolve(), False
            workdir.mkdir(parents=True, exist_ok=True)
        else:
            workdir, created = Path(tempfile.mkdtemp(prefix="fetch-test-vendor-")), True
    except OSError as error:
        raise VendorError(f"the work directory cannot be made ({error})") from error
    try:
        readers: dict[tuple[str, str], Reader] = {}
        for packages in composer_groups(sets):
            vendor = run_composer(composer_command(composer, workdir), workdir, packages)
            for name, version in packages.items():
                readers[name, version] = file_reader(vendor, name)
        for vendor_set in sets:
            for name, version in vendor_set.npm.items():
                readers[name, version] = npm_reader(name, version)
        return restore(sets, readers, root) or check(sets, root)
    finally:
        if created:
            shutil.rmtree(workdir, ignore_errors=True)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description="Restore the third-party test copies from their packages, or verify (--check)."
    )
    parser.add_argument(
        "--check", action="store_true", help="only verify the files in the tree, no network"
    )
    parser.add_argument(
        "--root", type=Path, default=ROOT, help="repository root (default: the one of this script)"
    )
    parser.add_argument(
        "--composer",
        help="composer or composer.phar, as a name on PATH or a path from the current directory "
        "(default: composer on PATH, else a verified download)",
    )
    parser.add_argument(
        "--workdir",
        type=Path,
        help="directory for the downloads, kept (default: a temporary one, removed afterwards)",
    )
    args = parser.parse_args(argv)
    root = args.root.resolve()
    try:
        sets = load_sets(root)
        problems = (
            check(sets, root) if args.check else fetch(sets, root, args.composer, args.workdir)
        )
    except (VendorError, subprocess.CalledProcessError, OSError) as error:
        print(f"fetch_test_vendor: {error}", file=sys.stderr)
        return 2
    listed = sum(len(vendor_set.files) for vendor_set in sets)
    if problems:
        print(
            f"fetch_test_vendor: {len(problems)} problem(s) for {listed} listed file(s):",
            file=sys.stderr,
        )
        print("\n".join(problems), file=sys.stderr)
        return 1
    print(f"fetch_test_vendor: OK, {listed} listed file(s) match their manifests")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
