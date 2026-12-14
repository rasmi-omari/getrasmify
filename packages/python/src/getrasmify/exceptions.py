from __future__ import annotations

TOP_UP_URL = "https://getrasmify.com/developers/pricing/"


class RasmifyError(Exception):
    """Base class for everything this package raises on purpose."""


class TransportError(RasmifyError):
    """The request never produced a usable HTTP response."""


class RequestTimeoutError(TransportError, TimeoutError):
    pass


class ApiError(RasmifyError):
    def __init__(
        self, message: str, *, status_code: int, code: str, request_id: str | None = None
    ) -> None:
        super().__init__(message)
        self.status_code = status_code
        self.code = code
        self.request_id = request_id


class AuthError(ApiError):
    pass


class BadRequestError(ApiError):
    pass


class OutOfCreditsError(ApiError):
    top_up_url = TOP_UP_URL
    required: float | None = None
    available: float | None = None

    def __str__(self) -> str:
        return f"{super().__str__()} (top up: {self.top_up_url})"


class RateLimitError(ApiError):
    retry_after: float | None = None


class ServerError(ApiError):
    pass
