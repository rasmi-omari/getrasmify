# getrasmify

JavaScript client and CLI for the [GetRasmify](https://getrasmify.com) image API. No runtime dependencies. Runs on Node 20+, Deno, Cloudflare Workers and Vercel Edge.

```sh
npm install getrasmify
deno add jsr:@rasmi-omari/getrasmify    # TypeScript source, same API
```

```js
import { readFile, writeFile } from "node:fs/promises";
import { Rasmify } from "getrasmify";

const rasmify = new Rasmify({ apiKey: process.env.RASMIFY_API_KEY });
const image = await rasmify.process(await readFile("shoe.png"), { op: "webp", quality: 82 });
await writeFile("shoe.webp", await rasmify.download(image));
```

Call it from a server. The API does not answer browser requests from other origins, and a key in a web page is public.

`processMany(items, { concurrency })` runs a batch and returns one `{ ok, value }` or `{ ok, error }` per item, in order.

## CLI

```sh
export RASMIFY_API_KEY=...
npx rasmify process *.png --op webp --out-dir out
npx rasmify account --json
```

Exit codes: `0` success, `1` API or network failure, `2` missing key or bad arguments.

## Retries

`429` and `503` are retried up to `maxRetries` times (default 3), following `Retry-After` when it is a minute or less. `process` does not retry timeouts or other `5xx` responses, because the lost request may already have been charged. Reads and downloads retry those too.

Every `process` call sends an `Idempotency-Key` header: a new UUID, or the `idempotencyKey` you pass. Retries repeat it unchanged. The API does not deduplicate on it yet, so do not rely on it to make your own repeated calls free.

Errors extend `RasmifyError` and carry `status`, `code` and `requestId`. Status codes are listed in the [main README](https://github.com/rasmi-omari/getrasmify#errors).
