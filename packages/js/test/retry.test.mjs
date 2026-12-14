import assert from "node:assert/strict";
import { test } from "node:test";
import { parseRetryAfter, retryDelay } from "../dist/esm/retry.js";

test("parseRetryAfter", () => {
  const now = Date.parse("Wed, 21 Oct 2026 07:28:00 GMT");
  const cases = [
    ["0", 0],
    [" 12 ", 12_000],
    ["Wed, 21 Oct 2026 07:28:30 GMT", 30_000],
    ["Wed, 21 Oct 2026 07:00:00 GMT", 0],
    ["-5", undefined],
    ["1.5", undefined],
    ["soon", undefined],
    ["", undefined],
    [null, undefined],
  ];
  for (const [value, expected] of cases) assert.equal(parseRetryAfter(value, now), expected, String(value));
});

test("429 without Retry-After outlasts the 60 second window", () => {
  const total = [0, 1, 2].reduce((sum, attempt) => sum + retryDelay(attempt, 429, undefined, () => 0), 0);
  assert.ok(total > 60_000);
});

test("5xx backoff is jittered and capped", () => {
  assert.equal(retryDelay(0, 503, undefined, () => 0), 250);
  assert.equal(retryDelay(20, 503, undefined, () => 1), 8_000);
});

test("Retry-After is followed up to a minute and refused past that", () => {
  assert.equal(retryDelay(0, 503, 60_000, () => 0), 60_000);
  assert.equal(retryDelay(0, 503, 60_001, () => 0), undefined);
});
