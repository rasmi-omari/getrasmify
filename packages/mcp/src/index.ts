#!/usr/bin/env node
import { readFileSync } from "node:fs";
import { open, readFile, rm } from "node:fs/promises";
import { isAbsolute } from "node:path";
import { McpServer } from "@modelcontextprotocol/server";
import type { CallToolResult } from "@modelcontextprotocol/server";
import { serveStdio } from "@modelcontextprotocol/server/stdio";
import { InsufficientCreditsError, Rasmify, RasmifyError, RateLimitError } from "getrasmify";
import { z } from "zod";

const { version } = JSON.parse(readFileSync(new URL("../package.json", import.meta.url), "utf8")) as {
  version: string;
};

const absolutePath = z.string().refine(isAbsolute, "must be an absolute path");

function createClient(): Rasmify {
  const apiKey = process.env.RASMIFY_API_KEY ?? "";
  const baseUrl = process.env.RASMIFY_BASE_URL;
  // Clients give up on a tool call after about a minute. Two retries stay inside that.
  return new Rasmify({ apiKey, maxRetries: 2, ...(baseUrl && { baseUrl }) });
}

function reply(value: Record<string, unknown>, isError = false): CallToolResult {
  return { content: [{ type: "text", text: JSON.stringify(value) }], structuredContent: value, isError };
}

function failure(error: unknown, resultUrl?: string): CallToolResult {
  const { message, code } = error as NodeJS.ErrnoException;
  return reply(
    {
      error: message,
      code: code ?? "invalid_request",
      ...(error instanceof RasmifyError && { status: error.status, request_id: error.requestId }),
      ...(error instanceof InsufficientCreditsError && {
        required_credits: error.requiredCredits,
        available_credits: error.availableCredits,
      }),
      ...(error instanceof RateLimitError && { retry_after_ms: error.retryAfterMs }),
      ...(resultUrl && { result_url: resultUrl }),
    },
    true,
  );
}

function createServer(): McpServer {
  const server = new McpServer({ name: "getrasmify", version });

  server.registerTool(
    "process_image",
    {
      title: "Process an image",
      description:
        "Convert, compress or edit one local image with the GetRasmify API and save the result as a new file. " +
        "The image is uploaded to getrasmify.com. Credits per call: convert, png2jpg, jpg2png 0; " +
        "compress, resize 0.25; clean (strip metadata) 0.35; webp 0.5; bg (replace background), shadow 2.5; " +
        "outfit, upscale 5. compress and resize return JPEG. On error, result_url means the work was done " +
        "and charged: fetch that link instead of calling again.",
      inputSchema: z.strictObject({
        input_path: absolutePath.describe("Absolute path of a JPEG, PNG, WebP or GIF file, up to 20 MB"),
        output_path: absolutePath.describe("Absolute path for the result. Must not exist yet"),
        op: z.enum([
          "convert", "png2jpg", "jpg2png", "compress", "resize", "clean",
          "webp", "bg", "shadow", "outfit", "upscale",
        ]),
        quality: z.int().min(1).max(100).optional().describe("Output quality, 82 if omitted"),
        fill: z
          .string()
          .regex(/^(transparent|#[0-9a-f]{6})$/i)
          .optional()
          .describe("Background for bg: #RRGGBB or transparent. White if omitted"),
      }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: true },
    },
    async ({ input_path, output_path, op, quality, fill }, { mcpReq: { signal } }) => {
      let reserved = false;
      let url: string | undefined;
      try {
        const client = createClient();
        const bytes = await readFile(input_path);
        // Claim the output before paying for a result that could not be saved.
        const output = await open(output_path, "wx");
        reserved = true;
        try {
          const image = await client.process(bytes, {
            op,
            signal,
            ...(quality !== undefined && { quality }),
            ...(fill !== undefined && { fill }),
          });
          url = image.url;
          await output.writeFile(await client.download(image, { signal }));
          return reply({
            output_path,
            format: image.format,
            bytes_before: bytes.length,
            bytes_after: image.bytesAfter,
            credits_charged: image.creditsCharged,
            credits_remaining: image.creditsRemaining,
          });
        } finally {
          await output.close();
        }
      } catch (error) {
        if (reserved) await rm(output_path, { force: true });
        return failure(error, url);
      }
    },
  );

  server.registerTool(
    "get_account",
    {
      title: "Check credits",
      description: "Plan and remaining credits of the GetRasmify account behind the configured API key.",
      inputSchema: z.strictObject({}),
      annotations: { readOnlyHint: true, openWorldHint: true },
    },
    async (_input, { mcpReq: { signal } }) => {
      try {
        const account = await createClient().account({ signal });
        return reply({ plan: account.plan, credits_remaining: account.creditsRemaining });
      } catch (error) {
        return failure(error);
      }
    },
  );

  return server;
}

// Stdout carries the protocol. Everything else goes to stderr.
serveStdio(createServer, { onerror: (error) => console.error(error.message) });
