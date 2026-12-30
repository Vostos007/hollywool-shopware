"""Owner-only Telegram V2 simulation. Start explicitly with synthetic data."""

import json
import time
from html import escape
from http import HTTPStatus

from scripts.order_crm_v2_core import MissingCardError
from scripts.order_crm_v2_watch import Monitor, card, load
from src.services.alerts.telegram_transport import post


def request(token, method, **payload):
    status, data = post(token, method, payload)
    if status != HTTPStatus.OK or not data.get("ok"):
        if method == "editMessageText" and status == HTTPStatus.BAD_REQUEST:
            description = data.get("description", "").lower()
            if description == "bad request: message to edit not found":
                raise MissingCardError("Deleted card")
            if description.startswith("bad request: message is not modified"):
                return True
        raise RuntimeError("Telegram unavailable")
    return data["result"]


def handle(update, owner, result, call):
    message = update.get("message", {})
    chat = message.get("chat", {})
    if (
        chat.get("type") != "private"
        or chat.get("id") != owner
        or message.get("from", {}).get("id") != owner
    ):
        return
    if message.get("text") in ("/start", "/status"):
        call(
            "sendRichMessage",
            chat_id=owner,
            rich_message={"html": "<pre>" + escape(card(result)) + "</pre>"},
            protect_content=True,
        )


def run(path, call, owner, bot_id):
    if owner <= 0 or call("getMe")["id"] != bot_id:
        raise ValueError("Invalid V2 identity")
    monitor = Monitor()
    previous = None
    offset = 0
    while True:
        updates = call("getUpdates", offset=offset, timeout=25, allowed_updates=["message"])
        result = monitor.update(load(path), int(time.time()))
        if result != previous:
            print(json.dumps(result), flush=True)
            previous = result
        for update in updates:
            handle(update, owner, result, call)
            offset = update["update_id"] + 1
