"""Request building and response parsing shared by the sync and async clients. No I/O on sockets."""

from __future__ import annotations

import base64
import os
import random
import re
import uuid
from datetime import datetime, timezone
from email.utils import parsedate_to_datetime
from pathlib import Path
from typing import Any

import httpx

from .exceptions import (
    ApiError,
    AuthError,
    BadRequestError,
    OutOfCreditsError,
    RateLimitError,
    ServerError,
)
from .models import Account, CreditPack, KeyStatus, Pricing, ProcessedImage, Rate

DEFAULT_BASE_URL = "https://getrasmify.com/wp-json/getrasmify/v1/api/v1"
MAX_IMAGE_BYTES = 20 * 1024 * 1024
MAX_RETRY_AFTER = 60.0

ImageSource = bytes | str | os.PathLike[str]


def check_url(value: str) -> httpx.URL:
    url = httpx.URL(value)
    if url.scheme == "https" and url.host:
        return url
    if url.scheme == "http" and url.host in {"127.0.0.1", "localhost"}:
        return url
    raise ValueError(f"refusing {value!r}: only https URLs are allowed outside localhost")


def resolve_key(explicit: str | None) -> str:
    key = (explicit or os.environ.get("RASMIFY_API_KEY", "")).strip()
    if not key:
        raise ValueError(
            "no API key: pass api_key or set RASMIFY_API_KEY "
            "(create one at https://getrasmify.com/account/api-keys/)"
        )
    return key


def sniff(data: bytes) -> str:
    if data.startswith(b"\x89PNG"):
        return "image/png"
    if data.startswith(b"\xff\xd8\xff"):
        return "image/jpeg"
    if data[:4] == b"RIFF" and data[8:12] == b"WEBP":
        return "image/webp"
    if data.startswith(b"GIF8"):
        return "image/gif"
    raise ValueError("unsupported image data: the API reads JPEG, PNG, WebP and GIF")


def encode_image(source: ImageSource) -> str:
    if isinstance(source, str) and re.match(r"https?://", source, re.IGNORECASE):
        return source
    data = source if isinstance(source, bytes) else Path(source).read_bytes()
    if len(data) > MAX_IMAGE_BYTES:
        raise ValueError(f"image is {len(data)} bytes, the API accepts up to {MAX_IMAGE_BYTES}")
    return f"data:{sniff(data)};base64,{base64.b64encode(data).decode('ascii')}"


def operation_key(key: str | None) -> str:
    key = str(uuid.uuid4()) if key is None else key
    if not re.fullmatch(r"[\x21-\x7e]{1,255}", key):
        raise ValueError(
            "idempotency_key must be 1 to 255 printable ASCII characters without spaces"
        )
    return key


def parse_retry_after(value: str | None, now: datetime | None = None) -> float | None:
    if value is None:
        return None
    value = value.strip()
    if value.isascii() and value.isdigit():
        return float(value)
    try:
        when = parsedate_to_datetime(value)
    except ValueError:
        return None
    if when.tzinfo is None:
        when = when.replace(tzinfo=timezone.utc)
    return max(0.0, (when - (now or datetime.now(timezone.utc))).total_seconds())


def should_retry(status: int | None, *, billable: bool) -> bool:
    """``status`` is None when no response arrived.

    A billable call may have been charged before its reply was lost, and the API does not
    deduplicate on Idempotency-Key yet. It is repeated only when the status says the server
    turned it away.
    """
    if billable:
        return status in {429, 503}
    return status is None or status == 429 or status >= 500


def backoff(attempt: int, response: httpx.Response | None) -> float | None:
    """Seconds to wait, or None when the server asks for more than we are willing to sleep."""
    if response is not None:
        wait = parse_retry_after(response.headers.get("retry-after"))
        if wait is not None:
            return None if wait > MAX_RETRY_AFTER else wait + random.uniform(0, 0.25)
        if response.status_code == 429:
            # The limit is a 60 second window and the API does not say when it ends.
            # 5 + 15 + 45 gets past it within three retries.
            return float(5 * 3**attempt) * random.uniform(1.0, 1.2)
    return float(min(8.0, 0.5 * 2**attempt)) * random.uniform(0.5, 1.0)


def decode(response: httpx.Response) -> dict[str, Any]:
    body = _json_object(response)
    if response.status_code != 200:
        raise error_for(response, body)
    if body is None or body.get("ok") is False:
        raise ApiError(
            str((body or {}).get("message") or "the API returned an unreadable response"),
            status_code=response.status_code,
            code=str((body or {}).get("code") or "invalid_response"),
            request_id=response.headers.get("cf-ray"),
        )
    return body


def _json_object(response: httpx.Response) -> dict[str, Any] | None:
    try:
        body = response.json()
    except ValueError:
        return None
    return body if isinstance(body, dict) else None


def error_for(response: httpx.Response, body: dict[str, Any] | None = None) -> ApiError:
    status = response.status_code
    body = body or {}
    data = body.get("data")
    data = data if isinstance(data, dict) else {}

    kind: type[ApiError]
    if status in {401, 403}:
        kind = AuthError
    elif status == 402:
        kind = OutOfCreditsError
    elif status == 429:
        kind = RateLimitError
    elif status >= 500:
        kind = ServerError
    elif status >= 400:
        kind = BadRequestError
    else:
        kind = ApiError

    if 300 <= status < 400:
        fallback = f"unexpected redirect (HTTP {status}), check base_url"
    else:
        fallback = f"HTTP {status} without a JSON body"
    error = kind(
        str(body.get("message") or fallback),
        status_code=status,
        code=str(body.get("code") or f"http_{status}"),
        request_id=response.headers.get("cf-ray"),
    )
    if isinstance(error, OutOfCreditsError):
        error.required = data.get("required_credits")
        error.available = data.get("available_credits")
    if isinstance(error, RateLimitError):
        error.retry_after = parse_retry_after(response.headers.get("retry-after"))
    return error


def download_bytes(response: httpx.Response) -> bytes:
    if response.status_code in {403, 404}:
        raise BadRequestError(
            "the download link is invalid or has expired",
            status_code=response.status_code,
            code="download_unavailable",
            request_id=response.headers.get("cf-ray"),
        )
    if response.status_code != 200:
        raise error_for(response)
    return response.content


def inline_bytes(url: str) -> bytes | None:
    if not url.startswith("data:"):
        return None
    return base64.b64decode(url.partition(",")[2])


def processed_image(body: dict[str, Any]) -> ProcessedImage:
    return ProcessedImage(
        url=body.get("output_url") or body.get("url") or body.get("dataUrl") or "",
        op=body.get("op", ""),
        format=body.get("format", ""),
        size=body.get("bytes_after") or body.get("bytes") or 0,
        original_size=body.get("bytes_before"),
        credits_charged=float(body.get("credits_charged", 0)),
        credits_remaining=float(body.get("credits_remaining", 0)),
    )


def _packs(body: dict[str, Any]) -> tuple[CreditPack, ...]:
    return tuple(
        CreditPack(id=p["id"], label=p["label"], credits=p["credits"], price=float(p["price"]))
        for p in body.get("packs", ())
    )


def key_status(body: dict[str, Any]) -> KeyStatus:
    return KeyStatus(
        plan=body["plan"],
        credits_remaining=float(body["credits_remaining"]),
        packs=_packs(body),
    )


def account(body: dict[str, Any]) -> Account:
    return Account(
        plan=body["plan"],
        credits_remaining=float(body["credits_remaining"]),
        credit_limit=float(body["credit_limit"]),
        can_optimize=bool(body["can_optimize"]),
    )


def pricing(body: dict[str, Any]) -> Pricing:
    return Pricing(
        currency=body["currency"],
        packs=_packs(body),
        rates=tuple(
            Rate(op=r["op"], cost=float(r["cost"]), note=r.get("note", "")) for r in body["rates"]
        ),
    )
