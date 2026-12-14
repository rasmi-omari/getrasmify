"""Behaviour that only shows up on a real socket."""

from __future__ import annotations

import json
import threading
import time
from collections.abc import Callable, Iterator
from contextlib import contextmanager
from email.message import Message
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import pytest

from getrasmify import ApiError, ProcessedImage, RasmifyClient, RequestTimeoutError

from .conftest import PNG, PROCESSED, WEBP

Seen = list[tuple[str, Message]]


@contextmanager
def serve(answer: Callable[[BaseHTTPRequestHandler], None]) -> Iterator[tuple[str, Seen]]:
    seen: Seen = []

    class Handler(BaseHTTPRequestHandler):
        def handle_any(self) -> None:
            self.rfile.read(int(self.headers.get("content-length", 0)))
            seen.append((self.path, self.headers))
            answer(self)

        do_GET = do_POST = handle_any

        def log_message(self, format: str, *args: object) -> None:
            pass

    server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    server.daemon_threads = True
    thread = threading.Thread(target=server.serve_forever, kwargs={"poll_interval": 0.01})
    thread.start()
    try:
        yield f"http://127.0.0.1:{server.server_port}", seen
    finally:
        server.shutdown()
        thread.join()
        server.server_close()


def redirect(status: int, location: str) -> Callable[[BaseHTTPRequestHandler], None]:
    def answer(handler: BaseHTTPRequestHandler) -> None:
        handler.send_response(status)
        handler.send_header("Location", location)
        handler.send_header("Content-Length", "0")
        handler.end_headers()

    return answer


def content(body: bytes) -> Callable[[BaseHTTPRequestHandler], None]:
    def answer(handler: BaseHTTPRequestHandler) -> None:
        handler.send_response(200)
        handler.send_header("Content-Length", str(len(body)))
        handler.end_headers()
        handler.wfile.write(body)

    return answer


def test_api_redirects_to_another_origin_are_refused() -> None:
    with (
        serve(content(json.dumps(PROCESSED).encode())) as (other, other_seen),
        serve(redirect(307, f"{other}/process-image")) as (api, _),
        RasmifyClient("rsm_test_key", base_url=api) as client,
    ):
        with pytest.raises(ApiError, match="unexpected redirect"):
            client.process(PNG, "webp")
        assert other_seen == []


def test_downloads_follow_redirects_without_the_key() -> None:
    with (
        serve(content(WEBP)) as (cdn, cdn_seen),
        serve(redirect(302, f"{cdn}/f.webp")) as (api, api_seen),
        RasmifyClient("rsm_test_key", base_url=api) as client,
    ):
        image = ProcessedImage(f"{api}/?gr_dl=1", "webp", "webp", 66, 0.5, 41.5)
        assert client.download(image) == WEBP
        assert "authorization" not in api_seen[0][1]
        assert "authorization" not in cdn_seen[0][1]


def test_stalled_body_times_out() -> None:
    def stall(handler: BaseHTTPRequestHandler) -> None:
        handler.send_response(200)
        handler.send_header("Content-Length", "500")
        handler.end_headers()
        handler.wfile.write(b'{"ok":')
        handler.wfile.flush()
        time.sleep(0.6)

    with (
        serve(stall) as (api, seen),
        RasmifyClient("rsm_test_key", base_url=api, timeout=0.2) as client,
    ):
        with pytest.raises(RequestTimeoutError):
            client.process(PNG, "webp")
        assert len(seen) == 1
