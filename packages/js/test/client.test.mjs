import assert from "node:assert/strict";
import { test } from "node:test";
import {
  AuthenticationError,
  ConnectionError,
  InsufficientCreditsError,
  InvalidRequestError,
  Rasmify,
  RateLimitError,
  ServerError,
  TimeoutError,
} from "../dist/esm/index.js";
import { badGateway, client, html, json, png, processed, serve, webp } from "./support.mjs";

test("process sends the image as a data URI and maps the reply", async (t) => {
  const api = await serve(t, json(200, processed));
  const result = await client(api.url).process(png, { op: "webp", quality: 70 });

  const [request] = api.requests;
  assert.equal(request.url, "/process-image");
  assert.equal(request.headers.authorization, "Bearer rsm_test_key");
  assert.match(request.headers["user-agent"], /^rasmify-js\/\d+\.\d+\.\d+$/);
  const sent = JSON.parse(request.body);
  assert.deepEqual(Object.keys(sent).sort(), ["compact", "image", "op", "quality"]);
  assert.deepEqual(Buffer.from(sent.image.replace("data:image/png;base64,", ""), "base64"), png);
  assert.equal(result.creditsCharged, 0.5);
  assert.equal(result.bytesAfter, 66);
});

test("free conversions report bytes but no original size", async (t) => {
  const { bytes_before, bytes_after, ...rest } = processed;
  const api = await serve(t, json(200, { ...rest, op: "png2jpg", format: "jpg", bytes: 694, credits_charged: 0 }));
  const result = await client(api.url).process(png, { op: "png2jpg" });
  assert.equal(result.bytesAfter, 694);
  assert.equal(result.bytesBefore, null);
});

test("large images survive base64 encoding", async (t) => {
  const api = await serve(t, json(200, processed));
  const big = Buffer.concat([png, Buffer.alloc(3_000_001, 7)]);
  await client(api.url).process(new Blob([big]), { op: "compress" });
  const sent = JSON.parse(api.requests[0].body).image.split(",")[1];
  assert.ok(Buffer.from(sent, "base64").equals(big));
});

test("bad input is refused before any request", async (t) => {
  const api = await serve(t, json(200, processed));
  const rasmify = client(api.url);
  await assert.rejects(rasmify.process(Buffer.from("%PDF-1.7"), { op: "webp" }), /Unsupported image data/);
  await assert.rejects(rasmify.process("./photo.png", { op: "webp" }), /http\(s\) URLs/);
  await assert.rejects(rasmify.process(new Uint8Array(20 * 1024 * 1024 + 1), { op: "webp" }), RangeError);
  assert.equal(api.requests.length, 0);
});

test("401 becomes AuthenticationError and is not retried", async (t) => {
  const api = await serve(
    t,
    json(401, { code: "gr_api", message: "Invalid API key", data: { status: 401 } }, { "cf-ray": "8f0-AMS" }),
  );
  await assert.rejects(client(api.url).account(), (error) => {
    assert.ok(error instanceof AuthenticationError);
    assert.equal(error.status, 401);
    assert.equal(error.code, "gr_api");
    assert.equal(error.requestId, "8f0-AMS");
    return true;
  });
  assert.equal(api.requests.length, 1);
});

test("402 carries the shortfall and where to top up", async (t) => {
  const api = await serve(
    t,
    json(402, {
      code: "gr_credits",
      message: "Payment Required",
      data: { status: 402, required_credits: 2.5, available_credits: 0.35, op: "bg" },
    }),
  );
  await assert.rejects(client(api.url).process(png, { op: "bg" }), (error) => {
    assert.ok(error instanceof InsufficientCreditsError);
    assert.equal(error.requiredCredits, 2.5);
    assert.equal(error.availableCredits, 0.35);
    assert.ok(error.message.includes("https://getrasmify.com/"));
    return true;
  });
});

test("400 and 422 both become InvalidRequestError", async (t) => {
  const api = await serve(
    t,
    json(400, { code: "gr_api", message: "Unsupported op: nope", data: { status: 400 } }),
    json(422, { code: "gr_api", message: "Unprocessable", data: { status: 422 } }),
  );
  const rasmify = client(api.url);
  await assert.rejects(rasmify.process(png, { op: "nope" }), InvalidRequestError);
  await assert.rejects(rasmify.process(png, { op: "webp" }), InvalidRequestError);
});

test("an HTML 502 is a ServerError, and process does not risk a second charge", async (t) => {
  const api = await serve(t, html(502, badGateway));
  await assert.rejects(client(api.url).process(png, { op: "webp" }), (error) => {
    assert.ok(error instanceof ServerError);
    assert.equal(error.code, "http_502");
    assert.ok(!error.message.includes("<"));
    return true;
  });
  assert.equal(api.requests.length, 1);
});

test("reads do retry an HTML 502", async (t) => {
  const api = await serve(t, html(502, badGateway), json(200, { ok: true, plan: "business", credits_remaining: 3 }));
  assert.equal((await client(api.url).account()).creditsRemaining, 3);
  assert.equal(api.requests.length, 2);
});

test("HTML with status 200 is reported, not parsed", async (t) => {
  const api = await serve(t, html(200, "<html>maintenance</html>"));
  await assert.rejects(client(api.url).pricing(), { code: "invalid_response" });
});

test("503 replays the identical binary upload", async (t) => {
  const api = await serve(t, html(503, "<h1>Service Unavailable</h1>"), json(200, processed));
  await client(api.url).process(webp, { op: "compress" });
  assert.equal(api.requests.length, 2);
  assert.ok(api.requests[0].body.equals(api.requests[1].body));
  assert.ok(api.requests[1].body.length > webp.length);
});

const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const keysOf = (api) => api.requests.map((request) => request.headers["idempotency-key"]);

test("retries repeat the same generated Idempotency-Key", async (t) => {
  const api = await serve(
    t,
    html(503, "busy"),
    json(429, { code: "gr_rate" }, { "retry-after": "0" }),
    json(200, processed),
  );
  await client(api.url).process(png, { op: "webp" });
  const keys = keysOf(api);
  assert.equal(keys.length, 3);
  assert.match(keys[0], UUID_V4);
  assert.equal(new Set(keys).size, 1);
});

test("a caller's Idempotency-Key is sent verbatim and stays out of the body", async (t) => {
  const api = await serve(t, html(503, "busy"), json(200, processed));
  await client(api.url).process(png, { op: "webp", idempotencyKey: "Order-1042/Shoe.PNG" });
  assert.deepEqual(keysOf(api), ["Order-1042/Shoe.PNG", "Order-1042/Shoe.PNG"]);
  assert.ok(!("idempotencyKey" in JSON.parse(api.requests[1].body)));
});

test("separate operations get separate keys, and reads get none", async (t) => {
  const api = await serve(t, json(200, processed));
  const rasmify = client(api.url);
  const items = [{ image: png, op: "webp" }, { image: png, op: "webp" }, { image: png, op: "webp", idempotencyKey: "c" }];
  await rasmify.processMany(items, { concurrency: 1 });
  await rasmify.account();
  const keys = keysOf(api);
  assert.equal(new Set(keys.slice(0, 3)).size, 3);
  assert.equal(keys[2], "c");
  assert.equal(keys[3], undefined);
});

test("an Idempotency-Key that cannot be a header value is refused", async (t) => {
  const api = await serve(t, json(200, processed));
  for (const idempotencyKey of ["", "a b", "a\r\nX-Other: 1", "مفتاح", "k".repeat(256)]) {
    await assert.rejects(client(api.url).process(png, { op: "webp", idempotencyKey }), /idempotencyKey must be/);
  }
  assert.equal(api.requests.length, 0);
});

test("429 waits for Retry-After in seconds", async (t) => {
  const api = await serve(t, json(429, { code: "gr_rate" }, { "RETRY-AFTER": "1" }), json(200, processed));
  const started = performance.now();
  await client(api.url).process(png, { op: "webp" });
  assert.ok(performance.now() - started >= 990);
  assert.equal(api.requests.length, 2);
});

test("429 waits for Retry-After as an HTTP-date", async (t) => {
  let readyAt;
  const api = await serve(
    t,
    (res) => {
      // HTTP-dates have whole-second resolution.
      readyAt = Math.ceil(Date.now() / 1000) * 1000 + 1000;
      json(429, { code: "gr_rate" }, { "Retry-After": new Date(readyAt).toUTCString() })(res);
    },
    json(200, processed),
  );
  await client(api.url).process(png, { op: "webp" });
  assert.ok(Date.now() >= readyAt - 5);
});

test("a Retry-After beyond the cap is handed to the caller", async (t) => {
  const api = await serve(t, json(429, { code: "gr_rate", message: "Too many requests" }, { "retry-after": "3600" }));
  await assert.rejects(client(api.url).process(png, { op: "webp" }), (error) => {
    assert.ok(error instanceof RateLimitError);
    assert.equal(error.retryAfterMs, 3_600_000);
    return true;
  });
  assert.equal(api.requests.length, 1);
});

test("a cross-origin redirect never sees the key or the image", async (t) => {
  const elsewhere = await serve(t, json(200, processed));
  const api = await serve(t, (res) => {
    res.writeHead(307, { location: `${elsewhere.url}/process-image` });
    res.end();
  });
  await assert.rejects(client(api.url).process(png, { op: "webp" }), { status: 307 });
  assert.equal(elsewhere.requests.length, 0);
});

test("download sends no credentials, even after a redirect", async (t) => {
  const cdn = await serve(t, (res) => res.end(webp));
  const api = await serve(t, (res) => {
    res.writeHead(302, { location: `${cdn.url}/f.webp` });
    res.end();
  });
  const bytes = await client(api.url).download({ url: `${api.url}/?gr_dl=1` });
  assert.ok(Buffer.from(bytes).equals(webp));
  assert.equal(api.requests[0].headers.authorization, undefined);
  assert.equal(cdn.requests[0].headers.authorization, undefined);
});

test("an expired download link is not mistaken for a bad key", async (t) => {
  const api = await serve(t, html(403, "Forbidden"));
  await assert.rejects(client(api.url).download({ url: `${api.url}/?gr_dl=1` }), {
    name: "InvalidRequestError",
    code: "download_unavailable",
  });
});

test("the caller can abort mid-flight", async (t) => {
  const controller = new AbortController();
  const api = await serve(t, () => controller.abort(new Error("user left")));
  await assert.rejects(client(api.url).process(png, { op: "bg", signal: controller.signal }), /user left/);
  assert.equal(api.requests.length, 1);
});

test("aborting also cuts a retry wait short", async (t) => {
  const controller = new AbortController();
  const api = await serve(t, (res) => {
    json(429, {}, { "retry-after": "30" })(res);
    setTimeout(() => controller.abort(), 50);
  });
  const started = performance.now();
  await assert.rejects(client(api.url).account({ signal: controller.signal }), { name: "AbortError" });
  assert.ok(performance.now() - started < 5_000);
});

test("a body that stalls after the headers still times out", async (t) => {
  const api = await serve(t, (res) => {
    res.writeHead(200, { "content-type": "application/json", "content-length": "500" });
    res.write('{"ok":');
  });
  await assert.rejects(client(api.url, { timeoutMs: 150 }).process(png, { op: "webp" }), TimeoutError);
  assert.equal(api.requests.length, 1);
});

test("a dropped socket is a ConnectionError and process is not resent", async (t) => {
  const api = await serve(t, (res) => res.destroy());
  await assert.rejects(client(api.url).process(png, { op: "webp" }), ConnectionError);
  assert.equal(api.requests.length, 1);
});

test("only https or loopback base URLs are accepted", () => {
  for (const baseUrl of ["http://getrasmify.com", "http://127.0.0.1.example.com", "http://localhost.example.com", "ftp://localhost"]) {
    assert.throws(() => client(baseUrl), /only https/, baseUrl);
  }
  client("http://localhost:8080/");
  assert.throws(() => new Rasmify({ apiKey: " " }), /apiKey is required/);
});

test("processMany keeps order, honours the limit and isolates failures", async (t) => {
  let active = 0;
  let peak = 0;
  const api = await serve(t, (res, request) => {
    const { quality } = JSON.parse(request.body);
    peak = Math.max(peak, ++active);
    setTimeout(() => {
      active--;
      if (quality === 3) json(400, { code: "gr_api", message: "Image re-encode failed" })(res);
      else json(200, { ...processed, bytes_after: quality })(res);
    }, 40 - quality * 5);
  });
  const items = [1, 2, 3, 4, 5, 6].map((quality) => ({ image: png, op: "webp", quality }));
  const outcomes = await client(api.url).processMany(items, { concurrency: 2 });

  assert.equal(peak, 2);
  assert.deepEqual(outcomes.map((o) => (o.ok ? o.value.bytesAfter : o.error.status)), [1, 2, 400, 4, 5, 6]);
});

test("processMany stops sending once the key is rejected", async (t) => {
  const api = await serve(t, json(401, { code: "gr_api", message: "Invalid API key" }));
  async function* items() {
    for (let i = 0; i < 10; i++) yield { image: png, op: "webp" };
  }
  const outcomes = await client(api.url).processMany(items(), { concurrency: 1 });
  assert.equal(outcomes.length, 10);
  assert.ok(outcomes.every((o) => o.error instanceof AuthenticationError));
  assert.equal(api.requests.length, 1);
});
