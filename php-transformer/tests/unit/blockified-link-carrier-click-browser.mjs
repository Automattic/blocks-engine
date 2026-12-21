// A breadcrumb's text-only "Home" link that is a direct item of a flex <div>
// row imports as a synthetic paragraph around a link the parent blockified
// (blocks-engine-synthetic-anchor-block-display). The paragraph was
// display:contents and only the link had a box. The editor makes links
// click-through, and a contentOnly lock makes the groups around the paragraph
// click-through too, so a click on "Home" fell through the boxless paragraph
// to the page's main group: the text could not be selected or edited. The
// paragraph now keeps a block box, which is the box the flex row gives its
// item anyway, so the front end lays out as before and a click on the text
// reaches the paragraph.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const style = '*{box-sizing:border-box;margin:0}a{color:#165525;text-underline-offset:.23em}a:focus-visible{outline:3px solid #187c36}'
    + '.crumbs{display:flex;gap:.55rem;align-items:center;font-size:14px}.crumbs a{font-weight:750}';
const markup = '<main><div class="crumbs"><a href="/">Home</a> <span aria-hidden="true">/</span> <span>Agenda</span></div><p>Body text.</p></main>';
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: `<style>${style}</style>${markup}`, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css');
const editorCss = css.filter(asset => asset.stylesheet_target !== 'frontend').map(asset => asset.content).join('\n');
const frontEndCss = css.filter(asset => asset.stylesheet_target !== 'editor').map(asset => asset.content).join('\n');
const linkInteractionCss = execFileSync('php', ['-r', 'require $argv[1]."/vendor/autoload.php"; echo Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\ThemeBootstrap::EDITOR_LINK_INTERACTION_CSS;', root], { encoding: 'utf8' });
assert.match(result.serialized_blocks, /<p class="[^"]*blocks-engine-synthetic-anchor-block-display[^"]*"[^>]*><a href="\/">Home<\/a><\/p>/, 'the breadcrumb link imports as a blockified-link synthetic paragraph');

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    // Where each phrase of the row sits, and how tall the row is.
    const textRect = async () => page.evaluate(() => {
        const row = document.querySelector('main > div');
        const walker = document.createTreeWalker(row, NodeFilter.SHOW_TEXT);
        const rects = [];
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            if (!node.textContent.trim()) continue;
            const range = document.createRange();
            range.selectNodeContents(node);
            const rect = range.getBoundingClientRect();
            rects.push([node.textContent, rect.x, rect.y, rect.width, rect.height]);
        }
        return rects.concat([['row', row.getBoundingClientRect().height]]);
    });
    // Front end: the row lays out like the source.
    await page.setContent(`<style>${style}</style>${markup}`);
    const sourceText = await textRect();
    await page.setContent(`<style>${frontEndCss}</style>${result.serialized_blocks}`);
    assert.deepEqual(await textRect(), sourceText, 'the row keeps its source layout on the front end');
    // What a click at the middle of the link's text lands on.
    const hit = () => page.evaluate(() => {
        const range = document.createRange();
        range.selectNodeContents(document.querySelector('main a'));
        const rect = range.getBoundingClientRect();
        const node = document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2);
        return { link: node?.closest('a')?.getAttribute('href'), paragraph: node?.closest('p')?.className, tag: node?.tagName };
    });
    assert.equal((await hit()).link, '/', 'the front-end link stays clickable');

    // Editor: core's block list rules (wp-includes/css/dist/block-editor/content.css),
    // with the contentOnly-locked groups disabled, the paragraph an editable
    // block, and the theme bootstrap's click-through links.
    const coreCss = '.block-editor-block-list__layout .block-editor-block-list__block{pointer-events:auto}'
        + '.block-editor-block-list__layout .block-editor-block-list__block.is-editing-disabled{pointer-events:none}';
    const canvas = result.serialized_blocks
        .replace('<main class="', '<main class="block-editor-block-list__block is-editing-disabled ')
        .replace('<div class="', '<div class="block-editor-block-list__block is-editing-disabled ')
        .replace(/<p class="([^"]*blocks-engine-synthetic-anchor-block-display)/, '<p contenteditable="true" class="block-editor-block-list__block $1');
    await page.setContent(`<style>${editorCss}</style><style>${coreCss}${linkInteractionCss}</style><div class="editor-styles-wrapper block-editor-block-list__layout">${canvas}</div>`);
    assert.deepEqual(await textRect(), sourceText, 'the canvas keeps the front-end layout');
    const target = await hit();
    assert.match(String(target.paragraph), /blocks-engine-synthetic-anchor-block-display/, `a click on the link text reaches its paragraph, not ${target.tag}`);
    console.log('blockified link carrier click browser passed');
} finally {
    await browser.close();
}
