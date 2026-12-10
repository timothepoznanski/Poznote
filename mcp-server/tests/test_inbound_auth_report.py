"""The MCP server tells Poznote how its endpoint is protected (GHSA-558f-96pv-cm68).

Poznote shows the report to administrators in Settings > Admin Tools > MCP
server, so the mode must be computed right and travel on every request.
"""

import httpx
import pytest

from poznote_mcp import server
from poznote_mcp.client import INBOUND_AUTH_HEADER, INBOUND_AUTH_MODES, PoznoteClient


@pytest.mark.parametrize(
    ("external", "token", "host", "expected"),
    [
        (None, None, "0.0.0.0", "none"),
        (None, None, "127.0.0.1", "none-loopback"),
        (None, "abc", "0.0.0.0", "token"),
        (object(), None, "0.0.0.0", "per-caller"),
        (object(), "abc", "127.0.0.1", "per-caller"),
    ],
)
def test_mode_follows_the_configuration(monkeypatch, external, token, host, expected):
    monkeypatch.setattr(server, "_external_auth_provider", external)
    monkeypatch.setattr(server, "_inbound_auth_token", token)
    assert server._inbound_auth_mode(host) == expected
    assert expected in INBOUND_AUTH_MODES


def test_mode_header_rides_on_every_request():
    seen = []

    def handler(request: httpx.Request) -> httpx.Response:
        seen.append(request.headers.get(INBOUND_AUTH_HEADER))
        return httpx.Response(200, json={"version": "test"})

    client = PoznoteClient(base_url="http://poznote.test/api/v1", service_token="svc")
    client.client = httpx.Client(
        base_url=client.base_url, headers=client._base_headers, transport=httpx.MockTransport(handler)
    )
    client.set_inbound_auth_mode("none")
    client.report_status()
    client.get_system_version()
    assert seen == ["none", "none"]


def test_unknown_mode_is_refused():
    client = PoznoteClient(base_url="http://poznote.test/api/v1", service_token="svc")
    with pytest.raises(ValueError):
        client.set_inbound_auth_mode("open")
