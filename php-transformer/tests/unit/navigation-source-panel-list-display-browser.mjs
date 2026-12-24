// Each menu kept in its source panel puts its links where the source does.
// Generate with: php tests/contract/navigation-source-panel-list-display.php /tmp/list-display.json
import fs from 'node:fs';
import assert from 'node:assert/strict';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const cases = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH || '/usr/bin/google-chrome', args: ['--no-sandbox'] });
const failures = [];
try {
    const page = await browser.newPage();
    // Boxes are relative to the panel, whose own place is not under test.
    const boxes = async html => {
        await page.setContent(html);
        return page.evaluate(() => {
            const panel = document.getElementById('drawer');
            panel.hidden = false;
            const origin = panel.getBoundingClientRect();
            return [...panel.querySelectorAll('a')].map(link => {
                const box = link.getBoundingClientRect();
                return [box.x - origin.x, box.y - origin.y, box.width, box.height].map(Math.round);
            });
        });
    };
    for (const [name, { source, native, css }] of Object.entries(cases)) {
        for (const width of [390, 700, 991, 992, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            const expected = await boxes(source);
            const actual = await boxes(`<!doctype html><style>${css}</style>${native}`);
            assert.equal(expected.length, 3);
            try {
                assert.deepEqual(actual, expected);
            } catch {
                failures.push(`${name} at ${width}px: source ${JSON.stringify(expected)}, import ${JSON.stringify(actual)}`);
            }
        }
    }
} finally {
    await browser.close();
}
assert.deepEqual(failures, []);
console.log('Source panel list display browser check passed');
