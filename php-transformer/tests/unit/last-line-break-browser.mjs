// Dropping the last break of a text must not move the published page: every
// case of last-line-break.php is as tall after the conversion as its source.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdtempSync, readFileSync, rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const dir = mkdtempSync(join(tmpdir(), 'last-line-break-'));
const browser = await chromium.launch({headless: true});
try {
    const file = join(dir, 'cases.json');
    execFileSync('php', [fileURLToPath(new URL('./last-line-break.php', import.meta.url)), file]);
    const {cases} = JSON.parse(readFileSync(file, 'utf8'));
    const page = await browser.newPage({viewport: {width: 800, height: 600}});
    const height = async (css, html) => {
        await page.setContent(`<!doctype html><style>${css}</style><main style="display:flow-root">${html}</main>`);
        await page.evaluate(() => Promise.all([...document.images].map(image => image.decode())));
        return page.locator('main').evaluate(main => main.getBoundingClientRect().height);
    };
    const moved = [];
    for (const [name, {source, css, markup, converted}] of Object.entries(cases)) {
        const before = await height(css, source);
        const after = await height(converted, markup);
        console.log(JSON.stringify({name, before, after}));
        if (Math.abs(before - after) > 0.5) moved.push(`${name}: ${before} became ${after}`);
    }
    assert.deepEqual(moved, []);
} finally {
    await browser.close();
    rmSync(dir, {recursive: true, force: true});
}
