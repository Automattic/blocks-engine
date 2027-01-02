import { launchHeadlessChrome } from '../Support/headless-chrome.mjs';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const directory = mkdtempSync(join(tmpdir(), 'device-variant-properties-'));
let browser;
try {
    const artifact = join(directory, 'fixture.json');
    execFileSync('php', [fileURLToPath(new URL('../contract/device-variant-custom-properties.php', import.meta.url))], {
        env: { ...process.env, DEVICE_VARIANT_PROPERTIES_ARTIFACT: artifact },
    });
    const fixture = JSON.parse(readFileSync(artifact, 'utf8'));
    browser = await launchHeadlessChrome(chromium);
    const page = await browser.newPage();
    const read = async (html, width) => {
        await page.setViewportSize({ width, height: 800 });
        await page.setContent(html);
        return page.evaluate(() => Object.fromEntries(['phone', 'desk'].map(id => {
            const box = document.getElementById(id), text = getComputedStyle(box.querySelector('p')), own = getComputedStyle(box);
            return [id, { size: own.getPropertyValue('--size').trim(), gap: own.getPropertyValue('--gap').trim(), maxWidth: text.maxWidth, marginTop: text.marginTop, letterSpacing: text.letterSpacing }];
        })));
    };
    for (const width of [1280, 390]) {
        const source = await read(fixture.source, width);
        // The attribute beats classes and ids, and loses to an important rule.
        assert.deepEqual([source.desk.maxWidth, source.phone.maxWidth, source.desk.marginTop, source.desk.letterSpacing], ['940px', '320px', '3px', '4px'], `source at ${width}px`);
        assert.deepEqual(await read(fixture.native, width), source, `Groups at ${width}px`);
    }
} finally {
    await browser?.close();
    rmSync(directory, { recursive: true, force: true });
}
console.log('Device variant custom property browser contract passed.');
