import unittest
from functools import partial
from unittest.mock import AsyncMock, Mock

from scripts.order_crm_v2_core import MissingCardError, orders, rich_data, summary
from scripts.order_crm_v2_core import publish as publish_card

BOT_ID = 987
publish = partial(publish_card, bot_id=BOT_ID)


def state(value):
    return {"stateMachineState": {"technicalName": value}}


def order():
    return {
        **state("open"),
        "orderNumber": "1001",
        "customFields": {},
        "transactions": [{**state("paid"), "updatedAt": "1970-01-01T00:01:40+00:00"}],
        "deliveries": [state("open")],
    }


class Pages(unittest.IsolatedAsyncioTestCase):
    async def test_bad_pages(self):
        for rows in ([{"id": "a"}], [{"id": "a"}, {"id": "a"}]):
            client = AsyncMock()
            client.search.return_value = {"total": 2, "data": rows}
            with self.assertRaises(ValueError):
                await orders(client)


class Live(unittest.TestCase):
    def test_tracking_and_partial(self):
        row = order()

        def reason():
            return summary([row], 3000, set(), {})["active"].get("1001")

        self.assertEqual(reason(), "check")
        row["deliveries"].append({**state("shipped"), "trackingCodes": []})
        self.assertEqual(reason(), "partial")
        row["deliveries"].pop(0)
        self.assertEqual(reason(), "tracking")
        row["deliveries"][0]["trackingCodes"] = ["tracking"]
        self.assertIsNone(reason())

    def test_etsy_and_missing(self):
        row = order()
        self.assertEqual(summary([row], 400, set(), {})["active"]["1001"], "waiting")
        row["customFields"]["etsy_receipt_id"] = "r"
        self.assertEqual(summary([row], 400, set(), {})["active"]["1001"], "check")
        self.assertEqual(summary([], 400, set(), {"1001": "check"})["active"], {"1001": "missing"})
        self.assertFalse(summary([row], 400, {"1001"}, {})["active"])

    def test_owner_only(self):
        for result in (
            [{"id": 1}],
            [{"id": BOT_ID}, {"id": 1, "type": "group"}],
            [{"id": BOT_ID}, {"id": 2, "type": "private"}],
        ):
            call = Mock(side_effect=result)
            with self.assertRaises(ValueError):
                publish({}, {}, call, 1)
            self.assertEqual(call.call_count, len(result))

    def test_rich_only(self):
        data = summary([order()], 3000, set(), {})
        identity = [{"id": BOT_ID}, {"id": 1, "type": "private"}]
        call = Mock(side_effect=[*identity, {"message_id": 12}, *identity, True])
        saved = {}
        publish(data, saved, call, 1)
        data["at"] += 120
        publish(data, saved, call, 1)
        self.assertEqual(
            [x.args[0] for x in call.call_args_list][2::3], ["sendRichMessage", "editMessageText"]
        )
        self.assertEqual(call.call_args.kwargs["message_id"], 12)
        data["active"] = {str(i): "check" for i in range(500)}
        html = rich_data(data)["html"]
        self.assertIn("Проверить 500", html)
        self.assertIn("ещё 440", html)
        self.assertIn("<details>", html)
        self.assertNotIn("text", call.call_args.kwargs)

    def test_notify_once_after_window(self):
        saved = {}
        identity = [{"id": BOT_ID}, {"id": 1, "type": "private"}]
        call = Mock(side_effect=[*identity, {"message_id": 1}, *identity, True, {}, *identity])
        publish(summary([order()], 200, set(), {}), saved, call, 1)
        result = summary([order()], 3000, set(), {})
        publish(result, saved, call, 1)
        publish(result, saved, call, 1)
        self.assertEqual(sum(c.args[0] == "sendRichMessage" for c in call.call_args_list), 2)

        notice = call.call_args_list[6].kwargs["rich_message"]["html"]
        self.assertIn('type="copy_text" text="1001"', notice)
        self.assertIn('type="web_app"', notice)
        self.assertIn('url="https://crm.hollywool.space/?order=1001"', notice)

    def test_failed_notice_survives_failed_scan(self):
        saved = {}
        identity = [{"id": BOT_ID}, {"id": 1, "type": "private"}]
        call = Mock(
            side_effect=[
                *identity,
                {"message_id": 1},
                *identity,
                True,
                RuntimeError("offline"),
                *identity,
                True,
                *identity,
                True,
                {},
            ]
        )
        publish(summary([order()], 200, set(), {}), saved, call, 1)
        result = summary([order()], 3000, set(), {})
        with self.assertRaises(RuntimeError):
            publish(result, saved, call, 1)
        publish({**result, "error": True}, saved, call, 1)
        self.assertEqual(saved["notified"], {})
        publish(result, saved, call, 1)
        self.assertEqual(call.call_args.args[0], "sendRichMessage")
        self.assertEqual(saved["notified"], {"1001": "check"})

    def test_deleted_card_replaced_but_timeout_not_replayed(self):

        saved = {"message": 1, "notified": {}}
        identity = [{"id": BOT_ID}, {"id": 1, "type": "private"}]
        call = Mock(
            side_effect=[
                *identity,
                TimeoutError(),
                *identity,
                MissingCardError(),
                {"message_id": 2},
                {},
            ]
        )
        result = summary([order()], 3000, set(), {})
        with self.assertRaises(TimeoutError):
            publish(result, saved, call, 1)
        self.assertEqual(saved["message"], 1)
        publish(result, saved, call, 1)
        self.assertEqual(saved["message"], 2)
        self.assertEqual(saved["notified"], {"1001": "check"})


def test_current_and_historical_statuses():
    row = order()
    row.update(state("completed"))
    result = summary([row], 3000, set(), {"1001": "check"})
    assert not result["active"]
    assert result["sent"] == 0
    row.update(state("cancelled"))
    assert summary([row], 3000, set(), {})["active"]["1001"] == "cancelled_paid"
    row.update(state("open"))
    row["customFields"]["hollywool_tracking_plus_h"] = "TEST"
    assert summary([row], 3000, set(), {})["active"]["1001"] == "supplier_track"


def test_carrier_progress_requires_evidence():
    row = order()
    row["deliveries"] = [{**state("shipped"), "trackingCodes": ["track"]}]
    for event, expected in (
        ("label", "carrier_pending"),
        ("accepted", None),
        ("delivered", None),
        ("pickup_required", "carrier_issue"),
    ):
        row["crmParcels"] = [{"code": "track", "event": event}]
        assert summary([row], 3000, set(), {})["active"].get("1001") == expected
    row["crmParcels"] = [{"code": "different", "event": "delivered"}]
    assert summary([row], 3000, set(), {})["active"]["1001"] == "carrier_mismatch"
    row.update(state("completed"))
    row["deliveries"].append(state("open"))
    assert summary([row], 3000, set(), {})["active"]["1001"] == "partial"


def test_untracked_part_cannot_be_delivered_by_other_parcel():
    row = order()
    row["deliveries"] = [{**state("shipped"), "trackingCodes": t} for t in (["first"], [])]
    row["crmParcels"] = [{"code": "first", "event": "delivered"}]
    assert summary([row], 3000, set(), {})["active"]["1001"] == "tracking"


def test_digital_only_and_mixed():
    row = order()
    row["lineItems"] = [{"type": "product", "states": ["is-download"]}]
    assert not summary([row], 3000, set(), {})["active"]
    row["lineItems"].append(
        {
            "type": "product",
            "product": {"customFields": {"hollywool_fulfillment_type": "dropship_supplier"}},
        }
    )
    assert summary([row], 3000, set(), {})["active"] == {"1001": "check"}


def test_stray_label_does_not_override_delivered_contract():
    row = order()
    row["deliveries"] = [{**state("shipped"), "trackingCodes": ["actual"]}]
    row["crmParcels"] = [
        {"supplier": "one", "code": "actual", "event": "delivered"},
        {"supplier": "one", "code": "extra", "event": "label"},
    ]
    assert summary([row], 3000, set(), {})["sent"] == 1
    row["crmParcels"][1]["supplier"] = "two"
    assert summary([row], 3000, set(), {})["active"] == {"1001": "carrier_mismatch"}


def test_market_cancellation_preserves_intervention_for_live_shipment():
    row = order()
    row["crmEtsy"] = {"status": "cancelled"}
    assert not summary([row], 3000, set(), {})["active"]
    row["crmParcels"] = [{"supplier": "one", "code": "a", "event": "accepted"}]
    assert summary([row], 3000, set(), {})["active"] == {"1001": "review"}


def test_stale_market_and_payment_conflicts_are_not_cleared():
    row = order()
    row["crmEtsy"] = {"status": "shipped", "at": 1}
    assert summary([row], 5000, set(), {})["active"] == {"1001": "check"}
    row["crmEtsy"] = {"status": "cancelled"}
    row["deliveries"].append({**state("shipped"), "trackingCodes": ["actual"]})
    assert summary([row], 5000, set(), {})["active"] == {"1001": "review"}
    row["crmEtsy"] = {"status": "review"}
    row["lineItems"] = [{"type": "product", "states": ["is-download"]}]
    assert summary([row], 5000, set(), {})["active"] == {"1001": "review"}


def test_refund_with_only_one_of_two_parcels_delivered():
    row = order()
    row["deliveries"] = [{**state("shipped"), "trackingCodes": [code]} for code in ("A", "B")]
    row["crmParcels"] = [{"code": "A", "event": "delivered"}]
    row["crmEtsy"] = {"status": "cancelled"}
    assert summary([row], 5000, set(), {})["active"] == {"1001": "review"}
    row["transactions"] = [state("refunded")]
    row.pop("crmEtsy")
    assert summary([row], 5000, set(), {})["active"] == {"1001": "review"}


def test_partial_shopware_delivery_cannot_be_cleared_by_one_parcel_or_etsy():
    row = order()
    row["deliveries"] = [{**state("shipped_partially"), "trackingCodes": ["A"]}]
    row["crmParcels"] = [{"supplier": "plus H", "code": "A", "event": "delivered"}]
    row["crmEtsy"] = {"status": "shipped", "at": 2990}
    assert summary([row], 3000, set(), {})["active"] == {"1001": "partial"}


def test_carrier_change_is_readable_without_opening_summary():
    saved = {"message": 1, "notified": {"12345": "carrier_issue"}}

    def call(method, **kwargs):
        if method == "getMe":
            return {"id": BOT_ID}
        if method == "getChat":
            return {"id": 1, "type": "private"}
        if method == "sendRichMessage":
            notices.append(kwargs["rich_message"]["html"])
        return True

    notices = []
    data = {
        "at": 100,
        "carrierAt": 100,
        "active": {"12345": "carrier_issue"},
        "alerts": {"12345": "pickup_required"},
    }
    publish(data, saved, call, 1)
    assert not notices
    assert "Посылка ждёт выдачи" in saved["data"]["html"]
    publish(dict(data, carrierAt=0, alerts={}), saved, call, 1)
    assert not notices
    publish(dict(data, alerts={"12345": "refused"}), saved, call, 1)
    assert "отказался" in notices[0] and "Посылка возвращена" not in notices[0]
    notices.clear()
    changed = dict(data, alerts={"12345": "returned_to_sender"})
    publish(changed, saved, call, 1)
    publish(changed, saved, call, 1)
    assert len(notices) == 1
    assert notices[0].startswith("<h3>↩️ №12345 · Посылка возвращена")
    assert "<details>" not in notices[0]
    assert "напишите клиенту" in notices[0]


def test_alerts_distinguish_partial_data_and_unconfirmed_delivery():
    data = {"at": 100, "active": {}}
    assert "✅" in rich_data(data)["html"]
    assert "✅" not in rich_data(dict(data, error=True))["html"]
    assert "✅" not in rich_data(dict(data, carrierAt=0))["html"]
    html = rich_data(dict(data, active={"123": "carrier_pending", "456": "waiting"}))["html"]
    assert "Проверить 1" in html and "только этикетка" in html and "№456" in html


def test_split_labels_require_explicit_disjoint_suppliers():
    row = order()
    row["customFields"]["hollywool_tracking_selected_yarns"] = "SY1"
    row["lineItems"] = [
        {"type": "product", "product": {"customFields": {"hollywool_supplier_code": name}}}
        for name in ("plus_h", "selected_yarns")
    ]
    row["crmParcels"] = [
        {"event": "label", "code": "SY1", "supplier": "Selected Yarns"},
        {"event": "label", "code": "PH1", "supplier": "plus H"},
    ]

    def reason():
        return summary([row], 3000, set(), {})["active"]["1001"]

    assert reason() == "carrier_pending"
    row["crmParcels"].append({"event": "label", "code": "PH2", "supplier": "plus H"})
    assert reason() == "extra_labels"
    for change in (
        {"event": "accepted"},
        {"supplier": "Selected Yarns"},
        {"code": ""},
        {"code": "PH1"},
    ):
        row["crmParcels"][-1] = {"event": "label", "code": "PH2", "supplier": "plus H", **change}
        assert reason() == "carrier_mismatch"
    row["crmParcels"].pop()
    row["lineItems"].pop()
    assert reason() == "carrier_mismatch"


async def _scan_two_pages(duplicate):
    client = AsyncMock()
    client.search.side_effect = [
        {"total": 201, "data": [{"id": str(i)} for i in range(200)]},
        {"total": 201, "data": [{"id": "199" if duplicate else "200"}]},
    ]
    rows = list(await orders(client))
    assert [
        (call.args[1]["page"], call.args[1]["limit"]) for call in client.search.await_args_list
    ] == [(1, 200), (2, 200)]
    return rows


class BatchSize(unittest.IsolatedAsyncioTestCase):
    async def test_complete_and_duplicate_boundaries(self):
        self.assertEqual(len(await _scan_two_pages(False)), 201)
        with self.assertRaisesRegex(ValueError, "Duplicate"):
            await _scan_two_pages(True)

    async def test_selective_page_reduces_requests_without_truncating(self):
        client = AsyncMock()
        rows = [{"id": str(i)} for i in range(209)]
        client.search.return_value = {"total": len(rows), "data": rows}
        self.assertEqual(list(await orders(client, page_size=250)), rows)
        client.search.assert_awaited_once()
        self.assertEqual(client.search.call_args.args[1]["limit"], 250)
        client.search.return_value = {"total": len(rows), "data": rows[:-1]}
        with self.assertRaisesRegex(ValueError, "Incomplete"):
            await orders(client, page_size=250)
