#!/usr/bin/env python3
"""
Reject oversized staged files so the repository history stops growing.

Large blobs stay in git history for good, so this gate stops them from getting in:
store large files outside Git.

It runs as a pre-commit hook and inspects only what is staged for the upcoming
commit (the index, not the worktree), so it sees exactly what would be written.
Nothing is rewritten, nothing existing is touched - it is a forward-only guard.

    python3 scripts/check_large_files.py                 # 10 MB default
    python3 scripts/check_large_files.py --threshold-mb 5
    LARGE_FILE_THRESHOLD_MB=5 python3 scripts/check_large_files.py

Exit 1 with an actionable message when any staged file exceeds the threshold.

The default threshold is 10 MB, well below GitHub's 50 MB soft warning, which leaves a
wide safety margin for ordinary source, config and doc files.
"""

from __future__ import annotations

import argparse
import os
import subprocess
import sys

DEFAULT_THRESHOLD_MB = 10
BYTES_PER_MB = 1024 * 1024


def staged_files() -> list[str]:
    """Repo-root-relative paths that are added/copied/modified in the index.

    Uses -z so paths with spaces or unusual bytes survive intact.
    """
    out = subprocess.run(
        ["git", "diff", "--staged", "--name-only", "-z", "--diff-filter=ACM"],
        capture_output=True,
        check=True,
    ).stdout
    return [p.decode() for p in out.split(b"\x00") if p]


def staged_size(path: str) -> int | None:
    """Byte size of the staged (index) blob for `path`, or None if absent."""
    res = subprocess.run(
        ["git", "cat-file", "-s", f":{path}"],
        capture_output=True,
        text=True,
        check=False,
    )
    if res.returncode != 0:
        return None
    try:
        return int(res.stdout.strip())
    except ValueError:
        return None


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description="Reject oversized staged files.")
    parser.add_argument(
        "--threshold-mb",
        type=int,
        default=int(os.environ.get("LARGE_FILE_THRESHOLD_MB", DEFAULT_THRESHOLD_MB)),
        help=f"max allowed MB per staged file (default {DEFAULT_THRESHOLD_MB})",
    )
    args = parser.parse_args(argv)
    limit = args.threshold_mb * BYTES_PER_MB

    files = staged_files()
    if not files:
        print("large-file gate: nothing staged, ok")
        return 0

    offenders = []
    for path in files:
        size = staged_size(path)
        if size is None:
            continue
        if size > limit:
            offenders.append((path, size))

    if not offenders:
        largest = max(
            (s for s in (staged_size(p) for p in files) if s is not None),
            default=0,
        )
        print(
            f"large-file gate: ok ({len(files)} staged, "
            f"largest {largest / BYTES_PER_MB:.1f} MB, limit {args.threshold_mb} MB)"
        )
        return 0

    offenders.sort(key=lambda ps: ps[1], reverse=True)
    print(
        f"FAIL: {len(offenders)} staged file(s) over the {args.threshold_mb} MB limit.\n"
        "Large files stay in git history permanently, so store them outside Git\n"
        "instead of committing them.\n",
        file=sys.stderr,
    )
    for path, size in offenders:
        print(f"  {size / BYTES_PER_MB:>7.1f} MB  {path}", file=sys.stderr)
    print(
        "\nWhat to do instead:\n"
        "  - keep large files (exports, archives, database snapshots) outside Git.\n"
        "  - if the file must be versioned, consider Git LFS.",
        file=sys.stderr,
    )
    return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
