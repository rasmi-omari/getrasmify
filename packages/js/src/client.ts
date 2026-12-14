import {
  AuthenticationError,
  ConnectionError,
  InsufficientCreditsError,
  InvalidRequestError,
  RasmifyError,
  RateLimitError,
  ServerError,
  TimeoutError,
} from "./errors.ts";
import { decodeDataUri, encodeImage, type ImageInput } from "./image.ts";
import { parseRetryAfter, retryDelay, sleep } from "./retry.ts";
import type {
  Account,
  BatchItem,
  BatchOptions,
  BatchOutcome,
  CreditPack,
  KeyStatus,
  Pricing,
  ProcessedImage,
  ProcessOptions,
  Rate,
  RasmifyOptions,
  RequestOptions,
} from "./types.ts";
import { VERSION } from "./version.ts";

const DEFAULT_BASE_URL = "https://getrasmify.com/wp-json/getrasmify/v1/api/v1";

type Json = Record<string, unknown>;

interface Call extends RequestOptions {
  method: "GET" | "POST";
  path: string;
  body?: Json;
  idempotencyKey?: string;
  retryable: (status: number | undefined) => boolean;
}

interface RawResponse {
  status: number;
  headers: Headers;
  bytes: Uint8Array;
}

// The API does not deduplicate on Idempotency-Key yet, and a lost reply may already
// have been charged. Only statuses that mean "turned away before any work" are retried.
const rejectedUnprocessed = (status: number | undefined) => status === 429 || status === 503;
const safeToRepeat = (status: number | undefined) =>
  status === undefined || status === 429 || status >= 500;

export class Rasmify {
  readonly #apiKey: string;
  readonly #baseUrl: string;
  readonly #timeoutMs: number;
  readonly #maxRetries: number;

  constructor(options: RasmifyOptions) {
    if (!options.apiKey?.trim()) {
      throw new TypeError("apiKey is required. Create one at https://getrasmify.com/account/api-keys/");
    }
    this.#apiKey = options.apiKey.trim();
    this.#baseUrl = requireSecureUrl(options.baseUrl ?? DEFAULT_BASE_URL).href.replace(/\/+$/, "");
    this.#timeoutMs = options.timeoutMs ?? 120_000;
    this.#maxRetries = options.maxRetries ?? 3;
  }

  async process(image: ImageInput, options: ProcessOptions): Promise<ProcessedImage> {
    const { signal, idempotencyKey = crypto.randomUUID(), ...fields } = options;
    if (!/^[\x21-\x7e]{1,255}$/.test(idempotencyKey)) {
      throw new TypeError("idempotencyKey must be 1 to 255 printable ASCII characters without spaces");
    }
    const body = await this.#json({
      method: "POST",
      path: "/process-image",
      body: { ...fields, image: await encodeImage(image), compact: 1 },
      idempotencyKey,
      retryable: rejectedUnprocessed,
      ...(signal && { signal }),
    });
    return {
      url: text(body.output_url) || text(body.url) || text(body.dataUrl),
      op: text(body.op),
      format: text(body.format),
      creditsCharged: number(body.credits_charged),
      creditsRemaining: number(body.credits_remaining),
      bytesAfter: number(body.bytes_after ?? body.bytes),
      bytesBefore: typeof body.bytes_before === "number" ? body.bytes_before : null,
    };
  }

  /**
   * Results come back in input order and one failure does not stop the others,
   * except a rejected key: after that, remaining items fail without being sent.
   */
  async processMany(
    items: Iterable<BatchItem> | AsyncIterable<BatchItem>,
    { concurrency = 4, signal }: BatchOptions = {},
  ): Promise<BatchOutcome[]> {
    if (!Number.isInteger(concurrency) || concurrency < 1) {
      throw new RangeError("concurrency must be a positive integer");
    }
    const outcomes: BatchOutcome[] = [];
    const source = toAsync(items);
    let index = 0;
    let rejectedKey: AuthenticationError | undefined;

    const worker = async () => {
      for await (const { image, ...options } of { [Symbol.asyncIterator]: () => source }) {
        const slot = index++;
        signal?.throwIfAborted();
        if (rejectedKey) {
          outcomes[slot] = { ok: false, error: rejectedKey };
          continue;
        }
        try {
          const value = await this.process(image, signal ? { ...options, signal } : options);
          outcomes[slot] = { ok: true, value };
        } catch (error) {
          signal?.throwIfAborted();
          if (error instanceof AuthenticationError) rejectedKey = error;
          outcomes[slot] = { ok: false, error };
        }
      }
    };
    await Promise.all(Array.from({ length: concurrency }, worker));
    return outcomes;
  }

  async download(image: Pick<ProcessedImage, "url">, options: RequestOptions = {}): Promise<Uint8Array> {
    if (image.url.startsWith("data:")) return decodeDataUri(image.url);
    const url = requireSecureUrl(image.url);
    // The link carries its own token. The API key stays out of this request.
    const response = await this.#send(url.href, { redirect: "follow" }, safeToRepeat, options.signal);
    if (response.status === 403 || response.status === 404) {
      throw new InvalidRequestError("The download link is invalid or has expired", {
        status: response.status,
        code: "download_unavailable",
        requestId: requestId(response.headers),
      });
    }
    if (response.status !== 200) throw toError(response);
    return response.bytes;
  }

  async verifyKey(options: RequestOptions = {}): Promise<KeyStatus> {
    const body = await this.#json({
      ...options,
      method: "POST",
      path: "/verify-key",
      body: {},
      retryable: safeToRepeat,
    });
    return {
      plan: text(body.plan),
      creditsRemaining: number(body.credits_remaining),
      packs: list(body.packs, toPack),
    };
  }

  async account(options: RequestOptions = {}): Promise<Account> {
    const body = await this.#json({
      ...options,
      method: "GET",
      path: "/user/plan-status",
      retryable: safeToRepeat,
    });
    return {
      plan: text(body.plan),
      creditsRemaining: number(body.credits_remaining),
      creditLimit: number(body.credit_limit),
      canOptimize: body.can_optimize === true,
    };
  }

  async pricing(options: RequestOptions = {}): Promise<Pricing> {
    const body = await this.#json({ ...options, method: "GET", path: "/pricing", retryable: safeToRepeat });
    return {
      currency: text(body.currency),
      packs: list(body.packs, toPack),
      rates: list(body.rates, toRate),
    };
  }

  async #json(call: Call): Promise<Json> {
    const headers: Record<string, string> = {
      Accept: "application/json",
      Authorization: `Bearer ${this.#apiKey}`,
    };
    if (call.body) headers["Content-Type"] = "application/json";
    if (call.idempotencyKey) headers["Idempotency-Key"] = call.idempotencyKey;
    const response = await this.#send(
      this.#baseUrl + call.path,
      {
        method: call.method,
        headers,
        // No endpoint redirects, so a 3xx means a wrong baseUrl or a hijacked one.
        redirect: "manual",
        ...(call.body && { body: JSON.stringify(call.body) }),
      },
      call.retryable,
      call.signal,
    );
    const body = parseJson(response.bytes);
    if (response.status !== 200) throw toError(response, body);
    if (!body || body.ok === false) {
      throw new RasmifyError(text(body?.message) || "The API returned an unreadable response", {
        status: response.status,
        code: text(body?.code) || "invalid_response",
        requestId: requestId(response.headers),
      });
    }
    return body;
  }

  async #send(
    url: string,
    init: RequestInit,
    retryable: Call["retryable"],
    signal: AbortSignal | undefined,
  ): Promise<RawResponse> {
    for (let attempt = 0; ; attempt++) {
      let response: RawResponse | undefined;
      let failure: unknown;
      try {
        response = await this.#attempt(url, init, signal);
      } catch (error) {
        signal?.throwIfAborted();
        failure = error;
      }
      const failed = failure !== undefined || response!.status === 429 || response!.status >= 500;
      if (failed && attempt < this.#maxRetries && retryable(response?.status)) {
        const retryAfter = parseRetryAfter(response?.headers.get("retry-after") ?? null);
        const delay = retryDelay(attempt, response?.status, retryAfter);
        if (delay !== undefined) {
          await sleep(delay, signal);
          continue;
        }
      }
      if (!response) throw failure;
      return response;
    }
  }

  async #attempt(url: string, init: RequestInit, signal: AbortSignal | undefined): Promise<RawResponse> {
    signal?.throwIfAborted();
    const controller = new AbortController();
    const onAbort = () => controller.abort(signal?.reason);
    signal?.addEventListener("abort", onAbort, { once: true });
    let timedOut = false;
    const timer = setTimeout(() => {
      timedOut = true;
      controller.abort();
    }, this.#timeoutMs);
    try {
      const response = await fetch(url, {
        ...init,
        headers: { "User-Agent": `rasmify-js/${VERSION}`, ...(init.headers as Record<string, string>) },
        signal: controller.signal,
      });
      const bytes = new Uint8Array(await response.arrayBuffer());
      return { status: response.status, headers: response.headers, bytes };
    } catch (cause) {
      if (timedOut) {
        throw new TimeoutError(`No response within ${this.#timeoutMs} ms`, { code: "timeout", cause });
      }
      throw new ConnectionError(`Could not reach ${new URL(url).host}`, { code: "connection_failed", cause });
    } finally {
      clearTimeout(timer);
      signal?.removeEventListener("abort", onAbort);
    }
  }
}

function requireSecureUrl(value: string): URL {
  const url = new URL(value);
  const loopback = url.hostname === "127.0.0.1" || url.hostname === "localhost";
  if (url.protocol !== "https:" && !(url.protocol === "http:" && loopback)) {
    throw new TypeError(`Refusing ${url.protocol}//${url.host}: only https is allowed outside localhost`);
  }
  return url;
}

async function* toAsync<T>(items: Iterable<T> | AsyncIterable<T>): AsyncGenerator<T, void, undefined> {
  yield* items;
}

function parseJson(bytes: Uint8Array): Json | undefined {
  try {
    const value: unknown = JSON.parse(new TextDecoder().decode(bytes));
    return typeof value === "object" && value !== null ? (value as Json) : undefined;
  } catch {
    return undefined;
  }
}

function requestId(headers: Headers): string | undefined {
  return headers.get("cf-ray") ?? undefined;
}

function toError({ status, headers }: RawResponse, body?: Json): RasmifyError {
  const details = {
    status,
    code: text(body?.code) || `http_${status}`,
    requestId: requestId(headers),
  };
  // Proxies answer with HTML error pages, which are no use inside an exception message.
  const message = text(body?.message) || `HTTP ${status} without a JSON body`;
  const data = (body?.data ?? {}) as Json;

  if (status === 401 || status === 403) return new AuthenticationError(message, details);
  if (status === 402) {
    return new InsufficientCreditsError(
      message,
      details,
      data.required_credits as number | undefined,
      data.available_credits as number | undefined,
    );
  }
  if (status === 429) {
    return new RateLimitError(message, details, parseRetryAfter(headers.get("retry-after")));
  }
  if (status >= 500) return new ServerError(message, details);
  if (status >= 400) return new InvalidRequestError(message, details);
  return new RasmifyError(`Unexpected HTTP ${status}. Check baseUrl.`, details);
}

function toPack(value: Json): CreditPack {
  return {
    id: text(value.id),
    label: text(value.label),
    credits: number(value.credits),
    price: number(value.price),
  };
}

function toRate(value: Json): Rate {
  return { op: text(value.op), cost: number(value.cost), note: text(value.note) };
}

function list<T>(value: unknown, map: (item: Json) => T): T[] {
  return Array.isArray(value) ? value.map(map) : [];
}

function text(value: unknown): string {
  return typeof value === "string" ? value : "";
}

function number(value: unknown): number {
  return typeof value === "number" ? value : 0;
}
