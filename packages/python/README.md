# getrasmify

Python client for the [GetRasmify](https://getrasmify.com) image API. Typed, sync and async, Python 3.10+.

```sh
pip install getrasmify
```

```python
from getrasmify import RasmifyClient

with RasmifyClient() as client:  # reads RASMIFY_API_KEY
    image = client.process("shoe.png", "webp", quality=82)
    client.save(image, "shoe.webp")
    print(image.credits_remaining)
```

`AsyncRasmifyClient` has the same methods. To run many images at once, gather them behind a semaphore; the API allows 60 process calls a minute per IP address.

`process` takes bytes, a path, or an http(s) URL the API can fetch.

## Failures

API errors derive from `ApiError` and have `status_code`, `code` and `request_id`. Network failures raise `TransportError`; timeouts raise its subclass `RequestTimeoutError`, which is also a `TimeoutError`.

`process` retries only `429` and `503`. A timeout or `502` is raised straight away, because the request may already have been charged. Other calls retry any `5xx` and dropped connections. `Retry-After` is followed up to 60 seconds; a longer one raises `RateLimitError` with `retry_after` set.

Every `process` call sends an `Idempotency-Key` header: a new UUID, or the `idempotency_key` you pass. Retries repeat it unchanged. The API does not deduplicate on it yet, so do not rely on it to make your own repeated calls free.
