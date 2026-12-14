from __future__ import annotations

import base64
import json
import uuid
from collections.abc import Callable
from datetime import datetime, timedelta, timezone
from email.utils import format_datetime
from pathlib import Path

import httpx
import pytest

from getrasmify import (
    ApiError,
    AuthError,
    BadRequestError,
    OutOfCreditsError,
    ProcessedImage,
    RasmifyClient,
    RateLimitError,
    RequestTimeoutError,
    ServerError,
    TransportError,
)

from .conftest import CLOUDFLARE_502, PLAN, PNG, PROCESSED, WEBP, Script

Scripted = Callable[..., tuple[RasmifyClient, Script]]


def sent_image(request: httpx.Request) -> bytes:
    uri: str = json.loads(request.content)["image"]
    return base64.b64decode(uri.partition(",")[2])


def test_process_request_and_result(scripted: Scripted) -> None:
    client, script = scripted(httpx.Response(200, json=PROCESSED))
    image = client.process(PNG, "webp", quality=70)

    request = script.requests[0]
    assert str(request.url).startswith("https://getrasmify.com/wp-json/")
    assert request.url.path.endswith("/process-image")
    assert request.headers["authorization"] == "Bearer rsm_test_key"
    assert request.headers["user-agent"].startswith("rasmify-python/")
    assert sent_image(request) == PNG
    assert set(json.loads(request.content)) == {"op", "compact", "quality", "image"}
    assert (image.size, image.original_size, image.credits_charged) == (66, 90, 0.5)


def test_arabic_and_spaced_file_names_round_trip(scripted: Scripted, tmp_path: Path) -> None:
    source = tmp_path / "صور المتجر" / "حذاء رياضي 01.png"
    source.parent.mkdir()
    source.write_bytes(PNG)
    client, script = scripted(
        httpx.Response(200, json=PROCESSED), httpx.Response(200, content=WEBP)
    )

    image = client.process(str(source), "webp")
    saved = client.save(image, source.with_suffix(".webp"))

    assert sent_image(script.requests[0]) == PNG
    assert saved.name == "حذاء رياضي 01.webp"
    assert saved.read_bytes() == WEBP


def test_image_urls_are_passed_through(scripted: Scripted) -> None:
    client, script = scripted(httpx.Response(200, json=PROCESSED))
    client.process("https://example.com/a.png", "compress")
    assert json.loads(script.requests[0].content)["image"] == "https://example.com/a.png"


def test_non_images_never_leave_the_machine(scripted: Scripted) -> None:
    client, script = scripted()
    with pytest.raises(ValueError, match="unsupported image data"):
        client.process(b"%PDF-1.7 not an image", "webp")
    assert script.requests == []


def test_invalid_key(scripted: Scripted) -> None:
    body = {"code": "gr_api", "message": "Invalid API key", "data": {"status": 401}}
    client, script = scripted(httpx.Response(401, json=body, headers={"cf-ray": "8f0-AMS"}))
    with pytest.raises(AuthError, match="Invalid API key") as caught:
        client.verify_key()
    assert caught.value.request_id == "8f0-AMS"
    assert len(script.requests) == 1


def test_out_of_credits(scripted: Scripted) -> None:
    body = {
        "code": "gr_credits",
        "message": "Payment Required",
        "data": {"status": 402, "required_credits": 2.5, "available_credits": 0.35, "op": "bg"},
    }
    client, _ = scripted(httpx.Response(402, json=body))
    with pytest.raises(OutOfCreditsError, match=r"top up: https://getrasmify\.com/") as caught:
        client.process(PNG, "bg")
    assert (caught.value.required, caught.value.available) == (2.5, 0.35)


@pytest.mark.parametrize("status", [400, 422])
def test_rejected_input(scripted: Scripted, status: int) -> None:
    client, _ = scripted(httpx.Response(status, json={"code": "gr_api", "message": "Bad image"}))
    with pytest.raises(BadRequestError, match="Bad image"):
        client.process(PNG, "webp")


def test_html_502_is_not_retried_for_a_billable_call(scripted: Scripted, naps: list[float]) -> None:
    client, script = scripted(httpx.Response(502, html=CLOUDFLARE_502))
    with pytest.raises(ServerError, match="HTTP 502 without a JSON body") as caught:
        client.process(PNG, "webp")
    assert caught.value.code == "http_502"
    assert len(script.requests) == 1
    assert naps == []


def test_html_502_is_retried_for_a_read(scripted: Scripted, naps: list[float]) -> None:
    client, _ = scripted(httpx.Response(502, html=CLOUDFLARE_502), httpx.Response(200, json=PLAN))
    assert client.account().credits_remaining == 41.5
    assert len(naps) == 1


def test_html_with_status_200(scripted: Scripted) -> None:
    client, _ = scripted(httpx.Response(200, html="<h1>Maintenance</h1>"))
    with pytest.raises(ApiError) as caught:
        client.pricing()
    assert caught.value.code == "invalid_response"


def test_503_resends_the_same_bytes(scripted: Scripted, naps: list[float]) -> None:
    client, script = scripted(httpx.Response(503, html="busy"), httpx.Response(200, json=PROCESSED))
    client.process(WEBP, "compress")
    first, second = script.requests
    assert first.content == second.content
    assert sent_image(second) == WEBP
    assert 0.25 <= naps[0] <= 0.5


def sent_keys(script: Script) -> list[str | None]:
    return [request.headers.get("idempotency-key") for request in script.requests]


def test_retries_repeat_the_generated_idempotency_key(
    scripted: Scripted, naps: list[float]
) -> None:
    client, script = scripted(
        httpx.Response(503, html="busy"), httpx.Response(429), httpx.Response(200, json=PROCESSED)
    )
    client.process(PNG, "webp")
    first, *rest = sent_keys(script)
    assert first is not None
    assert uuid.UUID(first).version == 4
    assert rest == [first, first]


def test_callers_idempotency_key_is_sent_verbatim(scripted: Scripted, naps: list[float]) -> None:
    client, script = scripted(httpx.Response(503, html="busy"), httpx.Response(200, json=PROCESSED))
    client.process(PNG, "webp", idempotency_key="Order-1042/Shoe.PNG")
    assert sent_keys(script) == ["Order-1042/Shoe.PNG"] * 2
    assert "idempotency_key" not in json.loads(script.requests[1].content)


def test_each_operation_gets_its_own_key_and_reads_get_none(scripted: Scripted) -> None:
    client, script = scripted(
        httpx.Response(200, json=PROCESSED),
        httpx.Response(200, json=PROCESSED),
        httpx.Response(200, json=PLAN),
    )
    client.process(PNG, "webp")
    client.process(PNG, "webp")
    client.account()
    one, two, read = sent_keys(script)
    assert one != two
    assert read is None


@pytest.mark.parametrize("key", ["", "a b", "a\r\nX-Other: 1", "مفتاح", "k" * 256])
def test_unusable_idempotency_keys_are_refused(scripted: Scripted, key: str) -> None:
    client, script = scripted()
    with pytest.raises(ValueError, match="idempotency_key must be"):
        client.process(PNG, "webp", idempotency_key=key)
    assert script.requests == []


@pytest.mark.parametrize("header", ["retry-after", "Retry-After", "RETRY-AFTER"])
def test_retry_after_seconds(scripted: Scripted, naps: list[float], header: str) -> None:
    client, _ = scripted(
        httpx.Response(429, headers={header: "7"}), httpx.Response(200, json=PROCESSED)
    )
    client.process(PNG, "webp")
    assert 7 <= naps[0] <= 7.25


def test_retry_after_http_date(scripted: Scripted, naps: list[float]) -> None:
    when = format_datetime(datetime.now(timezone.utc) + timedelta(seconds=30), usegmt=True)
    client, _ = scripted(
        httpx.Response(429, headers={"Retry-After": when}), httpx.Response(200, json=PROCESSED)
    )
    client.process(PNG, "webp")
    assert 28 <= naps[0] <= 30.25


def test_long_retry_after_is_left_to_the_caller(scripted: Scripted, naps: list[float]) -> None:
    client, _ = scripted(httpx.Response(429, headers={"Retry-After": "3600"}))
    with pytest.raises(RateLimitError) as caught:
        client.process(PNG, "webp")
    assert caught.value.retry_after == 3600
    assert naps == []


def test_429_without_a_hint_waits_out_the_window(scripted: Scripted, naps: list[float]) -> None:
    client, script = scripted(*[httpx.Response(429, json={"code": "gr_rate"}) for _ in range(4)])
    with pytest.raises(RateLimitError):
        client.process(PNG, "webp")
    assert len(script.requests) == 4
    assert sum(naps) > 60


def test_timeout_on_a_billable_call_is_not_retried(scripted: Scripted, naps: list[float]) -> None:
    client, script = scripted(httpx.ReadTimeout("slow"))
    with pytest.raises(RequestTimeoutError) as caught:
        client.process(PNG, "outfit")
    assert isinstance(caught.value, TimeoutError)
    assert isinstance(caught.value.__cause__, httpx.TimeoutException)
    assert len(script.requests) == 1
    assert naps == []


def test_connection_errors_on_reads_are_retried_then_raised(
    scripted: Scripted, naps: list[float]
) -> None:
    client, script = scripted(*[httpx.ConnectError("refused")] * 3, max_retries=2)
    with pytest.raises(TransportError, match="refused"):
        client.account()
    assert len(script.requests) == 3
    assert len(naps) == 2


def test_expired_download_link(scripted: Scripted) -> None:
    client, _ = scripted(httpx.Response(403, html="Forbidden"))
    image = ProcessedImage("https://getrasmify.com/?gr_dl=1", "webp", "webp", 66, 0.5, 41.5)
    with pytest.raises(BadRequestError, match="expired"):
        client.download(image)


@pytest.mark.parametrize(
    "url",
    ["http://getrasmify.com", "http://127.0.0.1.example.com", "ftp://localhost", "getrasmify.com"],
)
def test_insecure_base_urls(url: str) -> None:
    with pytest.raises(ValueError, match="only https"):
        RasmifyClient("rsm_test_key", base_url=url)


def test_key_comes_from_the_environment(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.delenv("RASMIFY_API_KEY", raising=False)
    with pytest.raises(ValueError, match="RASMIFY_API_KEY"):
        RasmifyClient()
    monkeypatch.setenv("RASMIFY_API_KEY", "rsm_test_key")
    script = Script(httpx.Response(200, json=PLAN))
    with RasmifyClient(transport=script) as client:
        client.account()
    assert script.requests[0].headers["authorization"] == "Bearer rsm_test_key"
