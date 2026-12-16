"""Remove sf-01 Docker resources by run label only (containers, networks, volumes)."""

from __future__ import annotations

import re
import subprocess
import sys
from collections.abc import Sequence

LABEL_KEY = "com.hollywool.sf01.run-id"
UUID_RE = re.compile(
    r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$",
    re.IGNORECASE,
)


def is_valid_run_id(run_id: str) -> bool:
    return bool(UUID_RE.match(run_id))


def _run(cmd: Sequence[str]) -> subprocess.CompletedProcess[str]:
    result = subprocess.run(cmd, capture_output=True, text=True, check=False)
    if result.returncode != 0:
        raise RuntimeError(
            f"command failed ({result.returncode}): {' '.join(cmd)}\n{result.stderr.strip()}"
        )
    return result


def _ids(resource_cmd: list[str], run_id: str) -> list[str]:
    proc = _run([*resource_cmd, "--filter", f"label={LABEL_KEY}={run_id}", "-q"])
    return [line.strip() for line in proc.stdout.splitlines() if line.strip()]


def _label_on(kind: str, resource_id: str, label_key: str) -> str:
    if kind == "container":
        fmt = f'{{{{ index .Config.Labels "{label_key}" }}}}'
        proc = _run(["docker", "inspect", "--format", fmt, resource_id])
    else:
        fmt = f'{{{{ index .Labels "{label_key}" }}}}'
        proc = _run(["docker", kind, "inspect", "--format", fmt, resource_id])
    return proc.stdout.strip()


def _remove_kind(kind: str, list_cmd: list[str], rm_cmd: list[str], run_id: str) -> None:
    for resource_id in _ids(list_cmd, run_id):
        actual = _label_on(kind, resource_id, LABEL_KEY)
        if actual != run_id:
            print(f"skip {kind} {resource_id}: label mismatch ({actual!r})", file=sys.stderr)
            continue
        _run([*rm_cmd, resource_id])


def remove_labeled_resources(run_id: str) -> None:
    """Remove only resources that carry this run's label.

    Containers go with ``docker rm -f -v``: Docker then drops the container's own
    anonymous volumes and never a named volume, so nothing outside the run is
    touched. Named volumes are removed only when labeled for this run.
    """
    if not is_valid_run_id(run_id):
        raise ValueError(f"run id is not a UUID: {run_id!r}")
    _remove_kind("container", ["docker", "ps", "-aq"], ["docker", "rm", "-f", "-v"], run_id)
    _remove_kind("network", ["docker", "network", "ls"], ["docker", "network", "rm"], run_id)
    _remove_kind("volume", ["docker", "volume", "ls"], ["docker", "volume", "rm"], run_id)


def leftovers(run_id: str) -> dict[str, list[str]]:
    return {
        "containers": _ids(["docker", "ps", "-aq"], run_id),
        "networks": _ids(["docker", "network", "ls"], run_id),
        "volumes": _ids(["docker", "volume", "ls"], run_id),
    }


def assert_no_leftovers(run_id: str) -> None:
    remain = leftovers(run_id)
    if any(remain.values()):
        raise RuntimeError(f"labeled resources still present for run {run_id}: {remain!r}")


def main(argv: list[str] | None = None) -> int:
    args = argv if argv is not None else sys.argv[1:]
    if len(args) != 1:
        print(f"usage: {sys.argv[0]} <run-uuid>", file=sys.stderr)
        return 2
    run_id = args[0]
    try:
        remove_labeled_resources(run_id)
        assert_no_leftovers(run_id)
    except (ValueError, RuntimeError) as exc:
        print(str(exc), file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
