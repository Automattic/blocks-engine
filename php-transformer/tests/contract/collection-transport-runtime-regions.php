<?php
declare(strict_types=1);

/**
 * Runtime regions that WooCommerce's Product Collection render prepends inside
 * the transparent collection transport stay out of the source grid while they
 * are empty, and still show once they carry a notice. Measured in Chromium.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryPresentation;

$wrappers = ListingQueryPresentation::COLLECTION_WRAPPERS;
$css = ListingQueryPresentation::collectionCss(
    array(array('type' => 'product_grids', 'payload' => array('entities' => array(array('collection_layout' => array('wrapper_classes' => $wrappers)))))),
    array()
);
if ('' === $css) throw new RuntimeException('A transported collection emits collection CSS.');

// The notices region as ProductCollection\Renderer::render_interactivity_notices_region()
// prints it (server render keeps the data-wp-each template; hydration drops it
// and leaves whitespace; a store notice renders a banner beside it).
$template = '<template data-wp-each--notice="state.notices" data-wp-each-key="context.notice.id"><div class="wc-block-components-notice-banner"><div class="wc-block-components-notice-banner__content"><span></span></div></div></template>';
$banner = '<div class="wc-block-components-notice-banner is-error" role="alert"><div class="wc-block-components-notice-banner__content"><span>Could not add to cart.</span></div></div>';
$render = static fn (string $notices): string => '<style>body{margin:0}.grid{display:grid;grid-template-columns:repeat(2,173px);gap:12px;width:358px}.card{height:100px}</style><style>' . $css . '</style>'
    . '<div class="grid"><div class="wp-block-woocommerce-product-collection ' . $wrappers['collection'] . '">'
    . "\t\t" . '<div data-wp-interactive="woocommerce/store-notices" class="wc-block-components-notices alignwide">' . $notices . '</div>'
    . '<ul class="wc-block-product-template ' . $wrappers['items'] . '">'
    . '<li class="wc-block-product ' . $wrappers['item'] . '"><div class="card">One</div></li>'
    . '<li class="wc-block-product ' . $wrappers['item'] . '"><div class="card">Two</div></li>'
    . '</ul></div></div>';

// Rows: notices region contents => [notices shown, first card cell, second card cell] as [x,y] in the grid.
$cases = array(
    'server render keeps only the each template' => array("\n\t\t\t" . $template . "\n\t\t", false, array(0, 0), array(185, 0)),
    'hydrated region holds only whitespace' => array("\n\t\t\t\n\t\t", false, array(0, 0), array(185, 0)),
    'rendered store notice still shows' => array("\n\t\t\t" . $template . $banner . "\n\t\t", true, array(185, 0), array(0, 112)),
);

$browser = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v chromium 2>/dev/null'));
if ('' === $browser) {
    // Public emitted-CSS fallback when no real browser is installed.
    if (! str_contains($css, '.' . $wrappers['collection'] . '>.wc-block-components-notices:not(:has(>:not(template))){display:none')) throw new RuntimeException('The collection CSS hides an empty runtime notices region.');
    echo "PASS: emitted notices rule (no Chromium)\n";
    return;
}

$scratch = sys_get_temp_dir() . '/collection-regions-' . bin2hex(random_bytes(6));
mkdir($scratch);
$page = $scratch . '/page.html';
$html = '<!doctype html><body>';
foreach ($cases as [$notices]) {
    $html .= '<iframe style="width:390px;height:400px;border:0" srcdoc="' . htmlspecialchars($render($notices), ENT_QUOTES) . '"></iframe>';
}
$html .= <<<'HTML'
<script>addEventListener('load', () => {
    document.body.dataset.measurements = JSON.stringify([...document.querySelectorAll('body > iframe')].map(frame => {
        const doc = frame.contentDocument, grid = doc.querySelector('.grid').getBoundingClientRect();
        const notices = doc.querySelector('.wc-block-components-notices');
        return {
            notices: frame.contentWindow.getComputedStyle(notices).display !== 'none' && notices.getBoundingClientRect().height > 0,
            cards: [...doc.querySelectorAll('.card')].map(card => { const box = card.getBoundingClientRect(); return [Math.round(box.x - grid.x), Math.round(box.y - grid.y)]; })
        };
    }));
});</script>
HTML;
try {
    file_put_contents($page, $html);
    $dom = shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($browser) . ' --headless --no-sandbox --disable-gpu --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
    if (! preg_match('/data-measurements="([^"]+)"/', (string) $dom, $match)) throw new RuntimeException('Browser did not return collection measurements');
    $measurements = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    $index = 0;
    foreach ($cases as $name => [, $shown, $first, $second]) {
        $actual = $measurements[$index++];
        $expected = array('notices' => $shown, 'cards' => array($first, $second));
        if ($expected !== $actual) throw new RuntimeException($name . ': ' . json_encode(array('expected' => $expected, 'actual' => $actual)));
        echo "PASS: {$name}\n";
    }
} finally {
    array_map('unlink', glob($scratch . '/*') ?: array());
    rmdir($scratch);
}
