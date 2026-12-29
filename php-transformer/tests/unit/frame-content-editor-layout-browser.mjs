// A page layout moved into the template keeps Post Content inside it. The front
// end renders that block without its element; the editor cannot, and the element
// became the layout's only item, so its columns stacked in the first track.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const php = String.raw`
require $argv[1] . '/vendor/autoload.php';
$layout = stream_get_contents(STDIN);
$page = static fn(string $title, string $main): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="style.css"></head><body><header><a href="index.html">Acme</a><nav><a href="index.html">Home</a><a href="visit.html">Visit</a></nav></header>' . $main . '<footer><p>Footer</p></footer></body></html>';
$plan = (new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'style.css' => 'body{margin:0}.layout{' . $layout . '}.copy,.card{min-width:0}',
    'index.html' => $page('Home', '<main><section><h1>Home</h1><p>Welcome</p></section></main>'),
    'visit.html' => $page('Visit', '<main class="layout"><section class="copy"><h1>Visit us</h1><p>Open daily.</p></section><section class="card"><h2>Hours</h2><p>Nine to five.</p></section></main>'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$writes = array_map(static fn(array $write): string => (string) ($write['payload']['data'] ?? ''), array_column($plan['writes'], null, 'target_path'));
$visit = array_column($plan['pages'], null, 'source_path')['visit.html'];
foreach ($plan['templates'] as $template) if (str_contains($template['canonical_block_markup'], 'class="wp-block-group layout')) $frame = $template['canonical_block_markup'];
// The editor's inline rules, as the generated theme registers them.
preg_match_all('/:root \.editor-styles-wrapper [^{}]*\{[^{}]*\}/', $writes['functions.php'], $rules);
echo json_encode(array('css' => implode("\n", array_filter($writes, static fn(string $path): bool => str_ends_with($path, '.css'), ARRAY_FILTER_USE_KEY)), 'editorCss' => implode("\n", $rules[0]), 'frame' => $frame ?? '', 'content' => $visit['canonical_block_markup']));
`;

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1200, height: 800 } });
    for (const layout of ['display:grid;grid-template-columns:3fr 2fr;gap:40px', 'display:flex;gap:40px']) {
        const plan = JSON.parse(execFileSync('php', ['-r', php, root], { input: layout, encoding: 'utf8' }));
        const slot = /<!-- wp:post-content (\{.*?\}) \/-->/.exec(plan.frame);
        assert.ok(slot, `${layout}: the template holds the layout around Post Content`);
        const boxes = async (content, css) => {
            await page.setContent(`<style>${css}</style><div class="editor-styles-wrapper">${plan.frame.replace(slot[0], () => content)}</div>`);
            return page.evaluate(() => ['.copy', '.card'].map(selector => {
                const { x, y, width } = document.querySelector(selector).getBoundingClientRect();
                return [x, y, width].map(Math.round);
            }));
        };
        const frontEnd = await boxes(plan.content, plan.css);
        assert.ok(frontEnd[1][0] > frontEnd[0][0], `${layout}: the front end shows two columns`);
        const element = `<div class="wp-block-post-content entry-content ${JSON.parse(slot[1]).className}">${plan.content}</div>`;
        assert.deepEqual(await boxes(element, `${plan.css}\n${plan.editorCss}`), frontEnd, `${layout}: the editor keeps the front-end columns`);
        // Playwright only clicks an element that receives the pointer.
        await page.locator('.card p').click();
    }
    console.log('frame content editor layout browser passed');
} finally {
    await browser.close();
}
