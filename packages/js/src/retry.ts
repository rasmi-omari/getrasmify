export const MAX_RETRY_AFTER_MS = 60_000;

/** Accepts both RFC 9110 forms: delta-seconds and HTTP-date. */
export function parseRetryAfter(value: string | null, now = Date.now()): number | undefined {
  const text = value?.trim();
  if (!text) return undefined;
  if (/^\d+$/.test(text)) return Number(text) * 1000;
  // Date.parse accepts things like "-5", so insist on a weekday first.
  if (!/^[A-Za-z]{3,9},? /.test(text)) return undefined;
  const at = Date.parse(text);
  return Number.isNaN(at) ? undefined : Math.max(0, at - now);
}

/**
 * Milliseconds to wait before the next attempt, or undefined to give up.
 *
 * The API counts requests in a 60 second window and sends no Retry-After on 429,
 * so that path waits 5 + 15 + 45 seconds to get past the window.
 */
export function retryDelay(
  attempt: number,
  status: number | undefined,
  retryAfterMs: number | undefined,
  random: () => number = Math.random,
): number | undefined {
  if (retryAfterMs !== undefined) {
    return retryAfterMs > MAX_RETRY_AFTER_MS ? undefined : retryAfterMs + random() * 250;
  }
  if (status === 429) return 5_000 * 3 ** attempt * (1 + random() * 0.2);
  return Math.min(8_000, 500 * 2 ** attempt) * (0.5 + random() * 0.5);
}

export function sleep(ms: number, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) return reject(signal.reason);
    const onAbort = () => {
      clearTimeout(timer);
      reject(signal?.reason);
    };
    const timer = setTimeout(() => {
      signal?.removeEventListener("abort", onAbort);
      resolve();
    }, ms);
    signal?.addEventListener("abort", onAbort, { once: true });
  });
}
