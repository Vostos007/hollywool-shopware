"""Offline Order CRM V2 reconciliation. No network, V1 imports or state writes."""

import json
import re
import sys
import time
from collections import Counter
from pathlib import Path

MAX_AGE = 300
SOURCES = ("etsy", "payments", "orders", "parts", "events")
STAGES = ("submitted", "accepted", "tracking", "movement")


def require(ok):
    if not ok:
        raise ValueError("Invalid snapshot")


def identifier(value):
    require(isinstance(value, str) and re.fullmatch(r"[a-zA-Z0-9_-]{1,64}", value))
    return value


def timestamp(value, ceiling=None):
    require(type(value) is int and value > 0 and (ceiling is None or value <= ceiling))
    return value


def index(rows):
    result = {}
    require(isinstance(rows, list))
    for row in rows:
        key = identifier(row["id"])
        require(result.setdefault(key, row) == row)
    return result


def quantities(lines):
    require(isinstance(lines, dict) and lines)
    for key, quantity in lines.items():
        identifier(key)
        require(type(quantity) is int and quantity > 0)
    return Counter(lines)


def evidence(sources, now, issues):
    orders = sources["orders"]
    by_order = {}
    events = {}
    for event in sources["events"].values():
        part = identifier(event["part"])
        stage = event["stage"]
        require(stage in STAGES)
        at = timestamp(event["at"], now)
        if part not in sources["parts"]:
            issues.add(f"orphan-event:{part}")
        seen = events.setdefault(part, {})
        seen[stage] = min(at, seen.get(stage, at))

    for part, row in sources["parts"].items():
        order = identifier(row["order"])
        require(row["supplier"] in ("plus_h", "selected_yarns"))
        if order not in orders:
            issues.add(f"orphan-part:{part}")
        by_order.setdefault(order, []).append(part)

    return by_order, events


def consistent(seen, paid_at):
    # A label may have a tracking ID before supplier submission.
    return all(value >= paid_at for value in seen.values()) and (
        seen.get("submitted", paid_at) <= seen.get("accepted", float("inf"))
        and max(seen.values(), default=paid_at) <= seen.get("movement", float("inf"))
    )


def check_parts(order, row, at, context, *, missing, issues):
    sources, by_order, events = context
    lines = quantities(row["lines"])
    parts = by_order.get(order, [])
    if not parts:
        missing(f"unassigned:{order}", at + 300)
        return
    allocated = Counter()
    for part in parts:
        record = sources["parts"][part]
        allocated.update(quantities(record["lines"]))
        seen = events.get(part, {})
        if not consistent(seen, at):
            issues.add(f"timeline:{order}:{part}")
        for stage in STAGES:
            if stage in seen:
                continue
            key = f"{stage}:{order}:{part}"
            if stage == "submitted":
                deadline = at + (300 if row.get("etsy_receipt_id") else 2100)
            elif stage == "accepted" and record["supplier"] == "selected_yarns":
                deadline = seen["submitted"] + 900
            else:
                # Business calendars belong to the snapshot provider.
                deadline = timestamp(record["deadlines"][stage])
            missing(key, deadline)
            break
    if allocated != lines:
        issues.add(f"allocation:{order}")


def check_orders(context, paid, now, missing, issues):
    sources = context[0]
    orders = sources["orders"]
    receipts = {}
    for order, row in orders.items():
        receipt = row.get("etsy_receipt_id")
        if receipt is not None:
            identifier(receipt)
            if receipts.setdefault(receipt, order) != order:
                issues.add(f"duplicate-import:{receipt}")
        state = row["state"]
        require(state in ("paid", "closed", "unpaid", "hold", "exchange"))
        if state == "closed":
            require(identifier(row["closure_evidence"]))
            continue
        if state == "unpaid":
            if order in paid or receipt in sources["etsy"]:
                issues.add(f"payment-conflict:{order}")
            continue
        if state in ("hold", "exchange"):
            issues.add(f"review:{order}")
            continue
        if order not in paid:
            issues.add(f"missing-payment:{order}")
        at = timestamp(row["paid_at"], now)
        if order in paid:
            at = min(at, paid[order])
        check_parts(order, row, at, context, missing=missing, issues=issues)
    return receipts


def reconcile(snapshot, now):
    """Compare complete independent snapshots, including historical open work."""
    require(snapshot["mode"] == "simulation")
    issues = set()
    pending = set()
    sources = {}
    for name in SOURCES:
        source = snapshot["sources"].get(name)
        if not source or source.get("complete") is not True:
            issues.add(f"source:{name}:incomplete")
        elif now - timestamp(source["as_of"], now) > MAX_AGE:
            issues.add(f"source:{name}:stale")
        else:
            sources[name] = index(source["rows"])
    if issues:
        return sorted(issues), [], None

    def missing(key, deadline):
        (issues if now >= deadline else pending).add(key)

    orders = sources["orders"]
    by_order, events = evidence(sources, now, issues)
    paid = {}
    for payment in sources["payments"].values():
        order = identifier(payment["order"])
        at = timestamp(payment["paid_at"], now)
        paid[order] = min(at, paid.get(order, at))
        if order not in orders:
            missing(f"missing-order:{order}", at + 300)

    receipts = check_orders((sources, by_order, events), paid, now, missing, issues)
    for receipt in receipts.keys() - sources["etsy"].keys():
        if orders[receipts[receipt]]["state"] == "paid":
            issues.add(f"missing-receipt:{receipts[receipt]}")
    for receipt, row in sources["etsy"].items():
        at = timestamp(row["paid_at"], now)
        if receipt not in receipts:
            missing(f"missing-import:{receipt}", at + 600)
    return sorted(issues), sorted(pending), len(orders)


def report(snapshot, now):
    try:
        issues, pending, count = reconcile(snapshot, now)
    except (ValueError, KeyError, TypeError, AttributeError):
        issues, pending, count = ["invalid-snapshot"], [], None
    status = "unknown" if count is None else "alert" if issues else "pending" if pending else "ok"
    return {
        "simulation": True,
        "status": status,
        "orders": count,
        "issues": issues,
        "pending": pending,
    }


class Monitor:
    """Hold unresolved simulation incidents across failed reads and dropped rows."""

    def __init__(self):
        self.open_orders = set()
        self.open_receipts = set()
        self.previous = set()

    def update(self, snapshot, now):
        result = report(snapshot, now)
        if result["status"] == "unknown":
            result["issues"] = sorted(set(result["issues"]) | self.previous)
            return result
        sources = snapshot["sources"]
        orders = index(sources["orders"]["rows"])
        self.open_orders.update(row["order"] for row in sources["payments"]["rows"])
        self.open_receipts.update(index(sources["etsy"]["rows"]))
        for key, row in orders.items():
            if row["state"] == "closed":
                self.open_orders.discard(key)
            elif row["state"] != "unpaid":
                self.open_orders.add(key)
            self.open_receipts.discard(row.get("etsy_receipt_id"))
        absent = self.open_orders.difference(orders)
        absent.difference_update(row["order"] for row in sources["payments"]["rows"])
        lost = self.open_receipts.difference(index(sources["etsy"]["rows"]))
        issues = set(result["issues"])
        for key in self.open_orders.intersection(orders):
            if orders[key]["state"] == "unpaid":
                issues.add(f"payment-conflict:{key}")
        issues.update(f"disappeared-order:{key}" for key in absent)
        issues.update(f"disappeared-receipt:{key}" for key in lost)
        if issues:
            result["status"] = "alert"
        self.previous = issues
        result["issues"] = sorted(issues)
        return result


def card(result):
    labels = {
        "unknown": "Нет достоверных данных",
        "alert": "Нужна проверка",
        "pending": "Ожидаем следующий этап",
        "ok": "Расхождений нет",
    }
    return "\n".join(
        [
            "CRM V2 · ТЕСТОВЫЕ ДАННЫЕ",
            labels[result["status"]],
            f"Заказов: {result['orders'] if result['orders'] is not None else '—'}",
            f"Проблем: {len(result['issues'])} · Ожидают: {len(result['pending'])}",
            *result["issues"][:10],
        ]
    )


def _unique_object(pairs):
    result = dict(pairs)
    require(len(result) == len(pairs))
    return result


def load(path):
    try:
        return json.loads(Path(path).read_text(encoding="utf-8"), object_pairs_hook=_unique_object)
    except (OSError, ValueError, RecursionError):
        return None


if __name__ == "__main__":
    result = report(load(sys.argv[1]) if len(sys.argv[1:]) == 1 else None, int(time.time()))
    print(json.dumps(result))
    sys.exit({"unknown": 2, "alert": 1}.get(result["status"], 0))
