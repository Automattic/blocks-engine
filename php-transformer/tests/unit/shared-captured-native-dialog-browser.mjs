import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const attr = value => JSON.stringify(value).replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;');
const panelClass = 'data-blocks-engine-capture-dialog';
// The capture uses a distinct key and a hidden envelope for each opened
// state of the same source dialog. The envelope's snapshots are both closed;
// only the trigger's panel state contains the populated native dialog.
const pair = (mode, label, link, action, face) => {
  const key = `data-blocks-engine-capture-dialog-${mode}`;
  const close = '<button class="closeBtn" aria-label="Close"';
  const root = '<dialog id="panel" aria-labelledby="panel-title"';
  const resting = `${root}>${close}>×</button><div class="contents"></div></dialog>`;
  const opened = `${root} data-mode="${mode}" open="" style="display: block !important; visibility: visible !important;">${close} data-blocks-engine-capture-dialog-close="${key}">×</button><div class="contents"><h2 id="panel-title">${label}</h2><a href="#${mode}">${link}</a><button data-open="contact">${action}</button></div></dialog>`;
  const snapshot = { html: resting, class: panelClass, style: null, hidden: true };
  return `<button data-open="${mode}" aria-label="${label}" data-blocks-engine-capture-disclosure-label="${label}" data-blocks-engine-capture-dialog-trigger="${key}" aria-controls="${key}" aria-expanded="false" aria-haspopup="dialog" data-blocks-engine-capture-dialog-panel-state="${attr({ html: opened, style: null, class: panelClass })}">${face}</button>
<div class="${panelClass}" role="dialog" aria-modal="true" hidden id="${key}" data-blocks-engine-capture-dialog-panel="${key}" data-blocks-engine-capture-existing-panel="${attr({ resting: snapshot, opened: snapshot })}">${resting.replace(`${close}>`, `${close} data-blocks-engine-capture-dialog-close="${key}">`)}</div>`;
};
const runtime = readFileSync(new URL('../fixtures/capture-disclosure-trigger-runtime.js', import.meta.url), 'utf8');
const source = `<!doctype html><html><head><style>header{display:flex;gap:12px}header>button{background:#dbe4e9;padding:8px 12px}dialog{width:230px}</style><script data-blocks-engine-capture-disclosure-runtime="true">${runtime}</script></head><body><header>${pair('menu', 'Menu', 'All pieces', 'Our story', '<svg class="i menu" aria-hidden="true" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M2 8h20M2 16h20"/></svg>')}${pair('saved', 'Saved pieces', 'Browse the shop', 'Clear saved', '<img width="100" height="72" style="width:100%" src="./chair.jpg" alt="Oak chair"><p>Saved pieces</p>')}</header><main><h1>Furniture</h1><p id="menu">Our collection</p><p id="saved">Visit the shop</p></main></body></html>`;
const { html, cardBlocks } = JSON.parse(execFileSync('php', ['-r', String.raw`
require 'vendor/autoload.php';
require 'tests/fixtures/render-core-dialogs.php';
$view = (new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler())->compile(array('files' => array('index.html' => stream_get_contents(STDIN))))->toWordPressSitePlanView();
$plan = $view['wordpress_site_plan'];
$contract = (new Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract())->definition('custom/captured-dialog');
$markup = '';
foreach (array('template_parts', 'pages') as $group) {
    $markup .= implode('', array_column($plan[$group], 'canonical_block_markup'));
}
$css = '';
foreach ($plan['assets'] as $asset) {
    if ('css' === ($asset['kind'] ?? '')) $css .= $asset['content'] ?? '';
}
$runtime = new Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime();
$card = static function (array $blocks) use (&$card): array {
    foreach ($blocks as $block) {
        if ('saved' === ($block['attrs']['metadata']['blocksEngineControlBox']['data-open'] ?? null)) {
            return array_merge(array($block['blockName']), array_column($block['innerBlocks'], 'blockName'));
        }
        $found = $card($block['innerBlocks'] ?? array());
        if (array() !== $found) return $found;
    }
    return array();
};
echo json_encode(array('cardBlocks' => $card($runtime->parseBlocks($markup)), 'html' => '<!doctype html><style>' . $contract['assets']['style.css'] . $css . '</style>' . render_core_dialogs($markup) . '<script>' . $contract['view_js'] . '</script>'), JSON_THROW_ON_ERROR);
`], { cwd: fileURLToPath(new URL('../..', import.meta.url)), input: source, encoding: 'utf8' }));
// This is the same kept-button tree as on trunk, before adding the binding.
assert.deepEqual(cardBlocks, ['core/group', 'core/image', 'core/paragraph']);

const browser = await chromium.launch();
try {
  const page = await browser.newPage({ viewport: { width: 390, height: 740 }, isMobile: true, hasTouch: true });
  const withViewport = markup => markup.replace('<!doctype html>', '<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">');
  const triggerLayout = () => page.locator('header button[data-open]').evaluateAll(nodes => nodes.map(node => {
    const { x, y, width, height } = node.getBoundingClientRect();
    const { backgroundColor, padding } = getComputedStyle(node);
    return { x, y, width, height, backgroundColor, padding };
  }));
  await page.setContent(withViewport(source));
  const sourceLayout = await triggerLayout();
  await page.setContent(withViewport(html));
  const popup = page.locator('dialog[open]');
  const open = async (mode, label, link, action) => {
    const trigger = page.locator(`header button[data-open="${mode}"]`);
    await trigger.tap({ timeout: 3000 });
    assert.equal(await popup.count(), 1, `${label} opens one native popup`);
    assert.equal(await popup.getByRole('heading', { name: label, exact: true }).isVisible(), true);
    assert.equal(await popup.getByRole('link', { name: link }).getAttribute('href'), `/#${mode}`);
    assert.equal(await popup.getByRole('button', { name: action }).isVisible(), true);
    return trigger;
  };
  const closed = async trigger => {
    assert.equal(await popup.count(), 0);
    await trigger.evaluate(node => new Promise((resolve, reject) => requestAnimationFrame(() => {
      if (document.activeElement === node) resolve();
      else reject(new Error('Focus did not return to the trigger'));
    })));
  };
  assert.equal(await popup.count(), 0);
  const menu = await open('menu', 'Menu', 'All pieces', 'Our story');
  await page.keyboard.press('Escape');
  await closed(menu);
  const saved = await open('saved', 'Saved pieces', 'Browse the shop', 'Clear saved');
  await popup.locator('.closeBtn button:visible, button.closeBtn:visible').tap({ timeout: 3000 });
  await closed(saved);
  await open('menu', 'Menu', 'All pieces', 'Our story');
  await page.touchscreen.tap(2, 2);
  await closed(menu);
  assert.deepEqual(await triggerLayout(), sourceLayout, 'the closed page keeps the author’s trigger placement and paint');
  console.log('Shared captured native dialog passed');
} finally {
  await browser.close();
}
