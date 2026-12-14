export const TOP_UP_URL = "https://getrasmify.com/developers/pricing/";

export interface ErrorDetails {
  status?: number | undefined;
  code: string;
  requestId?: string | undefined;
  cause?: unknown;
}

export class RasmifyError extends Error {
  override name = "RasmifyError";
  readonly status: number | undefined;
  readonly code: string;
  readonly requestId: string | undefined;

  constructor(message: string, details: ErrorDetails) {
    super(message, details.cause === undefined ? undefined : { cause: details.cause });
    this.status = details.status;
    this.code = details.code;
    this.requestId = details.requestId;
  }
}

export class AuthenticationError extends RasmifyError {
  override name = "AuthenticationError";
}

export class InvalidRequestError extends RasmifyError {
  override name = "InvalidRequestError";
}

export class InsufficientCreditsError extends RasmifyError {
  override name = "InsufficientCreditsError";
  readonly topUpUrl = TOP_UP_URL;

  constructor(
    message: string,
    details: ErrorDetails,
    readonly requiredCredits: number | undefined,
    readonly availableCredits: number | undefined,
  ) {
    super(`${message} Top up at ${TOP_UP_URL}`, details);
  }
}

export class RateLimitError extends RasmifyError {
  override name = "RateLimitError";

  constructor(
    message: string,
    details: ErrorDetails,
    readonly retryAfterMs: number | undefined,
  ) {
    super(message, details);
  }
}

export class ServerError extends RasmifyError {
  override name = "ServerError";
}

export class ConnectionError extends RasmifyError {
  override name = "ConnectionError";
}

export class TimeoutError extends RasmifyError {
  override name = "TimeoutError";
}
