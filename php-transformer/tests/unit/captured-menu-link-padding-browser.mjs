import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdtempSync, readFileSync, rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const temp = mkdtempSync(join(tmpdir(), 'captured-menu-'));
let fixture;
try {
    const path = join(temp, 'fixture.json');
    execFileSync('php', [fileURLToPath(new URL('./captured-menu-link-padding.php', import.meta.url)), path]);
    fixture = JSON.parse(readFileSync(path, 'utf8'));
} finally {
    rmSync(temp, {recursive: true, force: true});
}
const browser = await chromium.launch({executablePath: process.env.CHROME_PATH || '/usr/bin/google-chrome', args: ['--no-sandbox']});
try {
    const page = await browser.newPage();
    const boxes = async html => {
        await page.setContent(html);
        return page.locator('header, .brand, header nav a').evaluateAll(elements => elements.map(element => {
            const {x, y, width, height} = element.getBoundingClientRect();
            return {x, y, width, height};
        }));
    };
    for (const width of [390, 1280]) {
        await page.setViewportSize({width, height: 800});
        const source = await boxes(fixture.source);
        const candidate = await boxes(fixture.candidate);
        assert.equal(source.length, 5);
        assert.equal(candidate.length, source.length);
        for (const [index, box] of source.entries()) {
            for (const [axis, value] of Object.entries(box)) {
                assert.ok(Math.abs(candidate[index][axis] - value) <= 1,
                    `${width}px: box ${index} ${axis} expected ${value}, got ${candidate[index][axis]}`);
            }
        }
    }
} finally {
    await browser.close();
}
