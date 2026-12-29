import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');

// The saved blocks with their dialog shells, the button as the theme's own
// render filter publishes it, and the theme's dialog script.
const pages = JSON.parse(execFileSync('php', ['-r', `
require $argv[1] . '/vendor/autoload.php';
require $argv[1] . '/tests/fixtures/render-core-dialogs.php';
// The parts of the WordPress HTML API the render filter uses.
class WP_HTML_Tag_Processor {
    private $dom; private $tag;
    public function __construct($html) { $this->dom = new DOMDocument(); @$this->dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>'); }
    public function next_tag($query = array()) {
        foreach ($this->dom->getElementsByTagName('body')->item(0)->getElementsByTagName('*') as $tag) {
            if (isset($query['class_name']) && !in_array($query['class_name'], explode(' ', $tag->getAttribute('class')), true)) continue;
            $this->tag = $tag;
            return true;
        }
        return false;
    }
    public function get_attribute($name) { return $this->tag->hasAttribute($name) ? $this->tag->getAttribute($name) : null; }
    public function set_attribute($name, $value) { $this->tag->setAttribute($name, true === $value ? '' : $value); }
    public function get_updated_html() { return $this->dom->saveHTML($this->dom->getElementsByTagName('body')->item(0)->firstElementChild); }
}
function add_filter($hook, $callback) { $GLOBALS['renderFilter'] = $callback; }
eval(Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\RenderMetadataPolicy::source() . Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\RuntimeAttributesRuntime::source());
$compile = require $argv[1] . '/tests/fixtures/captured-menu-trigger-label.php';
$definition = (new Automattic\\BlocksEngine\\PhpTransformer\\WordPress\\CapturedDialogBlockContract())->definition('custom/captured-dialog');
$pages = array();
foreach (array('swap' => '{"closed":"☰","opened":"×"}', 'plain' => null, 'malformed' => '{"closed":"☰","opened":["×"]}') as $name => $label) {
    $result = $compile($label);
    $blocks = preg_replace_callback('/<!-- wp:button (\\{.*?\\}) -->(.*?)<!-- \\/wp:button -->/s', static fn (array $match): string => ($GLOBALS['renderFilter'])(trim($match[2]), array('blockName' => 'core/button', 'attrs' => json_decode($match[1], true))), $result['serialized_blocks']);
    $css = '';
    foreach ($result['assets'] as $asset) if ('css' === ($asset['kind'] ?? '') && !str_contains($asset['path'], 'editor-')) $css .= $asset['content'];
    // WordPress renders the navigation; its links are what the panel holds.
    $blocks = preg_replace('/<!-- wp:navigation \\{.*?<!-- \\/wp:navigation -->/s', '<nav id="links" class="wp-block-navigation links"><a href="#work">Work</a><a href="#about">About</a></nav>', $blocks);
    $html = preg_replace('/<!--.*?-->/s', '', render_core_dialogs($blocks));
    $pages[$name] = array('html' => '<!doctype html><meta charset="utf-8"><style>' . $css . $definition['assets']['style.css'] . '</style>' . $html, 'script' => $definition['view_js']);
}
echo json_encode($pages);
`, fileURLToPath(new URL('../..', import.meta.url)).replace(/\/$/, '')], { encoding: 'utf8' }));

const browser = await chromium.launch();
try {
    for (const [name, resting, opened] of [['swap', '☰', '×'], ['swap', 'Site menu', 'Site menu'], ['plain', '☰', '☰'], ['malformed', '☰', '☰']]) {
        const tab = await browser.newPage({ viewport: { width: 390, height: 800 } });
        await tab.setContent(pages[name].html);
        const button = tab.locator('#toggle button');
        // An owner's own label is not the observed one, so it stays as written.
        if ('Site menu' === resting) await button.evaluate((element) => { element.textContent = 'Site menu'; });
        await tab.addScriptTag({ content: pages[name].script });
        const read = async () => [(await button.textContent()).trim(), await button.getAttribute('aria-expanded'), await button.getAttribute('aria-label')];
        const accessible = 'plain' === name ? null : 'Menu';
        assert.deepEqual(await read(), [resting, 'false', accessible], `${name}: resting`);
        for (const close of ['button', 'escape', 'link', 'button']) {
            await button.click();
            assert.deepEqual(await read(), [opened, 'true', accessible], `${name}: open`);
            if ('button' === close) await button.click();
            else if ('escape' === close) await tab.keyboard.press('Escape');
            else await tab.locator('#links a[href="#about"]').click();
            await tab.waitForFunction(() => document.querySelector('#toggle button').getAttribute('aria-expanded') === 'false');
            await tab.waitForTimeout(50);
            assert.deepEqual(await read(), [resting, 'false', accessible], `${name}: closed by ${close}`);
        }
        await tab.close();
    }
} finally {
    await browser.close();
}
console.log('OK: captured-menu-trigger-label-browser passed');
