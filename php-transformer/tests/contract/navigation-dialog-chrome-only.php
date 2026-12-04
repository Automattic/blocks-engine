<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$html = <<<'HTML'
<!doctype html><html><body>
<header>
  <nav aria-label="Primary"><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li></ul></nav>
  <nav class="mobile-controls" aria-label="Mobile menu">
    <div class="hamburger-controls">
      <button class="menu-toggle" type="button" aria-haspopup="dialog" aria-controls="mobile-panel" aria-expanded="false" data-blocks-engine-capture-dialog-trigger="mobile-panel">Menu</button>
      <div id="mobile-panel" role="dialog" aria-modal="true" hidden data-blocks-engine-capture-dialog-panel="mobile-panel">
        <button type="button" data-blocks-engine-capture-dialog-close="mobile-panel">Close</button>
        <ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li></ul>
      </div>
    </div>
  </nav>
</header>
<main><h1>Home page</h1><p>Welcome.</p></main>
</body></html>
HTML;

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$markup = implode('', array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
preg_match_all('/<!-- wp:navigation\b(?!-)[^>]*-->/', $markup, $matches);
if (array() === $matches[0] || 1 !== count($plan['menus'])) {
    throw new RuntimeException('The primary menu should still be materialized.');
}
foreach ($matches[0] as $opening) {
    if (!str_contains($opening, '"ref":"' . WordPressSitePlan::NAVIGATION_TOKEN_PREFIX)) {
        throw new RuntimeException('Dialog chrome must not produce a navigation block without a menu: ' . $opening);
    }
}
$pattern = '~<nav class="[^"]*\bmobile-controls\b[^"]*" aria-label="Mobile menu">'
    . '<!-- wp:html\b[^>]*-->(<div class="hamburger-controls">.*?)<!-- /wp:html --></nav>~s';
if (1 !== preg_match($pattern, $markup, $chrome)
    || !str_contains($chrome[1], 'data-blocks-engine-capture-dialog-trigger="mobile-panel">Menu</button>')
    || !str_contains($chrome[1], 'data-blocks-engine-capture-dialog-panel="mobile-panel">')
    || !str_contains($chrome[1], 'data-blocks-engine-capture-dialog-close="mobile-panel">Close</button>')) {
    throw new RuntimeException('The source landmark must keep its captured controls together without lowering them as ordinary buttons.');
}

echo "navigation-dialog-chrome-only: ok\n";
