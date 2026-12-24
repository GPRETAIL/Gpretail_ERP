// Copies Node.js into the desktop app's build folder. The print connector runs on it, so a counter PC needs no Node.js.
//
//   node desktop/scripts/prepare-runtime.mjs <folder of the unzipped node-v...-win-x64.zip from nodejs.org>
//
// Only the version named below is accepted: node.exe must match the SHA-256 that nodejs.org publishes for it.
// To move to a newer Node.js, change both lines together from https://nodejs.org/dist/<version>/SHASUMS256.txt
// (the line "win-x64/node.exe") and run the connector's tests with that version.
import { createHash } from "node:crypto";
import { copyFileSync, existsSync, mkdirSync, readFileSync, statSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const VERSION = "v24.24.0";
const NODE_EXE_SHA256 = "48d1892809ac34d21aed7b21b3fbf6d6a4273b34a6637215e02f2d8fcefcb38e";

const stop = (message) => {
  console.error(message);
  process.exit(1);
};

const folder = process.argv[2];
if (!folder) stop(`Name the folder of the unzipped https://nodejs.org/dist/${VERSION}/node-${VERSION}-win-x64.zip`);
const exe = path.join(folder, "node.exe");
const licence = path.join(folder, "LICENSE");
for (const file of [exe, licence]) if (!existsSync(file)) stop(`Not found: ${file}\nUse the zip file, not the installer: only the zip has Node's LICENSE file, which must be shipped with it.`);

const sha256 = createHash("sha256").update(readFileSync(exe)).digest("hex");
if (sha256 !== NODE_EXE_SHA256) stop(`This node.exe is not Node.js ${VERSION} for Windows x64.\nExpected SHA-256 ${NODE_EXE_SHA256}\nFound            ${sha256}`);

const tauri = path.join(path.dirname(fileURLToPath(import.meta.url)), "..", "src-tauri");
const copies = [
  // Tauri asks for the build target in the file name and leaves it out when it installs the file.
  [exe, path.join(tauri, "binaries", "vynerix-print-runtime-x86_64-pc-windows-msvc.exe")],
  [licence, path.join(tauri, "licences", "node.txt")],
];
for (const [from, to] of copies) {
  mkdirSync(path.dirname(to), { recursive: true });
  copyFileSync(from, to);
  console.log(`${to} (${(statSync(to).size / 1048576).toFixed(1)} MB)`);
}
