// A breadcrumb's text-only "Home" link is a flex item, so it folds into a
// boxless inline layout carrier paragraph around a boxless link. The editor
// makes links click-through, and a contentOnly lock makes the group around
// the paragraph click-through too, so a click on "Home" fell through the
// boxless paragraph to the page's main group: the text could not be selected
// or edited. The carrier now keeps an inline box, which the flex row
// blockifies into the same item, so the front end lays out as before and a
// click on the text reaches the paragraph.
//
// The link inside that carrier is the source link, with the author's
// presentation. Chrome paints text decoration only from a box, so a boxless
// (display:contents) link dropped the breadcrumb's underline (#8115). The
// front end must paint the row exactly as the source does.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const style = '.crumbs{display:flex;gap:8px 15px;font-size:14px;line-height:1.6}.crumbs a{color:inherit;text-decoration:underline}';
const markup = '<main><nav class="crumbs"><a href="/">Home</a><span>/</span><span>Agenda</span></nav><p>Body text.</p></main>';
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: `<style>${style}</style>${markup}`, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css');
const editorCss = css.filter(asset => asset.stylesheet_target !== 'frontend').map(asset => asset.content).join('\n');
const frontEndCss = css.filter(asset => asset.stylesheet_target !== 'editor').map(asset => asset.content).join('\n');
const linkInteractionCss = execFileSync('php', ['-r', 'require $argv[1]."/vendor/autoload.php"; echo Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\ThemeBootstrap::EDITOR_LINK_INTERACTION_CSS;', root], { encoding: 'utf8' });
assert.match(result.serialized_blocks, /<p class="blocks-engine-inline-layout-carrier[^"]*"><a href="\/">Home<\/a><\/p>/, 'the breadcrumb link folds into an inline layout carrier');

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    // Where each phrase of the row sits, and how tall the row is.
    const textRect = async () => page.evaluate(() => [...document.querySelectorAll('nav a, nav span, nav p:not(:has(a))')].map(node => {
        const range = document.createRange();
        range.selectNodeContents(node);
        const rect = range.getBoundingClientRect();
        return [node.textContent, rect.x, rect.y, rect.width, rect.height];
    }).concat([[ 'nav', document.querySelector('nav').getBoundingClientRect().height ]]));
    // Front end: the row lays out like the source.
    await page.setContent(`<style>${style}</style>${markup}`);
    const sourceText = await textRect();
    await page.setContent(`<style>${frontEndCss}</style>${result.serialized_blocks}`);
    assert.deepEqual(await textRect(), sourceText, 'the row keeps its source layout on the front end');
    // Paint: the author's underline on the link, pixel for pixel. The text
    // positions match, so any differing pixel is lost or moved decoration.
    const navShot = async () => page.locator('nav').screenshot();
    await page.setContent(`<style>${style}</style>${markup}`);
    const sourcePaint = await navShot();
    await page.setContent(`<style>${frontEndCss}</style>${result.serialized_blocks}`);
    const importPaint = await navShot();
    const linkDecoration = await page.evaluate(() => {
        const link = document.querySelector('nav a');
        return { display: getComputedStyle(link).display, line: getComputedStyle(link).textDecorationLine };
    });
    assert.notEqual(linkDecoration.display, 'contents', `the carrier's link keeps a box, so its ${linkDecoration.line} can paint`);
    assert.ok(sourcePaint.equals(importPaint), 'the row paints like the source, including the link underline');
    // What a click at the middle of the link's text lands on.
    const hit = () => page.evaluate(() => {
        const range = document.createRange();
        range.selectNodeContents(document.querySelector('nav a'));
        const rect = range.getBoundingClientRect();
        const node = document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2);
        return { link: node?.closest('a')?.getAttribute('href'), paragraph: node?.closest('p')?.className, tag: node?.tagName };
    });
    assert.equal((await hit()).link, '/', 'the front-end link stays clickable');

    // Editor: core's block list rules (wp-includes/css/dist/block-editor/content.css),
    // with the contentOnly-locked row disabled, the paragraph an editable
    // block, and the theme bootstrap's click-through links.
    const coreCss = '.block-editor-block-list__layout .block-editor-block-list__block{pointer-events:auto}'
        + '.block-editor-block-list__layout .block-editor-block-list__block.is-editing-disabled{pointer-events:none}';
    const canvas = result.serialized_blocks
        .replace('<main class="', '<main class="block-editor-block-list__block is-editing-disabled ')
        .replace('<nav class="', '<nav class="block-editor-block-list__block is-editing-disabled ')
        .replace('<p class="blocks-engine-inline-layout-carrier', '<p contenteditable="true" class="block-editor-block-list__block blocks-engine-inline-layout-carrier');
    await page.setContent(`<style>${editorCss}</style><style>${coreCss}${linkInteractionCss}</style><div class="editor-styles-wrapper block-editor-block-list__layout">${canvas}</div>`);
    assert.deepEqual(await textRect(), sourceText, 'the canvas keeps the front-end layout');
    const target = await hit();
    assert.match(String(target.paragraph), /blocks-engine-inline-layout-carrier/, `a click on the link text reaches its paragraph, not ${target.tag}`);
    console.log('text link layout carrier click browser passed');
} finally {
    await browser.close();
}
