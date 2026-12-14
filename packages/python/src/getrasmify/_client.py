from __future__ import annotations

import asyncio
import os
import time
from importlib.metadata import version
from pathlib import Path
from types import TracebackType
from typing import Any

import httpx

from . import _wire
from .exceptions import RequestTimeoutError, TransportError
from .models import Account, KeyStatus, Operation, Pricing, ProcessedImage

USER_AGENT = f"rasmify-python/{version('getrasmify')}"


class _Config:
    def __init__(self, api_key: str | None, base_url: str, max_retries: int) -> None:
        self.headers = {"Authorization": f"Bearer {_wire.resolve_key(api_key)}"}
        self.base_url = str(_wire.check_url(base_url)).rstrip("/")
        self.max_retries = max_retries

    def retry_in(
        self, attempt: int, response: httpx.Response | None, *, billable: bool
    ) -> float | None:
        status = response.status_code if response is not None else None
        if attempt >= self.max_retries or not _wire.should_retry(status, billable=billable):
            return None
        return _wire.backoff(attempt, response)


def _client_options(timeout: float) -> dict[str, Any]:
    # The key is attached per request, so downloads through this pool never carry it.
    return {
        "http2": True,
        "follow_redirects": False,
        "headers": {"User-Agent": USER_AGENT},
        "timeout": httpx.Timeout(timeout, connect=10.0),
    }


def _wrap(exc: httpx.TransportError) -> TransportError:
    if isinstance(exc, httpx.TimeoutException):
        return RequestTimeoutError(f"timed out: {type(exc).__name__}")
    return TransportError(str(exc) or type(exc).__name__)


def _process_body(op: Operation, quality: int | None, fill: str | None) -> dict[str, Any]:
    body: dict[str, Any] = {"op": op, "compact": 1}
    if quality is not None:
        body["quality"] = quality
    if fill is not None:
        body["fill"] = fill
    return body


class RasmifyClient:
    """Thread-safe. Use it as a context manager, or call ``close()``."""

    def __init__(
        self,
        api_key: str | None = None,
        *,
        base_url: str = _wire.DEFAULT_BASE_URL,
        timeout: float = 120.0,
        max_retries: int = 3,
        transport: httpx.BaseTransport | None = None,
    ) -> None:
        self._config = _Config(api_key, base_url, max_retries)
        self._http = httpx.Client(transport=transport, **_client_options(timeout))

    def __enter__(self) -> RasmifyClient:
        return self

    def __exit__(
        self,
        exc_type: type[BaseException] | None,
        exc: BaseException | None,
        tb: TracebackType | None,
    ) -> None:
        self.close()

    def close(self) -> None:
        self._http.close()

    def process(
        self,
        image: _wire.ImageSource,
        op: Operation,
        *,
        quality: int | None = None,
        fill: str | None = None,
        idempotency_key: str | None = None,
    ) -> ProcessedImage:
        """``image`` is raw bytes, a file path, or an http(s) URL the API can fetch.

        ``fill`` applies to ``op="bg"``: a hex colour or ``"transparent"``.

        ``idempotency_key`` is sent as ``Idempotency-Key``, unchanged on every retry. It defaults
        to a new UUID per call.
        """
        body = _process_body(op, quality, fill)
        body["image"] = _wire.encode_image(image)
        key = _wire.operation_key(idempotency_key)
        return _wire.processed_image(self._call("POST", "/process-image", body, charge_key=key))

    def download(self, image: ProcessedImage) -> bytes:
        inline = _wire.inline_bytes(image.url)
        if inline is not None:
            return inline
        url = str(_wire.check_url(image.url))
        return _wire.download_bytes(self._send("GET", url, follow_redirects=True))

    def save(self, image: ProcessedImage, path: str | os.PathLike[str]) -> Path:
        target = Path(path)
        target.write_bytes(self.download(image))
        return target

    def verify_key(self) -> KeyStatus:
        return _wire.key_status(self._call("POST", "/verify-key", {}))

    def account(self) -> Account:
        return _wire.account(self._call("GET", "/user/plan-status"))

    def pricing(self) -> Pricing:
        return _wire.pricing(self._call("GET", "/pricing"))

    def _call(
        self,
        method: str,
        path: str,
        body: dict[str, Any] | None = None,
        *,
        charge_key: str | None = None,
    ) -> dict[str, Any]:
        headers = self._config.headers
        if charge_key is not None:
            headers = {**headers, "Idempotency-Key": charge_key}
        response = self._send(
            method,
            self._config.base_url + path,
            billable=charge_key is not None,
            json=body,
            headers=headers,
        )
        return _wire.decode(response)

    def _send(
        self, method: str, url: str, *, billable: bool = False, **kwargs: Any
    ) -> httpx.Response:
        attempt = 0
        while True:
            response: httpx.Response | None = None
            failure: httpx.TransportError | None = None
            try:
                response = self._http.request(method, url, **kwargs)
            except httpx.TransportError as exc:
                failure = exc
            delay = self._config.retry_in(attempt, response, billable=billable)
            if delay is None:
                if failure is not None:
                    raise _wrap(failure) from failure
                assert response is not None
                return response
            time.sleep(delay)
            attempt += 1


class AsyncRasmifyClient:
    """Same calls as :class:`RasmifyClient`, awaited. Cancelling the task cancels the request."""

    def __init__(
        self,
        api_key: str | None = None,
        *,
        base_url: str = _wire.DEFAULT_BASE_URL,
        timeout: float = 120.0,
        max_retries: int = 3,
        transport: httpx.AsyncBaseTransport | None = None,
    ) -> None:
        self._config = _Config(api_key, base_url, max_retries)
        self._http = httpx.AsyncClient(transport=transport, **_client_options(timeout))

    async def __aenter__(self) -> AsyncRasmifyClient:
        return self

    async def __aexit__(
        self,
        exc_type: type[BaseException] | None,
        exc: BaseException | None,
        tb: TracebackType | None,
    ) -> None:
        await self.aclose()

    async def aclose(self) -> None:
        await self._http.aclose()

    async def process(
        self,
        image: _wire.ImageSource,
        op: Operation,
        *,
        quality: int | None = None,
        fill: str | None = None,
        idempotency_key: str | None = None,
    ) -> ProcessedImage:
        body = _process_body(op, quality, fill)
        body["image"] = await asyncio.to_thread(_wire.encode_image, image)
        key = _wire.operation_key(idempotency_key)
        reply = await self._call("POST", "/process-image", body, charge_key=key)
        return _wire.processed_image(reply)

    async def download(self, image: ProcessedImage) -> bytes:
        inline = _wire.inline_bytes(image.url)
        if inline is not None:
            return inline
        url = str(_wire.check_url(image.url))
        return _wire.download_bytes(await self._send("GET", url, follow_redirects=True))

    async def save(self, image: ProcessedImage, path: str | os.PathLike[str]) -> Path:
        target = Path(path)
        await asyncio.to_thread(target.write_bytes, await self.download(image))
        return target

    async def verify_key(self) -> KeyStatus:
        return _wire.key_status(await self._call("POST", "/verify-key", {}))

    async def account(self) -> Account:
        return _wire.account(await self._call("GET", "/user/plan-status"))

    async def pricing(self) -> Pricing:
        return _wire.pricing(await self._call("GET", "/pricing"))

    async def _call(
        self,
        method: str,
        path: str,
        body: dict[str, Any] | None = None,
        *,
        charge_key: str | None = None,
    ) -> dict[str, Any]:
        headers = self._config.headers
        if charge_key is not None:
            headers = {**headers, "Idempotency-Key": charge_key}
        response = await self._send(
            method,
            self._config.base_url + path,
            billable=charge_key is not None,
            json=body,
            headers=headers,
        )
        return _wire.decode(response)

    async def _send(
        self, method: str, url: str, *, billable: bool = False, **kwargs: Any
    ) -> httpx.Response:
        attempt = 0
        while True:
            response: httpx.Response | None = None
            failure: httpx.TransportError | None = None
            try:
                response = await self._http.request(method, url, **kwargs)
            except httpx.TransportError as exc:
                failure = exc
            delay = self._config.retry_in(attempt, response, billable=billable)
            if delay is None:
                if failure is not None:
                    raise _wrap(failure) from failure
                assert response is not None
                return response
            await asyncio.sleep(delay)
            attempt += 1
