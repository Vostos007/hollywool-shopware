"""Semantic identity for supplier-sync Telegram: emit once per issue set."""

from __future__ import annotations

import hashlib
import json
import os
from collections.abc import Mapping
from pathlib import Path
from typing import Any

EMIT = "emit"
SKIP = "skip"
RECOVER = "recover"


def _sha(payload: object) -> str:
    blob = json.dumps(payload, ensure_ascii=False, sort_keys=True, separators=(",", ":"))
    return hashlib.sha256(blob.encode("utf-8")).hexdigest()


def _class_hash(anrs: list[str] | None) -> str | None:
    if anrs is None:
        return None
    return _sha(sorted({str(item) for item in anrs}))


def build_identity(facts: Mapping[str, Any]) -> dict[str, Any]:
    raw_classes = facts.get("classes") if isinstance(facts.get("classes"), dict) else {}
    classes: dict[str, str | None] = {}
    incomplete = False
    for name in sorted(str(key) for key in raw_classes):
        value = raw_classes[name] if name in raw_classes else raw_classes.get(name)
        if value is None:
            classes[name] = None
            incomplete = True
            continue
        if not isinstance(value, list):
            classes[name] = None
            incomplete = True
            continue
        classes[name] = _class_hash([str(item) for item in value])
    complete_classes = {name: digest for name, digest in classes.items() if digest is not None}
    key = _sha(
        {
            "v": "v1",
            "supplier": str(facts.get("supplier", "")),
            "lane": str(facts.get("lane", "")),
            "classes": complete_classes,
            "incomplete": incomplete,
        }
    )
    return {
        "v": "v1",
        "supplier": str(facts.get("supplier", "")),
        "lane": str(facts.get("lane", "")),
        "key": key,
        "classes": classes,
        "incomplete": incomplete,
    }


def should_emit(previous: Mapping[str, Any] | None, current: Mapping[str, Any]) -> str:
    current_classes = current.get("classes") if isinstance(current.get("classes"), dict) else {}
    current_issues = bool(current_classes) or bool(current.get("incomplete"))
    previous_issues = bool(previous) and (
        (isinstance(previous.get("classes"), dict) and previous.get("classes"))
        or bool(previous.get("incomplete"))
    )
    if not current_issues:
        return RECOVER if previous_issues else SKIP
    if current.get("incomplete") or previous is None or previous.get("incomplete"):
        return EMIT
    if previous.get("key") == current.get("key"):
        return SKIP
    return EMIT


def load_checkpoint(path: Path) -> dict[str, Any] | None:
    try:
        payload = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError):
        return None
    return payload if isinstance(payload, dict) else None


def checkpoint(
    path: Path,
    identity: Mapping[str, Any],
    extra: Mapping[str, Any] | None = None,
    *,
    send_ok: bool,
) -> bool:
    if not send_ok:
        return False
    payload = dict(identity)
    if extra:
        payload["extra"] = dict(extra)
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(f".{path.name}.{os.getpid()}.tmp")
    tmp.write_text(json.dumps(payload, ensure_ascii=False, indent=2, sort_keys=True) + "\n")
    tmp.replace(path)
    return True
