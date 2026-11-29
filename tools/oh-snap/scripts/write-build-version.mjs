import { readFile, writeFile } from 'node:fs/promises';

const configFile = new URL('../src-tauri/tauri.conf.json', import.meta.url);
const output = new URL('../src-tauri/target/release/version.txt', import.meta.url);
const { version } = JSON.parse(await readFile(configFile, 'utf8'));

if (!/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/.test(version)) {
  throw new Error('OH SNAP needs a valid Tauri package version.');
}

await writeFile(output, version + '\n', 'utf8');

// ===== SNAPSMACK EOF =====
