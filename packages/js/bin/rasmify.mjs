#!/usr/bin/env node
import { access, mkdir, readFile, writeFile } from "node:fs/promises";
import { basename, extname, join } from "node:path";
import { parseArgs } from "node:util";
import { Rasmify, VERSION } from "../dist/esm/index.js";

const OPERATIONS = [
  "convert", "png2jpg", "jpg2png", "compress", "resize", "clean",
  "webp", "bg", "shadow", "outfit", "upscale",
];

const USAGE = `Usage:
  rasmify process <file|url>... --op <operation> [options]
  rasmify account [--json]

Options:
  --op <name>          ${OPERATIONS.slice(0, 6).join(", ")},
                       ${OPERATIONS.slice(6).join(", ")}
  --quality <1-100>    Output quality
  --fill <colour>      Background for bg: hex colour or transparent
  --out-dir <dir>      Where to write results (default: current directory)
  --concurrency <n>    Parallel requests (default: 4)
  --json               Print machine-readable output
  --version            Print the version
  --help               Print this text

The API key is read from RASMIFY_API_KEY.
Exit codes: 0 success, 1 API or network failure, 2 missing key or bad arguments.
`;

class UsageError extends Error {}

const isUrl = (input) => /^https?:\/\//i.test(input);

function parse(argv) {
  try {
    return parseArgs({
      args: argv,
      allowPositionals: true,
      options: {
        op: { type: "string" },
        quality: { type: "string" },
        fill: { type: "string" },
        "out-dir": { type: "string", default: "." },
        concurrency: { type: "string", default: "4" },
        json: { type: "boolean", default: false },
        version: { type: "boolean", default: false },
        help: { type: "boolean", default: false },
      },
    });
  } catch (error) {
    throw new UsageError(error.message);
  }
}

function integer(name, value, max) {
  const number = Number(value);
  if (!Number.isInteger(number) || number < 1 || number > max) {
    throw new UsageError(`--${name} must be a whole number from 1 to ${max}`);
  }
  return number;
}

function createClient() {
  const apiKey = process.env.RASMIFY_API_KEY;
  if (!apiKey?.trim()) {
    throw new UsageError("RASMIFY_API_KEY is not set. Create a key at https://getrasmify.com/account/api-keys/");
  }
  try {
    const baseUrl = process.env.RASMIFY_BASE_URL;
    return new Rasmify(baseUrl ? { apiKey, baseUrl } : { apiKey });
  } catch (error) {
    throw new UsageError(error.message);
  }
}

// Never overwrites: photo.png and photo.jpg can both turn into photo.webp.
async function writeUnique(dir, stem, extension, bytes) {
  for (let n = 1; ; n++) {
    const path = join(dir, `${stem}${n > 1 ? `-${n}` : ""}.${extension}`);
    try {
      await writeFile(path, bytes, { flag: "wx" });
      return path;
    } catch (error) {
      if (error.code !== "EEXIST") throw error;
    }
  }
}

function stemOf(input) {
  const name = isUrl(input) ? basename(new URL(input).pathname) : basename(input);
  return basename(name, extname(name)) || "image";
}

async function runProcess(inputs, flags) {
  if (inputs.length === 0) throw new UsageError("process needs at least one file or URL");
  if (!OPERATIONS.includes(flags.op)) {
    throw new UsageError(`--op must be one of: ${OPERATIONS.join(", ")}`);
  }
  const options = { op: flags.op };
  if (flags.quality !== undefined) options.quality = integer("quality", flags.quality, 100);
  if (flags.fill !== undefined) options.fill = flags.fill;
  const concurrency = integer("concurrency", flags.concurrency, 32);

  for (const input of inputs) {
    if (isUrl(input)) continue;
    await access(input).catch(() => {
      throw new UsageError(`Cannot read ${input}`);
    });
  }
  const client = createClient();
  await mkdir(flags["out-dir"], { recursive: true });

  async function* items() {
    for (const input of inputs) {
      yield { ...options, image: isUrl(input) ? input : await readFile(input) };
    }
  }
  const outcomes = await client.processMany(items(), { concurrency });

  const report = [];
  for (const [i, outcome] of outcomes.entries()) {
    const input = inputs[i];
    try {
      if (!outcome.ok) throw outcome.error;
      const { value } = outcome;
      const extension = /^[a-z0-9]{2,5}$/.test(value.format) ? value.format : "bin";
      const output = await writeUnique(
        flags["out-dir"], stemOf(input), extension, await client.download(value),
      );
      report.push({ input, output, ...value });
      if (!flags.json) console.log(`${input} -> ${output} (${value.creditsCharged} credits)`);
    } catch (error) {
      const url = outcome.ok ? outcome.value.url : undefined;
      report.push({ input, error: { code: error.code, status: error.status, message: error.message }, url });
      if (!flags.json) console.error(`${input}: ${error.message}${url ? `\nResult is still at ${url}` : ""}`);
    }
  }
  if (flags.json) console.log(JSON.stringify(report, null, 2));
  return report.some((entry) => entry.error) ? 1 : 0;
}

async function runAccount(flags) {
  const account = await createClient().account();
  console.log(
    flags.json
      ? JSON.stringify(account, null, 2)
      : `Plan: ${account.plan}\nCredits remaining: ${account.creditsRemaining}`,
  );
  return 0;
}

async function main(argv) {
  const { values: flags, positionals } = parse(argv);
  if (flags.version) return console.log(VERSION), 0;
  if (flags.help) return process.stdout.write(USAGE), 0;
  const [command, ...rest] = positionals;
  if (command === "process") return runProcess(rest, flags);
  if (command === "account") return runAccount(flags);
  throw new UsageError(command ? `Unknown command: ${command}` : "Missing command");
}

const argv = process.argv.slice(2);
try {
  process.exitCode = await main(argv);
} catch (error) {
  const exitCode = error instanceof UsageError ? 2 : 1;
  if (argv.includes("--json")) {
    console.log(JSON.stringify({ error: { code: error.code, status: error.status, message: error.message } }));
  } else {
    console.error(error.message);
    if (exitCode === 2) console.error("Run rasmify --help for usage.");
  }
  process.exitCode = exitCode;
}
