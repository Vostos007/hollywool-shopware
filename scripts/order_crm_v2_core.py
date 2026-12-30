"""Portable order reconciliation and rich Telegram cards. All I/O is injected."""

import re
from datetime import datetime
from html import escape
from zoneinfo import ZoneInfo


class MissingCardError(RuntimeError):
    """Telegram confirmed that the message no longer exists."""


MARKET_TTL = 3600
PAGE = 200
LIMIT = 60
TERMINAL = {"shipped", "delivered"}
PAID = {"paid", "refunded_partially", "paid_partially"}


async def orders(client, *, page_size=PAGE):
    rows = {}
    total = None
    state = {"associations": {"stateMachineState": {}}}
    while True:
        response = await client.search(
            "order",
            {
                "limit": page_size,
                "page": len(rows) // page_size + 1,
                "total-count-mode": 1,
                "sort": [{"field": "id", "order": "ASC"}],
                "associations": {
                    "lineItems": {"associations": {"product": {}}},
                    "transactions": state,
                    "deliveries": state,
                    "stateMachineState": {},
                },
                "includes": {
                    "order": [
                        "id",
                        "orderNumber",
                        "orderDateTime",
                        "lineItems",
                        "transactions",
                        "deliveries",
                        "stateMachineState",
                        "customFields",
                    ],
                    "order_line_item": ["type", "product", "states"],
                    "product": ["customFields", "states"],
                    "order_transaction": ["stateMachineState", "createdAt", "updatedAt"],
                    "order_delivery": ["trackingCodes", "stateMachineState"],
                    "state_machine_state": ["technicalName"],
                },
            },
        )
        if total is None:
            total = response["total"]
        data = response["data"]
        if total != response["total"] or len(data) != min(page_size, total - len(rows)):
            raise ValueError("Incomplete order scan")
        for row in data:
            if not row["id"] or row["id"] in rows:
                raise ValueError("Duplicate order")
            rows[row["id"]] = row
        if len(rows) == total:
            return rows.values()


def status(row):
    return row["stateMachineState"]["technicalName"]


def supplier_tracks(row):
    fields = row.get("customFields") or {}
    return [
        {"supplier": label, "code": str(fields[key]).strip()}
        for key, label in (
            ("hollywool_tracking_plus_h", "plus H"),
            ("hollywool_tracking_selected_yarns", "Selected Yarns"),
        )
        if isinstance(fields.get(key), (str, int)) and str(fields[key]).strip()
    ]


def split_labels(row, active, expected, actual):
    """Recognize one known supplier track plus separate, unscanned labels for its partner."""
    if not expected or not expected < actual or len(actual) != len(active):
        return False
    if not all(p["event"] == "label" for p in active):
        return False
    names = {"plus_h": "plus H", "selected_yarns": "Selected Yarns"}
    goods = set()
    for item in row.get("lineItems", []):
        if item.get("type") in {"credit", "promotion"} or digital(item):
            continue
        codes = {
            (source.get("customFields") or {}).get("hollywool_supplier_code")
            for source in (item.get("payload") or {}, item.get("product") or {})
        } - {None, ""}
        if len(codes) != 1 or not codes <= names.keys():
            return False
        goods.add(names[next(iter(codes))])
    if goods != set(names.values()) or {p.get("supplier") for p in active} != goods:
        return False
    tracks = supplier_tracks(row)
    if len(tracks) != 1 or expected != {tracks[0]["code"]}:
        return False
    return all((p["supplier"] == tracks[0]["supplier"]) == (p["code"] in expected) for p in active)


def carrier_reason(row, base):
    parcels = row.get("crmParcels", [])
    if not parcels or base in {"cancelled_paid", "review", "partial", "tracking"}:
        return base
    active = [p for p in parcels if p["event"] != "cancelled"]
    events = {p["event"] for p in active}
    if not active or events & {
        "delivery_failed",
        "exception",
        "returned",
        "pickup_required",
        "unknown",
    }:
        return "carrier_issue"
    expected = {code for part in row["deliveries"] for code in part.get("trackingCodes") or []}
    expected.update(track["code"] for track in supplier_tracks(row))
    actual = {p["code"] for p in active if p["code"]}
    if events == {"delivered", "label"} and base in {"sent", "completed"} and expected:
        delivered = [p for p in active if p["event"] == "delivered"]
        owners = {p.get("supplier") for p in delivered}
        if (
            len(actual) == len(active)
            and None not in owners
            and expected == {p["code"] for p in delivered}
            and all(p.get("supplier") in owners for p in active)
        ):
            return "delivered"
    if split_labels(row, active, expected, actual):
        return (
            "carrier_pending"
            if len(active) == len({p["supplier"] for p in active})
            else "extra_labels"
        )
    if (expected and expected != actual) or len(active) > len(actual):
        return "carrier_mismatch"
    return parcel_progress(row, base, events)


def parcel_progress(row, base, events):
    if "label" in events:
        return "carrier_pending"
    if base not in {"sent", "tracking", "completed"}:
        return "carrier_mismatch"
    if events == {"delivered"}:
        return "delivered"
    if all(status(d) == "delivered" for d in row["deliveries"]):
        return "carrier_mismatch"
    return "in_transit"


def digital(item):
    product = item.get("product") or {}
    explicit = (product.get("customFields") or {}).get("hollywool_fulfillment_type")
    return item.get("type") == "product" and (
        explicit == "digital"
        if explicit
        else "is-download" in (item.get("states") or []) + (product.get("states") or [])
    )


def digital_only(row):
    goods = [i for i in row.get("lineItems", []) if i.get("type") not in {"credit", "promotion"}]
    return bool(goods) and all(digital(i) for i in goods)


def marketplace_check(row, checks):
    fields = row.get("customFields") or {}
    if fields.get("hollywool_exchange_of") or row["orderNumber"].endswith("EX"):
        return None
    return checks.get(str(fields.get("etsy_receipt_id") or "").strip())


def fully_refunded(row):
    states = {status(t) for t in row["transactions"]}
    return "refunded" in states and not states & PAID


def monitor_label(row, now):
    goods = [i for i in row.get("lineItems", []) if i.get("type") == "product" and not digital(i)]
    suppliers = {
        ((i.get("product") or {}).get("customFields") or {}).get("hollywool_supplier_code")
        for i in goods
    }
    parcels = [p for p in row.get("crmParcels", []) if p["event"] != "cancelled"]
    if len(parcels) != 1 or len(suppliers) != 1 or not row.get("orderDateTime"):
        return False
    supplier = {"plus_h": "plus H", "selected_yarns": "Selected Yarns"}.get(next(iter(suppliers)))
    age = now - datetime.fromisoformat(row["orderDateTime"]).timestamp()
    return bool(
        supplier
        and 0 <= age < 2 * 86400
        and supplier == parcels[0].get("supplier")
        and parcels[0]["code"] in {t["code"] for t in supplier_tracks(row)}
    )


def all_tracks_delivered(row):
    codes = {
        p.get("code")
        for p in row.get("crmParcels", [])
        if p["event"] == "delivered" and p.get("code")
    }
    expected = {c for d in row["deliveries"] for c in d.get("trackingCodes") or []}
    expected.update(t["code"] for t in supplier_tracks(row))
    if any(
        status(d) == "shipped_partially" or (status(d) == "shipped" and not d.get("trackingCodes"))
        for d in row["deliveries"]
    ):
        return False
    return bool(codes) and expected <= codes


def refund_reason(row, market, result):
    events = {p["event"] for p in row.get("crmParcels", []) if p["event"] != "cancelled"}
    deliveries = row["deliveries"]
    shipped = any(
        status(d) in {"shipped", "shipped_partially"} or d.get("trackingCodes") for d in deliveries
    )
    if (
        result in {"carrier_issue", "partial", "tracking"}
        or (result == "carrier_mismatch" and not fully_refunded(row))
        or (events and not all_tracks_delivered(row))
        or events - {"delivered"}
        or (
            (shipped or supplier_tracks(row))
            and not events
            and not (deliveries and all(status(d) == "delivered" for d in deliveries))
        )
    ):
        return "review"
    return "etsy_" + market if market in {"cancelled", "refunded"} else "refunded"


def resolved_market(row, now, result):
    check = row.get("crmEtsy") or {}
    if (
        check.get("status") == "shipped"
        and check.get("at")
        and 0 <= now - check["at"] <= MARKET_TTL
        and result in {"check", "supplier_track", "delivery"}
    ):
        return "etsy_shipped"
    return result


def classify(row, now):
    market = (row.get("crmEtsy") or {}).get("status")
    base = shopware_reason(row, now)
    result = carrier_reason(row, base)
    if market == "review":
        return "review"
    if market in {"cancelled", "refunded"} or fully_refunded(row):
        return refund_reason(row, market, result)
    if (
        digital_only(row)
        and result not in {"review", "cancelled_paid"}
        and not row.get("crmParcels")
    ):
        return "digital"
    if result == "carrier_pending" and monitor_label(row, now):
        return "monitoring"
    return resolved_market(row, now, result)


def shopware_reason(row, now):
    transactions = row["transactions"]
    payments = [t for t in transactions if status(t) in PAID]
    if not payments:
        return None
    if status(row) == "cancelled":
        return "cancelled_paid"
    if any(status(t) != "paid" for t in payments):
        return "review"
    return delivery_reason(row, payments, now)


def delivery_reason(row, payments, now):
    deliveries = row["deliveries"]
    if any(status(d) == "shipped_partially" for d in deliveries):
        return "partial"
    if deliveries and all(status(d) in TERMINAL for d in deliveries):
        tracked = all(status(d) == "delivered" or d["trackingCodes"] for d in deliveries)
        return "sent" if tracked else "tracking"
    if any(status(d) in TERMINAL for d in deliveries):
        return "partial"
    if status(row) == "completed":
        return "completed"
    if supplier_tracks(row):
        return "supplier_track"
    return pending_reason(row, payments, now)


def pending_reason(row, payments, now):
    deliveries = row["deliveries"]
    paid_at = min(
        datetime.fromisoformat(t["updatedAt"] or t["createdAt"]).timestamp() for t in payments
    )
    etsy = (row["customFields"] or {}).get("etsy_receipt_id")
    if now - paid_at < (300 if etsy or row["orderNumber"].endswith("EX") else 2100):
        return "waiting"
    if not deliveries:
        return "delivery"
    return "check"


def summary(rows, now, closed, previous):
    seen = set()
    active = {}
    sent = 0
    for row in rows:
        number = row["orderNumber"]
        if not re.fullmatch(r"[A-Za-z0-9_-]{1,32}", number) or number in seen:
            raise ValueError("Invalid order key")
        seen.add(number)
        if number in closed:
            continue
        reason = classify(row, now)
        if reason in {"sent", "delivered", "in_transit"}:
            sent += 1
        elif reason in {
            "completed",
            "digital",
            "etsy_cancelled",
            "etsy_refunded",
            "refunded",
            "etsy_shipped",
            "monitoring",
        }:
            continue
        elif reason:
            active[number] = reason
        elif number in previous and status(row) != "cancelled":
            active[number] = "review"
    for number in previous.keys() - seen - closed:
        active[number] = "missing"
    return {"at": now, "total": len(seen), "sent": sent, "active": active}


# Priority order also controls the first visible items in a batch.
LABELS = {
    "cancelled_paid": (
        "💳",
        "Есть оплата по отменённому заказу",
        "Проверьте, вернулись ли деньги клиенту.",
    ),
    "review": ("💳", "Нужно сверить оплату", "Проверьте платежи, отмену и возвраты в заказе."),
    "missing": (
        "🔎",
        "Заказ пропал из списка",
        "Сначала проверьте заказ в Shopware. Повторять отправку нельзя.",
    ),
    "carrier_issue": (
        "🚚",
        "Исключение при доставке",
        "CRM отслеживает обновления перевозчика.",
    ),
    "partial": (
        "📦",
        "Отправлена только часть",
        "CRM отслеживает каждую часть заказа отдельно.",
    ),
    "delivery": ("📍", "Способ доставки неизвестен", "Проверьте способ доставки в заказе."),
    "supplier_delay": (
        "⏳",
        "Нет нового статуса",
        "Передача зафиксирована. CRM отслеживает следующий этап.",
    ),
    "check": (
        "🔎",
        "Нет подтверждения отправки",
        "CRM сверяет передачу по каждому поставщику. Подтверждения пока нет.",
    ),
    "extra_labels": ("🏷️", "Несколько этикеток поставщика", "Приём посылок пока не подтверждён."),
    "carrier_mismatch": (
        "🚚",
        "Статусы посылок расходятся",
        "CRM обнаружила неоднозначную привязку трека.",
    ),
    "tracking": ("📦", "Нет трек-номера", "CRM ждёт трек от поставщика или Sendcloud."),
    "supplier_track": (
        "📦",
        "Поставщик дал трек-номер",
        "CRM отслеживает первое сканирование в Sendcloud.",
    ),
    "carrier_pending": (
        "🏷️",
        "Пока есть только этикетка",
        "Sendcloud пока не подтвердил приём посылки. CRM продолжает отслеживание.",
    ),
    "waiting": ("⏳", "Обрабатываются", "CRM следит за заказами автоматически."),
}
CARRIER_ALERTS = {
    "pickup_required": (
        "📦",
        "Посылка ждёт выдачи",
        "Посылка в пункте выдачи. CRM отслеживает получение.",
    ),
    "delivery_failed": (
        "🚚",
        "Посылку не удалось вручить",
        "Перевозчик не смог вручить посылку.",
    ),
    "refused": (
        "⚠️",
        "Получатель отказался от посылки",
        "Уточните причину отказа. Возврат пока не подтверждён.",
    ),
    "returned_to_sender": (
        "↩️",
        "Посылка возвращена",
        "Уточните, куда вернулась посылка, и напишите клиенту.",
    ),
    "cancelled": ("🚚", "Доставка отменена", "CRM отслеживает появление новой посылки."),
}
FALLBACK = ("🔎", "Нужна проверка", "Откройте заказ в CRM и проверьте статус.")


def order_button(number, *, compact=False, reply=False):
    if not re.fullmatch(r"[A-Za-z0-9_-]{1,32}", number):
        return "№" + escape(number)
    label = "№" + number if compact else "Открыть заказ"
    suffix = ""
    if reply:
        label = "Открыть переписку"
        suffix = "&amp;view=mail"
    return (
        f'<tg-button type="web_app" style="primary" '
        f'url="https://crm.hollywool.space/?order={number}{suffix}">{label}</tg-button>'
    )


def grouped(active):
    groups = {}
    for number, reason in active.items():
        groups.setdefault(reason, []).append(number)
    for reason in dict.fromkeys([*LABELS, *groups]):
        if reason in groups:
            yield reason, sorted(groups[reason], reverse=True)


def rich_data(result, *, changes=False):
    active = result["active"]
    waiting = sum(v == "waiting" for v in active.values())
    count = len(active) - waiting
    stamp = datetime.fromtimestamp(result["at"], ZoneInfo("Europe/Paris")).strftime("%d.%m %H:%M")
    title = f"🔎 Проверить {count}" if count else "✅ Проверок нет"
    if changes:
        title = f"🔎 Изменения · проверить {count}"
    if "steps" in result:
        title = f"📋 Отклонения · {count}" if count else "✅ Без отклонений"
    if result.get("error"):
        title = "⚠️ Заказы не обновились"
    elif not result.get("carrierAt", True):
        title = "⚠️ Доставка не обновилась"
    html = f"<h3>{title}</h3>"
    if result.get("error"):
        if not result["at"]:
            return {"html": html + "<p>Проверьте заказы в Shopware.</p>"}
        html += f"<p>Последние данные на {stamp}. Проверить {count}.</p>"
    elif not result.get("carrierAt", True):
        html += f"<p>Статусы посылок могут устареть. Проверить {count}.</p>"
    display_reasons = {n: notice_reason(result, n, r) for n, r in active.items()}
    for reason, numbers in grouped(display_reasons):
        icon, label, action = CARRIER_ALERTS.get(reason, LABELS.get(reason, FALLBACK))
        display = " ".join(order_button(n, compact=True) for n in numbers[:LIMIT])
        if len(numbers) > LIMIT:
            display += f" · ещё {len(numbers) - LIMIT}"
        html += (
            f"<details><summary>{icon} {label} · {len(numbers)}</summary>"
            f"<p>{action}</p><p>{display}</p></details>"
        )
    if not result.get("error"):
        html += f"<p>{stamp} · Париж</p>"
    return {"html": html, "skip_entity_detection": True}


def notice_reason(result, number, reason):
    if reason == "carrier_issue" and result.get("carrierAt"):
        event = result.get("alerts", {}).get(number)
        if event in CARRIER_ALERTS:
            return event
    return reason


def change_notice(result, changes):
    if len(changes) != 1:
        return rich_data({**result, "active": changes}, changes=True)
    number, reason = next(iter(changes.items()))
    kind = notice_reason(result, number, reason)
    icon, label, action = CARRIER_ALERTS.get(kind, LABELS.get(reason, FALLBACK))
    safe = escape(number)
    html = f"<h3>{icon} №{safe} · {label}</h3><p>{action}</p>"
    if not result.get("carrierAt", True):
        html += "<p>⚠️ Статусы посылок могут устареть.</p>"
    html += (
        f'<tg-button-row>{order_button(number)}<tg-button type="copy_text" text="{safe}">'
        "Скопировать номер</tg-button></tg-button-row>"
    )
    return {"html": html, "skip_entity_detection": True}


def publish(result, state, call, owner, bot_id):
    if owner <= 0 or call("getMe")["id"] != bot_id:
        raise ValueError("Wrong identity")
    chat = call("getChat", chat_id=owner)
    if chat["id"] != owner or chat["type"] != "private":
        raise ValueError("Not owner chat")
    data = rich_data(result)
    if state.get("message") and state.get("data") != data:
        try:
            call("editMessageText", chat_id=owner, message_id=state["message"], rich_message=data)
        except MissingCardError:
            del state["message"]
    if not state.get("message"):
        message = call("sendRichMessage", chat_id=owner, rich_message=data, protect_content=True)
        state["message"] = message["message_id"]
    state["data"] = data
    if result.get("error"):
        return
    current = {k: v for k, v in result["active"].items() if v != "waiting"}
    previous = state.get("notified", current)
    changes = {k: v for k, v in current.items() if previous.get(k) != v}
    # A pickup can turn into a return without changing the coarse order status.
    previous_alerts = state.get("notified_alerts", {})
    alerts = dict(previous_alerts)
    if result.get("carrierAt"):
        alerts = result.get("alerts", {})
        for number, event in alerts.items():
            if number in previous_alerts and previous_alerts[number] != event and number in current:
                changes[number] = current[number]
    if changes:
        notice = change_notice(result, changes)
        call("sendRichMessage", chat_id=owner, rich_message=notice, protect_content=True)
    state["notified"] = current
    state["notified_alerts"] = alerts
