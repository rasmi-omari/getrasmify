// RASMIFY_API_KEY=... node batch.mjs photos/*.png
import { readFile, writeFile } from "node:fs/promises";
import { Rasmify } from "getrasmify";

const files = process.argv.slice(2);
const rasmify = new Rasmify({ apiKey: process.env.RASMIFY_API_KEY });

async function* items() {
  for (const file of files) yield { image: await readFile(file), op: "webp", quality: 80 };
}

const outcomes = await rasmify.processMany(items(), { concurrency: 4 });
for (const [i, outcome] of outcomes.entries()) {
  if (outcome.ok) {
    await writeFile(`${files[i]}.webp`, await rasmify.download(outcome.value));
    console.log(files[i], `${outcome.value.bytesBefore} -> ${outcome.value.bytesAfter} bytes`);
  } else {
    console.error(files[i], outcome.error.message);
  }
}
