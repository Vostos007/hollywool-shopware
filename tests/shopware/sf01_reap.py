"""Find sf-01 stands older than N hours by their creation mark and remove them with bin/down.

Why: on 07.12.2026 parallel V109 lanes kept a dozen stands up for days and the disk ran low.
`bin/up` now stamps every Docker resource of a run with ``com.hollywool.sf01.created-at``
(epoch seconds) and ``com.hollywool.sf01.run-dir``. This tool reads only those labels:

- a stand without the creation mark is never removed (it predates the mark, or was not made by
  ``bin/up``); it is listed as skipped;
- only resources whose run id is a UUID and whose compose project is ``sf01-<run id>`` count;
- removal is ``bin/down <run id>`` of this tree (containers with their volumes, networks,
  named volumes, then the run directory); the run directory comes from the label only after it
  is checked to be ``.../.agent/artifacts/sf-01/<run id>`` and not a symlink.

Dry run is the default; ``--apply`` removes. ``--only-run`` narrows to one stand.

    reap # list, remove nothing
    reap --max-age-hours 12 --apply
"""

from __future__ import annotations

import argparse
import json
import os
import subprocess
import sys
import time
from collections.abc import Callable, Iterable
from dataclasses import dataclass, field
from pathlib import Path

RUN_KEY = "com.hollywool.sf01.run-id"
CREATED_KEY = "com.hollywool.sf01.created-at"
RUN_DIR_KEY = "com.hollywool.sf01.run-dir"
PROJECT_KEY = "com.docker.compose.project"
REPO_ROOT = Path(__file__).resolve().parents[2]
DOWN = REPO_ROOT / "shopware/local-fixture/bin/down"

try:  # package import under pytest, file import when run as a script
    from tests.shopware.sf01_teardown import is_valid_run_id
except ImportError:  # pragma: no cover - direct run
    sys.path.insert(0, str(Path(__file__).resolve().parent))
    from sf01_teardown import is_valid_run_id  # type: ignore[no-redef]


@dataclass
class Stand:
    run_id: str
    created_at: int | None = None
    run_dir: str = ""
    ports: set[str] = field(default_factory=set)
    resources: list[str] = field(default_factory=list)
    foreign: bool = False  # a resource carries the run label but not the sf01 compose project


def _created(value: str | None) -> int | None:
    return int(value) if value and value.isdigit() else None


def collect(resources: Iterable[tuple[str, dict[str, str], str]]) -> dict[str, Stand]:
    """Group (kind, labels, ports) of labelled Docker resources into stands by run id."""
    stands: dict[str, Stand] = {}
    for kind, labels, ports in resources:
        run_id = labels.get(RUN_KEY, "")
        if not is_valid_run_id(run_id):
            continue
        stand = stands.setdefault(run_id, Stand(run_id))
        stand.resources.append(kind)
        project = labels.get(PROJECT_KEY)
        if project is not None and project != f"sf01-{run_id}":
            stand.foreign = True
        created = _created(labels.get(CREATED_KEY))
        if created is not None:
            stand.created_at = created if stand.created_at is None else min(stand.created_at, created)
        if labels.get(RUN_DIR_KEY):
            stand.run_dir = labels[RUN_DIR_KEY]
        if ports:
            stand.ports.add(ports)
    return stands


def decide(stand: Stand, now: float, max_age_hours: float) -> tuple[str, str]:
    """('remove' | 'keep' | 'skip', reason)."""
    if stand.foreign:
        return "skip", "a resource is not in compose project sf01-<run id>"
    if stand.created_at is None:
        return "skip", "no creation mark (made before the mark or not by bin/up)"
    age_h = (now - stand.created_at) / 3600
    if age_h < max_age_hours:
        return "keep", f"age {age_h:.1f} h < {max_age_hours:g} h"
    return "remove", f"age {age_h:.1f} h >= {max_age_hours:g} h"


def valid_run_dir(stand: Stand) -> str | None:
    """The labelled run directory if it has the exact sf-01 shape, else None."""
    if not stand.run_dir:
        return None
    path = Path(stand.run_dir)
    if (not path.is_absolute() or path.name != stand.run_id
            or path.parent.as_posix().endswith("/.agent/artifacts/sf-01") is False
            or ".." in path.parts or path.is_symlink()):
        return None
    return str(path)


def _docker_resources() -> list[tuple[str, dict[str, str], str]]:
    out: list[tuple[str, dict[str, str], str]] = []
    listing = {
        "container": ["docker", "ps", "-aq", "--filter", f"label={RUN_KEY}"],
        "network": ["docker", "network", "ls", "-q", "--filter", f"label={RUN_KEY}"],
        "volume": ["docker", "volume", "ls", "-q", "--filter", f"label={RUN_KEY}"],
    }
    for kind, cmd in listing.items():
        ids = subprocess.run(cmd, capture_output=True, text=True, check=True).stdout.split()
        if not ids:
            continue
        inspect = ["docker", "inspect"] if kind == "container" else ["docker", kind, "inspect"]
        data = json.loads(subprocess.run([*inspect, *ids], capture_output=True, text=True,
                                         check=True).stdout)
        for item in data:
            labels = (item.get("Config") or {}).get("Labels") if kind == "container" else item.get("Labels")
            ports = ""
            if kind == "container":
                bindings = (item.get("HostConfig") or {}).get("PortBindings") or {}
                ports = ",".join(b.get("HostPort", "") for v in bindings.values() for b in (v or []))
            out.append((kind, labels or {}, ports))
    return out


def main(argv: list[str] | None = None,
         resources: Callable[[], list[tuple[str, dict[str, str], str]]] = _docker_resources,
         run: Callable[..., subprocess.CompletedProcess] = subprocess.run,
         now: Callable[[], float] = time.time) -> int:
    ap = argparse.ArgumentParser(description=(__doc__ or "").splitlines()[0])
    ap.add_argument("--max-age-hours", type=float, default=24.0)
    ap.add_argument("--only-run", help="consider only this run id")
    ap.add_argument("--apply", action="store_true", help="remove; without it nothing is removed")
    args = ap.parse_args(argv)
    if args.max_age_hours < 0:
        print("--max-age-hours must be >= 0", file=sys.stderr)
        return 2
    if args.only_run and not is_valid_run_id(args.only_run):
        print(f"--only-run is not a UUID: {args.only_run}", file=sys.stderr)
        return 2
    stands = collect(resources())
    if args.only_run:
        stands = {k: v for k, v in stands.items() if k == args.only_run}
    t = now()
    failed = 0
    for run_id, stand in sorted(stands.items()):
        verdict, reason = decide(stand, t, args.max_age_hours)
        ports = ",".join(sorted(stand.ports)) or "-"
        print(f"{verdict:6} {run_id} port={ports} resources={len(stand.resources)}: {reason}")
        if verdict != "remove" or not args.apply:
            continue
        env = dict(os.environ)
        env.pop("SF01_RUN_DIR", None)
        run_dir = valid_run_dir(stand)
        if run_dir:
            env["SF01_RUN_DIR"] = run_dir
        elif stand.run_dir:
            print(f"       run dir label refused, left in place: {stand.run_dir}")
        done = run([str(DOWN), run_id], env=env, capture_output=True, text=True)
        sys.stdout.write(done.stdout)
        sys.stderr.write(done.stderr)
        if done.returncode != 0:
            failed += 1
            print(f"       bin/down failed for {run_id} (rc={done.returncode})", file=sys.stderr)
    if not args.apply:
        print("dry run: nothing removed (repeat with --apply)")
    return 1 if failed else 0


if __name__ == "__main__":
    raise SystemExit(main())
