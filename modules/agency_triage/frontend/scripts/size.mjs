import { gzipSync } from 'node:zlib';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = dirname(fileURLToPath(import.meta.url));
const file = resolve(root, '../../dist/triage.js');
const raw = readFileSync(file);
const gzip = gzipSync(raw).byteLength;
const limit = 150 * 1024;
const kb = (gzip / 1024).toFixed(1);
console.log(`agency_triage island JS gzip: ${gzip} bytes (${kb} KB)`);
if (gzip > limit) {
  console.error(`Island JS exceeds ${limit} byte gzip budget.`);
  process.exit(1);
}
