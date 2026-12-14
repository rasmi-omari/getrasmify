import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { mkdtempSync, readdirSync, readFileSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const root = fileURLToPath(new URL("..", import.meta.url));
const manifest = JSON.parse(readFileSync(join(root, "package.json"), "utf8"));

test("the core uses web APIs only", () => {
  for (const build of ["src", "dist/esm", "dist/cjs"]) {
    for (const file of readdirSync(join(root, build))) {
      const source = readFileSync(join(root, build, file), "utf8");
      assert.doesNotMatch(source, /node:|require\("(?!\.)|\bBuffer\b|\bprocess\.(env|versions)/, `${build}/${file}`);
    }
  }
});

test("jsr.json publishes this version from source", () => {
  const jsr = JSON.parse(readFileSync(join(root, "jsr.json"), "utf8"));
  assert.equal(jsr.version, manifest.version);
  assert.deepEqual(jsr.publish.include, ["src", "README.md", "LICENSE"]);
  const index = readFileSync(join(root, jsr.exports), "utf8");
  for (const [, path] of index.matchAll(/from "\.\/(.+)"/g)) assert.match(path, /\.ts$/);
});

test("the packed tarball works from import, require and the bin", () => {
  const dir = mkdtempSync(join(tmpdir(), "rasmify-pack-"));
  const npm = (args, cwd) => execFileSync("npm", args, { cwd, encoding: "utf8", stdio: "pipe" });
  npm(["pack", "--ignore-scripts", "--pack-destination", dir], root);
  const tarball = readdirSync(dir).find((name) => name.endsWith(".tgz"));
  writeFileSync(join(dir, "package.json"), '{"private":true}');
  npm(["install", "--offline", "--no-audit", "--no-fund", join(dir, tarball)], dir);

  const node = (...args) => execFileSync(process.execPath, args, { cwd: dir, encoding: "utf8" }).trim();
  const print = "console.log(typeof m.Rasmify, m.VERSION)";
  const expected = `function ${manifest.version}`;
  assert.equal(node("--input-type=module", "-e", `const m = await import("getrasmify"); ${print}`), expected);
  assert.equal(node("--input-type=commonjs", "-e", `const m = require("getrasmify"); ${print}`), expected);
  assert.equal(node("node_modules/getrasmify/bin/rasmify.mjs", "--version"), manifest.version);
  assert.deepEqual(readdirSync(join(dir, "node_modules/getrasmify")).sort(), [
    "LICENSE", "README.md", "bin", "dist", "package.json",
  ]);
});
