"""PHP-backed normalization for existing fixture behavior tests, not a rule mirror."""
import json
from functools import lru_cache

from scripts.yarn_substitutes_report import report


def fixture_fields(row):
    row = dict(row, productNumber=row.get("productNumber", "test"), stock=row.get("stock", 1))
    return _fields(json.dumps(row, sort_keys=True))


@lru_cache(maxsize=2048)
def _fields(encoded):
    return report([json.loads(encoded)])["yarns"][0]["specs"]


def rank(source, candidate):
    from tests.shopware.test_yarn_substitute_rules import verdict

    result = verdict(source, candidate)
    return None if result is None else result["rank"]
