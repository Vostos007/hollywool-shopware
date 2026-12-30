import unittest
from unittest.mock import Mock, patch

from scripts.order_crm_v2_ui import handle, run
from scripts.order_crm_v2_watch import SOURCES, report

NOW = 100000


class WatchTests(unittest.TestCase):
    def setUp(self):
        self.sources = {name: {"complete": True, "as_of": NOW, "rows": []} for name in SOURCES}
        self.snapshot = {"mode": "simulation", "sources": self.sources}

    def check(self):
        return report(self.snapshot, NOW)

    def test_only_owner_private_status(self):
        call = Mock()
        for kind, user, command in [
            ("group", 5, "/status"),
            ("private", 4, "/start"),
            ("private", 5, "/send"),
            ("private", 5, "/status"),
        ]:
            handle(
                {
                    "message": {
                        "chat": {"type": kind, "id": 5},
                        "from": {"id": user},
                        "text": command,
                    }
                },
                5,
                report(None, NOW),
                call,
            )
        call.assert_called_once()
        self.assertEqual(call.call_args.args, ("sendRichMessage",))
        self.assertIn("Нет достоверных данных", call.call_args.kwargs["rich_message"]["html"])

    def test_polling_with_fake_transport(self):
        call = Mock(
            side_effect=[
                {"id": 987},
                [
                    {
                        "update_id": 8,
                        "message": {
                            "chat": {"type": "private", "id": 5},
                            "from": {"id": 5},
                            "text": "/status",
                        },
                    }
                ],
                {},
                StopIteration,
            ]
        )
        with (
            patch("scripts.order_crm_v2_ui.load", return_value=self.snapshot),
            patch("scripts.order_crm_v2_ui.time.time", return_value=NOW),
            patch("builtins.print"),
            self.assertRaises(StopIteration),
        ):
            run("unused", call, 5, 987)
        self.assertEqual(call.call_args.kwargs["offset"], 9)
        self.assertIn("ТЕСТОВЫЕ ДАННЫЕ", call.call_args_list[2].kwargs["rich_message"]["html"])


def test_transport_closes_after_invalid_response():
    from scripts.order_crm_v2_ui import request

    with patch("src.services.alerts.telegram_transport.http.client.HTTPSConnection") as connect:
        client = connect.return_value
        client.getresponse.return_value.read.return_value = b"invalid"
        with unittest.TestCase().assertRaises(ValueError):
            request("fixture", "getMe")
        client.request.assert_called_once()
        client.close.assert_called_once()


def test_transport_preserves_telegram_result():
    from scripts.order_crm_v2_ui import request

    with patch("src.services.alerts.telegram_transport.http.client.HTTPSConnection") as connect:
        client = connect.return_value
        response = client.getresponse.return_value
        response.status = 200
        response.read.return_value = b'{"ok":true,"result":{"id":7}}'
        assert request("fixture", "getMe") == {"id": 7}
        client.close.assert_called_once()
