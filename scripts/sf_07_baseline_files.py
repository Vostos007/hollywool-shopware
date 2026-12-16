"""Offline file comparison helper, not a Shopware baseline or rollback.

The caller must supply the actual owner directories; this module does not
discover deployed assets or capture database state.
"""

from __future__ import annotations

import hashlib
import os
import stat
from pathlib import Path


def capture_files(owners: dict[str, Path]) -> dict[str, dict[str, tuple[str, int]]]:
    if set(owners) != {"Perf", "Theme"}:
        raise ValueError("both owner roots are required")
    result = {}
    for owner, owner_root in owners.items():
        root = Path(owner_root)
        if root.is_symlink() or not root.is_dir():
            raise ValueError(f"{owner}: invalid root")
        files = {}

        def fail(error: OSError) -> None:
            raise error

        for directory, dirs, names in os.walk(root, followlinks=False, onerror=fail):
            for name in dirs:
                if (Path(directory) / name).is_symlink():
                    raise ValueError("symlink directory is not supported")
            for name in names:
                path = Path(directory) / name
                before = path.lstat()
                if not stat.S_ISREG(before.st_mode):
                    raise ValueError("non-regular file is not supported")
                digest = hashlib.sha256(path.read_bytes()).hexdigest()
                after = path.lstat()
                if (before.st_dev, before.st_ino, before.st_size, before.st_mtime_ns,
                    before.st_ctime_ns) != (
                    after.st_dev, after.st_ino, after.st_size, after.st_mtime_ns,
                    after.st_ctime_ns
                ):
                    raise ValueError("file changed while reading")
                files[path.relative_to(root).as_posix()] = (
                    digest, stat.S_IMODE(after.st_mode)
                )
        if not files:
            raise ValueError(f"{owner}: empty root")
        result[owner] = files
    return result


def verify_files(snapshot: dict, owners: dict[str, Path]) -> None:
    if capture_files(owners) != snapshot:
        raise ValueError("owner files differ from snapshot")
