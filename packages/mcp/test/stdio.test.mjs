import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { once } from "node:events";
import { existsSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { createServer } from "node:http";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { createInterface } from "node:readline";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const entry = fileURLToPath(new URL("../dist/index.js", import.meta.url));
const input = fileURLToPath(new URL("../../js/test/fixtures/pixel.png", import.meta.url));
const webp = readFileSync(new URL("../../js/test/fixtures/pixel.webp", import.meta.url));

const json = (status, body, headers = {}) => (res) => {
  res.writeHead(status, { "content-type": "application/json", ...headers });
  res.end(JSON.stringify(body));
};

async function fakeApi(t, routes) {
  const requests = [];
  const server = createServer(async (req, res) => {
    const chunks = [];
    for await (const chunk of req) chunks.push(chunk);
    requests.push({ url: req.url, headers: req.headers, body: Buffer.concat(chunks) });
    routes[req.url](res, url);
  });
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => {
    server.closeAllConnections();
    server.close();
  });
  const url = `http://127.0.0.1:${server.address().port}`;
  return { url, requests };
}

/** Speaks newline-delimited JSON-RPC to the built server, with no MCP client library in between. */
async function connect(t, env = {}) {
  const child = spawn(process.execPath, [entry], { env: { PATH: process.env.PATH, ...env } });
  t.after(() => child.kill());
  const pending = new Map();
  createInterface({ input: child.stdout }).on("line", (line) => {
    const message = JSON.parse(line);
    assert.equal(message.jsonrpc, "2.0");
    pending.get(message.id)?.(message);
    pending.delete(message.id);
  });
  let id = 0;
  const send = (message) => child.stdin.write(`${JSON.stringify({ jsonrpc: "2.0", ...message })}\n`);
  const request = (method, params) =>
    new Promise((resolve) => {
      pending.set(++id, resolve);
      send({ id, method, params });
    });
  const { result } = await request("initialize", {
    protocolVersion: "2025-11-25",
    capabilities: {},
    clientInfo: { name: "test", version: "0" },
  });
  send({ method: "notifications/initialized" });
  const call = async (name, args = {}) => (await request("tools/call", { name, arguments: args })).result;
  return { child, info: result, request, call };
}

const details = (result) => {
  const value = JSON.parse(result.content[0].text);
  assert.deepEqual(result.structuredContent, value);
  return value;
};

function workspace(t) {
  const dir = mkdtempSync(join(tmpdir(), "getrasmify-mcp-"));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  return dir;
}

const env = (api) => ({ RASMIFY_API_KEY: "rsm_test_key", RASMIFY_BASE_URL: api.url });

test("initialize and tools/list describe the server", async (t) => {
  const { info, request } = await connect(t);
  const { version } = JSON.parse(readFileSync(new URL("../package.json", import.meta.url)));
  assert.deepEqual(
    { name: info.serverInfo.name, version: info.serverInfo.version, protocol: info.protocolVersion },
    { name: "getrasmify", version, protocol: "2025-11-25" },
  );
  assert.ok(info.capabilities.tools);

  const { tools } = (await request("tools/list", {})).result;
  assert.deepEqual(tools.map((tool) => tool.name), ["process_image", "get_account"]);
  const { inputSchema } = tools[0];
  assert.deepEqual(inputSchema.required, ["input_path", "output_path", "op"]);
  assert.equal(inputSchema.additionalProperties, false);
  assert.equal(inputSchema.properties.op.enum.length, 11);
});

test("process_image uploads the file and saves the result", async (t) => {
  const api = await fakeApi(t, {
    "/process-image": (res, url) =>
      json(200, {
        ok: true, output_url: `${url}/result`, op: "webp", format: "webp",
        bytes_after: webp.length, credits_charged: 0.5, credits_remaining: 41.5,
      })(res),
    "/result": (res) => res.end(webp),
  });
  const { call } = await connect(t, env(api));
  const output_path = join(workspace(t), "صورة.webp");
  const result = await call("process_image", { input_path: input, output_path, op: "webp", quality: 70 });

  assert.equal(result.isError, false);
  assert.deepEqual(details(result), {
    output_path,
    format: "webp",
    bytes_before: readFileSync(input).length,
    bytes_after: webp.length,
    credits_charged: 0.5,
    credits_remaining: 41.5,
  });
  assert.deepEqual(readFileSync(output_path), webp);
  const [upload, download] = api.requests;
  const body = JSON.parse(upload.body);
  assert.equal(upload.headers.authorization, "Bearer rsm_test_key");
  assert.ok(upload.headers["idempotency-key"]);
  assert.deepEqual([body.op, body.quality], ["webp", 70]);
  assert.deepEqual(Buffer.from(body.image.split(",")[1], "base64"), readFileSync(input));
  assert.equal(download.headers.authorization, undefined);
});

test("402, 401 and 429 are tool errors and the server keeps answering", async (t) => {
  const replies = [
    json(402, {
      code: "gr_credits",
      message: "Payment Required",
      data: { status: 402, required_credits: 2.5, available_credits: 0.35 },
    }),
    json(401, { code: "gr_api", message: "Invalid API key", data: { status: 401 } }, { "cf-ray": "8f0-AMS" }),
    json(429, { code: "gr_rate", message: "Too many requests", data: { status: 429 } }, { "retry-after": "90" }),
  ];
  const api = await fakeApi(t, {
    "/process-image": (res) => replies.shift()(res),
    "/user/plan-status": json(200, { ok: true, plan: "business", credits_remaining: 0.35 }),
  });
  const { call } = await connect(t, env(api));
  const dir = workspace(t);
  const run = () => call("process_image", { input_path: input, output_path: join(dir, "out.png"), op: "bg" });

  const broke = await run();
  assert.equal(broke.isError, true);
  const { error, ...rest } = details(broke);
  assert.match(error, /Top up at https:\/\/getrasmify\.com\//);
  assert.deepEqual(rest, { code: "gr_credits", status: 402, required_credits: 2.5, available_credits: 0.35 });

  assert.deepEqual(details(await run()), {
    error: "Invalid API key", code: "gr_api", status: 401, request_id: "8f0-AMS",
  });
  const limited = details(await run());
  assert.deepEqual([limited.status, limited.retry_after_ms], [429, 90_000]);

  assert.deepEqual(readdirSync(dir), []);
  assert.deepEqual(details(await call("get_account")), { plan: "business", credits_remaining: 0.35 });
});

test("nothing is uploaded for bad arguments, unreadable input or an existing output", async (t) => {
  const api = await fakeApi(t, {});
  const { call } = await connect(t, env(api));
  const dir = workspace(t);
  const output_path = join(dir, "out.webp");
  const good = { input_path: input, output_path, op: "webp" };
  for (const bad of [
    { op: "sharpen" },
    { quality: 0 },
    { quality: 1.5 },
    { fill: "red" },
    { input_path: "pixel.png" },
    { output_path: "out.webp" },
    { overwrite: true },
  ]) {
    assert.equal((await call("process_image", { ...good, ...bad })).isError, true, JSON.stringify(bad));
  }
  assert.equal(details(await call("process_image", { ...good, input_path: join(dir, "none.png") })).code, "ENOENT");

  const secret = join(dir, "notes.txt");
  writeFileSync(secret, "not an image");
  assert.match(details(await call("process_image", { ...good, input_path: secret })).error, /Unsupported image data/);
  assert.equal(existsSync(output_path), false);

  writeFileSync(output_path, "keep me");
  assert.equal(details(await call("process_image", good)).code, "EEXIST");
  assert.equal(readFileSync(output_path, "utf8"), "keep me");
  assert.equal(api.requests.length, 0);
});

test("a charged result that cannot be downloaded is reported with its link", async (t) => {
  const api = await fakeApi(t, {
    "/process-image": (res, url) =>
      json(200, { ok: true, output_url: `${url}/result`, op: "webp", format: "webp", credits_charged: 0.5 })(res),
    "/result": (res) => res.writeHead(404).end(),
  });
  const { call } = await connect(t, env(api));
  const dir = workspace(t);
  const result = await call("process_image", { input_path: input, output_path: join(dir, "o.webp"), op: "webp" });
  assert.equal(result.isError, true);
  assert.equal(details(result).result_url, `${api.url}/result`);
  assert.deepEqual(readdirSync(dir), []);
});

test("a missing key is explained in the reply, and closing stdin ends the process", async (t) => {
  const { child, call } = await connect(t);
  const result = await call("get_account");
  assert.equal(result.isError, true);
  assert.match(details(result).error, /apiKey is required.*account\/api-keys/);
  child.stdin.end();
  const [code] = await once(child, "exit");
  assert.equal(code, 0);
});
