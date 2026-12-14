import { readFileSync } from "node:fs";
import { createServer } from "node:http";
import { Rasmify } from "../dist/esm/index.js";

export const png = readFileSync(new URL("fixtures/pixel.png", import.meta.url));
export const webp = readFileSync(new URL("fixtures/pixel.webp", import.meta.url));

export const processed = {
  ok: true,
  status: "success",
  output_url: "https://getrasmify.com/?gr_dl=1&u=7&f=gr-a.webp&t=abc",
  op: "webp",
  format: "webp",
  bytes_before: 90,
  bytes_after: 66,
  credits_charged: 0.5,
  credits_remaining: 41.5,
};

export const badGateway =
  "<!DOCTYPE html>\n<html><head><title>getrasmify.com | 502: Bad gateway</title></head><body></body></html>";

/** Each handler answers one request; the last one answers everything after it. */
export async function serve(t, ...handlers) {
  const requests = [];
  const server = createServer(async (req, res) => {
    const chunks = [];
    for await (const chunk of req) chunks.push(chunk);
    const handler = handlers[Math.min(requests.length, handlers.length - 1)];
    requests.push({ method: req.method, url: req.url, headers: req.headers, body: Buffer.concat(chunks) });
    handler(res, requests.at(-1));
  });
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => {
    server.closeAllConnections();
    server.close();
  });
  return { url: `http://127.0.0.1:${server.address().port}`, requests };
}

export const json = (status, body, headers = {}) => (res) => {
  res.writeHead(status, { "content-type": "application/json", ...headers });
  res.end(JSON.stringify(body));
};

export const html = (status, body, headers = {}) => (res) => {
  res.writeHead(status, { "content-type": "text/html", ...headers });
  res.end(body);
};

export const client = (baseUrl, options = {}) => new Rasmify({ apiKey: "rsm_test_key", baseUrl, ...options });
