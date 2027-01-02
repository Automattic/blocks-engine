// Runs the tests of a list, several at once, and prints each one's output when
// it ends, so a failure reads as if the test had run alone.
// Usage: node tests/run-browser-tests.mjs <list> [<list> ...]
// Lines run at the same time. Tests on one line run in order, up to the first
// that fails: a browser test can read a page that a PHP test before it writes.
// `name` is tests/unit/name-browser.mjs, `name.php` is tests/unit/name.php, and
// a path such as `contract/name-browser.mjs` is taken from tests/.
// BROWSER_TESTS_AT_ONCE sets how many lines run together (default: one per core).
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const fileOf = (name) => path.join('tests', name.includes('/') ? name : name.endsWith('.php') ? `unit/${name}` : `unit/${name}-browser.mjs`);
const lines = process.argv.slice(2).flatMap((list) => fs.readFileSync(list, 'utf8').split('\n').map((line) => line.split(/\s+/).filter(Boolean)).filter((line) => line.length))
    .map((line) => line.map((name) => ({ name, file: fileOf(name) })));
const tests = lines.flat();
if (!tests.length) throw new Error('No tests listed');
const missing = tests.filter(({ file }) => !fs.existsSync(path.join(root, file)));
if (missing.length) throw new Error(`Listed tests do not exist: ${missing.map(({ file }) => file).join(', ')}`);

const env = { PLAYWRIGHT_MODULE: path.join(root, 'tools/visual-parity/node_modules/playwright/index.mjs'), ...process.env };
const run = ({ name, file }) => new Promise((resolve) => {
    const started = Date.now(), output = [];
    const child = spawn(file.endsWith('.php') ? 'php' : process.execPath, [file], { cwd: root, env, stdio: ['ignore', 'pipe', 'pipe'] });
    child.stdout.on('data', (data) => output.push(data));
    child.stderr.on('data', (data) => output.push(data));
    child.on('error', (error) => output.push(Buffer.from(`${error.message}\n`)));
    child.on('close', (code, signal) => {
        const passed = code === 0, seconds = ((Date.now() - started) / 1000).toFixed(1);
        console.log(`${passed ? 'ok' : 'FAILED'} ${name} (${seconds}s)`);
        const text = Buffer.concat(output).toString().trimEnd();
        if (text) console.log(text.replace(/^/gm, '    '));
        if (!passed) console.log(`::error::${name} failed${signal ? ` (${signal})` : ''}`);
        resolve(passed);
    });
});

const queue = [...lines], failed = [], skipped = [];
await Promise.all(Array.from({ length: Number(process.env.BROWSER_TESTS_AT_ONCE) || os.availableParallelism() }, async () => {
    while (queue.length) {
        const line = queue.shift();
        for (const [at, test] of line.entries()) {
            if (await run(test)) continue;
            failed.push(test.name);
            skipped.push(...line.slice(at + 1).map(({ name }) => name));
            break;
        }
    }
}));
console.log(`\n${tests.length - failed.length - skipped.length} of ${tests.length} passed`);
if (skipped.length) console.log(`Not run, after a failure on their line: ${skipped.join(', ')}`);
if (failed.length) { console.log(`Failed: ${failed.join(', ')}`); process.exitCode = 1; }
