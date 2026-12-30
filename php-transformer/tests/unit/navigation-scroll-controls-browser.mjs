import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');

// The view script the generated theme enqueues.
const script = execFileSync('php', ['-r', `
    require $argv[1];
    function add_filter() {}
    function add_action($hook, $callback) { $callback(); }
    function wp_register_script() {}
    function wp_enqueue_script() {}
    function wp_add_inline_script($handle, $script) { echo $script; }
    eval(Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\NavigationScrollControlsRuntime::source());
`, fileURLToPath(new URL('../../vendor/autoload.php', import.meta.url))], { encoding: 'utf8' });

const link = (current) => `<a class="wp-block-navigation-item__content"${current ? ' aria-current="page"' : ''} href="#">Page</a>`;
// Five 100px items in a 300px view: the row scrolls 200px. Controls are 30px.
const strip = (current, { dir = 'ltr', marker = 'aria', submenu = false, width = 100 } = {}) => `<style>
    body{margin:0}.above{height:900px}.strip{width:300px;overflow-x:auto;scroll-behavior:smooth}
    nav,nav ul{display:flex;min-width:fit-content;margin:0;padding:0;list-style:none}
    li{flex:none;width:${width}px}li ul{display:none}
    .blocks-engine-navigation-scroll-control{position:sticky;display:flex;flex:none;width:0}
    .blocks-engine-navigation-scroll-control[hidden]{display:none}
    .is-back{left:0}.is-forward{right:0;justify-content:flex-end}button{flex:none;width:30px;border:0;padding:0}
</style><div class="above"></div><div class="strip" dir="${dir}"><nav class="wp-block-navigation"><ul class="wp-block-navigation__container">${[0, 1, 2, 3, 4].map((index) => {
    const own = index === current && !submenu;
    const nested = submenu && index === current ? `<ul class="wp-block-navigation__submenu-container"><li class="wp-block-navigation-item">${link(true)}</li></ul>` : '';
    return `<li class="wp-block-navigation-item${own && marker === 'class' ? ' current-menu-item' : ''}">${link(own && marker === 'aria')}${nested}</li>`;
}).join('')}</ul>${[['back', -1], ['forward', 1]].map(([name, direction]) => `<span class="blocks-engine-navigation-scroll-control is-${name}" data-direction="${direction}" hidden><button type="button"></button></span>`).join('')}</nav></div>`;

const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 600, height: 500 } });
    const state = () => page.evaluate(() => ({
        left: document.querySelector('.strip').scrollLeft,
        controls: [...document.querySelectorAll('[data-direction]')].map((control) => !control.hidden),
        page: window.scrollY,
    }));
    const cases = [
        ['no current item stays at rest', [-1], 0, [false, true]],
        ['an item in view at rest stays there', [2], 0, [false, true]],
        ['an item out of view starts past the back control', [3], 270, [true, true], 500],
        ['the last item is clamped to the end', [4], 200, [true, false]],
        ['a fractional start rounds to the nearest pixel', [3, { width: 100.2 }], 271, [true, true], 500],
        ['the current class alone marks the item', [4, { marker: 'class' }], 200, [true, false]],
        ['a current submenu link brings its top-level item', [4, { submenu: true }], 200, [true, false]],
        ['a right-to-left row mirrors', [4, { dir: 'rtl' }], -200, [false, true]],
    ];
    for (const [name, args, left, controls, last] of cases) {
        await page.setContent(strip(...args));
        if (last) await page.addStyleTag({ content: `li:last-child{width:${last}px}` });
        await page.addScriptTag({ content: script });
        // Read at once: the row must not animate there.
        assert.deepEqual(await state(), { left, controls, page: 0 }, name);
    }
    // A later layout change keeps the item placed, until the visitor scrolls.
    await page.setContent(strip(4));
    await page.addScriptTag({ content: script });
    const resize = async (width) => {
        await page.locator('.strip').evaluate((el, value) => { el.style.width = value; }, `${width}px`);
        await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
    };
    await resize(280);
    assert.equal((await state()).left, 220, 'an item first clamped to the end follows the end as the range grows');
    await resize(500);
    await resize(250);
    assert.equal((await state()).left, 250, 'a narrower view shows the item again');
    await page.locator('.strip').evaluate((el) => el.scrollTo({ left: 50, behavior: 'instant' }));
    await resize(300);
    assert.equal((await state()).left, 50, 'a menu the visitor scrolled is left alone');
    console.log('A scrolling menu opens on the current page\'s item.');
} finally {
    await browser.close();
}
