export type ImageInput = Uint8Array | ArrayBuffer | Blob | URL | string;

const MAX_IMAGE_BYTES = 20 * 1024 * 1024;

function sniff(bytes: Uint8Array): string | undefined {
  const ascii = (from: number, to: number) => String.fromCharCode(...bytes.subarray(from, to));
  if (bytes[0] === 0x89 && ascii(1, 4) === "PNG") return "image/png";
  if (bytes[0] === 0xff && bytes[1] === 0xd8 && bytes[2] === 0xff) return "image/jpeg";
  if (ascii(0, 4) === "RIFF" && ascii(8, 12) === "WEBP") return "image/webp";
  if (ascii(0, 4) === "GIF8") return "image/gif";
  return undefined;
}

function toBase64(bytes: Uint8Array): string {
  let binary = "";
  // Spreading a whole image into fromCharCode overflows the call stack.
  for (let i = 0; i < bytes.length; i += 0x8000) {
    binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
  }
  return btoa(binary);
}

/** Returns what the API's `image` field takes: an http(s) URL or a base64 data URI. */
export async function encodeImage(input: ImageInput): Promise<string> {
  if (input instanceof URL || typeof input === "string") {
    const text = String(input);
    if (/^(https?:\/\/|data:image\/)/i.test(text)) return text;
    throw new TypeError("String images must be http(s) URLs or data URIs. Pass file contents as bytes.");
  }
  const bytes =
    input instanceof Uint8Array
      ? input
      : new Uint8Array(input instanceof ArrayBuffer ? input : await input.arrayBuffer());
  if (bytes.length > MAX_IMAGE_BYTES) {
    throw new RangeError(`Image is ${bytes.length} bytes; the API accepts up to ${MAX_IMAGE_BYTES}.`);
  }
  const type = sniff(bytes);
  if (!type) throw new TypeError("Unsupported image data. The API reads JPEG, PNG, WebP and GIF.");
  return `data:${type};base64,${toBase64(bytes)}`;
}

export function decodeDataUri(uri: string): Uint8Array {
  const binary = atob(uri.slice(uri.indexOf(",") + 1));
  return Uint8Array.from(binary, (char) => char.charCodeAt(0));
}
