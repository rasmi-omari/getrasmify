from __future__ import annotations

from collections.abc import Callable, Iterator
from pathlib import Path
from typing import Any

import httpx
import pytest

from getrasmify import RasmifyClient

FIXTURES = Path(__file__).parent / "fixtures"
PNG = (FIXTURES / "pixel.png").read_bytes()
WEBP = (FIXTURES / "pixel.webp").read_bytes()

PROCESSED: dict[str, Any] = {
    "ok": True,
    "output_url": "https://getrasmify.com/?gr_dl=1&u=7&f=gr-a.webp&t=abc",
    "op": "webp",
    "format": "webp",
    "bytes_before": 90,
    "bytes_after": 66,
    "credits_charged": 0.5,
    "credits_remaining": 41.5,
}
PLAN: dict[str, Any] = {
    "ok": True,
    "plan": "business",
    "credits_remaining": 41.5,
    "credit_limit": 1000,
    "can_optimize": True,
}
CLOUDFLARE_502 = "<!DOCTYPE html><title>getrasmify.com | 502: Bad gateway</title>"

Reply = httpx.Response | Exception


class Script(httpx.MockTransport):
    """Plays back one reply per request and remembers what was sent."""

    def __init__(self, *replies: Reply) -> None:
        self.requests: list[httpx.Request] = []
        self._replies = iter(replies)
        super().__init__(self._reply)

    def _reply(self, request: httpx.Request) -> httpx.Response:
        self.requests.append(request)
        reply = next(self._replies)
        if isinstance(reply, Exception):
            raise reply
        return reply


@pytest.fixture
def scripted() -> Iterator[Callable[..., tuple[RasmifyClient, Script]]]:
    clients: list[RasmifyClient] = []

    def build(*replies: Reply, **options: Any) -> tuple[RasmifyClient, Script]:
        script = Script(*replies)
        clients.append(RasmifyClient("rsm_test_key", transport=script, **options))
        return clients[-1], script

    yield build
    for client in clients:
        client.close()


@pytest.fixture
def naps(monkeypatch: pytest.MonkeyPatch) -> list[float]:
    recorded: list[float] = []
    monkeypatch.setattr("time.sleep", recorded.append)
    return recorded
