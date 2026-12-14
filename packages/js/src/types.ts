import type { ImageInput } from "./image.ts";

export type Operation =
  | "convert"
  | "png2jpg"
  | "jpg2png"
  | "compress"
  | "resize"
  | "clean"
  | "webp"
  | "bg"
  | "shadow"
  | "outfit"
  | "upscale";

export interface RasmifyOptions {
  apiKey: string;
  baseUrl?: string;
  /** Per attempt, response body included. Default 120 000. */
  timeoutMs?: number;
  /** Default 3. */
  maxRetries?: number;
}

export interface RequestOptions {
  signal?: AbortSignal;
}

export interface ProcessOptions extends RequestOptions {
  op: Operation;
  /** 1 to 100. The API defaults to 82. */
  quality?: number;
  /** Background for `bg`: a hex colour or "transparent". The API defaults to white. */
  fill?: string;
  /** Sent as `Idempotency-Key`, unchanged on every retry. Defaults to a new UUID per call. */
  idempotencyKey?: string;
}

export interface ProcessedImage {
  /** Signed link, valid for 7 days. Anyone who has it can fetch the file. */
  url: string;
  op: string;
  format: string;
  creditsCharged: number;
  creditsRemaining: number;
  bytesAfter: number;
  /** Null for the free convert operations, which do not report it. */
  bytesBefore: number | null;
}

export interface BatchItem extends Omit<ProcessOptions, "signal"> {
  image: ImageInput;
}

export interface BatchOptions extends RequestOptions {
  /** Default 4. The API allows 60 process calls a minute per IP address. */
  concurrency?: number;
}

export type BatchOutcome = { ok: true; value: ProcessedImage } | { ok: false; error: unknown };

export interface CreditPack {
  id: string;
  label: string;
  credits: number;
  price: number;
}

export interface Rate {
  op: string;
  cost: number;
  note: string;
}

export interface KeyStatus {
  plan: string;
  creditsRemaining: number;
  packs: CreditPack[];
}

export interface Account {
  plan: string;
  creditsRemaining: number;
  creditLimit: number;
  canOptimize: boolean;
}

export interface Pricing {
  currency: string;
  packs: CreditPack[];
  rates: Rate[];
}
