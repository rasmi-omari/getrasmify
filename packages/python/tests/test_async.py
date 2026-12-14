from __future__ import annotations

import asyncio

import httpx
import pytest

from getrasmify import AsyncRasmifyClient, RateLimitError

from .conftest import PNG, PROCESSED, WEBP, Script


def test_process_retry_and_download(monkeypatch: pytest.MonkeyPatch) -> None:
    naps: list[float] = []

    async def nap(seconds: float) -> None:
        naps.append(seconds)

    monkeypatch.setattr("getrasmify._client.asyncio.sleep", nap)
    script = Script(
        httpx.Response(503, html="busy"),
        httpx.Response(200, json=PROCESSED),
        httpx.Response(200, content=WEBP),
    )

    async def main() -> bytes:
        async with AsyncRasmifyClient("rsm_test_key", transport=script) as client:
            image = await client.process(PNG, "webp", idempotency_key="job-7")
            return await client.download(image)

    assert asyncio.run(main()) == WEBP
    assert script.requests[0].content == script.requests[1].content
    sent = [request.headers.get("idempotency-key") for request in script.requests]
    assert sent == ["job-7", "job-7", None]
    assert "authorization" not in script.requests[2].headers
    assert len(naps) == 1


def test_retry_after_cap() -> None:
    script = Script(httpx.Response(429, headers={"retry-after": "61"}))

    async def main() -> None:
        async with AsyncRasmifyClient("rsm_test_key", transport=script) as client:
            await client.account()

    with pytest.raises(RateLimitError):
        asyncio.run(main())
    assert len(script.requests) == 1


def test_cancelling_the_task_cancels_the_request() -> None:
    cancelled = False

    async def hang(request: httpx.Request) -> httpx.Response:
        nonlocal cancelled
        try:
            await asyncio.Event().wait()
        except asyncio.CancelledError:
            cancelled = True
            raise
        raise AssertionError("unreachable")

    async def main() -> None:
        transport = httpx.MockTransport(hang)
        async with AsyncRasmifyClient("rsm_test_key", transport=transport) as client:
            await asyncio.wait_for(client.process(PNG, "bg"), timeout=0.05)

    with pytest.raises(asyncio.TimeoutError):
        asyncio.run(main())
    assert cancelled
