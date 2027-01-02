import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const fixture = JSON.parse(execFileSync('php', ['-r', String.raw`
require 'vendor/autoload.php';
$fixture = require 'tests/fixtures/portable-gallery-controls.php';
$r = (new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler())->compile($fixture['capture'])->toArray();
$carousel = array_values(array_filter($r['source_reports']['companion_plugin_payload']['blocks'], static fn(array $b): bool => 'authored-carousel' === $b['name']))[0];
$source = str_replace('<link rel="stylesheet" href="style.css">', '<style>' . $fixture['files']['files']['style.css'] . '</style>', $fixture['files']['files']['index.html']);
echo json_encode(array('source' => $source, 'markup' => $r['serialized_blocks'], 'view' => $carousel['view_js'], 'css' => $carousel['assets']['style.css'] . "\n" . $r['source_reports']['compiled_site']['theme']['static_css']), JSON_THROW_ON_ERROR);
`], { cwd: root, encoding: 'utf8' }));
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    for (const width of [390, 1280]) {
        const page = await browser.newPage({ viewport: { width, height: 800 }, reducedMotion: 'reduce' });
        const measure = () => page.locator('.exhibit[aria-roledescription]').evaluate(root => {
            const stage = root.getBoundingClientRect();
            const rect = element => {
                const box = element.getBoundingClientRect();
                return [box.x - stage.x, box.y - stage.y, box.width, box.height].map(Math.round);
            };
            return [stage.height, getComputedStyle(root).backgroundColor,
                ...Array.from(root.querySelectorAll('.frame h2')).filter(element => element.checkVisibility({ visibilityProperty: true })).map(rect),
                ...[...root.querySelectorAll('.pager button'), ...root.querySelectorAll('.steps button, .steps svg')].map(element => [
                    rect(element), getComputedStyle(element).backgroundColor,
                    getComputedStyle(element, '::after').backgroundColor, getComputedStyle(element, '::after').width,
                ])];
        });
        await page.setContent(fixture.source);
        const source = await measure();
        await page.setContent(`<!doctype html><style>body{margin:0}${fixture.css}</style>${fixture.markup}`);
        assert.deepEqual(await measure(), source, `resting stage and controls at ${width}px before hydration`);

        // Supply Interactivity API scope and wire the emitted directives to
        // their real generated callbacks; there is no WordPress test server.
        await page.evaluate(view => {
            const root = document.querySelector('.blocks-engine-authored-carousel');
            const context = JSON.parse(root.dataset.wpContext);
            let storeValue;
            let ref = root;
            Function('store', 'getContext', 'getElement', 'withScope', view.replace(/^import .*?;\s*/, ''))(
                (_name, value) => { storeValue = value; }, () => context, () => ({ ref }), callback => callback,
            );
            storeValue.callbacks.init();
            for (const button of root.querySelectorAll('[data-wp-on--click]')) {
                button.addEventListener('click', event => {
                    ref = button;
                    storeValue.actions[button.getAttribute('data-wp-on--click').split('.')[1]](event);
                });
            }
        }, fixture.view);
        const nextDot = page.getByRole('button', { name: 'Show slide 2' });
        const assertSelected = async () => {
            assert.equal(await page.locator('.frame[aria-hidden="false"] h2').textContent(), 'Second view');
            assert.equal(await nextDot.getAttribute('aria-pressed'), 'true');
            assert.equal(await page.getByRole('button', { name: 'Show slide 1' }).getAttribute('aria-pressed'), 'false');
            assert.equal(await nextDot.evaluate(dot => getComputedStyle(dot, '::after').width), '22px');
        };
        await nextDot.click();
        await assertSelected();
        await page.getByRole('button', { name: 'Show slide 1' }).click();
        await page.getByRole('button', { name: 'Next slide' }).click();
        await assertSelected();
        await page.close();
    }
} finally {
    await browser.close();
}
console.log('Portable gallery preserves stage and controls, and pages both ways');
