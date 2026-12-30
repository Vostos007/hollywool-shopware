"""Single-request Telegram transport without retries or credential logging."""

import http.client
import json


def post(token, method, payload):
    connection = http.client.HTTPSConnection("api.telegram.org", timeout=40)
    try:
        connection.request(
            "POST",
            f"/bot{token}/{method}",
            json.dumps(payload),
            {"Content-Type": "application/json"},
        )
        response = connection.getresponse()
        data = json.load(response)
        return response.status, data
    finally:
        connection.close()
