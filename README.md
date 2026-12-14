# GetRasmify clients

JavaScript, Python, WordPress and MCP clients for the [GetRasmify](https://getrasmify.com) image API.
Convert, compress, strip metadata, remove backgrounds and upscale.

You need an API key. Sign in at [getrasmify.com/account/api-keys](https://getrasmify.com/account/api-keys/), create one, and copy it. It is shown once. Put it in `RASMIFY_API_KEY`. Each operation costs credits; see the [price list](https://getrasmify.com/developers/pricing/).

## JavaScript

Node 20+, Deno, Cloudflare Workers, Vercel Edge. Includes a `rasmify` command. [Details](packages/js)

```sh
npm install getrasmify
```

```js
import { readFile, writeFile } from "node:fs/promises";
import { Rasmify } from "getrasmify";

const rasmify = new Rasmify({ apiKey: process.env.RASMIFY_API_KEY });
const image = await rasmify.process(await readFile("shoe.png"), { op: "webp" });
await writeFile("shoe.webp", await rasmify.download(image));
```

## Python

Python 3.10+, sync and async. [Details](packages/python)

```sh
pip install getrasmify
```

```python
from getrasmify import RasmifyClient

with RasmifyClient() as client:
    image = client.process("shoe.png", "webp")
    client.save(image, "shoe.webp")
```

## WordPress

WordPress 6.4+, PHP 8.2+. Download `rasmify-for-wordpress.zip` from [Releases](https://github.com/rasmi-omari/getrasmify/releases), upload it under Plugins > Add New, then add your key under Settings > Rasmify. Or set it in `wp-config.php`:

```php
define('RASMIFY_API_KEY', 'your-key');
```

Run it on one file from the Media Library list, on many with the bulk action, or on the whole library with `wp rasmify process`. Results are saved as new files. [Details](packages/wordpress)

## MCP

A stdio server with two tools, `process_image` and `get_account`. [Details](packages/mcp)

```json
{
  "mcpServers": {
    "getrasmify": { "command": "npx", "args": ["-y", "getrasmify-mcp"], "env": { "RASMIFY_API_KEY": "your-key" } }
  }
}
```

## Errors

| Status | Meaning | Retried for you |
| --- | --- | --- |
| `400` | Bad input: unknown operation, unreadable image, over 20 MB | No |
| `401` | Key is missing, wrong or revoked | No |
| `402` | Not enough credits. [Top up](https://getrasmify.com/developers/pricing/) | No |
| `422` | Handled like `400`. The API does not send it today | No |
| `429` | Over 60 process calls a minute from one IP address | Yes |

A process call that times out or ends in `502` or `504` is not retried, because it may already have been charged.

Every process call carries an `Idempotency-Key`, and retries repeat it unchanged. Pass your own with `idempotencyKey` in JavaScript or `idempotency_key` in Python. The API does not deduplicate on it yet, so a call you repeat yourself is charged again.

The full contract is in [`openapi/v1.yaml`](openapi/v1.yaml).

MIT licensed. Report security issues as described in [SECURITY.md](SECURITY.md).
