import assert from "node:assert/strict";
import { execFile } from "node:child_process";
import { mkdtemp, readdir, readFile, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import { VERSION } from "../dist/esm/index.js";
import { json, png, processed, serve, webp } from "./support.mjs";

const bin = fileURLToPath(new URL("../bin/rasmify.mjs", import.meta.url));

function run(args, env = {}) {
  return new Promise((resolve) => {
    execFile(process.execPath, [bin, ...args], { env: { PATH: process.env.PATH, ...env } }, (error, stdout, stderr) =>
      resolve({ code: error?.code ?? 0, stdout, stderr }),
    );
  });
}

test("process writes results without overwriting and exits 0", async (t) => {
  const dir = await mkdtemp(join(tmpdir(), "rasmify-"));
  await writeFile(join(dir, "صورة المنتج.png"), png);
  await writeFile(join(dir, "صورة المنتج.webp"), "keep me");
  const api = await serve(t, (res, request) => {
    if (request.method === "GET") return res.end(webp);
    json(200, { ...processed, output_url: `http://${request.headers.host}/?gr_dl=1` })(res);
  });
  const { code, stdout } = await run(
    ["process", join(dir, "صورة المنتج.png"), "--op", "webp", "--out-dir", dir, "--json"],
    { RASMIFY_API_KEY: "rsm_test_key", RASMIFY_BASE_URL: api.url },
  );
  assert.equal(code, 0);
  assert.equal(JSON.parse(stdout)[0].output, join(dir, "صورة المنتج-2.webp"));
  assert.ok((await readFile(join(dir, "صورة المنتج-2.webp"))).equals(webp));
  assert.equal(await readFile(join(dir, "صورة المنتج.webp"), "utf8"), "keep me");
  assert.equal((await readdir(dir)).length, 3);
});

test("API failures exit 1 and stay parseable with --json", async (t) => {
  const api = await serve(t, json(401, { code: "gr_api", message: "Invalid API key", data: { status: 401 } }));
  const { code, stdout } = await run(["account", "--json"], {
    RASMIFY_API_KEY: "rsm_test_key",
    RASMIFY_BASE_URL: api.url,
  });
  assert.equal(code, 1);
  assert.equal(JSON.parse(stdout).error.status, 401);
});

test("an unreachable host exits 1", async () => {
  const { code, stderr } = await run(["process", "https://example.com/a.png", "--op", "webp"], {
    RASMIFY_API_KEY: "rsm_test_key",
    RASMIFY_BASE_URL: "http://127.0.0.1:1",
  });
  assert.equal(code, 1);
  assert.match(stderr, /Could not reach 127\.0\.0\.1:1/);
});

test("missing key and bad arguments exit 2", async () => {
  const key = { RASMIFY_API_KEY: "rsm_test_key" };
  const cases = [
    [["account"], {}],
    [[], key],
    [["frobnicate"], key],
    [["account", "--nope"], key],
    [["process", "--op", "webp"], key],
    [["process", "x.png", "--op", "avif"], key],
    [["process", "does-not-exist.png", "--op", "webp"], key],
    [["process", bin, "--op", "webp", "--quality", "101"], key],
    [["account"], { ...key, RASMIFY_BASE_URL: "http://example.com" }],
  ];
  for (const [args, env] of cases) assert.equal((await run(args, env)).code, 2, args.join(" "));
});

test("--version and --help exit 0 without a key", async () => {
  assert.equal((await run(["--version"])).stdout.trim(), VERSION);
  const help = await run(["--help"]);
  assert.equal(help.code, 0);
  assert.match(help.stdout, /Exit codes/);
});
