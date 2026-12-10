// Carrier paragraphs the front end keeps boxless (`display:contents`) could
// not be edited: in the editor such a paragraph is the RichText root, and an
// element with no box cannot take focus, so a click on its text selected the
// group around it and typing went nowhere (#8183). The editor's links are
// click-through, so hover cannot give such a carrier a box either. Links that
// wrap other elements, a link that is a flex item with its own margin and
// `order`, and a layout-owning link in a positioned header over a full-bleed
// background image (where the click fell through to the image) were all still
// boxless. In the canvas each now takes a block box, which takes the link's
// item placement, so a click and a keystroke land in the paragraph and the
// canvas keeps the front-end layout. A non-link inline layout carrier keeps
// its hover box (#8338). The front end is unchanged.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const style = 'body{font:16px/1.5 sans-serif}a{color:#165525}'
    + '.hero-link{display:grid;grid-template-columns:1fr 1fr;gap:16px;text-decoration:none}'
    + '.meta span{display:block;font-size:12px}.meta strong{display:block;font-size:20px}'
    + '.byline{display:flex;gap:12px}.byline strong{display:block;margin-bottom:4px}.byline span{display:block}'
    + '.entry{display:flex;flex-direction:column}.more{display:block;margin-top:20px;text-decoration:none;order:4;align-self:flex-start}'
    + '.cover{position:relative;isolation:isolate;min-height:600px;display:flex;flex-direction:column}'
    + '.cover-photo{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;z-index:0;pointer-events:none}'
    + '.topbar{position:relative;z-index:3;display:flex;justify-content:space-between;align-items:flex-start;height:64px}'
    + '.lockup{position:relative;display:inline-block;text-decoration:none;line-height:1;padding-bottom:18px}'
    + '.lockup-main{display:block;font-size:40px;font-weight:900}.lockup-over{position:absolute;left:34%;top:48%;display:block}';
const markup = '<main>'
    + '<a class="hero-link" href="/video/"><div class="meta"><span>Start here · Topic</span><strong>Post A title</strong></div><div class="note"><b>Video and article</b><span>Watch the explanation first.</span></div></a>'
    + '<div class="byline"><div class="avatar">AB</div><div><strong>Author Name</strong><span>Role line.</span></div></div>'
    + '<article class="entry"><h2>Post B</h2><a class="more" href="/post-b/">Read More</a><p>Excerpt.</p></article>'
    + '<section class="cover"><img class="cover-photo" src="photo.jpg" alt="" width="1600" height="900"><div class="topbar"><a class="lockup" href="/"><span class="lockup-main">LOCKUP</span><span class="lockup-over">tagline</span></a><a href="/contact/">Contact</a></div><h2>Cover heading</h2></section>'
    + '</main>';
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: `<style>${style}</style>${markup}`, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css');
const editorCss = css.filter(asset => asset.stylesheet_target !== 'frontend').map(asset => asset.content).join('\n');
const frontEndCss = css.filter(asset => asset.stylesheet_target !== 'editor').map(asset => asset.content).join('\n');
const linkInteractionCss = execFileSync('php', ['-r', 'require $argv[1]."/vendor/autoload.php"; echo Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\ThemeBootstrap::EDITOR_LINK_INTERACTION_CSS;', root], { encoding: 'utf8' });
const carriers = ['Start here · Topic', 'Post A title', 'Author Name', 'Read More', 'LOCKUPtagline'];

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const textRects = () => page.evaluate(() => {
        const walker = document.createTreeWalker(document.querySelector('main'), NodeFilter.SHOW_TEXT);
        const rects = [];
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            if (!node.textContent.trim()) continue;
            const range = document.createRange();
            range.selectNodeContents(node);
            const rect = range.getBoundingClientRect();
            rects.push([node.textContent, rect.x, rect.y, rect.width, rect.height]);
        }
        return rects;
    });
    const paragraph = async text => {
        await page.evaluate(text => {
            document.querySelector('[data-carrier]')?.removeAttribute('data-carrier');
            [...document.querySelectorAll('p')].find(node => node.textContent.trim() === text)?.setAttribute('data-carrier', '');
        }, text);
        return page.locator('p[data-carrier]');
    };

    // Front end: the carriers stay boxless.
    await page.setContent(`<style>${frontEndCss}</style>${result.serialized_blocks}`);
    for (const text of carriers) {
        assert.equal(await (await paragraph(text)).evaluate(node => getComputedStyle(node).display), 'contents', `the front-end "${text}" carrier stays boxless`);
    }
    const frontEnd = await textRects();

    // Editor canvas: every paragraph is a contenteditable RichText root, and
    // the theme bootstrap makes links click-through.
    const canvas = result.serialized_blocks.replace(/<p( |>)/g, '<p contenteditable="true"$1');
    const load = () => page.setContent(`<style>${editorCss}</style><style>${linkInteractionCss}</style><div class="editor-styles-wrapper">${canvas}</div>`);
    await load();
    assert.deepEqual(await textRects(), frontEnd, 'the canvas keeps the front-end layout');
    for (const text of carriers) {
        await load();
        const target = await paragraph(text);
        const point = await target.evaluate(node => {
            const range = document.createRange();
            range.selectNodeContents(node);
            const rect = range.getClientRects()[0];
            return { x: rect.x + Math.min(rect.width / 2, 20), y: rect.y + rect.height / 2 };
        });
        await page.mouse.click(point.x, point.y);
        await page.keyboard.type('Q');
        assert.ok(await target.evaluate(node => document.activeElement === node && node.textContent.includes('Q')), `a click and a keystroke on "${text}" land in its paragraph`);
    }
    console.log('boxless carrier editor click browser passed');
} finally {
    await browser.close();
}
