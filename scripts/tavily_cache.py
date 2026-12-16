"""Short-lived, per-request cache for Tavily responses."""

import hashlib
import json
import os
import re
import tempfile
import time
from pathlib import Path
from typing import Any, Callable

CACHE_DIR = Path(__file__).resolve().parents[1] / "state" / "tavily_cache"
TTL = 30 * 86400


def _cacheable(result):
    return (isinstance(result, dict) and isinstance(result.get("results"), list)
            and bool(result["results"]) and not result.get("failed_results") and "error" not in result)


def cached_request(directory: Path, query: str, options: dict, fetch: Callable[[], Any],
                   *, accept: Callable[[Any], bool] | None = None) -> Any:
    query = query.strip()
    url = re.match(r"^(https?://)([^/?#]*)(.*)$", query, re.IGNORECASE | re.DOTALL)
    if url:
        scheme, authority, rest = url.groups()
        userinfo, separator, host = authority.rpartition("@")
        query = scheme.lower() + userinfo + separator + host.lower() + rest
        key_parts = ["url-v2", query, options]
    else:
        key_parts = [" ".join(query.casefold().split()), options]
    key = json.dumps(key_parts, sort_keys=True, ensure_ascii=False)
    path = directory / (hashlib.sha256(key.encode()).hexdigest() + ".json")
    try:
        if 0 <= time.time() - path.stat().st_mtime < TTL:
            with path.open(encoding="utf-8") as file:
                cached = json.load(file)
            if _cacheable(cached) and (accept is None or accept(cached)):
                return cached
    except (OSError, ValueError, TypeError):
        pass
    result = fetch()
    if not _cacheable(result) or (accept is not None and not accept(result)):
        return result
    try:
        directory.mkdir(parents=True, exist_ok=True)
        name = None
        try:
            with tempfile.NamedTemporaryFile(mode="w", encoding="utf-8", dir=directory, delete=False) as file:
                name = file.name
                json.dump(result, file, ensure_ascii=False)
            os.replace(name, path)
        finally:
            if name and os.path.exists(name):
                os.unlink(name)
    except OSError:
        pass
    return result
